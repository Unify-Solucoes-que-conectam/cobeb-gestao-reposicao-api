<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use App\Http\Resources\AvariaResource;
use App\Http\Resources\ClienteResource;
use App\Http\Resources\NotaFiscalResource;
use App\Models\Avaria;
use App\Models\Cliente;
use Illuminate\Http\Request;

class ClientesController extends Controller
{
    // Listar todos os clientes
    public function index(Request $request)
    {

        // consultar dados dos clientes e filtrar por nome ou cpf se os parâmetros forem fornecidos
        $query = Cliente::query();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($query) use ($search) {
                $query->where('codigo', 'like', '%' . $search . '%')
                    ->orWhere('nome_fantasia', 'like', '%' . $search . '%')
                    ->orWhere('razao_social', 'like', '%' . $search . '%');
            });
        }

        // filtrar por filial (revenda)
        // no tenant "Geral" usa o filtro da tela; numa filial, sempre a filial conectada
        Tenant::atual()->restringir($query, 'filial_id', $request->input('filial', $request->input('filial_id')));

        // paginado quando a tela envia "per_page" (listas com milhares de clientes)
        if ($request->filled('per_page')) {
            $query->with(['categoria', 'filial', 'contatos'])->orderBy('nome_fantasia')->orderBy('id');

            return static::paginarOuListar($request, $query, fn ($cliente) => new ClienteResource($cliente), 'Consulta de clientes realizada com sucesso.');
        }

        // limite opcional (usado pelas buscas de seleção)
        if ($request->filled('limit')) {
            $query->orderBy('nome_fantasia')->limit(min((int) $request->input('limit'), 200));
        }

        $cliente = $query->get()->load('categoria', 'filial', 'contatos');

        try {
            return response()->json([
                'success' => true,
                'message' => 'Consulta de clientes realizada com sucesso.',
                'data' => ClienteResource::collection($cliente)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao consultar clientes.'
            ], 500);
        }
    }

    // listar um cliente específico
    public function show(Request $request, $id)
    {
        // consultar dados do cliente
        $query = Cliente::query()->where('id', $id);

        try {

            $cliente = ClienteResource::collection($query->get()->load('categoria', 'filial', 'contatos'));

            if ($cliente->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cliente não encontrado.'
                ], 404);
            } else {
                return response()->json([
                    'success' => true,
                    'message' => 'Cliente encontrado com sucesso.',
                    'data' => $cliente->first()
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao encontrar cliente.'
            ], 500);
        }
    }

    public function notasFiscais(Request $request, $id, $notaFiscal_numero = null)
    {
        try {
            // 1. Busca o cliente primeiro
            $cliente = Cliente::find($id);

            if (!$cliente) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cliente não encontrado.'
                ], 404);
            }

            // 2. Carrega o relacionamento 'notasFiscais' aplicando o filtro
            $cliente->load(['notasFiscais' => function ($query) use ($request, $notaFiscal_numero) {
                if ($request->filled('search')) {
                    $search = $request->input('search');
                    $query->where('numero', 'like', '%' . $search . '%');
                }
                if ($notaFiscal_numero) {
                    $query->where('numero', $notaFiscal_numero);
                }
            }, 'notasFiscais.produtos', 'notasFiscais.produtos.produto']);

            $notasFiscais = $cliente->notasFiscais;

            // Retorna uma coleção chaveada por 'produto_nota_fiscal_id' => total_quantidade_avariada
            $totaisAvariados = Avaria::where('cliente_id', $id)
                ->whereDate('created_at', now()->toDateString())
                ->with('itens')
                ->get()
                ->pluck('itens')
                ->flatten()
                ->groupBy('produto_nota_fiscal_id')
                ->map(fn($itens) => $itens->sum('quantidade_avariada'));

            // Informa o total já avariado hoje (sempre em UN).
            // A quantidade da nota NÃO é abatida: ela está na unidade da nota (CX, DZ, PCT...)
            // e a avaria é em unidades, então subtrair uma da outra misturaria as unidades.
            if ($totaisAvariados->isNotEmpty()) {
                foreach ($notasFiscais as $notaFiscal) {
                    foreach ($notaFiscal->produtos as $produtoNota) {
                        // $produtoNota->id é a PK da tabela 'produto_nota_fiscal'
                        if ($totaisAvariados->has($produtoNota->id)) {
                            $produtoNota['quantidade_avariada'] = (int) $totaisAvariados->get($produtoNota->id);
                        }
                    }
                }
            }

            // Uma nota pode ter o mesmo produto em mais de uma linha (combo).
            // A operação móvel trabalha com o saldo lógico do produto, mantendo o
            // primeiro item como referência para o endpoint de cadastro.
            foreach ($notasFiscais as $notaFiscal) {
                $produtosAgrupados = $notaFiscal->produtos->groupBy('produto_id')->map(function ($itens) {
                    $referencia = $itens->first();
                    $referencia->quantidade = (int) $itens->sum('quantidade');
                    $referencia->valor_total = $itens->sum('valor_total');
                    $referencia->valor_desconto = $itens->sum('valor_desconto');
                    $referencia->valor_adicional = $itens->sum('valor_adicional');
                    $referencia->quantidade_avariada = (int) $itens->sum(fn ($item) => $item->quantidade_avariada ?? 0);
                    return $referencia;
                })->values();
                $notaFiscal->setRelation('produtos', $produtosAgrupados);
            }

            // Retorna a coleção filtrada
            return response()->json([
                'success' => true,
                'message' => 'Notas fiscais vinculadas encontradas com sucesso.',
                'data'    => $notasFiscais->count() > 1
                    ? NotaFiscalResource::collection($notasFiscais)
                    : ($notasFiscais->isNotEmpty() ? new NotaFiscalResource($notasFiscais->first()) : null)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao encontrar notas fiscais vinculadas.',
                'error'   => $e->getMessage() // Adicionado para facilitar o debug
            ], 500);
        }
    }

    /**

     * Retorna todas as avarias vinculadas a um cliente específico, separando-as por nota fiscal

     */

    public function avarias(Request $request, $id)
    {
        try {
            $query = Avaria::query();

            // filtrar pelo cliente específico
            $query->where('cliente_id', $id);

            // filtrar por status do item, se fornecido na query string
            if ($request->has('status')) {
                $status = $request->input('status');
                $query->where('status', $status);
            }

            $avarias = $query->with([
                'cliente',
                'aprovador',
                'anexos',
                'itens',
                'itens.produtoNotaFiscal.notaFiscal',
                'itens.produtoNotaFiscal.produto',
                'itens.tipoAvaria',
            ])->orderByDesc('created_at')->orderByDesc('id')->get();

            return response()->json([
                'success' => true,
                'message' => 'Avarias vinculadas encontradas com sucesso.',
                'data' => AvariaResource::collection($avarias)
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erro ao encontrar avarias vinculadas.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}
