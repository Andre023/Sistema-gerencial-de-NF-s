<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O fluxo real de ponta a ponta:
 * recebimento lança → pré-lote abre cards → compras corrige → pré-lote reconfere → libera.
 */
class FluxoNotaTest extends TestCase
{
    use RefreshDatabase;

    private User $recebimento;
    private User $preLote;
    private User $compras;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recebimento = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->preLote     = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
        $this->compras     = User::factory()->create(['role' => User::ROLE_COMPRAS]);
    }

    private function nota(array $extra = []): Nota
    {
        $forn = Fornecedor::firstOrCreate(['nome' => 'FORNECEDOR TESTE']);

        return Nota::create(array_merge([
            'numero_nota'   => (string) rand(1000, 99999),
            'fornecedor_id' => $forn->id,
            'user_id'       => $this->recebimento->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ], $extra));
    }

    private function cardAberto(Nota $nota, string $tipo = 'cadastro'): Card
    {
        return $nota->cards()->create([
            'tipo'       => $tipo,
            'status'     => Card::STATUS_ABERTO,
            'aberto_por' => $this->preLote->id,
        ]);
    }

    // ── Lançar ────────────────────────────────────────────────────────────────

    public function test_recebimento_lanca_nota(): void
    {
        $forn = Fornecedor::create(['nome' => 'FORN A']);

        $this->actingAs($this->recebimento)->post(route('notas.store'), [
            'numero_nota'   => '4625',
            'fornecedor_id' => $forn->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ])->assertRedirect();

        $this->assertDatabaseHas('notas', ['numero_nota' => '4625', 'origem' => 'recebimento']);
    }

    public function test_compras_nao_lanca_nota(): void
    {
        $forn = Fornecedor::create(['nome' => 'FORN B']);

        $this->actingAs($this->compras)->post(route('notas.store'), [
            'numero_nota'   => '999',
            'fornecedor_id' => $forn->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ])->assertForbidden();
    }

    // ── Fornecedor novo (checkbox no lançamento) ──────────────────────────────

    public function test_lanca_com_fornecedor_novo_cria_o_fornecedor(): void
    {
        $this->assertDatabaseMissing('fornecedores', ['nome' => 'PADARIA NOVA LTDA']);

        $this->actingAs($this->recebimento)->post(route('notas.store'), [
            'numero_nota'     => '5001',
            'fornecedor_novo' => true,
            'fornecedor_nome' => 'Padaria Nova Ltda',
            'loja'            => 1,
            'origem'          => 'recebimento',
        ])->assertRedirect();

        // Fornecedor foi cadastrado (em maiúsculas, padrão do sistema)
        $forn = Fornecedor::where('nome', 'PADARIA NOVA LTDA')->first();
        $this->assertNotNull($forn);
        $this->assertDatabaseHas('notas', ['numero_nota' => '5001', 'fornecedor_id' => $forn->id]);
    }

    public function test_fornecedor_novo_reaproveita_existente_sem_duplicar(): void
    {
        $forn = Fornecedor::create(['nome' => 'JA EXISTE LTDA']);

        // digita o mesmo nome (minúsculas) com "novo" marcado
        $this->actingAs($this->recebimento)->post(route('notas.store'), [
            'numero_nota'     => '5002',
            'fornecedor_novo' => true,
            'fornecedor_nome' => 'ja existe ltda',
            'loja'            => 1,
            'origem'          => 'recebimento',
        ])->assertRedirect();

        $this->assertSame(1, Fornecedor::where('nome', 'JA EXISTE LTDA')->count());
        $this->assertDatabaseHas('notas', ['numero_nota' => '5002', 'fornecedor_id' => $forn->id]);
    }

    public function test_fornecedor_novo_exige_o_nome(): void
    {
        $this->actingAs($this->recebimento)
            ->from(route('notas.index'))
            ->post(route('notas.store'), [
                'numero_nota'     => '5003',
                'fornecedor_novo' => true,
                'fornecedor_nome' => '',
                'loja'            => 1,
                'origem'          => 'recebimento',
            ])->assertSessionHasErrors('fornecedor_nome');

        $this->assertDatabaseMissing('notas', ['numero_nota' => '5003']);
    }

    // ── Cards: abrir ──────────────────────────────────────────────────────────

    public function test_pre_lote_abre_card(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->preLote)
            ->post(route('notas.cards.store', $nota), ['tipo' => 'cadastro', 'detalhe' => 'Item sem cadastro'])
            ->assertRedirect();

        $this->assertDatabaseHas('cards', [
            'nota_id'    => $nota->id,
            'tipo'       => 'cadastro',
            'status'     => 'aberto',
            'aberto_por' => $this->preLote->id,
        ]);
    }

    /**
     * O recebimento não abre card de conferência.
     *
     * Este teste usava 'cadastro' como exemplo até o recebimento passar a abrir
     * justamente esse (é ele quem esbarra no item sem cadastro ao digitar a
     * nota — ver CardCadastroRecebimentoTest). O que o teste sempre quis dizer
     * continua valendo, e agora com os tipos certos: 'regra' é do pré-lote,
     * 'custo' é de compras, e nenhum dos dois nasce na doca.
     */
    public function test_recebimento_nao_abre_card_de_conferencia(): void
    {
        foreach (['regra', 'custo'] as $tipo) {
            $nota = $this->nota();

            $this->actingAs($this->recebimento)
                ->post(route('notas.cards.store', $nota), ['tipo' => $tipo])
                ->assertForbidden();
        }
    }

    public function test_nao_duplica_card_ativo_do_mesmo_tipo(): void
    {
        $nota = $this->nota();
        $this->cardAberto($nota, 'regra');

        $this->actingAs($this->preLote)
            ->from(route('notas.index'))
            ->post(route('notas.cards.store', $nota), ['tipo' => 'regra'])
            ->assertSessionHasErrors('tipo');

        $this->assertSame(1, $nota->cards()->count());
    }

    // ── Cards: corrigir (compras) — corrigir já resolve, sem confirmação ──────

    /*
     * Os testes daqui usam CUSTO como card de compras, e não cadastro.
     *
     * Cadastro deixou de servir de exemplo genérico: corrigir um cadastro troca
     * ele por outro card (ver CardCadastroTrocaTest), então a nota não fica sem
     * card aberto ao fim — que é justamente o que estes testes medem.
     */

    public function test_compras_corrige_e_card_ja_fica_resolvido(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota, 'custo');

        $this->actingAs($this->compras)
            ->patch(route('notas.cards.corrigir', [$nota, $card]))
            ->assertRedirect();

        $card->refresh();
        $this->assertSame(Card::STATUS_RESOLVIDO, $card->status);
        $this->assertSame($this->compras->id, $card->corrigido_por);
        $this->assertNotNull($card->corrigido_em);
    }

    public function test_corrigir_o_unico_card_deixa_a_nota_reconferir(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota, 'custo');

        $this->actingAs($this->compras)->patch(route('notas.cards.corrigir', [$nota, $card]));

        $this->assertSame(Nota::STATUS_RECONFERIR, $nota->fresh()->load('cards')->statusCalculado());
    }

    public function test_corrigir_um_de_dois_cards_mantem_divergencia_e_o_corrigido_some(): void
    {
        $nota = $this->nota();
        $quantidade = $this->cardAberto($nota, 'quantidade');
        $this->cardAberto($nota, 'custo');

        $this->actingAs($this->compras)->patch(route('notas.cards.corrigir', [$nota, $quantidade]));

        $nota->refresh()->load('cards');
        // Ainda há o card de custo aberto → nota segue com divergência
        $this->assertSame(Nota::STATUS_DIVERGENCIA, $nota->statusCalculado());
        // O corrigido saiu da fila (só cards abertos aparecem)
        $abertos = $nota->cards->where('status', Card::STATUS_ABERTO);
        $this->assertCount(1, $abertos);
        $this->assertSame('custo', $abertos->first()->tipo);
    }

    public function test_recebimento_nao_marca_corrigido(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota);

        $this->actingAs($this->recebimento)
            ->patch(route('notas.cards.corrigir', [$nota, $card]))
            ->assertForbidden();
    }

    public function test_compras_corrige_cadastro_custo_e_quantidade_mas_nao_regra(): void
    {
        // Os tipos que compras arruma no ERP — pode marcar
        foreach (['cadastro', 'custo', 'quantidade'] as $tipo) {
            $nota = $this->nota();
            $card = $this->cardAberto($nota, $tipo);

            // Cadastro exige dizer por qual card ele será trocado — a permissão
            // é a mesma, o que muda é o que a correção significa.
            $corpo = $tipo === 'cadastro' ? ['substituto' => 'sem_pedido'] : [];

            $this->actingAs($this->compras)
                ->patch(route('notas.cards.corrigir', [$nota, $card]), $corpo)
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $this->assertSame(Card::STATUS_RESOLVIDO, $card->fresh()->status, "compras deveria corrigir {$tipo}");
        }

        // Regra é do pré-lote — compras é barrada
        $nota = $this->nota();
        $card = $this->cardAberto($nota, 'regra');

        $this->actingAs($this->compras)
            ->patch(route('notas.cards.corrigir', [$nota, $card]))
            ->assertForbidden();

        $this->assertSame(Card::STATUS_ABERTO, $card->fresh()->status);
    }

    public function test_admin_corrige_qualquer_tipo_inclusive_regra(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $nota  = $this->nota();
        $card  = $this->cardAberto($nota, 'regra');

        $this->actingAs($admin)
            ->patch(route('notas.cards.corrigir', [$nota, $card]))
            ->assertRedirect();

        $this->assertSame(Card::STATUS_RESOLVIDO, $card->fresh()->status);
    }

    // ── Cards: pré-lote resolve regra direto e reabre na conferência ──────────

    public function test_pre_lote_resolve_card_de_regra_direto(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota, 'regra');

        $this->actingAs($this->preLote)
            ->patch(route('notas.cards.resolver', [$nota, $card]))
            ->assertRedirect();

        $card->refresh();
        $this->assertSame(Card::STATUS_RESOLVIDO, $card->status);
        $this->assertSame($this->preLote->id, $card->resolvido_por);
    }

    public function test_pre_lote_reabre_card_resolvido_ainda_errado(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota);
        // compras corrigiu → resolvido
        $card->update(['status' => Card::STATUS_RESOLVIDO, 'corrigido_por' => $this->compras->id, 'corrigido_em' => now()]);

        $this->actingAs($this->preLote)
            ->patch(route('notas.cards.reabrir', [$nota, $card]))
            ->assertRedirect();

        $card->refresh();
        $this->assertSame(Card::STATUS_ABERTO, $card->status);
        $this->assertSame(1, $card->reaberturas);
        $this->assertNull($card->corrigido_por);
    }

    public function test_compras_nao_resolve_card(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota);

        $this->actingAs($this->compras)
            ->patch(route('notas.cards.resolver', [$nota, $card]))
            ->assertForbidden();
    }

    // ── Liberação ─────────────────────────────────────────────────────────────

    public function test_nao_libera_com_card_ativo(): void
    {
        $nota = $this->nota();
        $this->cardAberto($nota);

        $this->actingAs($this->preLote)
            ->from(route('notas.index'))
            ->post(route('notas.liberar', $nota))
            ->assertSessionHasErrors('nota');

        $this->assertNull($nota->fresh()->liberada_em);
    }

    public function test_pre_lote_libera_nota_limpa(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->preLote)
            ->post(route('notas.liberar', $nota))
            ->assertRedirect();

        $nota->refresh();
        $this->assertNotNull($nota->liberada_em);
        $this->assertSame($this->preLote->id, $nota->liberada_por);
    }

    public function test_libera_apos_todos_os_cards_resolvidos(): void
    {
        $nota = $this->nota();
        $card = $this->cardAberto($nota);
        $card->update(['status' => Card::STATUS_RESOLVIDO, 'resolvido_por' => $this->preLote->id, 'resolvido_em' => now()]);

        $this->actingAs($this->preLote)
            ->post(route('notas.liberar', $nota))
            ->assertRedirect();

        $this->assertNotNull($nota->fresh()->liberada_em);
    }

    public function test_recebimento_e_compras_nao_liberam(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->recebimento)->post(route('notas.liberar', $nota))->assertForbidden();
        $this->actingAs($this->compras)->post(route('notas.liberar', $nota))->assertForbidden();
    }

    // ── Excluir ───────────────────────────────────────────────────────────────

    private function liberada(): Nota
    {
        $nota = $this->nota();
        $nota->update(['liberada_em' => now(), 'liberada_por' => $this->preLote->id]);

        return $nota;
    }

    public function test_pre_lote_exclui_nota_da_fila(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->preLote)
            ->delete(route('notas.destroy', $nota))
            ->assertRedirect();

        $this->assertSoftDeleted('notas', ['id' => $nota->id]);
    }

    public function test_admin_exclui_nota_ja_liberada(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $nota  = $this->liberada();

        $this->actingAs($admin)
            ->delete(route('notas.destroy', $nota))
            ->assertRedirect();

        $this->assertSoftDeleted('notas', ['id' => $nota->id]);
    }

    public function test_admin_exclui_nota_da_fila_de_recebimento(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $nota  = $this->nota(['origem' => 'recebimento']);

        $this->actingAs($admin)
            ->delete(route('notas.destroy', $nota))
            ->assertRedirect();

        $this->assertSoftDeleted('notas', ['id' => $nota->id]);
    }

    /** Histórico fechado não é do pré-lote — desfazer liberação é ato de admin */
    public function test_pre_lote_nao_exclui_nota_liberada(): void
    {
        $nota = $this->liberada();

        $this->actingAs($this->preLote)
            ->delete(route('notas.destroy', $nota))
            ->assertForbidden();

        $this->assertNotSoftDeleted('notas', ['id' => $nota->id]);
    }

    public function test_recebimento_e_compras_nao_excluem_nota(): void
    {
        $nota = $this->nota();

        $this->actingAs($this->recebimento)->delete(route('notas.destroy', $nota))->assertForbidden();
        $this->actingAs($this->compras)->delete(route('notas.destroy', $nota))->assertForbidden();

        $this->assertNotSoftDeleted('notas', ['id' => $nota->id]);
    }

    // ── Status derivado ───────────────────────────────────────────────────────

    public function test_status_deriva_do_ciclo_dos_cards(): void
    {
        $nota = $this->nota();
        $nota->load('cards');
        $this->assertSame(Nota::STATUS_PENDENTE, $nota->statusCalculado());

        $card = $this->cardAberto($nota);
        $this->assertSame(Nota::STATUS_DIVERGENCIA, $nota->fresh()->load('cards')->statusCalculado());

        // Corrigido/resolvido: teve divergência e foi tratada → aguarda conferência final
        $card->update(['status' => Card::STATUS_RESOLVIDO]);
        $this->assertSame(Nota::STATUS_RECONFERIR, $nota->fresh()->load('cards')->statusCalculado());

        $nota->update(['liberada_em' => now(), 'liberada_por' => $this->preLote->id]);
        $this->assertSame(Nota::STATUS_LIBERADA, $nota->fresh()->load('cards')->statusCalculado());
    }

    // ── Fila do dia ───────────────────────────────────────────────────────────

    public function test_fila_separa_recebimento_de_pre_lote_e_liberadas(): void
    {
        $this->nota(['numero_nota' => 'R1', 'origem' => 'recebimento']);
        $this->nota(['numero_nota' => 'P1', 'origem' => 'pre_lote']);
        $liberada = $this->nota(['numero_nota' => 'L1']);
        $liberada->update(['liberada_em' => now(), 'liberada_por' => $this->preLote->id]);

        $this->actingAs($this->recebimento)
            ->get(route('notas.index'))
            ->assertInertia(fn($page) => $page
                ->has('recebimento', 1)
                ->where('recebimento.0.numero_nota', 'R1')
                ->has('preLote', 1)
                ->where('preLote.0.numero_nota', 'P1')
                ->has('liberadas', 1)
                ->where('liberadas.0.numero_nota', 'L1'));
    }

    // ── Contador e filtro de "reconferir" (prontas p/ liberar) ────────────────

    public function test_conta_e_filtra_notas_para_reconferir(): void
    {
        $this->nota(['numero_nota' => 'PEND']);                 // pendente (sem card)
        $comDiv = $this->nota(['numero_nota' => 'DIV']);        // com divergência
        $this->cardAberto($comDiv);
        $recon = $this->nota(['numero_nota' => 'RECON']);       // reconferir (card resolvido)
        $this->cardAberto($recon)->update([
            'status' => Card::STATUS_RESOLVIDO, 'corrigido_por' => $this->compras->id, 'corrigido_em' => now(),
        ]);

        // Sem filtro: contador mostra 1 reconferir e a fila traz as 3
        $this->actingAs($this->preLote)
            ->get(route('notas.index'))
            ->assertInertia(fn($page) => $page
                ->where('totalReconferir', 1)
                ->has('recebimento', 3));

        // Filtrando: a fila continua vindo inteira — quem corta pelo chip é a
        // tela (lib/filaNotas.ts), com o status que cada nota leva. O filtro
        // validado volta em `filtros` e o contador segue mostrando o todo.
        $this->actingAs($this->preLote)
            ->get(route('notas.index', ['status' => 'reconferir']))
            ->assertInertia(fn($page) => $page
                ->where('totalReconferir', 1)
                ->has('recebimento', 3)
                ->where('recebimento.2.numero_nota', 'RECON')
                ->where('recebimento.2.status', 'reconferir')
                ->where('filtros.status', 'reconferir'));
    }

    // ── Broadcast: o evento carrega a nota (para patch no cliente) ────────────

    public function test_evento_carrega_a_nota_formatada(): void
    {
        $nota = $this->nota();
        $this->cardAberto($nota, 'cadastro');

        $payload = (new \App\Events\NotaAtualizada($nota))->broadcastWith();

        $this->assertArrayHasKey('nota', $payload);
        $this->assertSame($nota->id, $payload['nota']['id']);
        $this->assertSame('com_divergencia', $payload['nota']['status']);
        $this->assertCount(1, $payload['nota']['cards']);
    }

    public function test_evento_de_remocao_carrega_so_o_id(): void
    {
        $payload = (new \App\Events\NotaAtualizada(removidaId: 42))->broadcastWith();

        $this->assertSame(['removida' => 42], $payload);
    }

    // ── Estatísticas e dossiê: admin e compras ────────────────────────────────

    public function test_estatisticas_e_dossie_so_admin_e_compras(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        foreach (['estatisticas.index', 'dossie.index'] as $rota) {
            $this->actingAs($this->preLote)->get(route($rota))->assertForbidden();
            $this->actingAs($this->recebimento)->get(route($rota))->assertForbidden();
            $this->actingAs($this->compras)->get(route($rota))->assertOk();
            $this->actingAs($admin)->get(route($rota))->assertOk();
        }
    }
}
