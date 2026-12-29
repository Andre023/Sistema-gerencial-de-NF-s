<?php

namespace Tests\Feature;

use App\Events\AvisosDeSetorAlterados;
use App\Events\ChegadasAtualizadas;
use App\Models\CaminhaoAcesso;
use App\Models\CaminhaoComentario;
use App\Models\CaminhaoHistorico;
use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\ChegadaConferente;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\User;
use App\Support\Chegadas\HistoricoDosCaminhoes;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Caminhões › Histórico e Estatísticas › Caminhões, os dois só do admin:
 * pedidos de 23/12 e 28/12/2026.
 */
class CaminhoesHistoricoEEstatisticasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $recebimento;    // "Pode mexer"
    private User $recebimentoSem; // sem a aba
    private User $compras;        // "Só vê"
    private User $preLote;
    private Fornecedor $a;
    private Fornecedor $b;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ChegadasAtualizadas::class, AvisosDeSetorAlterados::class]);
        $this->agora('2026-12-16 08:00:00');

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Administrador Geral']);
        $this->recebimentoSem = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->preLote = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
        $this->recebimento = $this->liberar(User::factory()->create(['role' => User::ROLE_RECEBIMENTO, 'name' => 'Ana Doca']), CaminhaoAcesso::MEXER);
        $this->compras = $this->liberar(User::factory()->create(['role' => User::ROLE_COMPRAS]), CaminhaoAcesso::VER);

        $this->a = Fornecedor::create(['nome' => 'LATICINIOS TESTE']);
        $this->b = Fornecedor::create(['nome' => 'BISCOITOS TESTE']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function liberar(User $u, string $nivel): User
    {
        CaminhaoAcesso::updateOrCreate(['user_id' => $u->id], ['nivel' => $nivel]);

        return $u->fresh();
    }

    private function agora(string $quando): void
    {
        Carbon::setTestNow($quando);
        CarbonImmutable::setTestNow($quando);
    }

    /** Uma nota lançada como caminhão na porta às $hora de 16/12, liberada às $liberada. */
    private function nota(Fornecedor $f, string $hora, ?string $liberada, int $loja = 1): Nota
    {
        $nota = Nota::create([
            'numero_nota'   => (string) random_int(10000, 99999),
            'fornecedor_id' => $f->id,
            'user_id'       => $this->recebimentoSem->id,
            'loja'          => $loja,
            'origem'        => 'recebimento',
        ]);
        $nota->forceFill([
            'created_at'   => "2026-12-16 {$hora}:00",
            'updated_at'   => "2026-12-16 {$hora}:00",
            'liberada_em'  => $liberada ? "2026-12-16 {$liberada}:00" : null,
            'liberada_por' => $liberada ? $this->preLote->id : null,
        ])->saveQuietly();

        return $nota->fresh();
    }

    private function iniciar(array $notas, ?ChegadaConferente $conferente = null)
    {
        return $this->actingAs($this->recebimento)->postJson(route('chegadas.iniciar'), [
            'data' => '2026-12-16', 'notas' => array_map(fn(Nota $n) => $n->id, $notas), 'conferente_id' => $conferente?->id,
        ]);
    }

    private function recebimentoDe(Nota $n): ChegadaRecebimento
    {
        return ChegadaRecebimento::findOrFail(ChegadaRecebimentoNota::where('nota_id', $n->id)->value('recebimento_id'));
    }

    // ── Quem vê ───────────────────────────────────────────────────────────────

    public function test_historico_so_o_admin_ve(): void
    {
        $this->actingAs($this->admin)->get(route('chegadas.historico'))
            ->assertOk()->assertInertia(fn($p) => $p->component('Chegadas/Historico')->where('auth.can.verHistoricoCaminhoes', true));

        $this->actingAs($this->recebimento)->get(route('chegadas.historico'))->assertForbidden();
        $this->actingAs($this->compras)->get(route('chegadas.historico'))->assertForbidden();
        $this->actingAs($this->recebimentoSem)->get(route('chegadas.historico'))->assertRedirect();

        $this->actingAs($this->recebimento)->get(route('chegadas.index'))
            ->assertInertia(fn($p) => $p->where('auth.can.verHistoricoCaminhoes', false));
    }

    /** Decisão de 28/12/2026: nem quem tem a aba Caminhões ("pode mexer" ou "só vê"). */
    public function test_estatisticas_so_o_admin_ve(): void
    {
        $this->actingAs($this->admin)->get(route('estatisticas.caminhoes'))
            ->assertOk()->assertInertia(fn($p) => $p->component('Estatisticas/Caminhoes')->where('auth.can.verEstatisticasCaminhoes', true));

        foreach ([$this->recebimento, $this->compras, $this->recebimentoSem] as $quem) {
            $this->actingAs($quem)->get(route('estatisticas.caminhoes'))->assertForbidden();
        }

        $this->actingAs($this->recebimento)->get(route('chegadas.index'))
            ->assertInertia(fn($p) => $p->where('auth.can.verEstatisticasCaminhoes', false));
    }

    // ── O que entra no histórico ──────────────────────────────────────────────

    public function test_cada_acao_no_caminhao_entra_no_historico_com_quem_fez(): void
    {
        $conferente = ChegadaConferente::create(['nome' => 'Zé Conferente', 'ativo' => true]);
        $n1 = $this->nota($this->a, '07:00', '07:20', 2);
        $n2 = $this->nota($this->a, '07:10', '07:30', 2);

        $this->agora('2026-12-16 08:00:00');
        $this->iniciar([$n1, $n2], $conferente)->assertOk();
        $r = $this->recebimentoDe($n1);

        $this->agora('2026-12-16 09:00:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $r), ['data' => '2026-12-16', 'recebido_em' => '2026-12-16 08:40'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.reabrir', $r), ['data' => '2026-12-16'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.desfazer', $r), ['data' => '2026-12-16'])->assertOk();

        $linhas = CaminhaoHistorico::orderBy('id')->get();
        $this->assertSame(['iniciado', 'recebido', 'reaberto', 'inicio_desfeito'], $linhas->pluck('acao')->all());
        foreach ($linhas as $h) {
            $this->assertSame('LATICINIOS TESTE', $h->fornecedor);
            $this->assertSame([2], $h->lojas);
            $this->assertSame([$n1->id, $n2->id], $h->notas);
            $this->assertSame($this->recebimento->id, $h->user_id);
            $this->assertSame('Ana Doca', $h->autor);
            $this->assertSame('2026-12-16', $h->data->toDateString());
            $this->assertFalse($h->reconstituido);
        }
        $this->assertSame('Conferente: Zé Conferente', $linhas[0]->detalhe);
        $this->assertStringContainsString('Fim informado: 16/12 às 08:40', $linhas[1]->detalhe);
        $this->assertSame('Estava recebido 16/12 às 08:40', $linhas[2]->detalhe);
        // O recebimento desfeito foi apagado, e o histórico continua contando dele.
        $this->assertNull(ChegadaRecebimento::find($r->id));
        $this->assertStringContainsString('Tinha começado 16/12 às 08:00', $linhas[3]->detalhe);
    }

    public function test_lancado_a_mao_recusa_e_comentarios_entram_no_historico(): void
    {
        $this->agora('2026-12-16 10:00:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.lancar'), [
            'fornecedor_id' => $this->b->id, 'lojas' => [3, 1], 'hora' => '09:30', 'observacao' => 'Sem nota',
        ])->assertOk();
        $m = CaminhaoManual::firstOrFail();

        $this->actingAs($this->recebimento)->postJson(route('chegadas.comentar'), ['data' => '2026-12-16', 'caminhao_manual_id' => $m->id, 'texto' => 'Motorista esperando'])->assertOk();
        $c = CaminhaoComentario::firstOrFail();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.comentario.apagar', $c), ['data' => '2026-12-16'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.recusar'), ['data' => '2026-12-16', 'caminhao_manual_id' => $m->id, 'motivo' => 'Avaria'])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.recusa.desfazer'), ['data' => '2026-12-16', 'caminhao_manual_id' => $m->id])->assertOk();
        $this->actingAs($this->recebimento)->postJson(route('chegadas.manual.excluir', $m), ['data' => '2026-12-16'])->assertOk();

        $linhas = CaminhaoHistorico::orderBy('id')->get();
        $this->assertSame(['lancado', 'comentou', 'comentario_apagado', 'recusado', 'recusa_desfeita', 'excluido'], $linhas->pluck('acao')->all());
        $this->assertSame('Chegou às 09:30 · Sem nota', $linhas[0]->detalhe);
        $this->assertSame('Motorista esperando', $linhas[1]->detalhe);
        $this->assertSame('Avaria', $linhas[3]->detalhe);
        $this->assertSame('Motivo que estava: Avaria', $linhas[4]->detalhe);
        $this->assertTrue($linhas->every(fn($h) => $h->fornecedor === 'BISCOITOS TESTE' && $h->lojas === [1, 3]));
    }

    public function test_comecar_do_zero_entra_no_historico(): void
    {
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'agora'])->assertRedirect();
        $this->actingAs($this->admin)->post(route('configuracoes.caminhoes.comeco'), ['acao' => 'tudo'])->assertRedirect();

        $this->assertSame(['comecou_do_zero', 'mostrou_tudo'], CaminhaoHistorico::orderBy('id')->pluck('acao')->all());
        $this->assertSame('Administrador Geral', CaminhaoHistorico::first()->autor);
    }

    public function test_a_tela_do_historico_filtra_e_mostra_a_mais_nova_primeiro(): void
    {
        $n1 = $this->nota($this->a, '07:00', '07:20');
        $n2 = $this->nota($this->b, '07:05', '07:25', 9);
        $this->agora('2026-12-16 08:00:00');
        $this->iniciar([$n1])->assertOk();
        $this->agora('2026-12-16 08:05:00');
        $this->iniciar([$n2])->assertOk();
        $this->agora('2026-12-16 08:30:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $this->recebimentoDe($n1)), ['data' => '2026-12-16'])->assertOk();

        $this->actingAs($this->admin)->get(route('chegadas.historico'))
            ->assertInertia(fn($p) => $p->has('linhas', 3)
                ->where('linhas.0.acao', 'recebido')
                ->where('linhas.0.rotulo', 'Marcou como recebido')
                ->where('linhas.0.notas', [$n1->numero_nota])
                ->where('linhas.2.fornecedor', 'LATICINIOS TESTE')
                ->where('paginacao.total', 3)
                ->where('pessoas', [['id' => $this->recebimento->id, 'nome' => 'Ana Doca']]));

        $this->actingAs($this->admin)->get(route('chegadas.historico', ['acao' => 'iniciado']))
            ->assertInertia(fn($p) => $p->has('linhas', 2));
        $this->actingAs($this->admin)->get(route('chegadas.historico', ['loja' => 9]))
            ->assertInertia(fn($p) => $p->has('linhas', 1)->where('linhas.0.fornecedor', 'BISCOITOS TESTE'));
        $this->actingAs($this->admin)->get(route('chegadas.historico', ['busca' => 'biscoito']))
            ->assertInertia(fn($p) => $p->has('linhas', 1));
        // Outro período: nada.
        $this->actingAs($this->admin)->get(route('chegadas.historico', ['de' => '2026-12-10', 'ate' => '2026-12-12']))
            ->assertInertia(fn($p) => $p->has('linhas', 0));
    }

    // ── O que aconteceu antes do histórico existir ────────────────────────────

    public function test_o_comando_monta_o_historico_de_antes_sem_repetir(): void
    {
        $n1 = $this->nota($this->a, '07:00', '07:20', 2);
        // O que foi feito antes do histórico existir (gravado direto, sem passar pela tela).
        $r = ChegadaRecebimento::create(['data' => '2026-12-16', 'iniciado_em' => '2026-12-16 07:30:00', 'iniciado_por' => $this->recebimento->id, 'conferente' => 'Zé']);
        ChegadaRecebimentoNota::create(['recebimento_id' => $r->id, 'nota_id' => $n1->id, 'chegou_em' => '2026-12-16 07:00:00']);
        $r->forceFill(['recebido_em' => '2026-12-16 07:50:00', 'recebido_por' => $this->recebimento->id, 'updated_at' => '2026-12-16 07:50:00'])->saveQuietly();
        $this->agora('2026-12-16 07:40:00');
        $m = CaminhaoManual::create(['data' => '2026-12-16', 'chegou_em' => '2026-12-16 07:35:00', 'fornecedor' => 'AVULSO', 'lojas' => [7], 'lancado_por' => $this->recebimento->id]);
        CaminhaoRecusa::create(['marcacao' => (string) Str::uuid(), 'data' => '2026-12-16', 'caminhao_manual_id' => $m->id, 'motivo' => 'Sem pedido', 'user_id' => $this->recebimento->id, 'autor' => 'Ana Doca']);
        CaminhaoComentario::create(['data' => '2026-12-16', 'nota_id' => $n1->id, 'user_id' => $this->recebimento->id, 'autor' => 'Ana Doca', 'texto' => 'Faltou uma caixa']);

        // Uma ação gravada na hora (depois da publicação) não entra de novo.
        $this->agora('2026-12-16 08:00:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.comentar'), ['data' => '2026-12-16', 'nota_id' => $n1->id, 'texto' => 'Conferido'])->assertOk();
        $this->assertSame(1, CaminhaoHistorico::count());

        $this->artisan('caminhoes:historico-de-antes')->expectsOutputToContain('5 ações de antes')->assertSuccessful();

        $de = CaminhaoHistorico::where('reconstituido', true)->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['iniciado', 'lancado', 'recusado', 'comentou', 'recebido'], $de->pluck('acao')->all());
        $this->assertSame('2026-12-16 07:30:00', $de[0]->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('LATICINIOS TESTE', $de[0]->fornecedor);
        $this->assertSame([2], $de[0]->lojas);
        $this->assertSame('Ana Doca', $de[0]->autor);
        $this->assertSame('Conferente: Zé', $de[0]->detalhe);
        $this->assertSame('Chegou às 07:35', $de[1]->detalhe);
        $this->assertSame('AVULSO', $de[2]->fornecedor);
        $this->assertSame([7], $de[2]->lojas);
        $this->assertSame('Faltou uma caixa', $de[3]->detalhe);
        $this->assertSame('2026-12-16 07:50:00', $de[4]->created_at->format('Y-m-d H:i:s'));
        $this->assertNull($de[4]->detalhe); // marcado na hora: sem "fim informado"

        // De novo: nada repete.
        $this->artisan('caminhoes:historico-de-antes')->expectsOutputToContain('Nada novo')->assertSuccessful();
        $this->assertSame(6, CaminhaoHistorico::count());
    }

    // ── As contas das estatísticas ────────────────────────────────────────────

    public function test_estatisticas_contam_os_tempos_de_cada_caminhao(): void
    {
        $conferente = ChegadaConferente::create(['nome' => 'Zé', 'ativo' => true]);
        // A: chegou 07:00, liberada 07:30, iniciou 08:00, recebido 08:45.
        $na = $this->nota($this->a, '07:00', '07:30', 2);
        // B: chegou 07:10 já liberada (antecipada), iniciou 08:10, ainda recebendo.
        $nb = $this->nota($this->b, '07:10', '06:00', 9);

        $this->agora('2026-12-16 08:00:00');
        $this->iniciar([$na], $conferente)->assertOk();
        $this->agora('2026-12-16 08:10:00');
        $this->iniciar([$nb])->assertOk();
        $this->agora('2026-12-16 08:45:00');
        $this->actingAs($this->recebimento)->postJson(route('chegadas.receber', $this->recebimentoDe($na)), ['data' => '2026-12-16'])->assertOk();

        $this->actingAs($this->admin)->get(route('estatisticas.caminhoes', ['periodo' => 7]))
            ->assertInertia(fn($p) => $p->component('Estatisticas/Caminhoes')
                ->where('filtros.periodo', 7)
                ->where('desde', '2026-12-10')
                ->where('kpis.caminhoes', 2)
                ->where('kpis.recebidos', 1)
                ->where('kpis.emRecebimento', 1)
                ->where('kpis.liberacaoMedia', 15)   // (30 + 0) / 2
                ->where('kpis.esperaMedia', 45)      // (30 + 60) / 2
                ->where('kpis.recebimentoMedio', 45)
                ->where('kpis.totalMedio', 105)
                ->where('kpis.noMesmoDia', 100)
                ->where('porConferente.0.nome', 'Zé')
                ->where('porConferente.0.recebimento', 45)
                ->where('porConferente.1.nome', 'Sem conferente escolhido')
                ->where('porConferente.1.emRecebimento', 1)
                ->where('porHora', [['hora' => 7, 'caminhoes' => 2]])
                ->where('evolucao.6.dia', '2026-12-16')
                ->where('evolucao.6.caminhoes', 2)
                ->where('agora.porEstado.iniciado', 1)
                ->where('agora.porEstado.recebida', 1));

        // Só a loja 9: só o caminhão B.
        $this->actingAs($this->admin)->get(route('estatisticas.caminhoes', ['periodo' => 7, 'loja' => 9]))
            ->assertInertia(fn($p) => $p->where('kpis.caminhoes', 1)->where('kpis.recebidos', 0)->where('porLoja', [])
                ->where('porFornecedor.0.nome', 'BISCOITOS TESTE'));
    }

    public function test_o_historico_nao_impede_a_acao_se_falhar_ao_gravar(): void
    {
        $n1 = $this->nota($this->a, '07:00', '07:20');
        CaminhaoHistorico::creating(function () {
            throw new \RuntimeException('o histórico falhou');
        });

        $this->agora('2026-12-16 08:00:00');
        $this->iniciar([$n1])->assertOk();
        $this->assertSame(1, ChegadaRecebimento::count());
        $this->assertSame(0, CaminhaoHistorico::count());
        $this->assertArrayHasKey(HistoricoDosCaminhoes::INICIADO, HistoricoDosCaminhoes::ROTULO);
    }
}
