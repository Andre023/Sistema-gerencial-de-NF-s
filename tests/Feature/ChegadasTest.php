<?php

namespace Tests\Feature;

use App\Events\AvisosDeSetorAlterados;
use App\Events\ChegadasAtualizadas;
use App\Models\CaminhaoAcesso;
use App\Models\CaminhaoComentario;
use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\Card;
use App\Models\ChegadaConferente;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\Ocorrencia;
use App\Models\PerfilAcesso;
use App\Models\User;
use App\Support\Chegadas\ChegadasDoDia;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use App\Services\Ocorrencias;
use App\Support\Telas;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Chegadas: a planilha de chegada dos caminhões dentro do sistema.
 *
 * Fase 1 sai sozinha das notas (pendente, recusada/recolhida, aguardando
 * recebimento); Fase 2 é marcada pelo recebimento (iniciado, recebida). Uma
 * linha por caminhão: notas do mesmo fornecedor lançadas perto uma da outra.
 */
class ChegadasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $recebimento;      // papel recebimento, liberado: "Pode mexer"
    private User $recebimentoSem;   // papel recebimento, não liberado
    private User $compras;          // liberado: "Só vê"
    private User $preLote;
    private Fornecedor $a;
    private Fornecedor $b;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ChegadasAtualizadas::class, AvisosDeSetorAlterados::class]);
        $this->agora('2026-12-16 11:40:00');

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->recebimentoSem = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->preLote = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);

        // A aba Caminhões é liberada por pessoa (Configurações › Caminhões).
        $this->recebimento = $this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_RECEBIMENTO]), CaminhaoAcesso::MEXER);
        $this->compras = $this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_COMPRAS]), CaminhaoAcesso::VER);

        $this->a = Fornecedor::create(['nome' => 'LATICINIOS TESTE']);
        $this->b = Fornecedor::create(['nome' => 'BISCOITOS TESTE']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function liberarCaminhoes(User $u, string $nivel): User
    {
        CaminhaoAcesso::updateOrCreate(['user_id' => $u->id], ['nivel' => $nivel]);

        return $u->fresh();
    }

    private function agora(string $quando): void
    {
        Carbon::setTestNow($quando);
        CarbonImmutable::setTestNow($quando);
    }

    /** Uma nota lançada como caminhão na porta, às $hora do dia de teste. */
    private function nota(Fornecedor $f, string $hora, array $extra = []): Nota
    {
        $nota = Nota::create(array_merge([
            'numero_nota'   => (string) random_int(10000, 99999),
            'fornecedor_id' => $f->id,
            'user_id'       => $this->recebimentoSem->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ], $extra));
        $nota->forceFill(['created_at' => "2026-12-16 {$hora}:00", 'updated_at' => "2026-12-16 {$hora}:00"])->saveQuietly();

        return $nota->fresh();
    }

    private function liberar(Nota $n, string $hora = '10:00'): void
    {
        $n->forceFill(['liberada_em' => "2026-12-16 {$hora}:00", 'liberada_por' => $this->preLote->id])->saveQuietly();
    }

    private function linhas(): array
    {
        return ChegadasDoDia::caminhoes('2026-12-16');
    }

    private function linhaDe(Fornecedor $f): array
    {
        $linhas = array_values(array_filter($this->linhas(), fn($c) => $c['fornecedor'] === $f->nome));
        $this->assertCount(1, $linhas, 'Esperava uma linha só de ' . $f->nome);

        return $linhas[0];
    }

    private function iniciar(User $quem, array $notas, ?ChegadaConferente $conferente = null)
    {
        return $this->actingAs($quem)->postJson(route('chegadas.iniciar'), [
            'data' => '2026-12-16', 'notas' => array_map(fn(Nota $n) => $n->id, $notas), 'conferente_id' => $conferente?->id,
        ]);
    }

    private function conferente(string $nome, bool $ativo = true): ChegadaConferente
    {
        return ChegadaConferente::create(['nome' => $nome, 'ativo' => $ativo]);
    }

    // ── Quem vê e quem marca ──────────────────────────────────────────────────

    public function test_so_quem_foi_liberado_ve_e_no_comeco_e_so_o_admin(): void
    {
        $this->actingAs($this->admin)->get(route('chegadas.index'))
            ->assertOk()
            ->assertInertia(fn($p) => $p->component('Chegadas/Index')->where('data', '2026-12-16'));

        // A aba saiu dos perfis: nenhum perfil traz Caminhões.
        $this->assertNotContains(Telas::CHEGADAS, Telas::chaves());
        $this->assertNotContains(Telas::CHEGADAS_MEXER, Telas::chaves());
        foreach (PerfilAcesso::PADRAO_DOS_PAPEIS as [, $telas]) {
            $this->assertNotContains(Telas::CHEGADAS, $telas);
        }
        $this->actingAs($this->recebimentoSem)->get(route('chegadas.index'))->assertRedirect();
        $this->actingAs($this->recebimentoSem)->getJson(route('chegadas.dados'))->assertForbidden();
        $this->assertFalse($this->recebimentoSem->podeUsarChegadas());

        // Perfil antigo com as chaves guardadas não dá mais acesso.
        $perfil = PerfilAcesso::create(['nome' => 'Antigo', 'telas' => [Telas::NOTAS, Telas::CHEGADAS, Telas::CHEGADAS_MEXER]]);
        $u = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $u->perfisDeAcesso()->sync([$perfil->id]);
        $this->assertFalse($u->fresh()->podeUsarChegadas());

        // Liberado por pessoa, abre.
        $this->actingAs($this->recebimento)->get(route('chegadas.index'))->assertOk();
    }

    public function test_dois_acessos_quem_so_ve_e_quem_pode_mexer(): void
    {
        $n = $this->nota($this->a, '09:00');
        $this->liberar($n);

        // "Só vê": vê a aba, os dados e a planilha, mas não mexe.
        $this->assertTrue($this->compras->podeUsarChegadas());
        $this->assertFalse($this->compras->podeMarcarChegadas());
        $this->actingAs($this->compras)->get(route('chegadas.index'))->assertOk()
            ->assertInertia(fn($p) => $p->where('auth.can.usarChegadas', true)->where('auth.can.marcarChegadas', false));
        $this->actingAs($this->compras)->getJson(route('chegadas.dados', ['data' => '2026-12-16']))->assertOk();
        $this->actingAs($this->compras)->get(route('chegadas.excel', ['data' => '2026-12-16']))->assertOk();
        $this->iniciar($this->compras, [$n])->assertForbidden();
        $this->iniciar($this->recebimentoSem, [$n])->assertForbidden();
        $this->assertSame(0, ChegadaRecebimento::count());

        // "Pode mexer" é da pessoa, não do papel: o pré-lote liberado mexe; o
        // recebimento com "só vê", não; visitante nunca (é só leitura).
        $this->assertTrue($this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_PRE_LOTE]), CaminhaoAcesso::MEXER)->podeMarcarChegadas());
        $this->assertFalse($this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_RECEBIMENTO]), CaminhaoAcesso::VER)->podeMarcarChegadas());
        $visitante = $this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_VISITANTE]), CaminhaoAcesso::MEXER);
        $this->assertTrue($visitante->podeUsarChegadas());
        $this->assertFalse($visitante->podeMarcarChegadas());
        $this->assertTrue($this->admin->podeMarcarChegadas());

        $this->actingAs($this->recebimento)->get(route('chegadas.index'))
            ->assertInertia(fn($p) => $p->where('auth.can.marcarChegadas', true));
        $this->iniciar($this->recebimento, [$n])->assertOk();
        $this->assertSame(1, ChegadaRecebimento::count());
    }

    public function test_admin_libera_por_pessoa_em_configuracoes_caminhoes(): void
    {
        $ana = User::factory()->create(['role' => User::ROLE_PRE_LOTE, 'name' => 'Ana Teste']);
        $liberar = fn(User $quem, User $pessoa, string $nivel) => $this->actingAs($quem)
            ->post(route('configuracoes.caminhoes.acesso'), ['user_id' => $pessoa->id, 'nivel' => $nivel]);

        // A lista: todas as contas de gente menos os admins, com o nível de cada uma.
        $this->actingAs($this->admin)->get(route('configuracoes.caminhoes'))->assertOk()
            ->assertInertia(fn($p) => $p->component('Configuracoes/Caminhoes')
                ->where('pessoas', fn($lista) => collect($lista)->firstWhere('id', $ana->id)['nivel'] === 'nenhum'
                    && collect($lista)->firstWhere('id', $this->recebimento->id)['nivel'] === 'mexer'
                    && collect($lista)->firstWhere('id', $this->compras->id)['nivel'] === 'ver'
                    && ! collect($lista)->contains('id', $this->admin->id)));

        $liberar($this->admin, $ana, 'ver')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([true, false], [$ana->fresh()->podeUsarChegadas(), $ana->fresh()->podeMarcarChegadas()]);
        $liberar($this->admin, $ana, 'mexer')->assertSessionHasNoErrors();
        $this->assertSame([true, true], [$ana->fresh()->podeUsarChegadas(), $ana->fresh()->podeMarcarChegadas()]);
        $this->assertSame($this->admin->id, CaminhaoAcesso::where('user_id', $ana->id)->value('liberado_por'));
        $liberar($this->admin, $ana, 'nenhum')->assertSessionHasNoErrors();
        $this->assertFalse($ana->fresh()->podeUsarChegadas());
        $this->assertSame(0, CaminhaoAcesso::where('user_id', $ana->id)->count());

        // Só o admin libera; visitante no máximo "só vê"; admin não precisa.
        $liberar($this->recebimento, $ana, 'ver')->assertForbidden();
        $visitante = User::factory()->create(['role' => User::ROLE_VISITANTE]);
        $liberar($this->admin, $visitante, 'mexer')->assertSessionHasErrors('nivel');
        $liberar($this->admin, $visitante, 'ver')->assertSessionHasNoErrors();
        $liberar($this->admin, $this->admin, 'ver')->assertSessionHasErrors('nivel');
        $liberar($this->admin, $ana, 'tudo')->assertSessionHasErrors('nivel');

        // A conta apagada leva a liberação junto.
        $liberar($this->admin, $ana, 'mexer');
        $ana->delete();
        $this->assertSame(0, CaminhaoAcesso::where('user_id', $ana->id)->count());
    }

    // ── Fase 1: sozinha, pelas notas ──────────────────────────────────────────

    public function test_fase_1_sai_das_notas_pendente_liberada_e_cancelada(): void
    {
        $pendente = $this->nota($this->a, '08:00');
        $liberada = $this->nota($this->b, '08:10');
        $this->liberar($liberada, '08:30');
        $outro = Fornecedor::create(['nome' => 'RECOLHEU TESTE']);
        $cancelada = $this->nota($outro, '08:20');
        $cancelada->forceFill(['cancelada_em' => '2026-12-16 08:50:00', 'cancelada_por' => $this->preLote->id, 'motivo_cancelamento' => 'Recolhida pelo fornecedor'])->saveQuietly();

        $this->assertSame('pendente', $this->linhaDe($this->a)['estado']);
        $this->assertSame('aguardando', $this->linhaDe($this->b)['estado']);
        $linha = $this->linhaDe($outro);
        $this->assertSame('cancelada', $linha['estado']);
        $this->assertSame('Recolhida pelo fornecedor', $linha['notas'][0]['motivo']);
        $this->assertSame([1, 1, 1], array_column($this->linhas(), 'fase'));
    }

    public function test_divergencia_aberta_aparece_na_linha_pendente(): void
    {
        $n = $this->nota($this->a, '09:00');
        Card::create(['nota_id' => $n->id, 'tipo' => 'custo', 'status' => Card::STATUS_ABERTO]);
        Card::create(['nota_id' => $n->id, 'tipo' => 'cadastro', 'status' => Card::STATUS_RESOLVIDO]);

        $linha = $this->linhaDe($this->a);
        $this->assertSame('pendente', $linha['estado']);
        $this->assertSame(['custo'], array_column($linha['notas'][0]['cards'], 'tipo'));
    }

    /** Lança pela tela de Notas, como a pessoa faz (POST notas.store). */
    private function lancar(User $quem, string $numero, string $fila, bool $confirmarMover = false)
    {
        return $this->actingAs($quem)->postJson(route('notas.store'), [
            'numero_nota' => $numero, 'fornecedor_id' => $this->a->id, 'loja' => 2,
            'origem' => $fila, 'confirmar_mover' => $confirmarMover,
        ]);
    }

    /** Nota lançada e liberada no pré-lote ontem: o caminhão ainda não veio. */
    private function antecipadaLiberadaOntem(string $numero = '777'): Nota
    {
        $this->agora('2026-12-15 15:00:00');
        $this->lancar($this->preLote, $numero, 'pre_lote')->assertSuccessful();
        $nota = Nota::where('numero_nota', $numero)->sole();
        $nota->forceFill(['liberada_em' => '2026-12-15 16:00:00', 'liberada_por' => $this->preLote->id])->saveQuietly();
        $this->agora('2026-12-16 11:40:00');

        return $nota->fresh();
    }

    public function test_antecipada_entra_quando_o_recebimento_lanca_de_novo_no_caminhao_na_porta(): void
    {
        $antecipada = $this->antecipadaLiberadaOntem();
        $this->assertSame([], $this->linhas());

        // O caminhão chegou: o recebimento lança o número de novo em Caminhão na porta.
        $this->agora('2026-12-16 10:05:00');
        $this->lancar($this->recebimentoSem, '777', 'recebimento')->assertSuccessful();
        $this->assertNotNull($antecipada->fresh()->recebida_em); // a tela de Notas segue igual

        $linha = $this->linhaDe($this->a);
        $this->assertSame('aguardando', $linha['estado']);
        $this->assertSame('10:05', CarbonImmutable::parse($linha['chegou_em'])->timezone(config('app.timezone'))->format('H:i'));
        // Já vinha liberada de ontem: a espera pela doca conta da chegada, não da liberação.
        $this->assertSame($linha['chegou_em'], $linha['pronta_em']);
    }

    // ── Só o recebimento cria caminhão (pedido de 17/12/2026) ────────────────

    public function test_antecipada_lancada_de_novo_no_pre_lote_nao_vira_caminhao(): void
    {
        $antecipada = $this->antecipadaLiberadaOntem();

        // O pré-lote lança de novo, na fila Pré-lote: a tela de Notas marca
        // "recebida hoje" como sempre, mas o caminhão não chegou.
        $this->lancar($this->preLote, '777', 'pre_lote')->assertSuccessful();
        $this->assertNotNull($antecipada->fresh()->recebida_em);

        $this->assertSame([], $this->linhas());
    }

    public function test_relancada_antes_da_mudanca_vale_a_fila_que_o_formulario_traz_para_a_pessoa(): void
    {
        // Ocorrências de antes de 17/12 não guardam a fila: o pré-lote abre o
        // formulário no Pré-lote; o recebimento, no Caminhão na porta.
        $doPreLote = $this->antecipadaLiberadaOntem('801');
        $doRecebimento = $this->antecipadaLiberadaOntem('802');

        foreach ([[$doPreLote, $this->preLote], [$doRecebimento, $this->recebimentoSem]] as [$nota, $quem]) {
            $this->actingAs($quem);
            Ocorrencias::intencao(Ocorrencia::NOTA_RECEBIDA); // sem a fila, como antes
            $nota->update(['recebida_em' => now()]);
        }

        $linhas = $this->linhas();
        $this->assertCount(1, $linhas);
        $this->assertSame([$doRecebimento->id], array_column($linhas[0]['notas'], 'id'));
    }

    public function test_nota_do_pre_lote_devolvida_ao_recebimento_nao_vira_caminhao(): void
    {
        // Lançada no pré-lote hoje, liberada e devolvida: o Devolver põe a nota
        // na fila "Caminhão na porta", mas o caminhão não chegou.
        $this->agora('2026-12-16 08:00:00');
        $this->lancar($this->preLote, '901', 'pre_lote')->assertSuccessful();
        $n = Nota::where('numero_nota', '901')->sole();
        $n->forceFill(['liberada_em' => '2026-12-16 08:30:00', 'liberada_por' => $this->preLote->id])->saveQuietly();
        $this->agora('2026-12-16 09:00:00');
        $this->actingAs($this->preLote)->postJson(route('notas.devolver', $n))->assertSuccessful();

        $this->assertSame('recebimento', $n->fresh()->origem);
        $this->assertSame([], $this->linhas());
    }

    public function test_trocar_a_fila_no_editar_nao_vira_caminhao(): void
    {
        $this->agora('2026-12-16 08:00:00');
        $this->lancar($this->preLote, '902', 'pre_lote')->assertSuccessful();
        $n = Nota::where('numero_nota', '902')->sole();

        $this->actingAs($this->preLote)->patchJson(route('notas.update', $n), ['origem' => 'recebimento'])->assertSuccessful();

        $this->assertSame('recebimento', $n->fresh()->origem);
        $this->assertSame([], $this->linhas());
    }

    public function test_nota_do_pre_lote_lancada_no_caminhao_na_porta_entra_na_hora_da_troca(): void
    {
        // Esperava no pré-lote desde ontem, sem liberar: fora.
        $this->agora('2026-12-15 15:00:00');
        $this->lancar($this->preLote, '903', 'pre_lote')->assertSuccessful();
        $this->agora('2026-12-16 11:40:00');
        $this->assertSame([], $this->linhas());

        // O motorista entregou a nota: o recebimento lança em Caminhão na porta e confirma a troca de fila.
        $this->agora('2026-12-16 09:15:00');
        $this->lancar($this->recebimentoSem, '903', 'recebimento', confirmarMover: true)->assertSuccessful();

        $linha = $this->linhaDe($this->a);
        $this->assertSame('pendente', $linha['estado']);
        $this->assertSame('09:15', CarbonImmutable::parse($linha['chegou_em'])->timezone(config('app.timezone'))->format('H:i'));
    }

    public function test_lancar_pelo_caminho_de_sempre_entra_sozinho_como_pendente(): void
    {
        $this->actingAs($this->recebimentoSem)->postJson(route('notas.store'), [
            'numero_nota' => '55501', 'fornecedor_id' => $this->a->id, 'loja' => 1, 'origem' => 'recebimento',
        ])->assertSuccessful();

        $this->assertSame('pendente', $this->linhaDe($this->a)['estado']);
    }

    // ── Uma linha por caminhão ────────────────────────────────────────────────

    public function test_notas_do_mesmo_fornecedor_e_da_mesma_loja_perto_uma_da_outra_sao_o_mesmo_caminhao(): void
    {
        $this->nota($this->a, '08:00', ['loja' => 2]);
        $this->nota($this->a, '08:40', ['loja' => 2]);   // 40 min depois, mesma loja: mesmo caminhão
        $this->nota($this->a, '08:20', ['loja' => 3]);   // mesmo fornecedor, outra loja: outro caminhão
        $this->nota($this->b, '08:10', ['loja' => 2]);   // outro fornecedor: outra linha
        $this->nota($this->a, '10:00', ['loja' => 2]);   // 80 min depois da última: outro caminhão

        $linhas = $this->linhas();
        $this->assertSame(
            [['LATICINIOS TESTE', [2], 2], ['BISCOITOS TESTE', [2], 1], ['LATICINIOS TESTE', [3], 1], ['LATICINIOS TESTE', [2], 1]],
            array_map(fn($c) => [$c['fornecedor'], $c['lojas'], count($c['notas'])], $linhas),
        );
    }

    public function test_mesmo_fornecedor_em_lojas_diferentes_cada_um_com_a_sua_situacao(): void
    {
        // Caso real (17/12/2026): entregou na loja 2, a nota foi tratada e
        // liberada; minutos depois, outro caminhão do mesmo fornecedor entregou
        // na loja 12. A da loja 2 não pode ficar "pendente" por causa da 12.
        $loja2 = $this->nota($this->a, '09:00', ['loja' => 2]);
        $this->liberar($loja2, '09:20');
        $this->nota($this->a, '09:25', ['loja' => 12]);

        $linhas = $this->linhas();
        $this->assertSame(
            [[[2], 'aguardando'], [[12], 'pendente']],
            array_map(fn($c) => [$c['lojas'], $c['estado']], $linhas),
        );

        // A da loja 2 já pode ser iniciada sozinha.
        $this->iniciar($this->recebimento, [$loja2])->assertOk();
        $this->assertSame(['iniciado', 'pendente'], array_column($this->linhas(), 'estado')); // em ordem de chegada
    }

    public function test_caminhao_so_fica_azul_quando_todas_as_notas_foram_liberadas(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:05');
        $this->liberar($n1);
        $this->assertSame('pendente', $this->linhaDe($this->a)['estado']);

        $this->liberar($n2);
        $this->assertSame('aguardando', $this->linhaDe($this->a)['estado']);

        // Uma das duas recusada: a outra, liberada, segue esperando a doca.
        $n2->forceFill(['cancelada_em' => '2026-12-16 10:30:00'])->saveQuietly();
        $this->assertSame('aguardando', $this->linhaDe($this->a)['estado']);
    }

    // ── Fase 2: marcada pelo recebimento ─────────────────────────────────────

    public function test_iniciar_receber_reabrir_e_desfazer(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:05');
        $this->liberar($n1);
        $this->liberar($n2, '10:00');

        $this->agora('2026-12-16 10:20:00');
        $beatriz = $this->conferente('Beatriz');
        $this->iniciar($this->recebimento, [$n2, $n1], $beatriz)->assertOk()->assertJsonPath('chegadas.0.estado', 'iniciado');

        $r = ChegadaRecebimento::sole();
        $this->assertSame(['Beatriz', $beatriz->id], [$r->conferente, $r->conferente_id]);
        $this->assertSame($this->recebimento->id, $r->iniciado_por);
        $this->assertSame([$n1->id, $n2->id], ChegadaRecebimentoNota::orderBy('nota_id')->pluck('nota_id')->all());
        $linha = $this->linhaDe($this->a);
        $this->assertSame([2, 'iniciado', 'Beatriz'], [$linha['fase'], $linha['estado'], $linha['conferente']]);
        Event::assertDispatched(ChegadasAtualizadas::class, fn($e) => $e->data === '2026-12-16');

        $this->agora('2026-12-16 10:50:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $r))->assertOk();
        $this->assertSame('recebida', $this->linhaDe($this->a)['estado']);
        $this->assertSame('10:50', $r->fresh()->recebido_em->format('H:i'));

        $this->actingAs($this->recebimento)->postJson(route('chegadas.desfazer', $r))->assertStatus(409);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.reabrir', $r))->assertOk();
        $this->assertSame('iniciado', $this->linhaDe($this->a)['estado']);

        $this->actingAs($this->recebimento)->postJson(route('chegadas.desfazer', $r))->assertOk();
        $this->assertSame(0, ChegadaRecebimento::count());
        $this->assertSame(0, ChegadaRecebimentoNota::count());
        $this->assertSame('aguardando', $this->linhaDe($this->a)['estado']);
    }

    public function test_conferente_vem_da_lista_e_so_os_ativos(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $desativado = $this->conferente('Saiu da Doca', false);
        $this->iniciar($this->admin, [$n], $desativado)->assertStatus(422)->assertJsonValidationErrors('conferente_id');

        // Sem conferente também vale (o nome é opcional).
        $this->iniciar($this->admin, [$n])->assertOk();
        $this->assertNull(ChegadaRecebimento::sole()->conferente);

        // A tela oferece só os ativos, em ordem alfabética.
        $this->conferente('Rafael');
        $this->conferente('Carla');
        $this->actingAs($this->admin)->get(route('chegadas.index'))->assertInertia(fn($p) => $p
            ->where('conferentes', fn($l) => collect($l)->pluck('nome')->all() === ['Carla', 'Rafael']));
    }

    public function test_renomear_ou_apagar_conferente_nao_muda_o_que_ja_foi_recebido(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $carla = $this->conferente('Carla');
        $this->iniciar($this->recebimento, [$n], $carla)->assertOk();

        $this->actingAs($this->admin)->patch(route('configuracoes.conferentes.update', $carla), ['nome' => 'Carla Souza', 'ativo' => true])->assertRedirect();
        $this->assertSame('Carla', $this->linhaDe($this->a)['conferente']);

        $this->actingAs($this->admin)->delete(route('configuracoes.conferentes.destroy', $carla))->assertRedirect();
        $r = ChegadaRecebimento::sole();
        $this->assertSame(['Carla', null], [$r->conferente, $r->conferente_id]);
    }

    // ── Configurações › Conferentes ──────────────────────────────────────────

    public function test_so_o_admin_cuida_da_lista_de_conferentes(): void
    {
        $this->actingAs($this->admin)->get(route('configuracoes.conferentes'))
            ->assertOk()->assertInertia(fn($p) => $p->component('Configuracoes/Conferentes'));

        foreach ([$this->recebimento, $this->compras, $this->preLote] as $outro) {
            $this->actingAs($outro)->get(route('configuracoes.conferentes'))->assertForbidden();
            $this->actingAs($outro)->post(route('configuracoes.conferentes.store'), ['nome' => 'Intruso'])->assertForbidden();
        }
        $this->assertSame(0, ChegadaConferente::count());
    }

    public function test_cadastrar_editar_desativar_e_apagar_conferente(): void
    {
        $this->actingAs($this->admin)->post(route('configuracoes.conferentes.store'), ['nome' => '  Beatriz   Souza '])->assertRedirect();
        $c = ChegadaConferente::sole();
        $this->assertSame(['Beatriz Souza', true], [$c->nome, $c->ativo]);

        // Nome repetido não entra.
        $this->actingAs($this->admin)->post(route('configuracoes.conferentes.store'), ['nome' => 'Beatriz Souza'])->assertSessionHasErrors('nome');
        $this->actingAs($this->admin)->post(route('configuracoes.conferentes.store'), ['nome' => ' '])->assertSessionHasErrors('nome');

        $this->actingAs($this->admin)->patch(route('configuracoes.conferentes.update', $c), ['nome' => 'Beatriz', 'ativo' => false])->assertRedirect();
        $this->assertSame(['Beatriz', false], [$c->fresh()->nome, $c->fresh()->ativo]);
        $this->assertSame([], ChegadaConferente::paraEscolher());

        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $c = $c->fresh();
        $c->update(['ativo' => true]);
        $this->iniciar($this->recebimento, [$n], $c)->assertOk();
        $this->actingAs($this->admin)->get(route('configuracoes.conferentes'))
            ->assertInertia(fn($p) => $p->where('conferentes.0.usos', 1));

        $this->actingAs($this->admin)->delete(route('configuracoes.conferentes.destroy', $c))->assertRedirect();
        $this->assertSame(0, ChegadaConferente::count());
    }

    public function test_sem_as_notas_no_inicio_vale_a_linha_inteira(): void
    {
        OpcoesDosCaminhoes::definir(notasNoInicio: false, esconderNumeros: false);

        $n1 = $this->nota($this->a, '08:00');
        $this->iniciar($this->recebimento, [$n1])->assertStatus(409)
            ->assertJsonPath('erro', 'Só dá para iniciar o recebimento quando todas as notas do caminhão estão liberadas.');

        $this->liberar($n1);
        $n2 = $this->nota($this->a, '08:30');   // entrou nota nova no mesmo caminhão
        $this->liberar($n2);
        $this->iniciar($this->recebimento, [$n1])->assertStatus(409); // a tela viu uma linha só com a n1

        $this->iniciar($this->recebimento, [$n1, $n2])->assertOk();
        $this->iniciar($this->admin, [$n1, $n2])->assertStatus(409);  // já iniciado por outra pessoa
        $this->assertSame(1, ChegadaRecebimento::count());
    }

    // ── "Iniciar recebimento" com as notas (Configurações › Caminhões) ─────────

    public function test_a_doca_tira_a_nota_que_nao_veio_e_ela_vira_outra_linha(): void
    {
        $this->assertTrue(OpcoesDosCaminhoes::notasNoInicio()); // ligada de fábrica
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:30'); // a dedução junta as duas
        $this->liberar($n1);
        $this->liberar($n2);
        $this->assertCount(1, $this->linhas());

        $this->iniciar($this->recebimento, [$n1])->assertOk();

        $linhas = $this->linhas();
        $this->assertSame(['iniciado', 'aguardando'], array_column($linhas, 'estado'));
        $this->assertSame([[$n1->id], [$n2->id]], array_map(fn($c) => array_column($c['notas'], 'id'), $linhas));
    }

    public function test_junta_nota_de_outro_fornecedor_no_mesmo_caminhao(): void
    {
        $n = $this->nota($this->a, '08:00');
        $m = $this->nota($this->b, '08:05', ['loja' => 3]);
        $this->liberar($n);
        $this->liberar($m);
        $this->assertCount(2, $this->linhas());

        $this->iniciar($this->recebimento, [$n, $m])->assertOk();

        $linhas = $this->linhas();
        $this->assertCount(1, $linhas);
        $this->assertSame('LATICINIOS TESTE / BISCOITOS TESTE', $linhas[0]['fornecedor']);
        $this->assertSame([1, 3], $linhas[0]['lojas']);
        $this->assertSame(['LATICINIOS TESTE', 'BISCOITOS TESTE'], array_column($linhas[0]['notas'], 'fornecedor'));
    }

    public function test_cada_nota_escolhida_e_conferida(): void
    {
        $pendente = $this->nota($this->a, '08:00');
        $this->iniciar($this->recebimento, [$pendente])->assertStatus(409)
            ->assertJsonPath('erro', 'Só dá para iniciar o recebimento com todas as notas liberadas pelo pré-lote.');

        $cancelada = $this->nota($this->b, '08:10');
        $cancelada->forceFill(['cancelada_em' => '2026-12-16 08:20:00', 'motivo_cancelamento' => 'Recolhida'])->saveQuietly();
        $this->iniciar($this->recebimento, [$cancelada])->assertStatus(409)
            ->assertJsonPath('erro', 'Escolha pelo menos uma nota que não foi cancelada.');

        $this->actingAs($this->recebimento)->postJson(route('chegadas.iniciar'), ['data' => '2026-12-16', 'notas' => [999999]])
            ->assertStatus(409);

        // A cancelada vai junto com uma liberada (estava no caminhão).
        $this->liberar($pendente);
        $this->iniciar($this->recebimento, [$pendente, $cancelada])->assertOk()->assertJsonPath('opcoes.notasNoInicio', true);
        $this->iniciar($this->admin, [$pendente])->assertStatus(409); // já está num recebimento
        $this->assertSame(1, ChegadaRecebimento::count());
        $this->assertSame(2, ChegadaRecebimentoNota::count());
    }

    // ── Configurações › Caminhões ─────────────────────────────────────────────

    public function test_so_o_admin_mexe_nas_opcoes_dos_caminhoes(): void
    {
        $this->actingAs($this->admin)->get(route('configuracoes.caminhoes'))->assertOk()
            ->assertInertia(fn($p) => $p->component('Configuracoes/Caminhoes')
                ->where('opcoes', ['notasNoInicio' => true, 'esconderNumeros' => true, 'comecaEm' => null]));

        $this->actingAs($this->recebimento)->get(route('configuracoes.caminhoes'))->assertForbidden();
        $this->actingAs($this->recebimento)->patch(route('configuracoes.caminhoes.update'), ['notasNoInicio' => false, 'esconderNumeros' => true])->assertForbidden();
        $this->actingAs($this->recebimento)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'agora'])->assertForbidden();
        $this->assertSame([true, true, null], [OpcoesDosCaminhoes::notasNoInicio(), OpcoesDosCaminhoes::esconderNumeros(), OpcoesDosCaminhoes::comecaEm()]);
    }

    public function test_o_numero_das_notas_nao_sai_de_fabrica(): void
    {
        $n = $this->nota($this->a, '08:00', ['numero_nota' => '777111', 'loja' => 2]);
        $this->liberar($n);

        // Sem ninguém mexer em Configurações › Caminhões: o número não sai.

        $this->actingAs($this->recebimento)->get(route('chegadas.index'))->assertOk()->assertInertia(fn($p) => $p
            ->where('opcoes.esconderNumeros', true)
            ->where('chegadas.0.notas.0.numero', null)
            ->where('chegadas.0.notas.0.loja', 2));
        $this->actingAs($this->recebimento)->getJson(route('chegadas.dados'))->assertOk()
            ->assertJsonPath('chegadas.0.notas.0.numero', null)->assertJsonPath('opcoes.esconderNumeros', true);
        $this->assertStringNotContainsString('777111', $this->actingAs($this->admin)->get(route('chegadas.index'))->getContent());

        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent());
        $this->assertStringNotContainsString('777111', $xml);
        $this->assertStringNotContainsString('NOTAS', $xml); // a coluna sai
        $this->assertStringContainsString('LOJAS', $xml);

        // Desligada em Configurações, o número volta (tela e planilha).
        $this->actingAs($this->admin)->patch(route('configuracoes.caminhoes.update'), ['notasNoInicio' => true, 'esconderNumeros' => false])->assertRedirect();
        $this->assertSame('777111', $this->linhaDe($this->a)['notas'][0]['numero']);
        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent());
        $this->assertStringContainsString('777111', $xml);
        $this->assertStringContainsString('NOTAS', $xml);
    }

    // ── O filtro de lojas fixado na conta ─────────────────────────────────────

    public function test_cada_um_fixa_o_filtro_de_lojas_na_conta(): void
    {
        $this->actingAs($this->recebimento)->get(route('chegadas.index'))->assertInertia(fn($p) => $p->where('lojasFixas', []));

        $this->actingAs($this->recebimento)->postJson(route('chegadas.filtro'), ['lojas' => [99]])->assertStatus(422);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.filtro'), ['lojas' => [3, 1, 3]])->assertOk()->assertJsonPath('lojas', [1, 3]);

        // Toda vez que entra, vem o filtro dele; o de outra pessoa não muda.
        $this->actingAs($this->recebimento)->get(route('chegadas.index'))->assertInertia(fn($p) => $p->where('lojasFixas', [1, 3]));
        $this->actingAs($this->admin)->get(route('chegadas.index'))->assertInertia(fn($p) => $p->where('lojasFixas', []));

        // "Mostrar todas" limpa.
        $this->actingAs($this->recebimento)->postJson(route('chegadas.filtro'), ['lojas' => []])->assertOk()->assertJsonPath('lojas', []);
        $this->actingAs($this->recebimento)->get(route('chegadas.index'))->assertInertia(fn($p) => $p->where('lojasFixas', []));

        // Quem não tem a tela não fixa nada.
        $this->actingAs($this->recebimentoSem)->postJson(route('chegadas.filtro'), ['lojas' => [1]])->assertForbidden();
        $this->assertSame(1, \App\Models\CaminhaoFiltro::count());
    }

    public function test_comecar_do_zero_esconde_o_que_veio_antes_e_mostrar_tudo_desfaz(): void
    {
        $antes = $this->nota($this->a, '08:00');
        $this->liberar($antes, '08:30');
        $this->agora('2026-12-16 09:00:00');
        $outra = $this->nota($this->b, '08:40');
        $this->liberar($outra, '08:50');
        $this->iniciar($this->recebimento, [$outra])->assertOk();
        $this->assertCount(2, $this->linhas());

        $this->agora('2026-12-16 10:00:00');
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'agora'])->assertRedirect();
        $this->assertSame([], $this->linhas());
        $this->assertSame('2026-12-16 10:00', OpcoesDosCaminhoes::comecaEm()->timezone(config('app.timezone'))->format('Y-m-d H:i'));
        $this->iniciar($this->recebimento, [$antes])->assertStatus(409); // sumiu da tela, não dá para iniciar

        $depois = $this->nota($this->a, '10:30');
        $this->assertSame([$depois->id], array_column($this->linhaDe($this->a)['notas'], 'id'));
        $this->assertStringNotContainsString('BISCOITOS TESTE', $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent()));

        // Nada foi apagado: "mostrar tudo de novo" traz de volta.
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'tudo'])->assertRedirect();
        $this->assertNull(OpcoesDosCaminhoes::comecaEm());
        // O recebimento do BISCOITOS e duas linhas do LATICINIOS (08:00 e 10:30: mais de 60 min de diferença).
        $this->assertSame(['aguardando', 'iniciado', 'pendente'], array_column($this->linhas(), 'estado'));
    }

    public function test_nota_que_chega_depois_do_inicio_vira_outra_linha(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $this->liberar($n1);
        $this->iniciar($this->recebimento, [$n1])->assertOk();

        $this->nota($this->a, '08:20'); // mesmo fornecedor, mas o caminhão já está sendo recebido

        $linhas = $this->linhas();
        $this->assertSame(['iniciado', 'pendente'], array_column($linhas, 'estado'));
    }

    public function test_nota_devolvida_ao_recebimento_volta_a_linha_para_a_fase_1(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();

        // Devolver ao recebimento (já existe na tela de Notas).
        $this->actingAs($this->preLote)->postJson(route('notas.devolver', $n))->assertSuccessful();

        $linha = $this->linhaDe($this->a);
        $this->assertSame([1, 'pendente'], [$linha['fase'], $linha['estado']]);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::sole()))->assertStatus(409);
    }

    public function test_recebimento_fica_no_dia_em_que_comecou(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();

        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-17'));
        $this->assertCount(1, $this->linhas());
    }

    // ── A planilha do dia ─────────────────────────────────────────────────────

    public function test_baixar_planilha_do_dia_com_as_duas_fases_e_o_filtro_de_lojas(): void
    {
        $n = $this->nota($this->a, '08:00', ['loja' => 2]);
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n], $this->conferente('Beatriz'))->assertOk();
        $this->nota($this->b, '09:00', ['loja' => 9]);

        $resposta = $this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']));
        $resposta->assertOk();
        $this->assertStringContainsString('spreadsheetml', $resposta->headers->get('Content-Type'));
        $xml = $this->planilha($resposta->getContent());
        $this->assertStringContainsString('FASE 1', $xml);
        $this->assertStringContainsString('FASE 2', $xml);
        $this->assertStringContainsString('LATICINIOS TESTE', $xml);
        $this->assertStringContainsString('BISCOITOS TESTE', $xml);
        $this->assertStringContainsString('Recebimento iniciado', $xml);
        $this->assertStringContainsString('Beatriz', $xml);

        $soLoja9 = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16', 'lojas' => [9]]))->getContent());
        $this->assertStringContainsString('BISCOITOS TESTE', $soLoja9);
        $this->assertStringNotContainsString('LATICINIOS TESTE', $soLoja9);
    }

    private function planilha(string $bytes): string
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($arquivo, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($arquivo) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($arquivo);

        return html_entity_decode((string) $xml);
    }

    // ── Caminhão lançado à mão (pedido de 17/12/2026) ────────────────────────

    private function lancarCaminhao(User $quem, array $extra = [])
    {
        return $this->actingAs($quem)->postJson(route('chegadas.manual.lancar'), array_merge([
            'fornecedor_id' => $this->a->id, 'lojas' => [3, 1], 'hora' => '09:30', 'observacao' => 'TEM TROCA',
        ], $extra));
    }

    public function test_lancar_caminhao_a_mao_entra_como_aguardando_recebimento(): void
    {
        $this->lancarCaminhao($this->recebimento)->assertOk()
            ->assertJsonPath('mensagem', 'Caminhão lançado: entrou como aguardando recebimento.');
        Event::assertDispatched(ChegadasAtualizadas::class);

        $linha = $this->linhaDe($this->a);
        $this->assertSame(['aguardando', 1, [1, 3], []], [$linha['estado'], $linha['fase'], $linha['lojas'], $linha['notas']]);
        $this->assertSame('TEM TROCA', $linha['manual']['observacao']);
        $this->assertSame(explode(' ', $this->recebimento->name)[0], $linha['manual']['lancado_por']);
        $this->assertSame('09:30', CarbonImmutable::parse($linha['chegou_em'])->timezone(config('app.timezone'))->format('H:i'));
        $this->assertSame($linha['chegou_em'], $linha['pronta_em']); // espera a doca desde a chegada

        // Fornecedor fora da lista: só o nome, sem cadastrar fornecedor.
        $this->lancarCaminhao($this->recebimento, [
            'fornecedor_id' => null, 'fornecedor_novo' => true, 'fornecedor_nome' => '  troca   loja 3 ', 'hora' => null, 'observacao' => '',
        ])->assertOk();
        $outra = collect($this->linhas())->firstWhere('fornecedor', 'TROCA LOJA 3');
        $this->assertNotNull($outra);
        $this->assertNull($outra['manual']['observacao']);
        $this->assertSame('11:40', CarbonImmutable::parse($outra['chegou_em'])->timezone(config('app.timezone'))->format('H:i'));
        $this->assertSame(2, Fornecedor::count());

        // Entra na ordem de chegada junto com os caminhões das notas.
        $this->nota($this->b, '09:00');
        $this->assertSame(['BISCOITOS TESTE', 'LATICINIOS TESTE', 'TROCA LOJA 3'], array_column($this->linhas(), 'fornecedor'));
    }

    public function test_lancar_caminhao_confere_os_campos_e_quem_pode(): void
    {
        $this->lancarCaminhao($this->compras)->assertForbidden(); // só vê
        $this->lancarCaminhao($this->recebimentoSem)->assertForbidden(); // nem vê
        $this->lancarCaminhao($this->recebimento, ['lojas' => []])->assertStatus(422)->assertJsonValidationErrors('lojas');
        $this->lancarCaminhao($this->recebimento, ['lojas' => [4]])->assertStatus(422)->assertJsonValidationErrors('lojas.0');
        $this->lancarCaminhao($this->recebimento, ['hora' => '12:00'])->assertStatus(422)->assertJsonValidationErrors('hora');
        $this->lancarCaminhao($this->recebimento, ['fornecedor_id' => null])->assertStatus(422)->assertJsonValidationErrors('fornecedor_id');
        $this->lancarCaminhao($this->recebimento, ['fornecedor_id' => null, 'fornecedor_novo' => true, 'fornecedor_nome' => '   '])
            ->assertStatus(422)->assertJsonValidationErrors('fornecedor_nome');
        $this->assertSame(0, CaminhaoManual::count());
    }

    public function test_caminhao_a_mao_segue_a_fase_2_e_desfazer_volta_a_esperar(): void
    {
        $this->lancarCaminhao($this->recebimento)->assertOk();
        $m = CaminhaoManual::sole();
        $iniciar = fn(array $corpo = []) => $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', $m), $corpo);

        $this->actingAs($this->compras)->postJson(route('chegadas.manual.iniciar', $m))->assertForbidden();
        $iniciar(['conferente_id' => $this->conferente('Beatriz')->id])->assertOk();
        $linha = $this->linhaDe($this->a);
        $this->assertSame(['iniciado', 2, 'Beatriz'], [$linha['estado'], $linha['fase'], $linha['conferente']]);
        $iniciar()->assertStatus(409); // já começou

        $r = ChegadaRecebimento::sole();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $r))->assertOk();
        $this->assertSame('recebida', $this->linhaDe($this->a)['estado']);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.reabrir', $r))->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.desfazer', $r))->assertOk();

        $this->assertSame(0, ChegadaRecebimento::count());
        $this->assertNull($m->fresh()->recebimento_id);
        $this->assertSame('aguardando', $this->linhaDe($this->a)['estado']);
    }

    public function test_excluir_caminhao_a_mao_so_antes_de_receber_e_nada_se_apaga(): void
    {
        $this->lancarCaminhao($this->recebimento)->assertOk();
        $m = CaminhaoManual::sole();
        $excluir = fn(User $quem) => $this->actingAs($quem)->postJson(route('chegadas.manual.excluir', $m));

        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', $m))->assertOk();
        $excluir($this->recebimento)->assertStatus(409);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.desfazer', ChegadaRecebimento::sole()))->assertOk();

        $excluir($this->compras)->assertForbidden();
        $excluir($this->recebimento)->assertOk()->assertJsonPath('chegadas', []);
        $excluir($this->recebimento)->assertStatus(409);
        $this->assertSame([$this->recebimento->id, true], [$m->fresh()->excluido_por, $m->fresh()->excluido_em !== null]);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', $m))->assertStatus(409);
    }

    public function test_caminhao_a_mao_respeita_o_comecar_do_zero_pela_hora_em_que_foi_lancado(): void
    {
        // Lançado às 09:40 (chegou 09:30) e depois "começar do zero" às 10:00: some.
        $this->agora('2026-12-16 09:40:00');
        $this->lancarCaminhao($this->recebimento, ['hora' => '09:30'])->assertOk();
        $this->agora('2026-12-16 10:00:00');
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'agora'])->assertRedirect();
        $this->assertSame([], $this->linhas());

        // Caso real (17/12/2026): lançado DEPOIS do "começar do zero", mas com a
        // chegada informada ANTES dele (chegou às 07:00). Tem que aparecer.
        $this->agora('2026-12-16 10:20:00');
        $resposta = $this->lancarCaminhao($this->recebimento, ['hora' => '07:00', 'fornecedor_id' => $this->b->id])->assertOk();
        $this->assertSame(['BISCOITOS TESTE'], array_column($resposta->json('chegadas'), 'fornecedor'));
        $linha = $this->linhaDe($this->b);
        $this->assertSame('07:00', CarbonImmutable::parse($linha['chegou_em'])->timezone(config('app.timezone'))->format('H:i'));
    }

    // ── Caminhão que passa de um dia para o outro (pedido de 17/12/2026) ─────

    public function test_caminhao_que_nao_terminou_passa_para_o_dia_seguinte(): void
    {
        $this->nota($this->a, '08:00');                                     // pendente: passa
        $aguardando = $this->nota($this->b, '08:10');
        $this->liberar($aguardando);                                        // aguardando: passa
        $recolheu = Fornecedor::create(['nome' => 'RECOLHEU TESTE']);
        $cancelada = $this->nota($recolheu, '08:20');
        $cancelada->forceFill(['cancelada_em' => '2026-12-16 08:50:00'])->saveQuietly(); // recusada: não passa
        $iniciado = Fornecedor::create(['nome' => 'INICIADO TESTE']);
        $ni = $this->nota($iniciado, '08:30');
        $this->liberar($ni);
        $this->iniciar($this->recebimento, [$ni])->assertOk();               // recebimento iniciado: passa
        $recebido = Fornecedor::create(['nome' => 'RECEBIDO TESTE']);
        $nr = $this->nota($recebido, '08:40');
        $this->liberar($nr);
        $this->iniciar($this->recebimento, [$nr])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::latest('id')->first()))->assertOk(); // recebido: não passa
        $manual = Fornecedor::create(['nome' => 'MANUAL TESTE']);
        $this->lancarCaminhao($this->recebimento, ['fornecedor_id' => $manual->id, 'hora' => '09:00'])->assertOk(); // lançado à mão: passa
        $this->assertCount(6, $this->linhas());

        $this->agora('2026-12-17 07:30:00');
        $hoje = ChegadasDoDia::caminhoes('2026-12-17');
        $this->assertSame(
            [['LATICINIOS TESTE', 'pendente'], ['BISCOITOS TESTE', 'aguardando'], ['INICIADO TESTE', 'iniciado'], ['MANUAL TESTE', 'aguardando']],
            array_map(fn($c) => [$c['fornecedor'], $c['estado']], $hoje),
        );
        // Mostra a chegada de ontem e a espera continua contando de lá.
        $this->assertSame('2026-12-16 08:10', CarbonImmutable::parse($hoje[1]['chegou_em'])->timezone(config('app.timezone'))->format('Y-m-d H:i'));

        // O dia 16 continua como era; a planilha de hoje traz a data em que cada um chegou.
        $this->assertCount(6, $this->linhas());
        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-17']))->getContent());
        $this->assertStringContainsString('16/12/2026', $xml);
        $this->assertStringNotContainsString('RECEBIDO TESTE', $xml);

        // Ver um dia que já passou não puxa nada de antes dele.
        $this->agora('2026-12-18 07:30:00');
        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-17'));
        $this->assertCount(4, ChegadasDoDia::caminhoes('2026-12-18'));
    }

    public function test_mexer_no_caminhao_de_ontem_pela_tela_de_hoje(): void
    {
        $b = $this->nota($this->b, '08:10');
        $this->liberar($b);
        $c = $this->nota($this->a, '08:30');
        $this->liberar($c);
        $this->iniciar($this->recebimento, [$c])->assertOk();
        $rc = ChegadaRecebimento::sole();
        $this->comentar($this->recebimento, ['nota_id' => $b->id, 'texto' => 'NÃO ESTÁ NA PORTA'])->assertOk();

        $this->agora('2026-12-17 09:00:00');
        // O comentário de ontem vem junto.
        $this->assertSame(['NÃO ESTÁ NA PORTA'], array_column(collect(ChegadasDoDia::caminhoes('2026-12-17'))->firstWhere('fornecedor', 'BISCOITOS TESTE')['comentarios'], 'texto'));

        // Iniciar o de ontem pela tela de hoje: o recebimento fica em hoje e sai do dia 16.
        $this->actingAs($this->recebimento)->postJson(route('chegadas.iniciar'), ['data' => '2026-12-17', 'notas' => [$b->id]])->assertOk();
        $this->assertSame('2026-12-17', ChegadaRecebimento::latest('id')->first()->data->toDateString());
        $this->assertSame(['LATICINIOS TESTE'], array_column(ChegadasDoDia::caminhoes('2026-12-16'), 'fornecedor'));

        // Terminar hoje o que começou ontem: a resposta é a lista de HOJE, com ele verde.
        $resposta = $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $rc), ['data' => '2026-12-17'])->assertOk();
        $this->assertSame([['BISCOITOS TESTE', 'iniciado'], ['LATICINIOS TESTE', 'recebida']], // em ordem de chegada
            array_map(fn($x) => [$x['fornecedor'], $x['estado']], $resposta->json('chegadas')));

        // No dia seguinte, o recebido ontem não passa mais.
        $this->agora('2026-12-18 09:00:00');
        $this->assertSame(['BISCOITOS TESTE'], array_column(ChegadasDoDia::caminhoes('2026-12-18'), 'fornecedor'));
    }

    public function test_caminhao_parado_passa_por_ate_7_dias(): void
    {
        $this->nota($this->a, '08:00');
        $this->agora('2026-12-23 09:00:00');
        $this->assertCount(1, ChegadasDoDia::caminhoes('2026-12-23'));
        $this->agora('2026-12-24 09:00:00');
        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-24'));
    }

    public function test_nota_de_ontem_lancada_de_novo_hoje_nao_aparece_duas_vezes(): void
    {
        $this->agora('2026-12-16 08:00:00');
        $this->lancar($this->recebimentoSem, '7001', 'recebimento')->assertSuccessful();
        $n = Nota::where('numero_nota', '7001')->sole();
        $this->liberar($n, '08:30');

        $this->agora('2026-12-17 09:15:00');
        $this->lancar($this->recebimentoSem, '7001', 'recebimento')->assertSuccessful(); // "recebida hoje"
        $hoje = ChegadasDoDia::caminhoes('2026-12-17');
        $this->assertCount(1, $hoje);
        $this->assertSame([$n->id], array_column($hoje[0]['notas'], 'id'));
        $this->assertSame('2026-12-17 09:15', CarbonImmutable::parse($hoje[0]['chegou_em'])->timezone(config('app.timezone'))->format('Y-m-d H:i'));
    }

    // ── Lista mais leve: uma conta só para todas as telas (17/12/2026) ───────

    public function test_lista_dividida_entre_as_telas_vale_ate_a_proxima_mudanca(): void
    {
        $n = $this->nota($this->a, '08:00');
        $dados = fn() => array_column($this->actingAs($this->admin)
            ->getJson(route('chegadas.dados', ['data' => '2026-12-16']))->assertOk()->json('chegadas'), 'estado');
        $contas = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$contas) {
            if (str_starts_with($q->sql, 'select * from `notas` where ((`origem`')) {
                $contas++;
            }
        });

        $this->assertSame(['pendente'], $dados());
        $umaConta = $contas; // hoje: o dia e os dias de antes
        $this->assertSame(['pendente'], $dados()); // a segunda tela leva a mesma conta
        $this->assertSame($umaConta, $contas);

        // Mudou SEM aviso: segue a conta guardada…
        $this->liberar($n);
        $this->assertSame(['pendente'], $dados());

        // …o aviso da nota (o mesmo que faz as telas pedirem de novo) refaz a conta.
        event(new \App\Events\NotaAtualizada($n->fresh()));
        $this->assertSame(['aguardando'], $dados());
        $this->assertSame(2 * $umaConta, $contas);

        // E, sem aviso nenhum, a conta guardada vale no máximo VALIDADE segundos.
        $n->forceFill(['cancelada_em' => '2026-12-16 11:00:00'])->saveQuietly();
        $this->assertSame(['aguardando'], $dados());
        $this->agora('2026-12-16 11:40:' . (\App\Support\Chegadas\ListaDosCaminhoes::VALIDADE + 1));
        $this->assertSame(['cancelada'], $dados());

        // A página e quem agiu também veem a conta certa.
        $this->actingAs($this->admin)->get(route('chegadas.index', ['data' => '2026-12-16']))
            ->assertInertia(fn($p) => $p->where('chegadas.0.estado', 'cancelada'));
    }

    public function test_comecar_do_zero_poupa_olhar_os_dias_de_antes(): void
    {
        $antes = $this->nota($this->a, '08:00');   // dia 16, antes do zero
        $depois = $this->nota($this->b, '10:00');  // dia 16, depois do zero
        $this->agora('2026-12-16 09:00:00');
        OpcoesDosCaminhoes::comecarAgora();

        // No dia seguinte: passa só o que chegou depois do zero (como antes).
        $this->agora('2026-12-17 08:00:00');
        $this->assertSame(['BISCOITOS TESTE'], array_column(ChegadasDoDia::caminhoes('2026-12-17'), 'fornecedor'));

        // Zero apertado hoje: os dias de antes nem são lidos.
        $this->agora('2026-12-17 07:00:00');
        OpcoesDosCaminhoes::comecarAgora();
        $this->agora('2026-12-17 08:00:00');
        $contas = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$contas) {
            if (str_starts_with($q->sql, 'select * from `notas` where ((`origem`')) {
                $contas++;
            }
        });
        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-17'));
        $this->assertSame(1, $contas); // só o dia de hoje

        // Exceção: recebimento de um dia de antes iniciado DEPOIS do zero continua aparecendo.
        $this->liberar($antes);
        $r = ChegadaRecebimento::create(['data' => '2026-12-16', 'iniciado_em' => '2026-12-17 07:30:00', 'iniciado_por' => $this->recebimento->id]);
        ChegadaRecebimentoNota::create(['recebimento_id' => $r->id, 'nota_id' => $antes->id, 'chegou_em' => '2026-12-16 08:00:00']);
        $this->assertSame([['LATICINIOS TESTE', 'iniciado']], array_map(fn($c) => [$c['fornecedor'], $c['estado']], ChegadasDoDia::caminhoes('2026-12-17')));
        $this->assertNotNull($depois);
    }

    // ── Card de Recusa deixa o caminhão vermelho (pedido de 17/12/2026) ─────

    public function test_card_de_recusa_aberto_deixa_o_caminhao_vermelho(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:20'); // mesmo caminhão
        $this->liberar($n2);
        $recusa = Card::create(['nota_id' => $n1->id, 'tipo' => 'recusa', 'status' => Card::STATUS_ABERTO, 'detalhe' => 'Mercadoria avariada']);

        $linha = $this->linhaDe($this->a);
        $this->assertSame(['cancelada', 1], [$linha['estado'], $linha['fase']]);
        $this->assertSame(['recusa'], array_column(array_merge(...array_column($linha['notas'], 'cards')), 'tipo'));
        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent());
        $this->assertStringContainsString('recusa: Mercadoria avariada', $xml);

        // Recusa ainda aberta passa para o dia seguinte; nota cancelada não.
        $outro = Fornecedor::create(['nome' => 'CANCELADA TESTE']);
        $this->nota($outro, '09:00')->forceFill(['cancelada_em' => '2026-12-16 09:30:00'])->saveQuietly();
        $this->agora('2026-12-17 08:00:00');
        $this->assertSame([['LATICINIOS TESTE', 'cancelada']], array_map(fn($c) => [$c['fornecedor'], $c['estado']], ChegadasDoDia::caminhoes('2026-12-17')));
        $this->agora('2026-12-16 11:40:00');

        // Outro card (não recusa) segue amarelo, como sempre.
        $recusa->update(['tipo' => 'custo']);
        $this->assertSame('pendente', $this->linhaDe($this->a)['estado']);

        // Recusa resolvida: volta à cor de sempre.
        $recusa->update(['tipo' => 'recusa', 'status' => Card::STATUS_RESOLVIDO]);
        $this->assertSame('pendente', $this->linhaDe($this->a)['estado']);
    }

    public function test_recusa_no_meio_do_recebimento_nao_muda_a_fase_2(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();
        Card::create(['nota_id' => $n->id, 'tipo' => 'recusa', 'status' => Card::STATUS_ABERTO, 'detalhe' => 'Parte avariada']);

        $this->assertSame('iniciado', $this->linhaDe($this->a)['estado']);
    }

    // ── Tags que entram nos Caminhões (pedido de 17/12/2026) ─────────────────

    public function test_tag_desligada_tira_a_nota_dos_caminhoes(): void
    {
        $uso = Fornecedor::create(['nome' => 'MATERIAL DE LIMPEZA TESTE', 'uso_consumo' => true]);
        $feira = Fornecedor::create(['nome' => 'HORTIFRUTI FEIRA TESTE', 'feira' => true]);
        $this->nota($this->a, '08:00', ['ceasa' => 1]);
        $this->nota($uso, '08:10');
        $this->nota($feira, '08:20');
        $iniciada = $this->nota($this->b, '08:30', ['ceasa' => 1]);
        $this->liberar($iniciada);
        $this->iniciar($this->recebimento, [$iniciada])->assertOk();

        // De fábrica todas entram.
        $this->assertCount(4, $this->linhas());
        $this->actingAs($this->admin)->get(route('configuracoes.caminhoes'))
            ->assertInertia(fn($p) => $p->where('tags', fn($tags) => collect($tags)->pluck('chave')->all() === ['ceasa', 'ceasa1', 'ceasa2', 'consignado', 'feira', 'uso_consumo']
                && collect($tags)->every(fn($t) => $t['entra'])));

        $desligar = fn(string $tag, bool $entra = false) => $this->actingAs($this->admin)
            ->post(route('configuracoes.caminhoes.tags'), ['tag' => $tag, 'entra' => $entra]);

        $desligar('uso_consumo')->assertSessionHasNoErrors()->assertSessionHas('success');
        Event::assertDispatched(ChegadasAtualizadas::class);
        $this->assertSame(['LATICINIOS TESTE', 'HORTIFRUTI FEIRA TESTE', 'BISCOITOS TESTE'], array_column($this->linhas(), 'fornecedor'));

        // CEASA 1 fora: a do LATICINIOS some; a do BISCOITOS, já em recebimento, continua.
        $desligar('ceasa1')->assertSessionHasNoErrors();
        $this->assertSame([['HORTIFRUTI FEIRA TESTE', 'aguardando'], ['BISCOITOS TESTE', 'iniciado']],
            array_map(fn($c) => [$c['fornecedor'], $c['estado'] === 'pendente' ? 'aguardando' : $c['estado']], $this->linhas()));
        $this->assertSame(['ceasa1', 'uso_consumo'], \App\Support\Chegadas\TagsDosCaminhoes::fora());

        // Religar traz de volta; nada foi apagado.
        $desligar('uso_consumo', true);
        $desligar('ceasa1', true);
        $this->assertCount(4, $this->linhas());

        // Só o admin; tag que não existe é recusada.
        $this->actingAs($this->recebimento)->post(route('configuracoes.caminhoes.tags'), ['tag' => 'feira', 'entra' => false])->assertForbidden();
        $desligar('qualquer')->assertSessionHasErrors('tag');
        $this->assertSame([], \App\Support\Chegadas\TagsDosCaminhoes::fora());
    }

    // ── Fornecedores fora dos Caminhões (pedido de 17/12/2026) ───────────────

    public function test_fornecedor_tirado_nao_vira_caminhao(): void
    {
        $filial = Fornecedor::create(['nome' => 'LATICINIOS TESTE FILIAL', 'matriz_id' => $this->a->id]);
        $outro = Fornecedor::create(['nome' => 'OUTRO TESTE']);
        $this->nota($this->a, '08:00');
        $this->nota($filial, '08:10', ['loja' => 4]);
        $this->nota($outro, '08:20');
        $iniciada = $this->nota($this->a, '07:00', ['loja' => 9]);
        $this->liberar($iniciada);
        $this->iniciar($this->recebimento, [$iniciada])->assertOk();
        $this->assertCount(4, $this->linhas());

        $tirar = fn(Fornecedor $f, bool $fora = true) => $this->actingAs($this->admin)
            ->post(route('configuracoes.caminhoes.fornecedores'), ['fornecedor_id' => $f->id, 'fora' => $fora]);

        // A matriz fora leva a filial junto; o que já começou a ser recebido continua.
        $tirar($this->a)->assertSessionHasNoErrors()->assertSessionHas('success');
        Event::assertDispatched(ChegadasAtualizadas::class);
        $this->assertSame([['LATICINIOS TESTE', 'iniciado'], ['OUTRO TESTE', 'pendente']],
            array_map(fn($c) => [$c['fornecedor'], $c['estado']], $this->linhas()));
        $this->actingAs($this->admin)->get(route('configuracoes.caminhoes'))
            ->assertInertia(fn($p) => $p->where('fornecedoresFora', [['id' => $this->a->id, 'nome' => 'LATICINIOS TESTE', 'filiais' => ['LATICINIOS TESTE FILIAL']]]));

        // Só a filial: a matriz volta, a filial continua fora.
        $tirar($filial);
        $tirar($this->a, false);
        $this->assertSame(['LATICINIOS TESTE', 'LATICINIOS TESTE', 'OUTRO TESTE'], array_column($this->linhas(), 'fornecedor'));
        $this->assertSame([$filial->id], \App\Support\Chegadas\FornecedoresForaDosCaminhoes::escolhidos());

        // Tirar duas vezes não duplica; caminhão à mão continua possível.
        $tirar($filial);
        $this->assertSame([$filial->id], \App\Support\Chegadas\FornecedoresForaDosCaminhoes::escolhidos());

        // Só o admin; fornecedor que não existe é recusado.
        $this->actingAs($this->recebimento)->post(route('configuracoes.caminhoes.fornecedores'), ['fornecedor_id' => $outro->id, 'fora' => true])->assertForbidden();
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.fornecedores'), ['fornecedor_id' => 999999, 'fora' => true])->assertSessionHasErrors('fornecedor_id');
        $tirar($filial, false);
        $this->assertCount(4, $this->linhas());
    }

    // ── Comentários (pedido de 17/12/2026) ───────────────────────────────────

    private function comentar(User $quem, array $corpo)
    {
        return $this->actingAs($quem)->postJson(route('chegadas.comentar'), array_merge(['data' => '2026-12-16'], $corpo));
    }

    public function test_comentario_no_caminhao_das_notas_vai_junto_com_a_nota(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:30');
        $this->liberar($n1);
        $this->liberar($n2);

        $this->comentar($this->recebimento, ['nota_id' => $n2->id, 'texto' => '  TEM TROCA  '])->assertOk()
            ->assertJsonPath('mensagem', 'Comentário salvo.');
        $k = $this->linhaDe($this->a)['comentarios'];
        $this->assertSame([['TEM TROCA', $this->recebimento->name, $this->recebimento->id]], array_map(fn($c) => [$c['texto'], $c['autor'], $c['autor_id']], $k));

        // A doca tira a nota 2 do caminhão: o comentário vai junto com ela.
        $this->iniciar($this->recebimento, [$n1])->assertOk();
        $linhas = $this->linhas();
        $this->assertSame(['iniciado', 'aguardando'], array_column($linhas, 'estado'));
        $this->assertSame([0, 1], array_map(fn($c) => count($c['comentarios']), $linhas));

        // Comentário na linha em recebimento (presa à nota 1) continua lá depois de recebida.
        $this->comentar($this->recebimento, ['nota_id' => $n1->id, 'texto' => 'Descarregando na doca 2'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::sole()))->assertOk();
        $this->assertSame(['Descarregando na doca 2'], array_column($this->linhas()[0]['comentarios'], 'texto'));

        // De outro dia não aparece.
        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-17'));
    }

    public function test_comentario_no_caminhao_a_mao_e_na_planilha(): void
    {
        $this->lancarCaminhao($this->recebimento, ['observacao' => 'Veio sem nota'])->assertOk();
        $m = CaminhaoManual::sole();
        $this->agora('2026-12-16 11:45:00');
        $this->comentar($this->recebimento, ['caminhao_manual_id' => $m->id, 'texto' => 'ESPERANDO O BOLETO'])->assertOk();

        $this->assertSame(['ESPERANDO O BOLETO'], array_column($this->linhaDe($this->a)['comentarios'], 'texto'));

        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent());
        $this->assertStringContainsString('COMENTÁRIOS', $xml);
        $this->assertStringContainsString('lançado à mão', $xml);
        $this->assertStringContainsString('Veio sem nota', $xml);
        $this->assertStringContainsString('11:45 ' . explode(' ', $this->recebimento->name)[0] . ': ESPERANDO O BOLETO', $xml);
    }

    public function test_comentario_confere_quem_pode_e_o_caminhao(): void
    {
        $n = $this->nota($this->a, '08:00');
        $fora = Nota::create(['numero_nota' => '4242', 'fornecedor_id' => $this->b->id, 'user_id' => $this->preLote->id, 'loja' => 1, 'origem' => 'pre_lote']);

        $this->comentar($this->compras, ['nota_id' => $n->id, 'texto' => 'oi'])->assertForbidden(); // só vê
        $this->comentar($this->recebimento, ['nota_id' => $n->id, 'texto' => '   '])->assertStatus(422);
        $this->comentar($this->recebimento, ['texto' => 'sem caminhão'])->assertStatus(422);
        $this->comentar($this->recebimento, ['nota_id' => $n->id, 'texto' => str_repeat('a', 1001)])->assertStatus(422);
        $this->comentar($this->recebimento, ['nota_id' => $fora->id, 'texto' => 'nota do pré-lote'])->assertStatus(409);
        $this->comentar($this->recebimento, ['nota_id' => $n->id, 'texto' => 'outro dia', 'data' => '2026-12-15'])->assertStatus(409);
        $this->assertSame(0, CaminhaoComentario::count());
    }

    public function test_so_quem_escreveu_apaga_o_comentario_e_nada_se_apaga(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->comentar($this->recebimento, ['nota_id' => $n->id, 'texto' => 'NÃO ESTÁ NA PORTA'])->assertOk();
        $c = CaminhaoComentario::sole();
        $apagar = fn(User $quem) => $this->actingAs($quem)->postJson(route('chegadas.comentario.apagar', $c));

        $outro = $this->liberarCaminhoes(User::factory()->create(['role' => User::ROLE_PRE_LOTE]), CaminhaoAcesso::MEXER);
        $apagar($outro)->assertStatus(409);
        $apagar($this->compras)->assertForbidden();
        $this->assertCount(1, $this->linhaDe($this->a)['comentarios']);

        $apagar($this->recebimento)->assertOk()->assertJsonPath('mensagem', 'Comentário apagado.');
        $this->assertSame([], $this->linhaDe($this->a)['comentarios']);
        $this->assertNotNull($c->fresh()->excluido_em); // fica guardado

        // O admin também apaga.
        $this->comentar($this->recebimento, ['nota_id' => $n->id, 'texto' => 'de novo'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('chegadas.comentario.apagar', CaminhaoComentario::latest('id')->first()))->assertOk();
        $this->assertSame([], $this->linhaDe($this->a)['comentarios']);
    }

    // ── "Recusado / recolhido" (pedido de 18/12/2026) ────────────────────────

    private function marcarRecusa(User $quem, array $corpo)
    {
        return $this->actingAs($quem)->postJson(route('chegadas.recusar'), array_merge(['data' => '2026-12-16', 'motivo' => 'Nota recolhida pelo fornecedor'], $corpo));
    }

    private function desfazerRecusa(User $quem, array $corpo)
    {
        return $this->actingAs($quem)->postJson(route('chegadas.recusa.desfazer'), array_merge(['data' => '2026-12-16'], $corpo));
    }

    public function test_recusado_recolhido_deixa_o_caminhao_vermelho_e_a_nota_nao_muda(): void
    {
        $n1 = $this->nota($this->a, '08:00');
        $n2 = $this->nota($this->a, '08:20'); // mesmo caminhão
        $this->liberar($n1);
        $this->liberar($n2);
        $outro = $this->nota($this->b, '08:30');
        $this->liberar($outro);
        $this->assertSame(['aguardando', 'aguardando'], array_column($this->linhas(), 'estado'));
        $antes = [$n1->fresh()->getAttributes(), $n2->fresh()->getAttributes()];

        $this->agora('2026-12-16 11:45:00');
        $this->marcarRecusa($this->recebimento, ['nota_id' => $n2->id, 'motivo' => '  Nota recolhida pelo fornecedor  '])->assertOk()
            ->assertJsonPath('mensagem', 'Caminhão marcado como recusado / recolhido.');

        $linha = $this->linhaDe($this->a);
        $this->assertSame(['cancelada', 1], [$linha['estado'], $linha['fase']]);
        $this->assertSame('Nota recolhida pelo fornecedor', $linha['recusa']['motivo']);
        $this->assertSame(explode(' ', $this->recebimento->name)[0], $linha['recusa']['por']);
        // O outro caminhão passa a ser o primeiro azul (o PRÓXIMO da tela).
        $this->assertSame('aguardando', $this->linhaDe($this->b)['estado']);

        // Só o caminhão: as notas em Notas não mudam.
        $this->assertSame($antes, [$n1->fresh()->getAttributes(), $n2->fresh()->getAttributes()]);
        $this->assertSame(2, CaminhaoRecusa::count()); // uma marca por nota do caminhão

        // Na planilha, com o motivo.
        $xml = $this->planilha($this->actingAs($this->admin)->get(route('chegadas.excel', ['data' => '2026-12-16']))->getContent());
        $this->assertStringContainsString('recusado / recolhido: Nota recolhida pelo fornecedor', $xml);
        $this->assertStringContainsString('marcado às 11:45', $xml);

        // Vermelho não entra em recebimento.
        $this->iniciar($this->recebimento, [$n1])->assertStatus(409);           // com as notas no Iniciar (de fábrica)
        OpcoesDosCaminhoes::definir(notasNoInicio: false, esconderNumeros: false);
        $this->iniciar($this->recebimento, [$n1, $n2])->assertStatus(409);      // linha inteira
        $this->assertSame(0, ChegadaRecebimento::count());

        // Desfazer (engano): volta a ser azul; nada se apaga.
        $this->desfazerRecusa($this->recebimento, ['nota_id' => $n1->id])->assertOk();
        $linha = $this->linhaDe($this->a);
        $this->assertSame(['aguardando', null], [$linha['estado'], $linha['recusa']]);
        $this->assertSame(2, CaminhaoRecusa::whereNotNull('desfeita_em')->count());
        $this->desfazerRecusa($this->recebimento, ['nota_id' => $n1->id])->assertStatus(409); // já desfeito
        $this->iniciar($this->recebimento, [$n1, $n2])->assertOk();
    }

    public function test_recusado_recolhido_confere_quem_pode_e_o_caminhao(): void
    {
        $n = $this->nota($this->a, '08:00'); // pendente: também pode (recolhido antes de liberar)
        $fora = Nota::create(['numero_nota' => '4242', 'fornecedor_id' => $this->b->id, 'user_id' => $this->preLote->id, 'loja' => 1, 'origem' => 'pre_lote']);

        $this->marcarRecusa($this->compras, ['nota_id' => $n->id])->assertForbidden(); // só vê
        $this->marcarRecusa($this->recebimentoSem, ['nota_id' => $n->id])->assertForbidden();
        $this->marcarRecusa($this->recebimento, ['nota_id' => $n->id, 'motivo' => '   '])->assertStatus(422);
        $this->marcarRecusa($this->recebimento, ['nota_id' => $n->id, 'motivo' => str_repeat('a', 501)])->assertStatus(422);
        $this->marcarRecusa($this->recebimento, [])->assertStatus(422);
        $this->marcarRecusa($this->recebimento, ['nota_id' => $fora->id])->assertStatus(409);
        $this->marcarRecusa($this->recebimento, ['nota_id' => $n->id, 'data' => '2026-12-15'])->assertStatus(409);
        $this->assertSame(0, CaminhaoRecusa::count());

        $this->marcarRecusa($this->recebimento, ['nota_id' => $n->id])->assertOk();
        $this->assertSame('cancelada', $this->linhaDe($this->a)['estado']);
        $this->marcarRecusa($this->admin, ['nota_id' => $n->id])->assertStatus(409); // já marcado
        $this->desfazerRecusa($this->compras, ['nota_id' => $n->id])->assertForbidden();
        $this->assertSame(1, CaminhaoRecusa::count());

        // Já em recebimento: não marca. Cancelada em Notas: já é vermelha.
        $this->desfazerRecusa($this->admin, ['nota_id' => $n->id])->assertOk();
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();
        $this->marcarRecusa($this->recebimento, ['nota_id' => $n->id])->assertStatus(409);
        $c = $this->nota($this->b, '09:00');
        $c->forceFill(['cancelada_em' => '2026-12-16 09:30:00'])->saveQuietly();
        $this->marcarRecusa($this->recebimento, ['nota_id' => $c->id])->assertStatus(409);
        $this->assertSame(1, CaminhaoRecusa::count());
    }

    public function test_caminhao_a_mao_recusado_recolhido(): void
    {
        $this->lancarCaminhao($this->recebimento)->assertOk();
        $m = CaminhaoManual::sole();

        $this->marcarRecusa($this->recebimento, ['caminhao_manual_id' => $m->id, 'motivo' => 'Foi embora sem descarregar'])->assertOk();
        $linha = $this->linhaDe($this->a);
        $this->assertSame(['cancelada', 'Foi embora sem descarregar'], [$linha['estado'], $linha['recusa']['motivo']]);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', $m), ['data' => '2026-12-16'])->assertStatus(409);

        $this->desfazerRecusa($this->recebimento, ['caminhao_manual_id' => $m->id])->assertOk();
        $this->assertSame('aguardando', $this->linhaDe($this->a)['estado']);
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', $m), ['data' => '2026-12-16'])->assertOk();
    }

    public function test_recusado_recolhido_nao_passa_de_dia(): void
    {
        $ontem = $this->nota($this->a, '08:00');
        $this->liberar($ontem);
        $parado = $this->nota($this->b, '08:10');
        $this->liberar($parado);
        $this->marcarRecusa($this->recebimento, ['nota_id' => $ontem->id])->assertOk();

        // Marcado no dia 16: no dia 17 não aparece mais (é caminhão terminado).
        $this->agora('2026-12-17 08:00:00');
        $this->assertSame([['BISCOITOS TESTE', 'aguardando']], array_map(fn($c) => [$c['fornecedor'], $c['estado']], ChegadasDoDia::caminhoes('2026-12-17')));

        // O de ontem marcado pela tela de hoje fica vermelho na lista de hoje, e some amanhã.
        $this->marcarRecusa($this->recebimento, ['nota_id' => $parado->id, 'data' => '2026-12-17'])->assertOk()
            ->assertJsonPath('chegadas.0.estado', 'cancelada');
        $this->agora('2026-12-18 08:00:00');
        $this->assertSame([], ChegadasDoDia::caminhoes('2026-12-18'));
    }

    public function test_marca_de_antes_da_chegada_nao_vale_para_o_caminhao(): void
    {
        // A nota lançada de novo outro dia é outro caminhão: a marca antiga não vale.
        $n = $this->nota($this->a, '08:00');
        $r = CaminhaoRecusa::create(['marcacao' => 'x', 'data' => '2026-12-15', 'nota_id' => $n->id, 'motivo' => 'antiga', 'autor' => 'Fulano']);
        $r->forceFill(['created_at' => '2026-12-15 17:00:00'])->saveQuietly();

        $this->assertSame(['pendente', null], [$this->linhaDe($this->a)['estado'], $this->linhaDe($this->a)['recusa']]);
    }

    // ── Menos conta (23/12/2026): os dias anteriores guardados ───────────────

    /** Quantas vezes a conta leu as notas de um período (a consulta pesada). */
    private function contarContas(): \Closure
    {
        $contas = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$contas) {
            if (str_starts_with($q->sql, 'select * from `notas` where ((`origem`')) {
                $contas++;
            }
        });

        // As contas criadas pelas migrations (o Hipermon) têm a hora de verdade,
        // "no futuro" do relógio parado dos testes: com uma mudança no futuro a
        // conta nunca seria guardada (o lado seguro), e o teste não veria nada.
        \Illuminate\Support\Facades\DB::table('users')->where('updated_at', '>', '2026-12-16 11:40:00')->update(['updated_at' => '2026-12-16 11:40:00']);

        return function () use (&$contas) {
            $n = $contas;
            $contas = 0;

            return $n;
        };
    }

    private function estadosDe17(): array
    {
        return array_map(fn($c) => [$c['fornecedor'], $c['estado']], ChegadasDoDia::caminhoes('2026-12-17'));
    }

    public function test_dias_anteriores_ficam_guardados_e_sao_refeitos_quando_algo_deles_muda(): void
    {
        $a = $this->nota($this->a, '08:00');
        $this->liberar($a);
        $b = $this->nota($this->b, '08:10'); // pendente

        $this->agora('2026-12-17 09:00:00');
        $contas = $this->contarContas();
        $this->assertSame([['LATICINIOS TESTE', 'aguardando'], ['BISCOITOS TESTE', 'pendente']], $this->estadosDe17());
        $this->assertSame(2, $contas()); // hoje + os dias anteriores

        // Nada mudou nos dias anteriores: só a conta de hoje.
        $this->assertSame([['LATICINIOS TESTE', 'aguardando'], ['BISCOITOS TESTE', 'pendente']], $this->estadosDe17());
        $this->assertSame(1, $contas());

        // Mudar uma nota de hoje não refaz os dias anteriores.
        $this->agora('2026-12-17 09:01:00');
        $this->nota($this->a, '08:00')->forceFill(['created_at' => '2026-12-17 08:50:00', 'loja' => 4])->saveQuietly();
        $this->agora('2026-12-17 09:02:00');
        $this->assertCount(3, $this->estadosDe17());
        $this->assertSame(1, $contas());

        // O pré-lote liberou a nota de ontem: refaz e ela fica azul.
        $this->liberar($b, '09:02');
        $this->assertSame([['LATICINIOS TESTE', 'aguardando'], ['BISCOITOS TESTE', 'aguardando']], array_slice($this->estadosDe17(), 0, 2));
        $this->assertSame(2, $contas());

        // Card de Recusa aberto na nota de ontem (o card muda, a nota não): vermelho.
        $this->agora('2026-12-17 09:03:00');
        $card = Card::create(['nota_id' => $a->id, 'tipo' => 'recusa', 'status' => Card::STATUS_ABERTO, 'detalhe' => 'Avariada']);
        $this->assertSame('cancelada', $this->estadosDe17()[0][1]);
        $this->agora('2026-12-17 09:04:00');
        $card->update(['status' => Card::STATUS_RESOLVIDO]);
        $this->assertSame('aguardando', $this->estadosDe17()[0][1]);

        // O fornecedor trocou de nome: refaz.
        $this->agora('2026-12-17 09:05:00');
        $this->b->update(['nome' => 'BISCOITOS NOVO']);
        $this->assertSame('BISCOITOS NOVO', $this->estadosDe17()[1][0]);

        // Iniciar pela tela de hoje o caminhão de ontem: ele sai dos dias anteriores.
        $this->agora('2026-12-17 09:06:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.iniciar'), ['data' => '2026-12-17', 'notas' => [$a->id]])->assertOk();
        $estados = $this->estadosDe17();
        $this->assertCount(1, array_filter($estados, fn($e) => $e[0] === 'LATICINIOS TESTE' && $e[1] === 'iniciado'));
        $this->assertCount(3, $estados);
    }

    public function test_nota_antiga_que_volta_para_o_caminhao_na_porta_aparece(): void
    {
        // Nasceu no caminhão na porta ontem; trocaram a fila para o pré-lote (Editar).
        $n = $this->nota($this->b, '08:10');
        $n->update(['origem' => 'pre_lote']);
        $contas = $this->contarContas();
        $leiturasInteiras = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$leiturasInteiras) {
            if (str_starts_with($q->sql, 'select `id`, `updated_at`, `fornecedor_id` from `notas` where') && ! str_contains($q->sql, ') and `id` in (')) {
                $leiturasInteiras++;
            }
        });

        $this->agora('2026-12-17 09:00:00');
        $this->assertSame([], $this->estadosDe17());
        $this->assertSame(1, $leiturasInteiras); // a primeira conta lê tudo
        $this->assertSame([], $this->estadosDe17());
        $this->assertSame(1, $leiturasInteiras); // a conferência, não
        $this->assertSame(3, $contas());          // e a conta guardada valeu (2 + só a de hoje)

        // Voltou para o caminhão na porta (Editar não marca hora): o caminhão de ontem volta.
        $this->agora('2026-12-17 09:05:00');
        $n->fresh()->update(['origem' => 'recebimento']);
        $this->assertSame([['BISCOITOS TESTE', 'pendente']], $this->estadosDe17());
    }

    public function test_mudanca_no_mesmo_segundo_da_conta_nao_fica_escondida(): void
    {
        $b = $this->nota($this->b, '08:10');
        $contas = $this->contarContas();

        // Sem mudança recente, a conta fica guardada.
        $this->agora('2026-12-17 08:59:00');
        $this->estadosDe17();
        $this->estadosDe17();
        $this->assertSame(3, $contas());

        // Tudo no mesmo segundo: liberar, contar, cancelar, contar de novo.
        $this->agora('2026-12-17 09:00:00');
        $this->liberar($b, '09:00');
        $this->assertSame([['BISCOITOS TESTE', 'aguardando']], $this->estadosDe17());
        $b->fresh()->forceFill(['cancelada_em' => '2026-12-17 09:00:00'])->saveQuietly(); // mesmo updated_at
        // Cancelada de ontem não passa mais para hoje.
        $this->assertSame([], $this->estadosDe17());
    }

    public function test_a_situacao_do_recebimento_e_a_mesma_da_lista(): void
    {
        $iniciado = $this->nota($this->a, '08:00');
        $this->liberar($iniciado);
        $this->iniciar($this->recebimento, [$iniciado])->assertOk();

        $recebidoF = Fornecedor::create(['nome' => 'RECEBIDO TESTE']);
        $recebido = $this->nota($recebidoF, '08:10');
        $this->liberar($recebido);
        $this->iniciar($this->recebimento, [$recebido])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::latest('id')->first()))->assertOk();

        // Nota devolvida ao pré-lote depois de começar: volta a pendente.
        $devolvidaF = Fornecedor::create(['nome' => 'DEVOLVIDA TESTE']);
        $devolvida = $this->nota($devolvidaF, '08:20');
        $this->liberar($devolvida);
        $this->iniciar($this->recebimento, [$devolvida])->assertOk();
        $devolvida->fresh()->forceFill(['liberada_em' => null, 'liberada_por' => null])->saveQuietly();

        // Todas as notas canceladas depois de começar.
        $canceladaF = Fornecedor::create(['nome' => 'CANCELADA TESTE']);
        $cancelada = $this->nota($canceladaF, '08:30');
        $this->liberar($cancelada);
        $this->iniciar($this->recebimento, [$cancelada])->assertOk();
        $cancelada->fresh()->forceFill(['cancelada_em' => '2026-12-16 11:00:00'])->saveQuietly();

        // Nota excluída: o caminhão some da lista.
        $excluidaF = Fornecedor::create(['nome' => 'EXCLUIDA TESTE']);
        $excluida = $this->nota($excluidaF, '08:40');
        $this->liberar($excluida);
        $this->iniciar($this->recebimento, [$excluida])->assertOk();
        $excluida->fresh()->delete();

        // Lançado à mão e iniciado.
        $this->lancarCaminhao($this->recebimento, ['hora' => '09:00'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.iniciar', CaminhaoManual::sole()))->assertOk();

        $daLista = function (ChegadaRecebimento $r): string {
            $g = collect(ChegadasDoDia::montar($r->data->toDateString()))->first(fn($g) => $g['recebimento']?->id === $r->id);

            return $g ? ChegadasDoDia::estado($g) : ChegadasDoDia::CANCELADA;
        };
        $comparar = function () use ($daLista) {
            $vistos = [];
            foreach (ChegadaRecebimento::orderBy('id')->get() as $r) {
                $this->assertSame($daLista($r), ChegadasDoDia::estadoDoRecebimento($r), "recebimento {$r->id}");
                $vistos[] = ChegadasDoDia::estadoDoRecebimento($r);
            }

            return $vistos;
        };

        $this->assertSame(['iniciado', 'recebida', 'pendente', 'cancelada', 'cancelada', 'iniciado'], $comparar());

        // Depois do "começar do zero", os de antes somem da lista: cancelada para as ações.
        $this->agora('2026-12-16 12:00:00');
        OpcoesDosCaminhoes::comecarAgora();
        $this->assertSame(array_fill(0, 6, 'cancelada'), $comparar());
    }

    public function test_acao_responde_com_a_lista_nova_mesmo_com_a_lista_guardada(): void
    {
        $a = $this->nota($this->a, '08:00');
        $this->liberar($a);
        $b = $this->nota($this->b, '08:10');
        $this->iniciar($this->recebimento, [$a])->assertOk();
        $dados = fn() => array_map(fn($c) => [$c['fornecedor'], $c['estado']], $this->actingAs($this->admin)
            ->getJson(route('chegadas.dados', ['data' => '2026-12-16']))->assertOk()->json('chegadas'));

        $this->assertSame([['LATICINIOS TESTE', 'iniciado'], ['BISCOITOS TESTE', 'pendente']], $dados());

        // Mudou por fora, sem aviso: a lista guardada ainda não sabe...
        $this->liberar($b);
        $this->assertSame([['LATICINIOS TESTE', 'iniciado'], ['BISCOITOS TESTE', 'pendente']], $dados());

        // ...mas quem age recebe a lista nova, e as outras telas também.
        $resposta = $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::sole()), ['data' => '2026-12-16'])->assertOk();
        $this->assertSame([['LATICINIOS TESTE', 'recebida'], ['BISCOITOS TESTE', 'aguardando']],
            array_map(fn($c) => [$c['fornecedor'], $c['estado']], $resposta->json('chegadas')));
        $this->assertSame([['LATICINIOS TESTE', 'recebida'], ['BISCOITOS TESTE', 'aguardando']], $dados());
    }

    // ── Fim do recebimento com dia e hora (23/12/2026) ───────────────────────

    public function test_caminhao_que_ficou_recebendo_de_um_dia_para_o_outro_recebe_o_fim_com_dia_e_hora(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk(); // começou 16/12 às 11:40
        $r = ChegadaRecebimento::sole();
        $receber = fn(array $corpo) => $this->actingAs($this->recebimento)
            ->postJson(route('chegadas.receber', $r), array_merge(['data' => '2026-12-17'], $corpo));

        // No dia seguinte ainda está "recebendo".
        $this->agora('2026-12-17 09:00:00');
        $this->assertSame('iniciado', collect(ChegadasDoDia::caminhoes('2026-12-17'))->firstWhere('fornecedor', 'LATICINIOS TESTE')['estado']);

        // Quem só vê não marca; dia e hora errados não passam.
        $this->actingAs($this->compras)->postJson(route('chegadas.receber', $r), ['recebido_em' => '2026-12-16 18:30'])->assertForbidden();
        $receber(['recebido_em' => '16/12/2026 18:30'])->assertStatus(422)->assertJsonValidationErrors('recebido_em');
        $receber(['recebido_em' => '2026-12-16 11:39'])->assertStatus(409)
            ->assertJsonPath('erro', 'O fim do recebimento não pode ser antes do início (16/12 às 11:40).');
        $receber(['recebido_em' => '2026-12-17 09:01'])->assertStatus(409)
            ->assertJsonPath('erro', 'O fim do recebimento não pode ser depois de agora.');
        $this->assertNull($r->fresh()->recebido_em);

        // Terminou ontem às 18:30: verde, com o fim escolhido e quem marcou.
        $resposta = $receber(['recebido_em' => '2026-12-16 18:30'])->assertOk()
            ->assertJsonPath('mensagem', 'Nota recebida, com o fim em 16/12 às 18:30.');
        $this->assertSame('2026-12-16 18:30:00', $r->fresh()->recebido_em->format('Y-m-d H:i:s'));
        $this->assertSame($this->recebimento->id, $r->fresh()->recebido_por);

        // Continua na lista de hoje até o fim do dia, para quem marcou ver.
        $linha = collect($resposta->json('chegadas'))->firstWhere('fornecedor', 'LATICINIOS TESTE');
        $this->assertSame('recebida', $linha['estado']);
        $this->assertSame('2026-12-16 18:30', CarbonImmutable::parse($linha['recebido_em'])->timezone(config('app.timezone'))->format('Y-m-d H:i'));

        // No dia 16 aparece recebido com o fim certo; no dia 18 não passa mais.
        $this->assertSame('recebida', collect(ChegadasDoDia::caminhoes('2026-12-16'))->firstWhere('fornecedor', 'LATICINIOS TESTE')['estado']);
        $this->agora('2026-12-18 08:00:00');
        $this->assertNull(collect(ChegadasDoDia::caminhoes('2026-12-18'))->firstWhere('fornecedor', 'LATICINIOS TESTE'));
    }

    public function test_marcar_recebida_sem_dia_e_hora_continua_sendo_agora(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();

        $this->agora('2026-12-16 12:05:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::sole()))
            ->assertOk()->assertJsonPath('mensagem', 'Nota recebida.');
        $this->assertSame('2026-12-16 12:05', ChegadaRecebimento::sole()->recebido_em->format('Y-m-d H:i'));

        // Recebido ontem na hora certa não passa para hoje (como sempre).
        $this->agora('2026-12-17 09:00:00');
        $this->assertNull(collect(ChegadasDoDia::caminhoes('2026-12-17'))->firstWhere('fornecedor', 'LATICINIOS TESTE'));
    }

    // ── Nada do que já existe muda ───────────────────────────────────────────

    public function test_a_tela_de_notas_continua_igual(): void
    {
        $n = $this->nota($this->a, '08:00');
        $this->liberar($n);
        $this->iniciar($this->recebimento, [$n])->assertOk();

        // A nota não ganhou nem perdeu nada por entrar num recebimento.
        $antes = $n->fresh()->getAttributes();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', ChegadaRecebimento::sole()))->assertOk();
        $this->assertSame($antes, $n->fresh()->getAttributes());

        $this->actingAs($this->admin)->get(route('notas.index'))->assertOk();
    }
}
