<?php

namespace Tests\Feature;

use App\Models\Cotacao;
use App\Models\CotacaoDestino;
use App\Models\Fornecedor;
use App\Models\FornecedorApelido;
use App\Models\Nota;
use App\Models\User;
use App\Services\AvisosDeSetor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * O passo 5 da cotação e os cards Padaria / Sushi / Restaurante da tela de
 * Notas: o item designado, o fornecedor dele e quando o aviso some.
 */
class ConsideracoesFinaisTest extends TestCase
{
    use RefreshDatabase;

    private User $compras;
    private Cotacao $cotacao;
    private Fornecedor $oesa;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([\App\Events\AvisosDeSetorAlterados::class]);

        // Lista feita na segunda, 02/11; compra na terça, 03/11 (agora); a
        // mercadoria chega na quarta, 04/11.
        CarbonImmutable::setTestNow('2026-11-03 09:00:00');
        \Carbon\Carbon::setTestNow('2026-11-03 09:00:00');

        $this->compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $this->cotacao = Cotacao::create(['titulo' => 'CEASA terça', 'criada_por' => $this->compras->id]);
        $this->cotacao->forceFill(['created_at' => '2026-11-02 16:00:00'])->save();
        $this->oesa = Fornecedor::create(['nome' => 'OESA COMERCIO E VAREJO']);
        Fornecedor::create(['nome' => 'DISTRIBUIDORA OESTE LTDA']);

        foreach (['gb' => 'Gentil Bicalho', 'wa' => 'Wilson Alvarenga'] as $loja => $nome) {
            $this->cotacao->folhas()->create([
                'tipo' => 'compra', 'nome' => "$nome · Mercearia", 'meta' => ['loja' => $loja, 'setor' => 'merc'],
                'colunas' => [], 'linhas' => [
                    ['id' => 'a', 'k' => 'g7891000100103', 'v' => ['produto' => '1501', 'desc' => 'ACUCAR CRISTAL 5KG', 'gtin' => '7891000100103', 'quantidade' => 30, 'fornecedor' => 'Oesa']],
                    ['id' => 'b', 'k' => 'g7891000200200', 'v' => ['produto' => '1502', 'desc' => 'OLEO DE SOJA 900ML', 'gtin' => '7891000200200', 'quantidade' => 20, 'fornecedor' => 'Oesa']],
                    ['id' => 'c', 'k' => 'g7891000300300', 'v' => ['produto' => '1503', 'desc' => 'OLEO DE MILHO 900ML', 'gtin' => '7891000300300']],
                ],
            ]);
        }
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function designar(array $dados)
    {
        return $this->actingAs($this->compras)->postJson(route('cotacao.destinos.designar', $this->cotacao), $dados + ['loja' => 'ambas']);
    }

    private function nota(array $extra = []): Nota
    {
        return Nota::create(array_merge([
            'numero_nota'   => (string) rand(1000, 99999),
            'fornecedor_id' => $this->oesa->id,
            'user_id'       => $this->compras->id,
            'loja'          => 2,
            'origem'        => 'pre_lote',
        ], $extra));
    }

    private function hoje(string $quando): CarbonImmutable
    {
        CarbonImmutable::setTestNow($quando);
        \Carbon\Carbon::setTestNow($quando);

        return CarbonImmutable::today();
    }

    // ── Designar ──────────────────────────────────────────────────────────────

    public function test_acha_o_item_pela_descricao_gtin_ou_codigo_nas_duas_lojas(): void
    {
        $r = $this->designar(['destino' => 'padaria', 'texto' => "Açúcar cristal 5kg\n0007891000200200\n\n1503"])->assertOk();

        $this->assertSame(3, $r->json('adicionados'));
        $this->assertSame([], $r->json('naoAchados'));
        $this->assertSame(6, CotacaoDestino::count());
    }

    public function test_so_uma_loja_e_descricao_com_varios_produtos_pede_escolha(): void
    {
        $r = $this->designar(['destino' => 'sushi', 'loja' => 'wa', 'texto' => "oleo\nfarinha"])->assertOk();

        $this->assertSame([['texto' => 'farinha', 'outrasLojas' => []]], $r->json('naoAchados'));
        $this->assertCount(2, $r->json('varios.0.opcoes'));
        $this->assertSame(0, CotacaoDestino::count());

        $this->designar(['destino' => 'sushi', 'loja' => 'wa', 'chaves' => ['g7891000300300']])->assertOk();
        $this->assertSame(['wa'], CotacaoDestino::pluck('loja')->all());
    }

