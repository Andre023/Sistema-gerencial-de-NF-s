<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\Notificacao;
use App\Models\TipoCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Os tipos de card configuráveis (Configurações › Tipos de card), o pedido de
 * reconferência como status, as preferências de aviso e a ordem do caminhão
 * na porta.
 */
class TiposDeCardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $preLote;
    private User $compras;
    private User $recebimento;
    private Fornecedor $forn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin       = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->preLote     = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
        $this->compras     = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $this->recebimento = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->forn        = Fornecedor::create(['nome' => 'FORN TESTE']);
    }

    private function nota(array $extra = []): Nota
    {
        return Nota::create(array_merge([
            'numero_nota'   => (string) rand(1000, 99999),
            'fornecedor_id' => $this->forn->id,
            'user_id'       => $this->recebimento->id,
            'loja'          => 1,
            'origem'        => 'pre_lote',
        ], $extra));
    }

    private function novoTipo(array $dados = [])
    {
        return $this->actingAs($this->admin)->post(route('configuracoes.tipos-card.store'), array_merge([
            'nome' => 'Validade', 'cor' => '#0ea5e9', 'caminho' => 'compras',
            'abrem' => ['pre_lote'], 'resolvem' => ['compras'], 'avisa' => true, 'so_ceasa' => false, 'ativo' => true,
        ], $dados));
    }

    // ── O padrão de fábrica ───────────────────────────────────────────────────

    public function test_a_migration_semeia_os_tipos_de_hoje(): void
    {
        $this->assertSame(Card::TIPOS, Card::tipos());
        $this->assertSame(Card::TIPOS_COMPRAS, Card::tiposCompras());
        $this->assertSame(Card::TIPOS_DOCA, Card::tiposAvisamDoca());
        $this->assertSame(Card::TIPOS_COMPRAS_ABRE, Card::tiposAvisamPreLote());
    }

    // ── Reconferir: um só ─────────────────────────────────────────────────────

    public function test_pedir_reconferencia_poe_a_nota_no_status_reconferir(): void
    {
        $nota = $this->nota(['ceasa' => 1]);

        $this->actingAs($this->compras)->post(route('notas.cards.store', $nota), ['tipo' => 'reconferir'])
            ->assertSessionHasNoErrors();

        $nota->refresh()->load('cards');
        $this->assertSame(Nota::STATUS_RECONFERIR, $nota->statusCalculado());
        $this->assertSame(Card::STATUS_RESOLVIDO, $nota->cards->first()->status);
        $this->assertTrue($nota->podeSerLiberada());
    }

    public function test_reconferir_continua_so_de_ceasa(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->preLote)->post(route('notas.cards.store', $nota), ['tipo' => 'reconferir'])
            ->assertSessionHasErrors('tipo');
        $this->assertSame(0, $nota->cards()->count());
    }

    // ── O admin cria e configura ──────────────────────────────────────────────

    public function test_so_o_admin_abre_a_configuracao(): void
    {
        $this->actingAs($this->admin)->get(route('configuracoes.tipos-card'))->assertOk();

        foreach ([$this->preLote, $this->compras, $this->recebimento] as $u) {
            $this->actingAs($u)->get(route('configuracoes.tipos-card'))->assertForbidden();
            $this->actingAs($u)->post(route('configuracoes.tipos-card.store'), ['nome' => 'X'])->assertForbidden();
        }
    }

    public function test_tipo_novo_segue_o_caminho_escolhido(): void
    {
        $this->novoTipo()->assertSessionHasNoErrors();
        $this->assertContains('validade', Card::tipos());

        $nota = $this->nota();

        // Recebimento não está em "quem abre"
        $this->actingAs($this->recebimento)->post(route('notas.cards.store', $nota), ['tipo' => 'validade'])->assertForbidden();

        $this->actingAs($this->preLote)->post(route('notas.cards.store', $nota), ['tipo' => 'validade'])->assertSessionHasNoErrors();
        $card = $nota->cards()->first();

        // Caminho "compras corrige": o sino cobra compras
        $this->assertTrue(Notificacao::where('user_id', $this->compras->id)->where('tipo', Notificacao::TIPO_DIVERGENCIA)->exists());

        // Recebimento não resolve; compras corrige e a nota vai para Reconferir
        $this->assertFalse($card->podeSerCorrigidoPor($this->recebimento));
        $this->actingAs($this->compras)->patch(route('notas.cards.corrigir', [$nota, $card]))->assertSessionHasNoErrors();
        $this->assertSame(Nota::STATUS_RECONFERIR, $nota->refresh()->load('cards')->statusCalculado());
    }

    public function test_tipo_direto_avisa_quem_resolve(): void
    {
        $this->novoTipo(['nome' => 'Avaria', 'caminho' => 'direto', 'abrem' => ['compras', 'pre_lote'], 'resolvem' => ['recebimento', 'pre_lote']]);
        $nota = $this->nota();

        $this->actingAs($this->compras)->post(route('notas.cards.store', $nota), ['tipo' => 'avaria'])->assertSessionHasNoErrors();

        $this->assertTrue(Notificacao::where('user_id', $this->recebimento->id)->where('tipo', Notificacao::TIPO_DOCA)->exists());
        $this->assertFalse(Notificacao::where('user_id', $this->compras->id)->exists());
    }

    public function test_tipo_desativado_nao_se_abre_e_usado_nao_se_apaga(): void
    {
        $tipo = TipoCard::where('slug', 'bluesoft')->first();
        $this->actingAs($this->admin)->patch(route('configuracoes.tipos-card.update', $tipo), [
            'nome' => 'Bluesoft', 'caminho' => 'direto', 'abrem' => ['pre_lote'], 'resolvem' => ['pre_lote'], 'ativo' => false,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->preLote)->post(route('notas.cards.store', $this->nota()), ['tipo' => 'bluesoft'])
            ->assertSessionHasErrors('tipo');

        $this->actingAs($this->admin)->delete(route('configuracoes.tipos-card.destroy', $tipo))->assertSessionHasErrors('tipo');
        $this->assertNotNull(TipoCard::where('slug', 'bluesoft')->first());
    }

    public function test_renomear_muda_o_nome_em_todo_lugar(): void
    {
        $tipo = TipoCard::where('slug', 'custo')->first();
        $this->actingAs($this->admin)->patch(route('configuracoes.tipos-card.update', $tipo), [
            'nome' => 'Preço', 'caminho' => 'compras', 'abrem' => ['pre_lote'], 'resolvem' => ['compras'],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Preço', Card::rotulo('custo'));
    }

    // ── Preferências de aviso ─────────────────────────────────────────────────

    public function test_aviso_desmarcado_no_perfil_nao_chega(): void
    {
        $this->actingAs($this->compras)->patch(route('profile.notificacoes'), ['notificacoes_desligadas' => ['divergencia']])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->preLote)->post(route('notas.cards.store', $this->nota()), ['tipo' => 'custo']);

        $this->assertFalse(Notificacao::where('user_id', $this->compras->id)->exists());
    }

    public function test_preferencia_so_aceita_avisos_que_existem(): void
    {
        $this->actingAs($this->compras)->patch(route('profile.notificacoes'), ['notificacoes_desligadas' => ['inventado']])
            ->assertSessionHasErrors('notificacoes_desligadas.0');
    }

    // ── Caminhão na porta: quem chegou primeiro ───────────────────────────────

    public function test_caminhao_na_porta_pela_hora_que_chegou(): void
    {
        // Lançada no pré-lote há três dias e o caminhão trouxe agora
        $antecipada = $this->nota(['origem' => 'recebimento', 'origem_anterior' => 'pre_lote', 'origem_alterada_em' => now()]);
        $antecipada->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();

        // Lançada na doca uma hora atrás
        $daDoca = $this->nota(['origem' => 'recebimento']);
        $daDoca->forceFill(['created_at' => now()->subHour()])->saveQuietly();

        $this->actingAs($this->preLote)->get(route('notas.index'))
            ->assertInertia(fn($page) => $page
                ->where('recebimento.0.id', $daDoca->id)
                ->where('recebimento.1.id', $antecipada->id));
    }
}
