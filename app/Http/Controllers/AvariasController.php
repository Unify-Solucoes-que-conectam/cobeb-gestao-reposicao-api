<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use App\Events\GlobalEvent;
use App\Http\Resources\AvariaResource;
use App\Http\Resources\ItemAvariaResource;
use App\Jobs\ProcessarRelatorioAvariaJob;
use App\Models\AnexosAvaria;
use App\Models\Avaria;
use App\Models\Cliente;
use App\Models\ClienteTelefones;
use App\Models\ItemAvaria;
use App\Models\Motorista;
use App\Models\ProdutoNotaFiscal;
use App\Services\AvariaWhatsAppNotificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AvariasController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = Avaria::query();

            // 1. Busca agrupada (Isola os ORs dentro de parênteses lógicos)
            if ($request->filled('search')) {
                $search = $request->input('search');

                // Onde (where) inicia o bloco ( )
                $query->where(function ($q) use ($search) {
                    $q->whereHas('cliente', function ($qCliente) use ($search) {
                        $qCliente->where('nome_fantasia', 'like', '%' . $search . '%')
                            ->orWhere('codigo', 'like', '%' . $search . '%')
                        ;
                    })
                        ->orWhere('id', 'like', '%' . $search . '%') // Fecha o bloco ( )
                    ;
                });
            }

            // 2. Filtro de Status
            // O filled garante que só filtra se vier um status válido, ignorando strings vazias
            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            // 3. Filial: no tenant "Geral" usa o filtro da tela; numa filial, sempre a filial conectada
            $tenant = Tenant::atual();
            if (!$tenant->geral || $request->filled('filialId')) {
                $query->whereHas('motorista', fn ($q) => $tenant->restringir($q, 'motoristas.filial_id', $request->input('filialId')));
            }

            $avarias = $query->with([
                'anexos',
                'cliente',
                'cliente.contatos',
                'motorista.mapas' => fn ($query) => $query
                    ->orderByDesc('data_entrega')
                    ->orderByDesc('created_at'),
                'motorista.mapas.filial',
                'motorista.usuario',
                'motorista.cluster',
                'motorista.filial',
                'aprovador',
                'registradoPor',
                'anexos',
                'itens.produtoNotaFiscal.produto',
                'itens.produtoNotaFiscal.notaFiscal',
                'itens.tipoAvaria',
                'itens.trocas.responsavel',
            ])->where('status', '!=', 'pendente')
                // mais recentes primeiro (data de criação)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Avarias carregadas com sucesso.',
                'data' => AvariaResource::collection($avarias),
            ]);
        }
        catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar avarias.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function store(Request $request)
    {
        // 1. Validação fora da transação para economizar recursos de banco
        $validator = Validator::make($request->all(), Avaria::createRules(), Avaria::messages());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erro de validação.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Inicia a transação
            $resultado = DB::transaction(function () use ($request, $validator) {
                $validated = $validator->validated();
                $produtosInput = $request->input('produtos');

                // 2. Agrupa os produtos da requisição por nota_fiscal_id
                // Isso garante que se o motorista mandar produtos de notas diferentes na mesma requisição,
                // o sistema crie/atualize as avarias separadamente.
                $produtosPorNota = [];

                foreach ($produtosInput as $produtoReq) {
                    // Importante: ajuste o namespace '\App\Models\ProdutoNotaFiscal' se o seu for diferente
                    $produtoNota = ProdutoNotaFiscal::find($produtoReq['produto_id']);

                    if ($produtoNota) {
                        $produtosPorNota[$produtoNota->nota_fiscal_id][] = $produtoReq;
                    }
                }

                $avariasProcessadas = [];

                // 3. Processa a regra de negócio para cada Nota Fiscal encontrada
                foreach ($produtosPorNota as $notaFiscalId => $produtosDaNota) {
                    // Busca se JÁ EXISTE uma avaria PENDENTE para este cliente e esta Nota
                    $avaria = Avaria::where('cliente_id', $validated['cliente_id'])
                        ->where('status', 'pendente') // Evita alterar avarias já aprovadas/fechadas
                        ->whereHas('itens.produtoNotaFiscal', function ($q) use ($notaFiscalId) {
                            $q->where('nota_fiscal_id', $notaFiscalId);
                        })
                        ->first()
                    ;

                    // Se não encontrou, cria a Avaria principal
                    if (!$avaria) {
                        $avaria = Avaria::create([
                            ...$validated,
                            'status' => 'pendente',
                            'data_emissao' => today()->toDateString(),
                        ]);
                    }

                    // 4. Processa os itens desta Nota Fiscal
                    $this->registrarItens($avaria, $produtosDaNota, $validated['cliente_id']);

                    // 5. Salva os Anexos vinculados à Avaria (seja ela nova ou existente)
                    $this->salvarAnexos($avaria, $request->input('anexos') ?? []);

                    $avariasProcessadas[] = $avaria;
                }

                return collect($avariasProcessadas);
            });

            return response()->json([
                'success' => true,
                'message' => 'Avaria registrada/atualizada com sucesso.',
            ], 201);
        }
        catch (\Exception $e) {
            Log::error('Erro ao registrar avaria: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Ocorreu um erro ao processar o registro da avaria.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Registro de avaria pelo painel, em nome do motorista (celular descarregado, problema no app...).
     *
     * - A avaria continua vinculada ao motorista (motorista_id), como se ele mesmo tivesse registrado.
     * - Fica gravado quem registrou (registrado_por_id) e uma observação "Registrada pelo painel por X".
     * - Não reaproveita avarias pendentes do app: cria uma avaria nova e já envia para aprovação.
     * - Quantidades SEMPRE em unidades (UN), independente da unidade do produto na nota.
     */
    public function storePainel(Request $request)
    {
        $validator = Validator::make($request->all(), [
            ...Avaria::createRules(),
            'anexos.*.base64' => ['required', 'string', 'max:' . (15 * 1024 * 1024)],
            'observacao' => ['nullable', 'string', 'max:1000'],
        ], [
            ...Avaria::messages(),
            'observacao.max' => 'A observação deve ter no máximo 1000 caracteres.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $usuario = $request->user();
        $motorista = Motorista::with('usuario')->findOrFail($validated['motorista_id']);
        $cliente = Cliente::findOrFail($validated['cliente_id']);

        // numa filial, só é possível registrar para motoristas da filial conectada
        $tenant = Tenant::atual();
        if (!$tenant->geral && $motorista->filial_id !== $tenant->id()) {
            return response()->json(['success' => false, 'message' => 'O motorista não pertence à filial conectada.'], 403);
        }
        if ($cliente->filial_id && $motorista->filial_id && $cliente->filial_id !== $motorista->filial_id) {
            return response()->json(['success' => false, 'message' => 'O cliente não pertence à filial do motorista.'], 422);
        }

        $produtosNota = ProdutoNotaFiscal::with('notaFiscal')->whereIn('id', collect($validated['produtos'])->pluck('produto_id'))->get();
        if ($produtosNota->pluck('nota_fiscal_id')->unique()->count() !== 1) {
            return response()->json(['success' => false, 'message' => 'Registre os produtos de uma nota fiscal por vez.'], 422);
        }
        if ($produtosNota->first()->notaFiscal?->cliente_id !== $cliente->id) {
            return response()->json(['success' => false, 'message' => 'A nota fiscal informada não pertence ao cliente.'], 422);
        }

        $observacao = sprintf(
            'Avaria registrada pelo painel por %s em %s, em nome do motorista %s.',
            $usuario->nome,
            now()->format('d/m/Y H:i'),
            $motorista->usuario?->nome ?? "código {$motorista->codigo}",
        );
        if (filled($validated['observacao'] ?? null)) {
            $observacao .= ' Observação: ' . trim($validated['observacao']);
        }

        try {
            $avaria = DB::transaction(function () use ($validated, $usuario, $observacao) {
                $avaria = Avaria::create([
                    'cliente_id' => $validated['cliente_id'],
                    'motorista_id' => $validated['motorista_id'],
                    'registrado_por_id' => $usuario->id,
                    'observacao' => $observacao,
                    'status' => 'aguardando_aprovacao',
                    'data_emissao' => today()->toDateString(),
                ]);

                $this->registrarItens($avaria, $validated['produtos'], $validated['cliente_id']);
                $this->salvarAnexos($avaria, $validated['anexos'] ?? []);

                return $avaria;
            });
        }
        catch (\Exception $e) {
            Log::error('Erro ao registrar avaria pelo painel: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Ocorreu um erro ao registrar a avaria.',
                'error' => $e->getMessage(),
            ], 500);
        }

        // mesmo fluxo do motorista ao enviar para aprovação (notificação + relatório ao cliente).
        // A avaria já foi gravada: uma falha aqui não pode virar erro 500, senão o usuário
        // tenta de novo e a avaria é registrada em duplicidade.
        try {
            $relatorioEnviado = $this->notificarEnvioParaAprovacao($avaria->fresh());
        }
        catch (\Throwable $e) {
            Log::error('Avaria registrada pelo painel, mas falhou ao notificar/enviar o relatório: ' . $e->getMessage(), ['avaria_id' => $avaria->id]);
            $relatorioEnviado = false;
        }

        return response()->json([
            'success' => true,
            'message' => $relatorioEnviado
                ? "Avaria #{$avaria->id} registrada e enviada para aprovação."
                : "Avaria #{$avaria->id} registrada e enviada para aprovação, mas o relatório não foi enviado ao cliente: contato de WhatsApp não cadastrado.",
            'data' => new AvariaResource($avaria->fresh(['cliente', 'motorista', 'registradoPor', 'itens.produtoNotaFiscal.produto', 'itens.tipoAvaria'])),
        ], 201);
    }

    /**
     * Grava os itens de uma nota fiscal na avaria.
     * A quantidade é SEMPRE em unidades (UN) e não é limitada pela quantidade da nota.
     *
     * @param  array<int, array{produto_id: string, tipo_avaria_id: string, quantidade: int|string}>  $produtosDaNota
     */
    private function registrarItens(Avaria $avaria, array $produtosDaNota, string $clienteId): void
    {
        foreach ($produtosDaNota as $prodReq) {
            $referencia = ProdutoNotaFiscal::lockForUpdate()->findOrFail($prodReq['produto_id']);
            $componentes = ProdutoNotaFiscal::where('nota_fiscal_id', $referencia->nota_fiscal_id)
                ->where('produto_id', $referencia->produto_id)
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            $componentIds = $componentes->pluck('id');

            // Mantém a mesma janela de disponibilidade já usada na consulta
            // de notas, mas aplica o limite ao conjunto inteiro do combo.
            $consumido = ItemAvaria::whereIn('produto_nota_fiscal_id', $componentIds)
                ->whereHas('avaria', fn ($query) => $query
                    ->where('cliente_id', $clienteId)
                    ->whereDate('created_at', now()->toDateString()))
                ->selectRaw('produto_nota_fiscal_id, SUM(quantidade_avariada) as total')
                ->groupBy('produto_nota_fiscal_id')->pluck('total', 'produto_nota_fiscal_id');

            // A quantidade informada NÃO é limitada pela nota fiscal.
            // Distribui primeiro pela capacidade de cada componente (combo) e o excedente
            // vai para o último componente, garantindo que nada seja descartado.
            $restante = (int) $prodReq['quantidade'];
            $ultimoIndice = $componentes->count() - 1;
            foreach ($componentes->values() as $indice => $componente) {
                if ($restante <= 0) break;
                $capacidade = max(0, (int) $componente->quantidade - (int) ($consumido[$componente->id] ?? 0));
                $quantidade = $indice === $ultimoIndice ? $restante : min($restante, $capacidade);
                if ($quantidade <= 0) continue;

                $itemExistente = $avaria->itens()
                    ->where('produto_nota_fiscal_id', $componente->id)
                    ->where('tipo_avaria_id', $prodReq['tipo_avaria_id'])->first();
                if ($itemExistente) {
                    $itemExistente->quantidade_avariada += $quantidade;
                    $itemExistente->save();
                } else {
                    $avaria->itens()->create([
                        'produto_nota_fiscal_id' => $componente->id,
                        'tipo_avaria_id' => $prodReq['tipo_avaria_id'],
                        'quantidade_avariada' => $quantidade,
                    ]);
                }
                $restante -= $quantidade;
            }
        }
    }

    /**
     * Salva as fotos (base64) vinculadas à avaria.
     *
     * @param  array<int, array{nome?: string, base64: string}>  $anexos
     */
    private function salvarAnexos(Avaria $avaria, array $anexos): void
    {
        foreach ($anexos as $anexo) {
            $nomeOriginal = $anexo['nome'] ?? 'anexo_sem_nome.jpg';
            $base64Anexo = $anexo['base64'];

            if (preg_match('/^data:image\/([a-zA-Z0-9]+);base64,/', $base64Anexo, $type)) {
                $extensaoReal = strtolower($type[1]);
            }
            else {
                $extensaoReal = pathinfo($nomeOriginal, PATHINFO_EXTENSION) ?: 'jpg';
            }

            if (strpos($base64Anexo, ',') !== false) {
                $base64Anexo = explode(',', $base64Anexo)[1];
            }

            $base64Anexo = str_replace(' ', '+', $base64Anexo);
            $anexoDecodificado = base64_decode($base64Anexo);

            if ($anexoDecodificado === false) {
                continue;
            }

            $nomeSemExtensao = pathinfo($nomeOriginal, PATHINFO_FILENAME);
            $nomeLimpo = Str::slug($nomeSemExtensao);

            $nomeArquivo = uniqid() . '_' . $nomeLimpo . '.' . $extensaoReal;
            $caminhoAnexo = 'anexos_avarias/' . $nomeArquivo;

            Storage::disk('public')->put($caminhoAnexo, $anexoDecodificado);

            AnexosAvaria::create([
                'avaria_id' => $avaria->id,
                'path' => $caminhoAnexo,
            ]);
        }
    }

    /**
     * Efeitos do envio para aprovação: notifica o painel e envia o relatório (PDF) ao cliente via WhatsApp.
     * Retorna false quando o cliente não tem contato de WhatsApp (relatório não enviado).
     */
    private function notificarEnvioParaAprovacao(Avaria $avaria): bool
    {
        event(new GlobalEvent([
            'titulo' => 'Nova avaria registrada',
            'mensagem' => 'Uma nova avaria foi registrada/atualizada para o cliente: ' . $avaria->cliente->nome_fantasia,
            'tipo' => 'info',
            'data_envio' => now(),
            'lida' => false,
            'link' => null,
        ]));

        // data_emissao é uma coluna "date": compara só a data (o valor em memória pode ter hora)
        $avarias = Avaria::where('cliente_id', $avaria->cliente_id)
            ->whereDate('data_emissao', Carbon::parse($avaria->data_emissao)->toDateString())
            ->get();
        if ($avarias->isEmpty()) {
            $avarias = collect([$avaria]);
        }

        $avariaPrincipal = $avarias->first()->load([
            'itens.produtoNotaFiscal.notaFiscal',
            'itens.tipoAvaria',
            'cliente',
            'cliente.contatos',
        ]);

        $clienteModel = $avariaPrincipal->cliente;
        $enderecoCompleto = $clienteModel->endereco . ', ' . $clienteModel->bairro . ', ' . $clienteModel->cidade . ' - ' . $clienteModel->uf . ', CEP: ' . $clienteModel->cep;
        $contatoCliente = $clienteModel->contatos->where('isWhatsapp', true)->first() ?? null;

        if (!$contatoCliente) {
            return false;
        }

        $tipoDocumento = Str::length($clienteModel->documento ?? '') === 11 ? 'cpf' : 'cnpj';

        $cliente = (object) [
            'nome' => $clienteModel->razao_social ?? $clienteModel->nome_fantasia ?? 'Cliente',
            $tipoDocumento => $clienteModel->documento ?? '',
            'endereco' => $enderecoCompleto ?? 'Endereço não cadastrado',
            'telefone' => $contatoCliente->numero ?? 'N/A',
        ];

        $protocolo = 'AVR-' . $avariaPrincipal->id;

        // Dispara o Job para processar o PDF e o WhatsApp em segundo plano
        ProcessarRelatorioAvariaJob::dispatch(
            $avarias,
            $cliente,
            $contatoCliente,
            $protocolo,
            $avaria->motorista->filial_id,
        );

        return true;
    }

    /**
     * Atualiza a quantidade de um produto específico em uma avaria (via Nota Fiscal).
     */
    public function updateQuantidadeProduto(Request $request, string $avariaId, string $itemId)
    {
        // Valida se a nova quantidade foi enviada e é um número válido
        $request->validate([
            'quantidade' => 'required|integer|min:1',
        ]);

        try {
            $itemAvaria = ItemAvaria::where('avaria_id', $avariaId)
                ->where('id', $itemId)
                ->firstOrFail()
            ;

            // Sem limite pela quantidade da nota fiscal: o motorista pode informar o que desejar
            $produtoNotaFiscal = ProdutoNotaFiscal::find($itemAvaria->produto_nota_fiscal_id);

            if (!$produtoNotaFiscal) {
                return response()->json([
                    'success' => false,
                    'message' => 'Produto não encontrado na nota fiscal.',
                ], 404);
            }

            $itemAvaria->quantidade_avariada = $request->quantidade;
            $itemAvaria->save();

            return response()->json([
                'success' => true,
                'message' => 'Quantidade atualizada com sucesso.',
            ], 200);
        }
        catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Produto não encontrado nas notas fiscais desta avaria.',
            ], 404);
        }
        catch (\Exception $e) {
            Log::error('Erro ao atualizar quantidade do produto na avaria: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Ocorreu um erro ao atualizar a quantidade.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Aprova ou reprova uma avaria.
     *
     * @param  string  $id  UUID da Avaria
     * @return JsonResponse
     */
    public function updateStatus(Request $request, string $id)
    {
        // 1. Valida se o status enviado é estritamente 'aprovada' ou 'reprovada'
        // 1. Valida se o status enviado é estritamente 'aprovada' ou 'reprovada'
        $request->validate([
            'status' => ['required', 'string', 'in:aprovada,reprovada,aguardando_aprovacao,trocada'],
            'motivo_reprovacao' => ['nullable', 'string', 'max:255'],
        ], [
            'status.in' => 'O status deve ser apenas aprovada, reprovada, aguardando aprovação ou trocada.',
        ]);

        // enviar para aprovação é do motorista; os demais status são decisões do monitoramento
        $acao = $request->status === 'aguardando_aprovacao' ? 'avarias.registrar' : 'avarias.aprovar';
        if (!$request->user()->can($acao)) {
            return response()->json([
                'success' => false,
                'message' => $acao === 'avarias.aprovar'
                    ? 'Seu grupo não tem permissão para aprovar ou reprovar avarias.'
                    : 'Seu grupo não tem permissão para enviar avarias para aprovação.',
            ], 403);
        }

        try {
            // 2. Busca a avaria pelo ID
            $avaria = Avaria::findOrFail($id);

            // 4. Atualiza o status e salva
            $avaria->status = $request->status;

            // adicionar dados do aprovador/reprovador de acordo com o status
            if ($request->status === 'aprovada') {
                $avaria->aprovador_id = $request->user()->id;
                $avaria->data_aprovacao = now();
            }
            elseif ($request->status === 'reprovada') {
                $avaria->aprovador_id = $request->user()->id;
                $avaria->data_aprovacao = now();

                if (empty($request->motivo_reprovacao)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'O motivo da reprovação é obrigatório.',
                    ], 400);
                }

                $avaria->motivo_reprovacao = $request->motivo_reprovacao;
            }
            $avaria->save();

            if ($request->status === 'aguardando_aprovacao' && !$this->notificarEnvioParaAprovacao($avaria)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Avaria registrada/atualizada, mas não foi possível enviar relatório via WhatsApp. Contato do cliente não cadastrado.',
                ], 404);
            }

            $clientePhone = $avaria->cliente->contatos
                ->where('isWhatsapp', true)
                ->pluck('numero')
                ->map(fn ($phone) => preg_replace('/\D/', '', (string) $phone))
                ->first(fn ($phone) => strlen($phone) === 11);

            // Se não encontrou nenhum número válido, retorna erro
            if (!$clientePhone) {
                Log::warning("Nenhum número de telefone válido encontrado para o cliente {$avaria->cliente->razao_social} (ID: {$avaria->cliente->id}).");

                $avaria->update([
                    'whatsapp_notification_status' => 'failed',
                    'whatsapp_notification_phone' => null,
                    'whatsapp_notification_error' => 'O cliente não possui um número de WhatsApp válido. Informe um número com DDD para enviar a notificação.',
                    'whatsapp_notification_sent_at' => null,
                ]);

                event(new GlobalEvent([
                    'titulo' => "Falha no WhatsApp — Avaria #{$avaria->id}",
                    'mensagem' => "O cliente da avaria #{$avaria->id} não possui um número de WhatsApp válido. Informe um número com DDD para enviar a notificação.",
                    'tipo' => 'error',
                    'link' => "/admin/avarias?avaria={$avaria->id}",
                ]));

                return response()->json([
                    'success' => true,
                    'message' => "Avaria atualizada para {$request->status}, mas o cliente ainda precisa de um número de WhatsApp válido.",
                    'error_code' => 'WHATSAPP_PHONENUMBER_NOTFOUND',
                    'data' => new AvariaResource($avaria->fresh()),
                ], 200);
            }

            if ($clientePhone && in_array($request->status, ['aprovada', 'reprovada'], true)) {
                app(AvariaWhatsAppNotificationService::class)->queue($avaria, $clientePhone);
            }

            return response()->json([
                'success' => true,
                'message' => in_array($request->status, ['aprovada', 'reprovada'], true)
                    ? "Avaria atualizada para {$request->status}. A notificação do cliente foi enfileirada e será processada em segundo plano."
                    : "Avaria atualizada para {$request->status}.",
                'data' => $avaria,
            ], 200);
        }
        catch (\Exception $e) {
            // Tratamento de erros gerais
            return response()->json([
                'success' => false,
                'message' => 'Ocorreu um erro ao atualizar o status da avaria.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function retryWhatsApp(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?\d[\d\s().-]{9,19}$/'],
        ], ['phone.regex' => 'Informe um telefone válido com DDD.']);

        $avaria = Avaria::query()->with(['cliente', 'motorista.filial'])->findOrFail($id);
        $phone = preg_replace('/\D/', '', $data['phone']);
        if (str_starts_with($phone, '55') && strlen($phone) >= 12) {
            $phone = substr($phone, 2);
        }
        if (strlen($phone) !== 11) {
            return response()->json(['success' => false, 'message' => 'Informe 11 dígitos: DDD e número com o nono dígito.'], 422);
        }

        DB::transaction(function () use ($avaria, $phone) {
            ClienteTelefones::query()->where('cliente_id', $avaria->cliente_id)->update(['isWhatsapp' => false]);
            ClienteTelefones::query()->updateOrCreate(
                ['cliente_id' => $avaria->cliente_id, 'numero' => $phone],
                ['isWhatsapp' => true],
            );
            app(AvariaWhatsAppNotificationService::class)->queue($avaria, $phone, true);
        });

        return response()->json([
            'success' => true,
            'message' => 'Número atualizado. A notificação foi enfileirada novamente.',
            'data' => new AvariaResource($avaria->fresh(['cliente', 'motorista.filial'])),
        ], 202);
    }

    public function itens(Request $request, string $id)
    {
        try {
            $avaria = Avaria::with([
                'itens',
                'itens.produtoNotaFiscal',
                'itens.produtoNotaFiscal.produto',
                'itens.tipoAvaria',
                'itens.trocas.responsavel',
            ])->findOrFail($id);

            return response()->json([
                'success' => true,
                'message' => 'Itens da avaria carregados com sucesso.',
                'data' => ItemAvariaResource::collection($avaria->itens),
            ]);
        }
        catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar itens da avaria.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            $avaria = Avaria::findOrFail($id);

            // Verifica se a avaria está em status 'pendente'
            if ($avaria->status !== 'pendente') {
                return response()->json([
                    'success' => false,
                    'message' => "Não é possível deletar a avaria. O status atual é '{$avaria->status}'.",
                ], 400);
            }

            // Deleta os anexos associados à avaria
            foreach ($avaria->anexos as $anexo) {
                Storage::disk('public')->delete($anexo->path);
                $anexo->delete();
            }

            // Deleta os itens da avaria
            $avaria->itens()->delete();

            // Deleta a avaria
            $avaria->delete();

            return response()->json([
                'success' => true,
                'message' => 'Avaria deletada com sucesso.',
            ]);
        }
        catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Ocorreu um erro ao deletar a avaria.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
