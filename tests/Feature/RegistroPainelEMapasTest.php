<?php

namespace Tests\Feature;

use App\Models\Avaria;
use App\Models\Cliente;
use App\Models\ClienteTelefones;
use App\Models\Filial;
use App\Models\Grupo;
use App\Models\Mapa;
use App\Models\Motorista;
use App\Models\NotaFiscal;
use App\Models\Produto;
use App\Models\ProdutoNotaFiscal;
use App\Models\TipoAvaria;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RegistroPainelEMapasTest extends TestCase
{
    use RefreshDatabase;

    private Filial $matriz;
    private Filial $abaete;
    private Motorista $motorista;
    private Cliente $cliente;
    private ProdutoNotaFiscal $itemNota;
    private TipoAvaria $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');

        $this->matriz = Filial::create(['codigo' => '1', 'descricao' => 'Matriz']);
        $this->abaete = Filial::create(['codigo' => '2', 'descricao' => 'Abaeté']);

        $usuarioMotorista = Usuario::create(['nome' => 'João Motorista', 'cpf' => '12345678901', 'senha' => 'x', 'role' => 'motorista']);
        $this->motorista = Motorista::create(['codigo' => '10', 'filial_id' => $this->matriz->id, 'usuario_id' => $usuarioMotorista->id, 'status' => 'ativo']);
        $this->cliente = Cliente::create(['codigo' => '5', 'nome_fantasia' => 'Mercado', 'filial_id' => $this->matriz->id]);
        ClienteTelefones::create(['cliente_id' => $this->cliente->id, 'numero' => '31999999999', 'isWhatsapp' => true]);

        $nota = NotaFiscal::create(['numero' => '1000', 'cliente_id' => $this->cliente->id, 'filial_id' => $this->matriz->id, 'data_emissao' => now()->toDateString()]);
        $produto = Produto::create(['codigo' => 'P1', 'descricao' => 'Refrigerante']);
        // produto vendido em CAIXA: 2 CX na nota
        $this->itemNota = ProdutoNotaFiscal::create(['nota_fiscal_id' => $nota->id, 'produto_id' => $produto->id, 'quantidade' => 2, 'unidade_medida' => 'CX', 'valor_total' => 100]);
        $this->tipo = TipoAvaria::forceCreate(['codigo' => '5', 'nome' => 'Avaria', 'descricao' => 'Produto avariado']);
    }

    private function usuario(string $role, bool $geral = true, array $filiais = []): Usuario
    {
        $u = Usuario::create(['nome' => "Maria {$role}", 'cpf' => (string) random_int(10000000000, 99999999999), 'senha' => 'x', 'role' => $role]);
        $u->acesso_geral = $geral;
        $u->save();
        $u->filiais()->sync($filiais);

        return $u->fresh();
    }

    private function payloadAvaria(int $quantidade = 15): array
    {
        return [
            'motorista_id' => $this->motorista->id,
            'cliente_id' => $this->cliente->id,
            'produtos' => [['produto_id' => $this->itemNota->id, 'tipo_avaria_id' => $this->tipo->id, 'quantidade' => $quantidade]],
            'observacao' => 'Celular do motorista descarregou',
        ];
    }

    // ─── Registro de avaria pelo painel ────────────────────────────────

    public function test_painel_registra_avaria_em_nome_do_motorista_e_envia_para_aprovacao(): void
    {
        $monitoramento = $this->usuario('monitoramento');

        $resposta = $this->actingAs($monitoramento, 'sanctum')
            ->withHeader('X-Tenant', 'geral')
            ->postJson('/avarias/painel', $this->payloadAvaria())
            ->assertCreated();

        $avaria = Avaria::with('itens')->findOrFail($resposta->json('data.id'));

        // dados do motorista permanecem; quem registrou fica gravado na observação
        $this->assertSame($this->motorista->id, $avaria->motorista_id);
        $this->assertSame($monitoramento->id, $avaria->registrado_por_id);
        $this->assertSame('aguardando_aprovacao', $avaria->status);
        $this->assertStringContainsStringIgnoringCase('registrada pelo painel por Maria monitoramento', $avaria->observacao);
        $this->assertStringContainsString(mb_strtoupper('em nome do motorista João Motorista'), mb_strtoupper($avaria->observacao));
        $this->assertStringContainsString('Celular do motorista descarregou', $avaria->observacao);

        // 15 UN registradas mesmo a nota tendo só 2 CX: a quantidade é sempre em unidades
        $this->assertSame(15, (int) $avaria->itens->sum('quantidade_avariada'));
        $this->assertSame('UN', $resposta->json('data.itens.0.produto.unidade_avariada'));
        $this->assertSame($monitoramento->nome, $resposta->json('data.registrado_por.nome'));

        // aparece na listagem do painel com quem registrou
        $lista = $this->actingAs($monitoramento, 'sanctum')->withHeader('X-Tenant', 'geral')->getJson('/avarias')->assertOk()->json('data');
        $this->assertSame($monitoramento->nome, $lista[0]['registrado_por']['nome']);
    }

    public function test_registro_pelo_painel_exige_a_acao(): void
    {
        $motorista = $this->motorista->usuario;
        $this->actingAs($motorista, 'sanctum')->postJson('/avarias/painel', $this->payloadAvaria())->assertForbidden();

        $semAcao = $this->usuario('monitoramento');
        $semAcao->update(['grupo_id' => Grupo::create(['nome' => 'Consulta', 'perfil' => 'monitoramento'])->id]);
        $this->actingAs($semAcao->fresh(), 'sanctum')->withHeader('X-Tenant', 'geral')->postJson('/avarias/painel', $this->payloadAvaria())->assertForbidden();
    }

    public function test_numa_filial_nao_registra_para_motorista_de_outra_filial(): void
    {
        $usuario = $this->usuario('monitoramento', false, [$this->abaete->id]);

        $this->actingAs($usuario, 'sanctum')
            ->withHeader('X-Tenant', $this->abaete->id)
            ->postJson('/avarias/painel', $this->payloadAvaria())
            ->assertForbidden();

        $this->assertSame(0, Avaria::count());
    }

    public function test_nota_de_outro_cliente_e_recusada(): void
    {
        $outro = Cliente::create(['codigo' => '6', 'nome_fantasia' => 'Outro', 'filial_id' => $this->matriz->id]);

        $this->actingAs($this->usuario('monitoramento'), 'sanctum')
            ->withHeader('X-Tenant', 'geral')
            ->postJson('/avarias/painel', ['cliente_id' => $outro->id] + $this->payloadAvaria())
            ->assertStatus(422);
    }

    // ─── Quantidade sempre em UN ───────────────────────────────────────

    public function test_consulta_da_nota_nao_abate_unidades_avariadas_da_quantidade_em_caixas(): void
    {
        $usuario = $this->usuario('monitoramento');
        $this->actingAs($usuario, 'sanctum')->withHeader('X-Tenant', 'geral')
            ->postJson('/avarias/painel', $this->payloadAvaria(5))->assertCreated();

        $nota = $this->actingAs($usuario, 'sanctum')->withHeader('X-Tenant', 'geral')
            ->getJson("/clientes/{$this->cliente->id}/notas-fiscais/1000")
            ->assertOk()->json('data');

        // antes: 2 CX - 5 UN = 0 (unidades misturadas). Agora a nota continua com 2 CX e 5 UN avariadas.
        $this->assertSame(2, $nota['produtos'][0]['quantidade']);
        $this->assertSame('CX', $nota['produtos'][0]['unidade_medida']);
        $this->assertSame(5, $nota['produtos'][0]['quantidade_avariada']);
    }

    // ─── Cadastro de mapas ─────────────────────────────────────────────

    public function test_cadastra_mapa_com_motorista_e_clientes(): void
    {
        $resposta = $this->actingAs($this->usuario('monitoramento'), 'sanctum')
            ->withHeader('X-Tenant', 'geral')
            ->postJson('/mapas', [
                'codigo' => '777',
                'filial_id' => $this->matriz->id,
                'data_entrega' => now()->toDateString(),
                'placa' => 'abc1d23',
                'motorista_id' => $this->motorista->id,
                'clientes' => [$this->cliente->id],
            ])
            ->assertCreated();

        $mapa = Mapa::with('clientes')->findOrFail($resposta->json('data.id'));
        $this->assertSame('ABC1D23', $mapa->placa);
        $this->assertSame($this->motorista->id, $mapa->motorista_id);
        $this->assertNotNull($mapa->designado_em);
        $this->assertSame('em_andamento', $mapa->status);
        $this->assertCount(1, $mapa->clientes);
    }

    public function test_cadastro_de_mapa_valida_codigo_filial_e_data(): void
    {
        $usuario = $this->usuario('monitoramento');
        Mapa::create(['codigo' => '777', 'filial_id' => $this->matriz->id, 'data_entrega' => now()->toDateString(), 'placa' => 'X']);
        $post = fn (array $dados) => $this->actingAs($usuario, 'sanctum')->withHeader('X-Tenant', 'geral')->postJson('/mapas', $dados + [
            'codigo' => '888', 'filial_id' => $this->matriz->id, 'data_entrega' => now()->toDateString(), 'placa' => 'X',
        ]);

        $post(['codigo' => '777'])->assertStatus(422);                                         // código repetido na filial
        $post(['codigo' => '777', 'filial_id' => $this->abaete->id])->assertCreated();         // mesmo código em outra filial
        $post(['data_entrega' => now()->subDay()->toDateString()])->assertStatus(422);         // entrega no passado
        $post(['motorista_id' => $this->motorista->id, 'filial_id' => $this->abaete->id, 'codigo' => '999'])->assertStatus(422); // motorista de outra filial
    }

    public function test_numa_filial_o_mapa_e_sempre_da_filial_conectada(): void
    {
        $usuario = $this->usuario('monitoramento', false, [$this->abaete->id]);

        $resposta = $this->actingAs($usuario, 'sanctum')
            ->withHeader('X-Tenant', $this->abaete->id)
            ->postJson('/mapas', ['codigo' => '1', 'filial_id' => $this->matriz->id, 'data_entrega' => now()->toDateString(), 'placa' => 'X'])
            ->assertCreated();

        $this->assertSame($this->abaete->id, Mapa::findOrFail($resposta->json('data.id'))->filial_id);
    }

    public function test_clientes_da_filial_sao_filtrados_e_paginados_pela_api(): void
    {
        foreach (range(1, 30) as $i) {
            Cliente::create(['codigo' => "C{$i}", 'nome_fantasia' => "Padaria {$i}", 'filial_id' => $this->matriz->id]);
        }
        Cliente::create(['codigo' => 'X1', 'nome_fantasia' => 'Padaria Abaeté', 'filial_id' => $this->abaete->id]);

        $usuario = $this->usuario('monitoramento');
        $get = fn (string $query) => $this->actingAs($usuario, 'sanctum')->withHeader('X-Tenant', 'geral')
            ->getJson("/clientes?filial={$this->matriz->id}&{$query}")->assertOk();

        // só a página pedida, com o total da filial
        $pagina = $get('per_page=10&page=2');
        $this->assertCount(10, $pagina->json('data'));
        $this->assertSame(31, $pagina->json('pagination.total')); // 30 padarias + o cliente do setUp
        $this->assertSame(4, $pagina->json('pagination.last_page'));

        // a busca é feita no servidor e respeita a filial
        $busca = $get('per_page=50&search=Padaria 1');
        $this->assertSame(11, $busca->json('pagination.total')); // 1, 10..19
        $this->assertNotContains('Padaria Abaeté', array_column($busca->json('data'), 'nome_fantasia'));
    }

    public function test_motorista_nao_cadastra_mapa(): void
    {
        $this->actingAs($this->motorista->usuario, 'sanctum')
            ->postJson('/mapas', ['codigo' => '1', 'filial_id' => $this->matriz->id, 'data_entrega' => now()->toDateString(), 'placa' => 'X'])
            ->assertForbidden();
    }
}