    public function test_designar_de_novo_troca_o_setor(): void
    {
        $this->designar(['destino' => 'padaria', 'texto' => '1501']);
        $this->designar(['destino' => 'restaurante', 'texto' => '1501']);

        $this->assertSame(['restaurante', 'restaurante'], CotacaoDestino::pluck('destino')->all());
    }

    public function test_outros_papeis_nao_designam(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_RECEBIMENTO]))
            ->postJson(route('cotacao.destinos.designar', $this->cotacao), ['destino' => 'padaria', 'loja' => 'ambas', 'texto' => '1501'])
            ->assertForbidden();
    }

    // ── Vínculo com o cadastro ────────────────────────────────────────────────

    public function test_nome_desconhecido_vem_com_sugestao_e_o_vinculo_fica_gravado(): void
    {
        $r = $this->actingAs($this->compras)->postJson(route('cotacao.fornecedores.resolver'), ['nomes' => ['Oesa']])->assertOk();
        $this->assertNull($r->json('cadastros.oesa.fornecedor'));
        $this->assertSame($this->oesa->id, $r->json('cadastros.oesa.sugestao.id'));

        $this->actingAs($this->compras)->postJson(route('cotacao.fornecedores.vincular'), ['nome' => 'OESA', 'fornecedor_id' => $this->oesa->id])->assertOk();

        $r = $this->actingAs($this->compras)->postJson(route('cotacao.fornecedores.resolver'), ['nomes' => ['Oesa']]);
        $this->assertSame('OESA COMERCIO E VAREJO', $r->json('cadastros.oesa.fornecedor.nome'));
    }

    public function test_gtin_colado_com_espaco_invisivel_ainda_e_achado(): void
    {
        $r = $this->designar(['destino' => 'padaria', 'loja' => 'wa', 'texto' => "\u{200B}7891000100103\u{00A0}\r\n 7891000 200200"])->assertOk();

        $this->assertSame(2, $r->json('adicionados'));
        $this->assertSame([], $r->json('naoAchados'));
    }

    public function test_linha_digitada_a_mao_na_planilha_de_compra_tambem_e_achada(): void
    {
        // Como na planilha real: o item da padaria que não veio da lista do ERP
        // — sem código interno, sem custo, sem chave.
        $folha = $this->cotacao->folhas()->where('meta->loja', 'wa')->first();
        $folha->update(['linhas' => array_merge([
            ['id' => 'manual1', 'v' => ['desc' => 'ACUCAR UNIAO DOCUCAR 1KG (PADARIA)', 'gtin' => '7891910007004', 'quantidade' => '1 caixa', 'fornecedor' => 'Oesa']],
            ['id' => 'vazia', 'v' => []],
        ], $folha->linhas)]);
        AvisosDeSetor::vincular('Oesa', $this->oesa->id);

        $r = $this->designar(['destino' => 'padaria', 'loja' => 'wa', 'texto' => "7891910007004\nacucar uniao docucar 1kg (padaria)"])->assertOk();

        $this->assertSame(1, CotacaoDestino::count());
        $this->assertSame('l:manual1', CotacaoDestino::first()->chave);
        $this->assertSame([], $r->json('naoAchados'));

        $card = AvisosDeSetor::paraNotas(CarbonImmutable::today())[0]['lojas'][0];
        $this->assertSame('wa', $card['loja']);
        $this->assertSame('ACUCAR UNIAO DOCUCAR 1KG (PADARIA)', $card['fornecedores'][0]['itens'][0]['desc']);
    }

    public function test_item_so_na_outra_loja_diz_onde_esta(): void
    {
        $folha = $this->cotacao->folhas()->where('meta->loja', 'wa')->first();
        $folha->update(['linhas' => array_slice($folha->linhas, 1)]);

        $r = $this->designar(['destino' => 'padaria', 'loja' => 'wa', 'texto' => '7891000100103'])->assertOk();

        $this->assertSame([['texto' => '7891000100103', 'outrasLojas' => ['Gentil Bicalho']]], $r->json('naoAchados'));
    }

    public function test_nome_que_nao_e_fornecedor_sai_da_lista_e_nao_vira_aviso(): void
    {
        $this->prepararPadaria();
        $this->actingAs($this->compras)->postJson(route('cotacao.fornecedores.ignorar'), ['nome' => 'oesa', 'ignorar' => true])
            ->assertOk()->assertJsonPath('cadastros.oesa.ignorado', true);

        $this->assertSame([], AvisosDeSetor::situacoes($this->cotacao));
        $this->assertNull($this->cardDaPadaria(CarbonImmutable::today()));

        $this->actingAs($this->compras)->postJson(route('cotacao.fornecedores.ignorar'), ['nome' => 'Oesa', 'ignorar' => false]);
        $this->assertNotNull($this->cardDaPadaria(CarbonImmutable::today()));
    }

    public function test_vincular_a_filial_grava_a_matriz(): void
    {
        $filial = Fornecedor::create(['nome' => 'OESA FILIAL', 'matriz_id' => $this->oesa->id]);

        AvisosDeSetor::vincular('Oesa', $filial->id);

        $this->assertSame($this->oesa->id, FornecedorApelido::first()->fornecedor_id);
    }

    // ── Quando o aviso aparece e some ─────────────────────────────────────────

    private function cardDaPadaria(CarbonImmutable $hoje): ?array
    {
        return collect(AvisosDeSetor::paraNotas($hoje))->firstWhere('destino', 'padaria');
    }

    private function prepararPadaria(): void
    {
        $this->designar(['destino' => 'padaria', 'loja' => 'gb', 'texto' => "1501\n1502\n1503"]);
        AvisosDeSetor::vincular('Oesa', $this->oesa->id);
    }

    public function test_card_mostra_o_fornecedor_e_os_itens_comprados_por_loja(): void
    {
        $this->prepararPadaria();

        $card = $this->cardDaPadaria(CarbonImmutable::today());

        $this->assertSame(['gb'], array_column($card['lojas'], 'loja'));
        $oesa = $card['lojas'][0]['fornecedores'][0];
        $this->assertSame('Oesa', $oesa['fornecedor']);
        $this->assertSame('aguardando', $oesa['estado']);
        $this->assertSame('2026-11-04', $oesa['chegada']);
        // O óleo de milho não foi comprado (sem fornecedor): não há nota a esperar.
        $this->assertSame(['ACUCAR CRISTAL 5KG', 'OLEO DE SOJA 900ML'], array_column($oesa['itens'], 'desc'));
    }

    public function test_nota_liberada_so_no_pre_lote_nao_baixa_o_aviso(): void
    {
        $this->prepararPadaria();
        $this->nota(['liberada_em' => now()]);

        $this->assertSame('nota_chegou', $this->cardDaPadaria(CarbonImmutable::today())['lojas'][0]['fornecedores'][0]['estado']);
    }

    public function test_recebido_fica_ate_o_fim_do_dia_e_some_no_dia_seguinte(): void
    {
        $this->prepararPadaria();
        $nota = $this->nota(['liberada_em' => now()]);

        $quarta = $this->hoje('2026-11-04 10:00:00');
        $nota->update(['recebida_em' => now()]);

        $this->assertSame('recebido', $this->cardDaPadaria($quarta)['lojas'][0]['fornecedores'][0]['estado']);
        $this->assertNull($this->cardDaPadaria($this->hoje('2026-11-05 07:00:00')));
    }

    public function test_nota_lancada_no_recebimento_e_liberada_conta_como_recebida(): void
    {
        $this->prepararPadaria();
        $this->hoje('2026-11-04 10:00:00');
        // Loja 3 é o restaurante da Gentil Bicalho: conta para a GB.
        $this->nota(['origem' => 'recebimento', 'loja' => 3, 'liberada_em' => now()]);

        $this->assertSame('recebido', $this->cardDaPadaria(CarbonImmutable::today())['lojas'][0]['fornecedores'][0]['estado']);
    }

    public function test_nota_de_outra_loja_ou_de_antes_da_compra_nao_conta(): void
    {
        $this->prepararPadaria();
        $this->nota(['origem' => 'recebimento', 'loja' => 12, 'liberada_em' => now()]);
        $antiga = $this->nota(['origem' => 'recebimento', 'liberada_em' => now()->subDays(3)]);
        $antiga->forceFill(['created_at' => now()->subDays(3)])->save();

        $this->assertSame('aguardando', $this->cardDaPadaria(CarbonImmutable::today())['lojas'][0]['fornecedores'][0]['estado']);
    }

    public function test_nota_que_nao_chega_fica_atrasada_por_uma_semana(): void
    {
        $this->prepararPadaria();

        $this->assertSame('atrasado', $this->cardDaPadaria($this->hoje('2026-11-06 08:00:00'))['lojas'][0]['fornecedores'][0]['estado']);
        $this->assertNotNull($this->cardDaPadaria($this->hoje('2026-11-11 08:00:00')));
        $this->assertNull($this->cardDaPadaria($this->hoje('2026-11-12 08:00:00')));
    }

    public function test_sem_vinculo_o_aviso_nunca_baixa_sozinho(): void
    {
        $this->designar(['destino' => 'padaria', 'loja' => 'gb', 'texto' => '1501']);
        $this->oesa->update(['nome' => 'COMERCIAL XYZ']);
        $this->nota(['origem' => 'recebimento', 'liberada_em' => now()]);

        $oesa = $this->cardDaPadaria(CarbonImmutable::today())['lojas'][0]['fornecedores'][0];
        $this->assertNull($oesa['cadastro']);
        $this->assertSame('aguardando', $oesa['estado']);
    }

    // ── Desempenho: cache e avisos só quando interessa ────────────────────────

    public function test_cards_em_cache_mudam_quando_a_nota_do_fornecedor_chega(): void
    {
        $this->prepararPadaria();
        $this->assertSame('aguardando', AvisosDeSetor::paraNotas()[0]['lojas'][0]['fornecedores'][0]['estado']);

        Event::fake([\App\Events\AvisosDeSetorAlterados::class]);
        $this->nota(['origem' => 'recebimento', 'liberada_em' => now()]);

        Event::assertDispatched(\App\Events\AvisosDeSetorAlterados::class);
        $this->assertSame('recebido', AvisosDeSetor::paraNotas()[0]['lojas'][0]['fornecedores'][0]['estado']);
    }

    public function test_nota_de_outro_fornecedor_ou_so_o_visualizando_nao_avisa(): void
    {
        $this->prepararPadaria();
        $nota = $this->nota();
        AvisosDeSetor::paraNotas();

        Event::fake([\App\Events\AvisosDeSetorAlterados::class]);
        $outro = Fornecedor::create(['nome' => 'QUALQUER UM']);
        $this->nota(['fornecedor_id' => $outro->id]);
        Event::assertNotDispatched(\App\Events\AvisosDeSetorAlterados::class);
        $nota->update(['observacao' => 'só um texto']);

        Event::assertNotDispatched(\App\Events\AvisosDeSetorAlterados::class);
    }

    public function test_editar_item_que_nao_esta_em_card_nao_avisa(): void
    {
        $this->prepararPadaria();
        $folha = $this->cotacao->folhas()->where('meta->loja', 'wa')->first();
        Event::fake([\App\Events\AvisosDeSetorAlterados::class]);

        $alterar = fn(string $linha) => $this->actingAs($this->compras)->patchJson(
            route('cotacao.folhas.alterar', [$this->cotacao, $folha]),
            ['ops' => [['t' => 'cels', 'itens' => [[$linha, 'fornecedor', 'Outro']]]]],
        )->assertOk();

        // A padaria é só da GB: mexer na WA não interessa a nenhum card.
        $alterar('a');
        Event::assertNotDispatched(\App\Events\AvisosDeSetorAlterados::class);

        $folhaGb = $this->cotacao->folhas()->where('meta->loja', 'gb')->first();
        $this->actingAs($this->compras)->patchJson(
            route('cotacao.folhas.alterar', [$this->cotacao, $folhaGb]),
            ['ops' => [['t' => 'cels', 'itens' => [['a', 'quantidade', 40]]]]],
        )->assertOk();
        Event::assertDispatched(\App\Events\AvisosDeSetorAlterados::class);
    }

    public function test_endereco_leve_dos_cards(): void
    {
        $this->prepararPadaria();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_RECEBIMENTO]))
            ->getJson(route('notas.avisos-setor'))
            ->assertOk()->assertJsonPath('cards.0.destino', 'padaria');
    }

    public function test_tela_de_notas_recebe_os_cards(): void
    {
        $this->prepararPadaria();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_PRE_LOTE]))
            ->get(route('notas.index'))
            ->assertInertia(fn($page) => $page->has('avisosSetor', 1)->where('avisosSetor.0.destino', 'padaria'));
    }
}
