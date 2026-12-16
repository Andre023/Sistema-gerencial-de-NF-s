<?php

namespace Tests\Feature;

use App\Models\Cotacao;
use App\Models\CotacaoDestino;
use App\Models\CotacaoDestinoOpcao;
use App\Models\Fornecedor;
use App\Models\User;
use App\Services\AvisosDeSetor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Configurações › Destinos da cotação: as opções do passo 5 (Padaria, Sushi,
 * Restaurante, Açougue…) saíram do código para o banco, e o admin cadastra,
 * edita, ordena, desativa e apaga.
 */
class DestinosDaCotacaoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $compras;
    private Cotacao $cotacao;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([\App\Events\AvisosDeSetorAlterados::class]);

        CarbonImmutable::setTestNow('2026-11-03 09:00:00');
        \Carbon\Carbon::setTestNow('2026-11-03 09:00:00');

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $this->cotacao = Cotacao::create(['titulo' => 'CEASA terça', 'criada_por' => $this->compras->id]);
        $this->cotacao->forceFill(['created_at' => '2026-11-02 16:00:00'])->save();

        $this->cotacao->folhas()->create([
            'tipo' => 'compra', 'nome' => 'Gentil Bicalho · Frios', 'meta' => ['loja' => 'gb', 'setor' => 'frios'],
            'colunas' => [], 'linhas' => [
                ['id' => 'a', 'k' => 'g7891000100103', 'v' => ['produto' => '1501', 'desc' => 'ALCATRA KG', 'gtin' => '7891000100103', 'quantidade' => 30, 'fornecedor' => 'Frigo']],
                ['id' => 'b', 'k' => 'g7891000200200', 'v' => ['produto' => '1502', 'desc' => 'SALMAO KG', 'gtin' => '7891000200200', 'quantidade' => 5, 'fornecedor' => 'Frigo']],
            ],
        ]);
        AvisosDeSetor::vincular('Frigo', Fornecedor::create(['nome' => 'FRIGORIFICO MONLEVADE'])->id);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function designar(string $destino, string $texto = '1501')
    {
        return $this->actingAs($this->compras)->postJson(route('cotacao.destinos.designar', $this->cotacao),
            ['destino' => $destino, 'loja' => 'gb', 'texto' => $texto]);
    }

    private function opcao(string $slug): CotacaoDestinoOpcao
    {
        return CotacaoDestinoOpcao::where('slug', $slug)->firstOrFail();
    }

    // ── O que já vem pronto ───────────────────────────────────────────────────

    public function test_nasce_com_as_tres_de_antes_e_o_acougue(): void
    {
        $this->assertSame(
            [['padaria', 'Padaria', '🥖'], ['sushi', 'Sushi', '🍣'], ['restaurante', 'Restaurante', '🍽️'], ['acougue', 'Açougue', '🥩']],
            CotacaoDestinoOpcao::orderBy('ordem')->get()->map(fn($o) => [$o->slug, $o->nome, $o->icone])->all(),
        );
    }

    public function test_acougue_aparece_no_passo_5_e_recebe_itens_e_vira_card_em_notas(): void
    {
        $this->actingAs($this->compras)->get(route('cotacao.mostrar', $this->cotacao))
            ->assertInertia(fn($page) => $page
                ->where('destinosInternos.3', ['id' => 'acougue', 'nome' => 'Açougue', 'icone' => '🥩', 'ativo' => true]));

        $this->designar('acougue')->assertOk()->assertJsonPath('adicionados', 1);
        $this->assertSame(['acougue'], CotacaoDestino::pluck('destino')->all());

        $card = collect(AvisosDeSetor::paraNotas(CarbonImmutable::today()))->firstWhere('destino', 'acougue');
        $this->assertSame('Açougue', $card['nome']);
        $this->assertSame('🥩', $card['icone']);
        $this->assertSame(['ALCATRA KG'], array_column($card['lojas'][0]['fornecedores'][0]['itens'], 'desc'));
    }

    // ── Quem entra ────────────────────────────────────────────────────────────

    public function test_so_o_admin_abre_e_mexe(): void
    {
        $this->actingAs($this->admin)->get(route('configuracoes.destinos-cotacao'))
            ->assertOk()
            ->assertInertia(fn($page) => $page->component('Configuracoes/DestinosCotacao')->has('opcoes', 4)
                ->where('opcoes.0.id', 'padaria')->where('opcoes.0.usos', 0));

        $this->actingAs($this->compras)->get(route('configuracoes.destinos-cotacao'))->assertForbidden();
        $this->actingAs($this->compras)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => 'Peixaria'])->assertForbidden();
        $this->actingAs($this->compras)->delete(route('configuracoes.destinos-cotacao.destroy', $this->opcao('sushi')))->assertForbidden();
        $this->assertSame(4, CotacaoDestinoOpcao::count());
    }

    // ── Cadastrar, editar, ordenar ────────────────────────────────────────────

    public function test_cadastrar_cria_no_fim_e_ja_vale_no_passo_5(): void
    {
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => '  Peixaria ', 'icone' => '🐟'])
            ->assertSessionHasNoErrors();

        $nova = $this->opcao('peixaria');
        $this->assertSame(['Peixaria', '🐟', 5, true], [$nova->nome, $nova->icone, $nova->ordem, $nova->ativo]);

        $this->designar('peixaria', '1502')->assertOk()->assertJsonPath('adicionados', 1);
    }

    public function test_nome_repetido_ou_vazio_nao_entra(): void
    {
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => 'açougue'])
            ->assertSessionHasErrors('nome');
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => '   '])
            ->assertSessionHasErrors('nome');

        $this->assertSame(4, CotacaoDestinoOpcao::count());
    }

    public function test_slug_nunca_repete_nem_vira_numero(): void
    {
        // Um item antigo gravado com "frios" (sem opção): a nova não pode herdá-lo.
        CotacaoDestino::create(['cotacao_id' => $this->cotacao->id, 'destino' => 'frios', 'loja' => 'gb', 'chave' => 'x']);

        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => 'Frios']);
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => '2']);
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.store'), ['nome' => 'Hortifrúti e verduras da loja nova']);

        $this->assertSame(['frios_2', 'd_2', 'hortifruti_e_ver'],
            CotacaoDestinoOpcao::where('ordem', '>', 4)->orderBy('ordem')->pluck('slug')->all());
        $this->assertTrue(collect(CotacaoDestinoOpcao::pluck('slug'))->every(fn($s) => strlen($s) <= 20));
    }

    public function test_renomear_nao_solta_os_itens_ja_designados(): void
    {
        $this->designar('acougue')->assertOk();

        $this->actingAs($this->admin)->patch(route('configuracoes.destinos-cotacao.update', $this->opcao('acougue')),
            ['nome' => 'Açougue e Frios', 'icone' => '🍖', 'ativo' => true])->assertSessionHasNoErrors();

        $this->assertSame('Açougue e Frios', $this->opcao('acougue')->nome);
        $card = collect(AvisosDeSetor::paraNotas())->firstWhere('destino', 'acougue');
        $this->assertSame(['Açougue e Frios', '🍖'], [$card['nome'], $card['icone']]);
        Event::assertDispatched(\App\Events\AvisosDeSetorAlterados::class);
    }

    public function test_ordenar_muda_a_ordem_dos_botoes_e_dos_cards(): void
    {
        $ids = CotacaoDestinoOpcao::orderBy('ordem')->pluck('id')->all();
        $this->actingAs($this->admin)->post(route('configuracoes.destinos-cotacao.ordenar'), ['ids' => array_reverse($ids)]);

        $this->assertSame(['acougue', 'restaurante', 'sushi', 'padaria'], array_column(CotacaoDestinoOpcao::paraTelaTodas(), 'id'));

        $this->designar('padaria', '1501');
        $this->designar('acougue', '1502');
        $this->assertSame(['acougue', 'padaria'], array_column(AvisosDeSetor::paraNotas(), 'destino'));
    }

    // ── Desativar e apagar ────────────────────────────────────────────────────

    public function test_desativada_some_dos_botoes_mas_o_que_ja_foi_designado_continua(): void
    {
        $this->designar('sushi', '1502')->assertOk();

        $this->actingAs($this->admin)->patch(route('configuracoes.destinos-cotacao.update', $this->opcao('sushi')),
            ['nome' => 'Sushi', 'icone' => '🍣', 'ativo' => false])->assertSessionHasNoErrors();

        // Item novo para ela: recusado.
        $this->designar('sushi', '1501')->assertUnprocessable()->assertJsonValidationErrors('destino');
        // O de antes: continua no passo 5 e no card de Notas.
        $this->actingAs($this->compras)->get(route('cotacao.mostrar', $this->cotacao))
            ->assertInertia(fn($page) => $page->where('destinosInternos.1.ativo', false)->has('consideracoes.destinos', 1));
        $this->assertSame('Sushi', collect(AvisosDeSetor::paraNotas())->firstWhere('destino', 'sushi')['nome']);
    }

    public function test_apaga_a_que_nunca_foi_usada_e_recusa_a_usada(): void
    {
        $this->designar('padaria')->assertOk();

        $this->actingAs($this->admin)->delete(route('configuracoes.destinos-cotacao.destroy', $this->opcao('padaria')))
            ->assertSessionHasErrors('opcao');
        $this->assertSame(1, CotacaoDestino::count());
        $this->assertTrue(CotacaoDestinoOpcao::where('slug', 'padaria')->exists());

        $this->actingAs($this->admin)->delete(route('configuracoes.destinos-cotacao.destroy', $this->opcao('restaurante')))
            ->assertSessionHasNoErrors();
        $this->assertFalse(CotacaoDestinoOpcao::where('slug', 'restaurante')->exists());
        $this->designar('restaurante')->assertUnprocessable();
    }
}
