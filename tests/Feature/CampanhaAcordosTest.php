<?php

namespace Tests\Feature;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaAtendimento;
use App\Models\CampanhaFornecedor;
use App\Models\CampanhaNota;
use App\Models\CampanhaPagamento;
use App\Models\CompraPadaria;
use App\Models\Configuracao;
use App\Models\Loja;
use App\Models\User;
use App\Models\UsuarioAcesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Campanha de aniversário — o controle dos acordos, as notas e os relatórios
 * que vieram do Hiper Compras, e a cópia da lista de atendidos.
 */
class CampanhaAcordosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ana;
    private User $bruno;
    private User $recebimento;

    protected function setUp(): void
    {
        parent::setUp();
        Configuracao::definirCampanhaAtiva(true);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Admin']);
        $this->ana = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Ana Compras']);
        $this->bruno = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Bruno Compras']);
        $this->recebimento = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(10, 0));
    }

    private function acordo(array $extra = [], ?User $quem = null): array
    {
        return $this->actingAs($quem ?? $this->ana)->postJson(route('campanha.acordos.store'), array_merge([
            'fornecedor' => 'Café Três Corações', 'cnpjFornecedor' => '17.467.515/0001-07', 'valorInicial' => 1000,
        ], $extra))->assertCreated()->json();
    }

    private function nota(array $extra = [], ?User $quem = null)
    {
        return $this->actingAs($quem ?? $this->ana)->postJson(route('campanha.notas.store'), array_merge([
            'numeroNFe' => '3101573', 'dataCompra' => '2026-11-27', 'fornecedor' => 'CAFE TRES CORACOES SA', 'cnpjFornecedor' => '17.467.515/0001-07',
            'valorTotalNota' => 300, 'itens' => [['descricao' => 'Café 500g', 'quantidade' => 10, 'custoUnitario' => 25]],
        ], $extra));
    }

    private function posicao(int $id): ?array
    {
        return collect($this->actingAs($this->admin)->getJson(route('campanha.acordos.lista'))->json())->firstWhere('id', $id);
    }

    private function pagar(int $acordo, array $extra = [], ?User $quem = null)
    {
        return $this->actingAs($quem ?? $this->ana)->postJson(route('campanha.acordos.pagamento', $acordo), array_merge([
            'requestId' => (string) Str::uuid(), 'valor' => 100, 'dataPagamento' => '2026-12-01', 'forma' => 'pix',
        ], $extra));
    }

    // ─── Quem entra ──────────────────────────────────────────────────────────

    public function test_acesso_e_o_mesmo_da_campanha_e_historico_e_painel_sao_do_admin(): void
    {
        $this->actingAs($this->ana)->get(route('campanha.acordos'))->assertOk()->assertInertia(fn($p) => $p->component('Campanha/Acordos')->where('percentualSugerido', 2));
        $this->actingAs($this->ana)->get(route('campanha.notas.nova'))->assertOk();
        $this->actingAs($this->ana)->get(route('campanha.relatorios'))->assertOk();
        $this->actingAs($this->ana)->get(route('campanha.notas.historico'))->assertForbidden();
        $this->actingAs($this->ana)->get(route('campanha.painel'))->assertForbidden();
        $this->actingAs($this->ana)->getJson(route('campanha.notas.lista'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('campanha.painel'))->assertOk();
        $this->actingAs($this->admin)->get(route('campanha.notas.historico'))->assertOk();

        $this->actingAs($this->recebimento)->getJson(route('campanha.acordos.lista'))->assertForbidden();
        Configuracao::definirCampanhaAtiva(false);
        $this->actingAs($this->ana)->getJson(route('campanha.acordos.lista'))->assertForbidden();
    }

    // ─── Acordos ─────────────────────────────────────────────────────────────

    public function test_cadastra_acordo_com_plano_de_parcelas(): void
    {
        $a = $this->acordo(['valorInicial' => '1000.00', 'faturamento' => 50000, 'observacoes' => 'Aniversário 2026', 'parcelasPagamento' => [
            ['valor' => 500, 'vencimento' => '2026-12-10', 'forma' => 'pix'], ['valor' => 500, 'vencimento' => '2027-01-10', 'forma' => 'bonificacao'],
        ]]);

        $this->assertSame('17467515000107', $a['cnpjFornecedor']);
        $this->assertSame($this->ana->id, $a['compradorId']);
        $this->assertEquals(1000, $a['valorInicial']);
        $this->assertEquals(1000, $a['saldo']);
        $this->assertCount(2, $a['parcelasPagamento']);
        $this->assertSame(CampanhaFornecedor::chaveDe('Café Três Corações'), CampanhaAcordo::find($a['id'])->chave);
    }

    public function test_validacoes_do_acordo(): void
    {
        $post = fn(array $d) => $this->actingAs($this->ana)->postJson(route('campanha.acordos.store'), array_merge(['fornecedor' => 'X Ltda', 'valorInicial' => 100], $d));

        $post(['valorInicial' => 0])->assertJsonValidationErrors('valorInicial');
        $post(['valorInicial' => '10.555'])->assertJsonValidationErrors('valorInicial');
        $post(['cnpjFornecedor' => '123'])->assertJsonValidationErrors('cnpjFornecedor');
        $post(['parcelasPagamento' => [['valor' => 80, 'forma' => 'pix'], ['valor' => 30, 'forma' => 'pix']]])->assertJsonValidationErrors('parcelasPagamento');
        $post(['parcelasPagamento' => [['valor' => 50, 'forma' => 'cheque']]])->assertJsonValidationErrors('parcelasPagamento');
        $post(['vencimentoNota' => '2026-12-20', 'parcelasPagamento' => [['valor' => 50, 'forma' => 'pix']]])->assertJsonValidationErrors('vencimentoNota');
        $post(['compradorId' => $this->recebimento->id])->assertJsonValidationErrors('compradorId');
        $post(['compradorId' => $this->bruno->id])->assertCreated()->assertJsonPath('compradorNome', 'Bruno Compras')->assertJsonPath('lancadoPorNome', 'Ana Compras');
    }

    public function test_saldo_desconta_notas_parcelas_e_pagamentos(): void
    {
        $a = $this->acordo(['parcelasPagamento' => [['valor' => 200, 'vencimento' => '2026-12-05', 'forma' => 'pix'], ['valor' => 300, 'vencimento' => '', 'forma' => 'boleto']]]);

        $this->nota()->assertCreated()->assertJsonPath('acordoId', $a['id']);                     // abate o total da nota: 300
        $parcela = $a['parcelasPagamento'][0]['id'];
        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.parcela', [$a['id'], $parcela]), ['recebido' => true])->assertOk();  // 200
        $this->pagar($a['id'], ['valor' => 150])->assertCreated();                                    // 150

        $pos = $this->posicao($a['id']);
        $this->assertEquals(300, $pos['valorAbatido']);
        $this->assertEquals(350, $pos['valorRecebido']);
        $this->assertEquals(350, $pos['saldo']);
        $this->assertSame(1, $pos['notas']);
        $this->assertEquals([['data' => '2026-11-27', 'valor' => 300]], $pos['abatimentos']);

        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.parcela', [$a['id'], $parcela]), ['recebido' => false])->assertOk();
        $this->assertEquals(550, $this->posicao($a['id'])['saldo']);
    }

    public function test_pagamento_fora_da_nota_regras(): void
    {
        $a = $this->acordo(['valorInicial' => 500]);
        $id = (string) Str::uuid();

        $this->pagar($a['id'], ['requestId' => $id, 'valor' => 100])->assertCreated();
        $this->pagar($a['id'], ['requestId' => $id, 'valor' => 100])->assertOk()->assertJsonPath('alreadyRecorded', true);
        $this->pagar($a['id'], ['requestId' => $id, 'valor' => 90])->assertStatus(409);
        $this->assertSame(1, CampanhaPagamento::count(), 'Repetir o formulário não lança de novo.');

        $this->pagar($a['id'], ['valor' => 401])->assertStatus(409);
        $this->pagar($a['id'], ['dataPagamento' => '2026-12-09'])->assertJsonValidationErrors('valor');
        $this->pagar($a['id'], ['forma' => 'bonificacao'])->assertJsonValidationErrors('numeroNota');
        $this->pagar($a['id'], ['forma' => 'pix', 'numeroNota' => '123'])->assertJsonValidationErrors('numeroNota');
        $this->pagar($a['id'], ['forma' => 'bonificacao', 'numeroNota' => '000.123'])->assertCreated();
        $this->assertSame('123', CampanhaPagamento::where('forma', 'bonificacao')->value('numero_nota'));
        $this->pagar($a['id'], ['forma' => 'bonificacao', 'numeroNota' => '123'])->assertStatus(409);
    }

    public function test_pagamento_numa_parcela_quita_as_seguintes_e_trava_o_plano(): void
    {
        $a = $this->acordo(['valorInicial' => 300, 'parcelasPagamento' => [
            ['valor' => 100, 'vencimento' => '2026-12-10', 'forma' => 'pix'], ['valor' => 100, 'vencimento' => '2027-01-10', 'forma' => 'pix'], ['valor' => 100, 'vencimento' => '2027-02-10', 'forma' => 'bonificacao'],
        ]]);
        [$p1, $p2, $p3] = array_column($a['parcelasPagamento'], 'id');

        $this->pagar($a['id'], ['valor' => 150, 'parcelaId' => $p1])->assertCreated();
        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.parcela', [$a['id'], $p1]), ['recebido' => true])->assertStatus(409);
        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.parcela', [$a['id'], $p3]), ['recebido' => true])->assertStatus(409);

        // Parcela com pagamento ligado não muda nem sai.
        $this->actingAs($this->ana)->putJson(route('campanha.acordos.update', $a['id']), ['valorInicial' => 300, 'parcelasPagamento' => [
            ['id' => $p1, 'valor' => 100, 'vencimento' => '2026-12-10', 'forma' => 'pix'], ['id' => $p3, 'valor' => 200, 'vencimento' => '2027-02-10', 'forma' => 'bonificacao'],
        ]])->assertStatus(409);
        $this->assertCount(3, CampanhaAcordo::find($a['id'])->parcelas);
        $this->assertEquals(150, $this->posicao($a['id'])['saldo']);
    }

    public function test_pagamento_de_varios_acordos_e_tudo_ou_nada(): void
    {
        $a = $this->acordo(['valorInicial' => 100]);
        $b = $this->acordo(['fornecedor' => 'Moinho Sol', 'cnpjFornecedor' => '', 'valorInicial' => 50]);
        $lote = fn(array $valores) => $this->actingAs($this->bruno)->postJson(route('campanha.acordos.lote'), [
            'loteId' => (string) Str::uuid(), 'forma' => 'transferencia', 'observacao' => 'Pix de novembro',
            'itens' => [
                ['acordoId' => $a['id'], 'requestId' => (string) Str::uuid(), 'valor' => $valores[0], 'dataPagamento' => '2026-12-01'],
                ['acordoId' => $b['id'], 'requestId' => (string) Str::uuid(), 'valor' => $valores[1], 'dataPagamento' => '2026-12-02'],
            ],
        ]);

        $lote([100, 60])->assertStatus(409);
        $this->assertSame(0, CampanhaPagamento::count(), 'Um acordo sem saldo derruba o lote inteiro.');

        $lote([100, 50])->assertCreated()->assertJsonPath('registrados', 2)->assertJsonPath('valorTotal', 150);
        $this->assertSame(1, CampanhaPagamento::distinct()->count('lote'));
        $this->assertEquals(0, $this->posicao($a['id'])['saldo']);
        $this->assertEquals(0, $this->posicao($b['id'])['saldo']);
    }

    public function test_estorno_e_de_quem_registrou_ou_do_admin(): void
    {
        $a = $this->acordo();
        $id = (string) Str::uuid();
        $this->pagar($a['id'], ['requestId' => $id], $this->ana)->assertCreated();

        $this->actingAs($this->bruno)->patchJson(route('campanha.acordos.estornar', [$a['id'], $id]))->assertForbidden();
        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.estornar', [$a['id'], $id]))->assertOk();
        $this->actingAs($this->ana)->patchJson(route('campanha.acordos.estornar', [$a['id'], $id]))->assertStatus(409);
        $this->assertNotNull(CampanhaPagamento::where('uuid', $id)->value('estornado_em'), 'Estornar não apaga.');
        $this->assertEquals(1000, $this->posicao($a['id'])['saldo']);

        $outro = (string) Str::uuid();
        $this->pagar($a['id'], ['requestId' => $outro], $this->bruno)->assertCreated();
        $this->actingAs($this->admin)->patchJson(route('campanha.acordos.estornar', [$a['id'], $outro]))->assertOk();
    }

    public function test_excluir_acordo_so_sem_nota_e_sem_pagamento_e_e_esconder(): void
    {
        $com = $this->acordo();
        $this->nota()->assertCreated();
        $this->actingAs($this->ana)->deleteJson(route('campanha.acordos.destroy', $com['id']))->assertStatus(409);

        $pago = $this->acordo(['fornecedor' => 'Pago Ltda', 'cnpjFornecedor' => '']);
        $this->pagar($pago['id'])->assertCreated();
        $this->actingAs($this->ana)->deleteJson(route('campanha.acordos.destroy', $pago['id']))->assertStatus(409);

        $livre = $this->acordo(['fornecedor' => 'Livre Ltda', 'cnpjFornecedor' => '']);
        $this->actingAs($this->ana)->deleteJson(route('campanha.acordos.destroy', $livre['id']))->assertOk();
        $this->assertNotNull(CampanhaAcordo::find($livre['id'])->excluido_em);
        $this->assertNull($this->posicao($livre['id']));
    }

    public function test_nao_reduz_o_valor_abaixo_do_que_ja_foi_abatido(): void
    {
        $a = $this->acordo(['valorInicial' => 500]);
        $this->nota()->assertCreated();   // 300

        $this->actingAs($this->ana)->putJson(route('campanha.acordos.update', $a['id']), ['valorInicial' => 299])->assertJsonValidationErrors('valorInicial');
        $this->actingAs($this->ana)->putJson(route('campanha.acordos.update', $a['id']), ['valorInicial' => 400, 'compradorId' => $this->bruno->id, 'observacoes' => 'novo'])
            ->assertOk()->assertJsonPath('saldo', 100)->assertJsonPath('compradorNome', 'Bruno Compras');
    }

    public function test_avisos_de_vencimento_do_comprador(): void
    {
        $this->acordo(['valorInicial' => 300, 'parcelasPagamento' => [
            ['valor' => 100, 'vencimento' => '2026-12-05', 'forma' => 'pix'], ['valor' => 100, 'vencimento' => '2026-12-12', 'forma' => 'pix'], ['valor' => 100, 'vencimento' => '2027-03-01', 'forma' => 'pix'],
        ]]);
        $this->acordo(['fornecedor' => 'Do Bruno', 'cnpjFornecedor' => '', 'vencimentoNota' => '2026-12-09'], $this->bruno);

        $avisos = $this->actingAs($this->ana)->getJson(route('campanha.acordos.alertas'))->assertOk()->json();
        $this->assertSame(['2026-12-05', '2026-12-12'], array_column($avisos, 'vencimento'));
        $this->assertSame([-3, 4], array_column($avisos, 'diasRestantes'));
        $this->assertSame(['integral'], array_column($this->actingAs($this->bruno)->getJson(route('campanha.acordos.alertas'))->json(), 'tipo'));
    }

    // ─── Notas da campanha ───────────────────────────────────────────────────

    public function test_nota_acha_o_acordo_pelo_cnpj_ou_pede_a_escolha(): void
    {
        $this->nota(['numeroNFe' => '1'])->assertCreated()->assertJsonPath('acordoId', null);   // sem acordo ainda

        $a = $this->acordo();
        $this->nota(['numeroNFe' => '2'])->assertCreated()->assertJsonPath('acordoId', $a['id']);

        $this->acordo();   // segundo acordo do mesmo CNPJ
        $this->nota(['numeroNFe' => '3'])->assertStatus(409);
        $this->nota(['numeroNFe' => '3', 'acordoId' => $a['id']])->assertCreated()->assertJsonPath('acordoId', $a['id']);
        $this->nota(['numeroNFe' => '4', 'acordoId' => null])->assertCreated()->assertJsonPath('acordoId', null);

        // CNPJ diferente: só com a confirmação da escolha manual.
        $outro = $this->acordo(['fornecedor' => 'Outro', 'cnpjFornecedor' => '11.222.333/0001-81']);
        $this->nota(['numeroNFe' => '5', 'acordoId' => $outro['id']])->assertStatus(422);
        $this->nota(['numeroNFe' => '5', 'acordoId' => $outro['id'], 'confirmarAcordoDiferente' => true])->assertCreated();
    }

    public function test_valor_que_abate_e_o_total_da_nota_ou_a_soma_dos_produtos(): void
    {
        $this->nota(['numeroNFe' => '10'])->assertCreated()->assertJsonPath('valorAbatido', 300)->assertJsonPath('valorProdutos', 250);
        $this->nota(['numeroNFe' => '11', 'valorTotalNota' => null])->assertCreated()->assertJsonPath('valorAbatido', 250);
        $this->nota(['numeroNFe' => '12', 'valorTotalNota' => 0])->assertJsonValidationErrors('valorTotalNota');
    }

    public function test_nfe_nao_se_repete_entre_padaria_e_campanha(): void
    {
        $loja = Loja::create(['codigo' => 1, 'nome' => 'Centro', 'ativa' => true]);
        $this->nota(['numeroNFe' => '777', 'lojaDestino' => $loja->id])->assertCreated();
        $this->nota(['numeroNFe' => '0777', 'lojaDestino' => $loja->id])->assertStatus(409);

        $ana = $this->comTelas($this->ana, ['padaria']);
        $padaria = fn(string $n) => $this->actingAs($ana)->postJson(route('padaria.compras.store'), [
            'numeroNFe' => $n, 'dataCompra' => '2026-11-10', 'fornecedor' => 'Moinho', 'lojaDestino' => $loja->id, 'tipoCompra' => 'Para venda',
            'itens' => [['descricao' => 'Farinha', 'quantidade' => 1, 'custoUnitario' => 10]],
        ]);
        $padaria('777')->assertStatus(409);
        $padaria('888')->assertCreated();
        $this->nota(['numeroNFe' => '888', 'lojaDestino' => $loja->id])->assertStatus(409)->assertJsonPath('message', fn($m) => str_contains($m, 'Padaria'));

        $this->actingAs($this->ana)->getJson(route('campanha.notas.existe', ['numero' => '888']))->assertJsonPath('existe', true)->assertJsonPath('onde', 'padaria');
        $this->actingAs($this->ana->fresh())->getJson(route('padaria.compras.existe', ['numero' => '777']))->assertJsonPath('existe', true);
    }

    public function test_com_lojas_cadastradas_a_loja_e_obrigatoria(): void
    {
        $this->nota(['numeroNFe' => '20'])->assertCreated();   // sem lojas: opcional
        Loja::create(['codigo' => 1, 'nome' => 'Centro', 'ativa' => true]);
        $this->nota(['numeroNFe' => '21'])->assertJsonValidationErrors('lojaDestino');
    }

    public function test_vincular_nota_e_historico_do_admin(): void
    {
        $n = $this->nota(['numeroNFe' => '30'])->json();
        $a = $this->acordo();
        $this->actingAs($this->ana)->getJson(route('campanha.notas.existe', ['numero' => '30']))->assertJson(['existe' => true, 'onde' => 'campanha', 'notaId' => $n['id'], 'temAcordo' => false]);

        $this->actingAs($this->ana)->get(route('campanha.notas.vincular.tela', $n['id']))->assertOk()->assertInertia(fn($p) => $p->component('Campanha/Vincular'));
        $this->actingAs($this->ana)->patchJson(route('campanha.notas.vincular', $n['id']), ['acordoId' => $a['id']])->assertOk();
        $this->assertSame($a['id'], CampanhaNota::find($n['id'])->acordo_id);
        $this->assertEquals(700, $this->posicao($a['id'])['saldo']);

        $lista = $this->actingAs($this->admin)->getJson(route('campanha.notas.lista', ['q' => 'café']))->assertOk()->json();
        $this->assertSame(1, $lista['total']);
        $this->assertSame($a['id'], $lista['rows'][0]['acordoId']);

        $this->actingAs($this->ana)->deleteJson(route('campanha.notas.destroy', $n['id']))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson(route('campanha.notas.destroy', $n['id']))->assertOk();
        $this->assertEquals(1000, $this->posicao($a['id'])['saldo']);
    }

    // ─── A lista de atendidos vira acordos ───────────────────────────────────

    public function test_trazer_atendidos_copia_sem_mexer_nas_tabelas_antigas(): void
    {
        $at = CampanhaAtendimento::create(['user_id' => $this->ana->id, 'fornecedor' => 'Laticínios Serra', 'chave' => CampanhaFornecedor::chaveDe('Laticínios Serra'),
            'faturamento' => 100000, 'investimento' => 2000, 'pago' => 0]);
        $at->parcelas()->create(['valor' => 500, 'data' => '2026-10-10']);
        $at->parcelas()->create(['valor' => 300, 'data' => '2026-11-10']);
        $at->recalcularPago();
        CampanhaAtendimento::create(['user_id' => $this->bruno->id, 'fornecedor' => 'Sem Meta', 'chave' => 'SEM META', 'faturamento' => null, 'investimento' => 0, 'pago' => 0]);
        $antes = [\DB::table('campanha_atendimentos')->get()->toArray(), \DB::table('campanha_parcelas')->get()->toArray()];

        $this->artisan('campanha:trazer-atendidos', ['--simular' => true])->assertSuccessful()->expectsOutputToContain('nada foi gravado');
        $this->assertSame(0, CampanhaAcordo::count());

        $this->artisan('campanha:trazer-atendidos')->assertSuccessful();
        $acordo = CampanhaAcordo::where('atendimento_id', $at->id)->sole();
        $this->assertEquals(2000, $acordo->valor);
        $this->assertEquals(100000, $acordo->faturamento);
        $this->assertSame($this->ana->id, $acordo->comprador_id);
        $this->assertSame(2, $acordo->pagamentos()->count());
        $this->assertEquals(1200, $this->posicao($acordo->id)['saldo']);
        $this->assertSame('atendidos', $this->posicao($acordo->id)['origem']);
        $this->assertSame(1, CampanhaAcordo::count(), 'Atendido sem meta e sem pagamento não vira acordo.');

        $this->artisan('campanha:trazer-atendidos')->assertSuccessful();
        $this->assertSame(1, CampanhaAcordo::count());
        $this->assertSame(2, CampanhaPagamento::count(), 'Rodar de novo não duplica.');
        $this->assertEquals($antes, [\DB::table('campanha_atendimentos')->get()->toArray(), \DB::table('campanha_parcelas')->get()->toArray()]);
    }

    public function test_sugestoes_de_fornecedor_juntam_cadastro_e_base_de_faturamento(): void
    {
        \App\Models\Fornecedor::create(['nome' => 'CAFE TRES CORACOES SA', 'cnpj' => '17.467.515/0001-07']);
        CampanhaFornecedor::create(['nome' => 'CAFE TRES CORACOES SA', 'chave' => 'CAFE TRES CORACOES SA', 'faturamento' => 250000]);
        CampanhaFornecedor::create(['nome' => 'CAFE PILAO LTDA', 'chave' => 'CAFE PILAO LTDA', 'faturamento' => 90000]);

        $r = $this->actingAs($this->ana)->getJson(route('campanha.acordos.fornecedores', ['q' => 'cafe']))->assertOk()->json();
        $this->assertSame(['CAFE TRES CORACOES SA', 'CAFE PILAO LTDA'], array_column($r, 'fornecedor'));
        $this->assertSame('17467515000107', $r[0]['cnpj']);
        $this->assertEquals(250000, $r[0]['faturamento']);
    }

    /**
     * Defeito de 11/12/2026: o "Baixar Excel" do Relatório dos acordos usava a
     * rota da Padaria, e quem tinha só a Campanha levava 403.
     */
    public function test_quem_tem_so_a_campanha_baixa_o_excel_do_relatorio(): void
    {
        $this->assertTrue($this->ana->podeUsarCampanha());
        $this->assertFalse($this->ana->podeUsarPadaria(), 'O caso do defeito: Campanha sem Padaria.');

        $pedido = [
            'titulo'  => 'Acordos da campanha',
            'colunas' => [['key' => 'fornecedor', 'label' => 'Fornecedor'], ['key' => 'valorAcordado', 'label' => 'Valor do acordo']],
            'linhas'  => [['Café Três Corações', 1000.5]],
        ];

        $resposta = $this->actingAs($this->ana)->post(route('campanha.exportar.excel'), $pedido);
        $resposta->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('Acordos-da-campanha.xlsx', $resposta->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $resposta->getContent());

        // A Padaria continua fechada para ela, e a Campanha para quem não a tem.
        $this->actingAs($this->ana)->postJson(route('padaria.exportar.excel'), $pedido)->assertForbidden();
        $this->actingAs($this->recebimento)->postJson(route('campanha.exportar.excel'), $pedido)->assertForbidden();

        // Campanha desligada pelo admin: ninguém de compras baixa.
        Configuracao::definirCampanhaAtiva(false);
        $this->actingAs($this->ana)->postJson(route('campanha.exportar.excel'), $pedido)->assertForbidden();
    }
}
