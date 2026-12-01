<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use App\Http\Resources\AvariaResource;
use App\Http\Resources\ClienteResource;
use App\Http\Resources\MapaResource;
use App\Models\Avaria;
use App\Models\Cliente;
use App\Models\ClientesMapa;
use App\Models\Mapa;
use App\Models\Motorista;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MapasController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = Mapa::query();

            // filtro por código
            if ($request->filled('search')) {
                $query->where('codigo', 'like', '%' . $request->input('search') . '%');
            }

            // filial: no tenant "Geral" usa o filtro da tela; numa filial, sempre a filial conectada
            Tenant::atual()->restringir($query, 'filial_id', $request->input('filial'));

            $query->with([
                'clientes',
                'clientes.cliente',
                'motorista',
                'motorista.filial',
                'motorista.cluster',
                'filial'
            ])->orderByDesc('data_entrega')->orderBy('codigo')->orderBy('id');

            // paginado quando a tela envia "per_page"
            return static::paginarOuListar($request, $query, fn ($mapa) => new MapaResource($mapa), 'Mapas carregados com sucesso.');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar mapas.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cadastro manual de mapa (rota), sem depender da importação.
     * Mesmas regras da importação: código único por filial, motorista e clientes da mesma filial.
     * Se o motorista for informado, a designação vale somente hoje (como na tela de designar).
     */
    public function store(Request $request)
    {
        $tenant = Tenant::atual();

        // numa filial, o mapa sempre é da filial conectada
        if (!$tenant->geral && $tenant->id()) {
            $request->merge(['filial_id' => $tenant->id()]);
        }

        $dados = $request->validate([
            'codigo'        => ['required', 'string', 'max:50'],
            'filial_id'     => ['required', 'string', 'exists:filiais,id'],
            'data_entrega'  => ['required', 'date', 'after_or_equal:today'],
            'placa'         => ['required', 'string', 'max:10'],
            'motorista_id'  => ['nullable', 'string', 'exists:motoristas,id'],
            'clientes'      => ['nullable', 'array'],
            'clientes.*'    => ['string', 'distinct', 'exists:clientes,id'],
        ], [
            'codigo.required'             => 'Informe o código do mapa.',
            'filial_id.required'          => 'Informe a filial do mapa.',
            'filial_id.exists'            => 'Filial não encontrada.',
            'data_entrega.required'       => 'Informe a data de entrega.',
            'data_entrega.after_or_equal' => 'A data de entrega não pode ser anterior a hoje.',
            'placa.required'              => 'Informe a placa do veículo.',
            'motorista_id.exists'         => 'Motorista não encontrado.',
            'clientes.*.exists'           => 'Cliente não encontrado.',
        ]);

        $codigo = trim($dados['codigo']);
        $filialId = $dados['filial_id'];
        $clienteIds = $dados['clientes'] ?? [];

        if (Mapa::where('codigo', $codigo)->where('filial_id', $filialId)->exists()) {
            return response()->json(['success' => false, 'message' => "Já existe um mapa com o código {$codigo} nesta filial."], 422);
        }

        if (!empty($dados['motorista_id'])) {
            $motorista = Motorista::find($dados['motorista_id']);
            if ($motorista->filial_id !== $filialId) {
                return response()->json(['success' => false, 'message' => 'O motorista não pertence à filial do mapa.'], 422);
            }
            if ($motorista->status !== 'ativo') {
                return response()->json(['success' => false, 'message' => 'Apenas motoristas ativos podem ser designados.'], 422);
            }
            if (!$request->user()->can('mapas.designar_motorista')) {
                return response()->json(['success' => false, 'message' => 'Seu grupo não tem permissão para designar motoristas.'], 403);
            }
        }

        if ($clienteIds && Cliente::whereIn('id', $clienteIds)->whereNotNull('filial_id')->where('filial_id', '!=', $filialId)->exists()) {
            return response()->json(['success' => false, 'message' => 'Há clientes que não pertencem à filial do mapa.'], 422);
        }

        try {
            $mapa = DB::transaction(function () use ($dados, $codigo, $filialId, $clienteIds) {
                $mapa = new Mapa([
                    'codigo'       => $codigo,
                    'filial_id'    => $filialId,
                    'data_entrega' => $dados['data_entrega'],
                    'placa'        => mb_strtoupper(trim($dados['placa'])),
                ]);
                // a designação (se houver) vale somente hoje: às 00h a rota é encerrada
                $mapa->designar($dados['motorista_id'] ?? null);
                $mapa->save();

                foreach ($clienteIds as $clienteId) {
                    ClientesMapa::firstOrCreate(['mapa_id' => $mapa->id, 'cliente_id' => $clienteId]);
                }

                return $mapa;
            });

            return response()->json([
                'success' => true,
                'message' => "Mapa {$mapa->codigo} cadastrado com sucesso.",
                'data'    => new MapaResource($mapa->load(['clientes.cliente', 'motorista', 'filial'])),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao cadastrar o mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Edição do mapa: somente filial, data de entrega, placa e motorista.
     * O status é recalculado pela data de entrega (passou => encerrado; hoje => em andamento;
     * futura => agendado). Ao trocar a filial, os clientes de outra filial são desvinculados.
     */
    public function update(Request $request, string $mapaId)
    {
        $mapa = Mapa::find($mapaId);
        if (!$mapa) {
            return response()->json(['success' => false, 'message' => 'Mapa não encontrado.'], 404);
        }

        $tenant = Tenant::atual();

        // numa filial, só edita mapas da filial conectada e não pode trocá-la
        if (!$tenant->geral && $tenant->id()) {
            if ($mapa->filial_id !== $tenant->id()) {
                return response()->json(['success' => false, 'message' => 'Mapa não encontrado.'], 404);
            }
            $request->merge(['filial_id' => $tenant->id()]);
        }

        $dados = $request->validate([
            'filial_id'     => ['required', 'string', 'exists:filiais,id'],
            'data_entrega'  => ['required', 'date'],
            'placa'         => ['required', 'string', 'max:10'],
            'motorista_id'  => ['nullable', 'string', 'exists:motoristas,id'],
        ], [
            'filial_id.required'    => 'Informe a filial do mapa.',
            'filial_id.exists'      => 'Filial não encontrada.',
            'data_entrega.required' => 'Informe a data de entrega.',
            'placa.required'        => 'Informe a placa do veículo.',
            'motorista_id.exists'   => 'Motorista não encontrado.',
        ]);

        $filialId = $dados['filial_id'];
        $dataEntrega = \Illuminate\Support\Carbon::parse($dados['data_entrega'])->toDateString();
        $motoristaId = $dados['motorista_id'] ?? null;
        $trocouFilial = $mapa->filial_id !== $filialId;
        $trocouData = substr((string) $mapa->data_entrega, 0, 10) !== $dataEntrega;
        $trocouMotorista = $mapa->motorista_id !== $motoristaId;

        // uma nova data de entrega não pode ser anterior a hoje (a data atual pode ser mantida)
        if ($trocouData && $dataEntrega < today()->toDateString()) {
            return response()->json(['success' => false, 'message' => 'A data de entrega não pode ser anterior a hoje.'], 422);
        }

        if ($trocouFilial && Mapa::where('codigo', $mapa->codigo)->where('filial_id', $filialId)->where('id', '!=', $mapa->id)->exists()) {
            return response()->json(['success' => false, 'message' => "Já existe um mapa com o código {$mapa->codigo} na filial selecionada."], 422);
        }

        if ($trocouMotorista && !$request->user()->can('mapas.designar_motorista')) {
            return response()->json(['success' => false, 'message' => 'Seu grupo não tem permissão para designar motoristas.'], 403);
        }

        // o motorista precisa ser da filial do mapa (inclusive quando só a filial muda)
        if ($motoristaId) {
            $motorista = Motorista::find($motoristaId);
            if ($motorista->filial_id !== $filialId) {
                return response()->json(['success' => false, 'message' => 'O motorista não pertence à filial do mapa.'], 422);
            }
            if ($trocouMotorista && $motorista->status !== 'ativo') {
                return response()->json(['success' => false, 'message' => 'Apenas motoristas ativos podem ser designados.'], 422);
            }
        }

        try {
            $removidos = DB::transaction(function () use ($mapa, $filialId, $dataEntrega, $dados, $motoristaId, $trocouFilial, $trocouMotorista) {
                $mapa->filial_id = $filialId;
                $mapa->data_entrega = $dataEntrega;
                $mapa->placa = mb_strtoupper(trim($dados['placa']));

                if ($trocouMotorista) {
                    $mapa->designar($motoristaId);
                }

                // o status acompanha a data de entrega
                $mapa->sincronizarEncerramento();
                $mapa->save();

                // clientes precisam ser da filial do mapa
                if (!$trocouFilial) {
                    return 0;
                }

                return ClientesMapa::query()
                    ->where('mapa_id', $mapa->id)
                    ->whereHas('cliente', fn ($q) => $q->whereNotNull('filial_id')->where('filial_id', '!=', $filialId))
                    ->delete();
            });

            $mensagem = "Mapa {$mapa->codigo} atualizado com sucesso.";
            if ($removidos > 0) {
                $mensagem .= " {$removidos} cliente(s) de outra filial foram desvinculados.";
            }

            return response()->json([
                'success' => true,
                'message' => $mensagem,
                'data'    => new MapaResource($mapa->load(['clientes.cliente', 'motorista', 'filial'])),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao atualizar o mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function show(Mapa $mapa)
    {
        try {
            $mapa->load([
                'clientes',
                'clientes.cliente',
                'motorista.filial',
                'motorista.cluster'
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Mapa carregado com sucesso.',
                'data'    => new MapaResource($mapa)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function clientes(Request $request, string $mapaId)
    {
        try {
            $user = $request->user();
            $query = ClientesMapa::query();

            // Filtra o mapa pelo ID fornecido
            $query->where('mapa_id', $mapaId);

            $clientesMapa = ClientesMapa::where('mapa_id', $mapaId)
                // motorista só vê os clientes da sua rota em andamento (rotas encerram às 00h)
                ->when($user->role === 'motorista', fn($query) => $query->whereHas('mapa', function ($query) use ($user) {
                    $query->ativos()->where('motorista_id', $user->motorista?->id);
                }))
                ->with([
                    // Usamos um array no 'cliente' para injetar o withCount e carregar as outras relações
                    'cliente' => function ($query) {
                        $query->withCount('notasFiscais') // Traz o número de notas sem carregar todos os registros
                            ->with(['filial', 'categoria', 'contatos']);
                    }
                ])->get();

            // adicionar demais filtros na requisição
            if ($request->has('search')) {
                $search = $request->input('search');
                $clientesMapa = $clientesMapa->filter(function ($clienteMapa) use ($search) {
                    return str_contains(strtolower($clienteMapa->cliente->nome_fantasia), strtolower($search)) ||
                           str_contains(strtolower($clienteMapa->cliente->razao_social), strtolower($search)) ||
                            str_contains(strtolower($clienteMapa->cliente->codigo), strtolower($search));
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Clientes vinculados ao mapa carregados com sucesso.',
                'data'    => ClienteResource::collection($clientesMapa->pluck('cliente'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar clientes vinculados ao mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function avarias(Request $request, string $mapaId)
    {
        try {
            // 1. Encontra todos os IDs de clientes associados ao mapa fornecido
            $clienteIds = ClientesMapa::where('mapa_id', $mapaId)->pluck('cliente_id');

            // 2. Filtra as avarias onde o cliente_id está dentro da lista de clientes do mapa
            $query = Avaria::query()->whereIn('cliente_id', $clienteIds);

            // 3. Carrega os relacionamentos (mantendo a sua lógica original)
            $avariasMapa = $query->with([
                'itens',
                'itens.produtoNotaFiscal' => function ($query) {
                    $query->withCount('produto') // Traz a quantidade de produtos
                        ->with(['produto.tipoMarca', 'produto.embalagem']);
                }
            ])->get();

            return response()->json([
                'success' => true,
                'message' => 'Avarias vinculadas ao mapa carregadas com sucesso.',
                'data'    => AvariaResource::collection($avariasMapa)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar avarias vinculadas ao mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Designa ou troca o motorista responsável pelo mapa.
     * Regra: um mapa que já possui motorista pode ser alterado para outro motorista.
     */
    public function designarMotorista(Request $request, string $mapaId, string $motoristaId)
    {
        try {
            $mapa = Mapa::find($mapaId);
            if (!$mapa) {
                return response()->json(['success' => false, 'message' => 'Mapa não encontrado.'], 404);
            }

            $motorista = Motorista::find($motoristaId);
            if (!$motorista) {
                return response()->json(['success' => false, 'message' => 'Motorista não encontrado.'], 404);
            }

            // o motorista precisa ser da mesma revenda (filial) do mapa
            if ($mapa->filial_id && $motorista->filial_id !== $mapa->filial_id) {
                return response()->json(['success' => false, 'message' => 'O motorista não pertence à filial do mapa.'], 422);
            }

            if ($motorista->status !== 'ativo') {
                return response()->json(['success' => false, 'message' => 'Apenas motoristas ativos podem ser designados.'], 422);
            }

            $trocou = $mapa->motorista_id !== null && $mapa->motorista_id !== $motorista->id;

            // a designação vale somente hoje: às 00h a rota é encerrada
            $mapa->designar($motorista->id);
            $mapa->save();

            return response()->json([
                'success' => true,
                'message' => $trocou ? 'Motorista do mapa alterado com sucesso.' : 'Motorista designado ao mapa com sucesso.',
                'data'    => new MapaResource($mapa->load(['motorista', 'filial'])),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao designar motorista ao mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Substitui a lista de clientes vinculados ao mapa.
     */
    public function atualizarClientes(Request $request, string $mapaId)
    {
        $mapa = Mapa::find($mapaId);
        if (!$mapa) {
            return response()->json(['success' => false, 'message' => 'Mapa não encontrado.'], 404);
        }

        $dados = $request->validate([
            'clientes'   => ['present', 'array'],
            'clientes.*' => ['string', 'distinct', 'exists:clientes,id'],
        ], [
            'clientes.*.exists' => 'Cliente não encontrado.',
        ]);

        $clienteIds = $dados['clientes'];

        // os clientes precisam ser da mesma revenda (filial) do mapa
        if ($mapa->filial_id) {
            $deOutraFilial = Cliente::query()
                ->whereIn('id', $clienteIds)
                ->whereNotNull('filial_id')
                ->where('filial_id', '!=', $mapa->filial_id)
                ->exists();

            if ($deOutraFilial) {
                return response()->json(['success' => false, 'message' => 'Há clientes que não pertencem à filial do mapa.'], 422);
            }
        }

        try {
            DB::transaction(function () use ($mapa, $clienteIds) {
                ClientesMapa::query()
                    ->where('mapa_id', $mapa->id)
                    ->whereNotIn('cliente_id', $clienteIds)
                    ->delete();

                foreach ($clienteIds as $clienteId) {
                    ClientesMapa::firstOrCreate(['mapa_id' => $mapa->id, 'cliente_id' => $clienteId]);
                }
            });

            $mapa->load(['clientes.cliente', 'motorista', 'filial']);

            return response()->json([
                'success' => true,
                'message' => 'Clientes do mapa atualizados com sucesso.',
                'data'    => new MapaResource($mapa),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao atualizar os clientes do mapa.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}
