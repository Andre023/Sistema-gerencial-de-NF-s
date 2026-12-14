<?php

namespace Tests\Feature;

use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Estatísticas › Solicitações (só o administrador, pedido de 14/12/2026):
 * quanto demora, a média de atendimento e quem tem feito.
 */
class SolicitacoesEstatisticasTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
    }

    private function pedir(array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), array_merge([
            'nome' => 'Carlos', 'descricao' => 'Acertar o estoque.',
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function noSetor(string $acao, Solicitacao $s, array $dados = []): void
    {
        Auth::guard('setor')->login($this->eficiencia);
        $this->postJson(route("solicitacoes.setor.acoes.{$acao}", $s), $dados)->assertOk();
    }

    public function test_so_o_administrador_ve(): void
    {
        $this->get(route('estatisticas.solicitacoes'))->assertRedirect(route('login'));
        Auth::guard('setor')->login($this->eficiencia);
        $this->get(route('estatisticas.solicitacoes'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_COMPRAS]))->get(route('estatisticas.solicitacoes'))->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))->get(route('estatisticas.solicitacoes'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Estatisticas/Solicitacoes')
                ->where('filtros', ['periodo' => 30, 'setor' => null])->where('kpis.feitos', 0)->where('kpis.totalMedio', null));
    }

    public function test_conta_a_espera_o_tempo_fazendo_e_quem_fez(): void
    {
        // A: pedido às 08:00, Maria pega às 10:00 e resolve às 14:00 → espera 2 h, fazendo 4 h, total 6 h.
        $this->travelTo('2026-12-10 08:00:00');
        $a = $this->pedir(['prioridade' => 'alta']);
        $this->travelTo('2026-12-10 10:00:00');
        $this->noSetor('assumir', $a, ['pessoa_id' => $this->maria->id]);
        $this->travelTo('2026-12-10 14:00:00');
        $this->noSetor('resolver', $a);

        // B: João pega em 30 min e devolve; Maria pega às 11:00 e resolve no dia seguinte às 09:00.
        // A espera conta a PRIMEIRA vez que alguém pegou: 0,5 h. Fazendo: 22 h. Total: 24 h.
        $this->travelTo('2026-12-11 09:00:00');
        $b = $this->pedir();
        $this->travelTo('2026-12-11 09:30:00');
        $this->noSetor('assumir', $b, ['pessoa_id' => $this->joao->id]);
        $this->travelTo('2026-12-11 10:00:00');
        $this->noSetor('devolver', $b);
        $this->travelTo('2026-12-11 11:00:00');
        $this->noSetor('assumir', $b, ['pessoa_id' => $this->maria->id]);
        $this->travelTo('2026-12-12 09:00:00');
        $this->noSetor('resolver', $b);

        // C: na fila desde 12/12 08:00. D: recusado sem ninguém pegar. E: feito há 1 hora, João fazendo.
        $this->travelTo('2026-12-12 08:00:00');
        $c = $this->pedir(['pessoa_id' => $this->joao->id]);
        $d = $this->pedir();
        $this->noSetor('recusar', $d, ['resposta' => 'Não é com a gente.']);
        $this->travelTo('2026-12-14 07:00:00');
        $e = $this->pedir(['prioridade' => 'urgente']);
        $this->noSetor('assumir', $e, ['pessoa_id' => $this->joao->id]);

        $this->travelTo('2026-12-14 08:00:00');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('estatisticas.solicitacoes'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('kpis.feitos', 5)
            ->where('kpis.resolvidos', 2)
            ->where('kpis.recusados', 1)
            ->where('kpis.emAberto', 2)
            // Espera: A 2 h, B 0,5 h, E 0 h (C e D ninguém pegou) → 0,8 h.
            ->where('kpis.esperaMedia', 0.8)
            ->where('kpis.fazendoMedia', 13)
            ->where('kpis.totalMedio', 15)
            ->where('kpis.totalMediana', 15)
            ->where('kpis.resolvidosEm24h', 100)
            // Agora: C na fila há 48 h (laranja), E sendo feito há 1 h (amarelo).
            ->where('agora.naFila', 1)
            ->where('agora.fazendo', 1)
            ->where('agora.amarelo', 1)
            ->where('agora.laranja', 1)
            ->where('agora.vermelho', 0)
            ->where('agora.maisAntigos.0.codigo', $c->codigo)
            ->where('agora.maisAntigos.0.paraQuem', 'João')
            ->where('agora.maisAntigos.1.fazendo', 'João')
            // Quem tem feito: Maria resolveu os dois; João está fazendo o E.
            ->where('porPessoa.0.nome', 'Maria')
            ->where('porPessoa.0.resolvidos', 2)
            ->where('porPessoa.0.fazendoMedia', 13)
            ->where('porPessoa.1.nome', 'João')
            ->where('porPessoa.1.resolvidos', 0)
            ->where('porPessoa.1.fazendoAgora', 1)
            ->where('porSetor.0.nome', 'Eficiência Operacional')
            ->where('porSetor.0.feitos', 5)
            ->where('porPrioridade.0.prioridade', 'urgente')
            ->where('evolucao', fn ($dias) => collect($dias)->firstWhere('dia', '2026-12-12')['resolvidos'] === 1
                && collect($dias)->firstWhere('dia', '2026-12-12')['feitos'] === 2)
        );

        // Fora do período escolhido (7 dias contam de 08/12): A ainda entra; com outro setor, nada.
        $this->get(route('estatisticas.solicitacoes', ['periodo' => 7]))->assertInertia(fn (Assert $p) => $p->where('kpis.feitos', 5)->where('filtros.periodo', 7));
        $this->get(route('estatisticas.solicitacoes', ['setor' => $this->comercial->id]))->assertInertia(fn (Assert $p) => $p
            ->where('kpis.feitos', 0)->where('agora.naFila', 0)->where('porSetor', [])->where('filtros.setor', $this->comercial->id));
        // Período que não existe volta para 30 dias.
        $this->get(route('estatisticas.solicitacoes', ['periodo' => 3]))->assertInertia(fn (Assert $p) => $p->where('filtros.periodo', 30));
    }
}
