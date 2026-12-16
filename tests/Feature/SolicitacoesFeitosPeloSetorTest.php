<?php

namespace Tests\Feature;

use App\Events\NovidadeNoPedido;
use App\Events\SolicitacaoAtualizada;
use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoOrigem;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pedido de 16/12/2026: no painel do setor, a lista "Feitos pelo setor" (o que
 * as pessoas do setor pediram a outros setores, com filtro por quem pediu) e o
 * filtro por pessoa na fila (o que o setor recebeu).
 */
class SolicitacoesFeitosPeloSetorTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private SolicitacaoPessoa $anaNoSetor;
    private SolicitacaoPessoa $carla;
    private User $ana;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([NovidadeNoPedido::class, SolicitacaoAtualizada::class, SolicitacaoParaVoce::class]);

        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $this->anaNoSetor = $this->eficiencia->pessoas()->create(['nome' => 'Ana']);
        $this->carla = $this->comercial->pessoas()->create(['nome' => 'Carla']);
        $this->ana = User::factory()->create(['name' => 'Ana Silva', 'role' => User::ROLE_COMPRAS]);
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->anaNoSetor->id, 'user_id' => $this->ana->id]);
    }

    /**
     * Entra com a senha do setor. A sessão começa limpa: ela guarda a marca da
     * senha do setor em que se entrou, e a marca de outro setor derruba o login.
     */
    private function comoSetor(SolicitacaoSetor $setor): void
    {
        $this->flushSession();
        Auth::guard('setor')->login($setor);
    }

    /** Pede no computador conectado com a senha de `$doSetor` (ou com a conta `$conta`, ou sem nada). */
    private function pedir(SolicitacaoSetor $para, array $dados = [], ?SolicitacaoSetor $doSetor = null, ?User $conta = null)
    {
        if ($doSetor) {
            $this->comoSetor($doSetor);
        }
        if ($conta) {
            $this->actingAs($conta);
        }
        $r = $this->post(route('solicitacoes.publico.enviar', $para->slug), array_merge([
            'nome' => 'Quem pede', 'descricao' => 'Rever o preço do arroz 5kg.',
        ], $dados));
        Auth::guard('setor')->logout();
        Auth::guard('web')->logout();

        return $r;
    }

    private function ultimo(): Solicitacao
    {
        return Solicitacao::latest('id')->firstOrFail();
    }

    private function feitos(SolicitacaoSetor $setor, array $query = [])
    {
        $this->comoSetor($setor);
        $r = $this->get(route('solicitacoes.setor.feitos', $query))->assertOk();
        Auth::guard('setor')->logout();

        return $r->viewData('page')['props'];
    }

    private function fila(SolicitacaoSetor $setor, array $query = [])
    {
        $this->comoSetor($setor);
        $r = $this->get(route('solicitacoes.setor.painel', $query))->assertOk();
        Auth::guard('setor')->logout();

        return $r->viewData('page')['props'];
    }

    public function test_o_formulario_pergunta_quem_esta_pedindo_so_no_computador_do_setor(): void
    {
        $this->get(route('solicitacoes.publico.formulario', $this->comercial->slug))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Publico/Formulario')->where('origem', null));

        $this->comoSetor($this->eficiencia);
        $this->get(route('solicitacoes.publico.formulario', $this->comercial->slug))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('origem.setor', 'Eficiência Operacional')
                ->where('origem.pessoas', [['id' => $this->anaNoSetor->id, 'nome' => 'Ana'], ['id' => $this->joao->id, 'nome' => 'João'], ['id' => $this->maria->id, 'nome' => 'Maria']]));
    }

    public function test_com_a_senha_do_setor_grava_o_setor_e_quem_pediu(): void
    {
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->maria->id], $this->eficiencia)->assertSessionHasNoErrors();
        $this->assertSame(['setor_id' => $this->eficiencia->id, 'pessoa_id' => $this->maria->id],
            $this->ultimo()->origem->only(['setor_id', 'pessoa_id']));

        // Sem escolher, ou escolhendo alguém de outro setor: não grava o pedido.
        $antes = Solicitacao::count();
        $this->pedir($this->comercial, ['origem_pessoa_id' => ''], $this->eficiencia)->assertSessionHasErrors(['origem_pessoa_id' => 'Escolha quem está pedindo.']);
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->carla->id], $this->eficiencia)->assertSessionHasErrors('origem_pessoa_id');
        $this->assertSame($antes, Solicitacao::count());

        // Tela aberta antes desta versão (sem o campo): o pedido vai, só com o setor.
        $this->pedir($this->comercial, [], $this->eficiencia)->assertSessionHasNoErrors();
        $this->assertSame(['setor_id' => $this->eficiencia->id, 'pessoa_id' => null], $this->ultimo()->origem->only(['setor_id', 'pessoa_id']));
    }

    public function test_setor_sem_a_lista_de_pessoas_grava_so_o_setor(): void
    {
        $semPessoas = SolicitacaoSetor::create(['nome' => 'Fiscal', 'slug' => 'fiscal', 'password' => 'senha-fiscal']);
        $this->pedir($this->comercial, ['origem_pessoa_id' => ''], $semPessoas)->assertSessionHasNoErrors();
        $this->assertSame(['setor_id' => $semPessoas->id, 'pessoa_id' => null], $this->ultimo()->origem->only(['setor_id', 'pessoa_id']));
    }

    public function test_com_a_conta_ligada_grava_a_pessoa_da_conta_e_sem_nada_nao_grava(): void
    {
        $this->pedir($this->comercial, [], null, $this->ana)->assertSessionHasNoErrors();
        $this->assertSame(['setor_id' => $this->eficiencia->id, 'pessoa_id' => $this->anaNoSetor->id], $this->ultimo()->origem->only(['setor_id', 'pessoa_id']));

        $this->pedir($this->comercial, [], null, $this->bruno)->assertSessionHasNoErrors();
        $this->assertNull($this->ultimo()->origem);
        $this->pedir($this->comercial)->assertSessionHasNoErrors();
        $this->assertNull($this->ultimo()->origem);

        // A senha do setor vale mais que a conta: o computador é do setor.
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->joao->id], $this->eficiencia, $this->bruno)->assertSessionHasNoErrors();
        $this->assertSame($this->joao->id, $this->ultimo()->origem->pessoa_id);
    }

    public function test_feitos_pelo_setor_lista_o_que_o_setor_pediu_e_filtra_por_pessoa(): void
    {
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->maria->id, 'descricao' => 'Pedido da Maria.'], $this->eficiencia);
        $daMaria = $this->ultimo();
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->joao->id, 'descricao' => 'Pedido do João.'], $this->eficiencia);
        $doJoao = $this->ultimo();
        // Pedido de antes desta versão, feito com a conta da Ana (sem origem gravada).
        $this->pedir($this->comercial, ['descricao' => 'Pedido antigo da Ana.'], null, $this->ana);
        $antigoDaAna = $this->ultimo();
        $antigoDaAna->origem()->delete();
        // Fora da lista: conta sem setor, e o que o Comercial pediu à Eficiência.
        $this->pedir($this->comercial, ['descricao' => 'Pedido do Bruno.'], null, $this->bruno);
        $this->pedir($this->eficiencia, ['origem_pessoa_id' => $this->carla->id, 'descricao' => 'Pedido da Carla.'], $this->comercial);
        $daCarla = $this->ultimo();

        $props = $this->feitos($this->eficiencia);
        $this->assertSame('todas', $props['aba']);
        $this->assertEqualsCanonicalizing([$daMaria->codigo, $doJoao->codigo, $antigoDaAna->codigo], collect($props['pedidos']['dados'])->pluck('codigo')->all());
        $this->assertSame(['Ana' => 'Ana', 'João' => 'João', 'Maria' => 'Maria'],
            collect($props['pedidos']['dados'])->pluck('quemPediu', 'quemPediu')->sortKeys()->all());
        $this->assertSame(3, array_sum($props['contagens']));
        $this->assertSame(['Ana' => 1, 'João' => 1, 'Maria' => 1], collect($props['pessoasDoFiltro'])->pluck('n', 'nome')->sortKeys()->all());

        // Só os da Maria; só os da Ana (pela conta, pedido de antes).
        $this->assertSame([$daMaria->codigo], collect($this->feitos($this->eficiencia, ['pessoa' => $this->maria->id])['pedidos']['dados'])->pluck('codigo')->all());
        $this->assertSame([$antigoDaAna->codigo], collect($this->feitos($this->eficiencia, ['pessoa' => $this->anaNoSetor->id])['pedidos']['dados'])->pluck('codigo')->all());
        // Pessoa de outro setor no filtro: ignorada.
        $props = $this->feitos($this->eficiencia, ['pessoa' => $this->carla->id]);
        $this->assertNull($props['pessoa']);
        $this->assertCount(3, $props['pedidos']['dados']);

        // O Comercial vê o que ele pediu.
        $this->assertSame([$daCarla->codigo], collect($this->feitos($this->comercial)['pedidos']['dados'])->pluck('codigo')->all());
    }

    public function test_feitos_pelo_setor_nao_mostra_quem_esta_fazendo_no_outro_setor(): void
    {
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->maria->id], $this->eficiencia);
        $pedido = $this->ultimo();
        $this->comoSetor($this->comercial);
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $pedido), ['pessoa_id' => $this->carla->id])->assertOk();
        Auth::guard('setor')->logout();

        $props = $this->feitos($this->eficiencia);
        $this->assertSame('em_andamento', $props['pedidos']['dados'][0]['status']);
        $this->assertStringNotContainsString('Carla', json_encode($props['pedidos']));
    }

    public function test_a_fila_filtra_por_pessoa_do_setor(): void
    {
        // Para a Eficiência: um que a Maria pegou, um pedido para o João, e um pedido para a Maria que o João pegou.
        $this->pedir($this->eficiencia, ['descricao' => 'Um.']);
        $maria = $this->ultimo();
        $this->pedir($this->eficiencia, ['descricao' => 'Dois.', 'pessoa_id' => $this->joao->id]);
        $paraJoao = $this->ultimo();
        $this->pedir($this->eficiencia, ['descricao' => 'Três.', 'pessoa_id' => $this->maria->id]);
        $paraMariaComJoao = $this->ultimo();
        $this->comoSetor($this->eficiencia);
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $maria), ['pessoa_id' => $this->maria->id])->assertOk();
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $paraMariaComJoao), ['pessoa_id' => $this->joao->id])->assertOk();
        Auth::guard('setor')->logout();

        $props = $this->fila($this->eficiencia);
        $this->assertNull($props['pessoa']);
        $this->assertCount(3, $props['solicitacoes']['dados']);
        $this->assertSame(['Ana' => 0, 'João' => 2, 'Maria' => 2], collect($props['pessoasDoFiltro'])->pluck('n', 'nome')->sortKeys()->all());

        $daMaria = collect($this->fila($this->eficiencia, ['pessoa' => $this->maria->id])['solicitacoes']['dados'])->pluck('codigo')->all();
        $this->assertEqualsCanonicalizing([$maria->codigo, $paraMariaComJoao->codigo], $daMaria);
        $doJoao = collect($this->fila($this->eficiencia, ['pessoa' => $this->joao->id])['solicitacoes']['dados'])->pluck('codigo')->all();
        $this->assertEqualsCanonicalizing([$paraJoao->codigo, $paraMariaComJoao->codigo], $doJoao);
        // As contagens do topo continuam as do setor inteiro.
        $this->assertSame(3, array_sum($this->fila($this->eficiencia, ['pessoa' => $this->maria->id])['contagens']));
    }

    public function test_quem_saiu_da_lista_aparece_no_filtro_so_com_pedido(): void
    {
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->joao->id], $this->eficiencia);
        $this->joao->update(['ativo' => false]);
        $this->maria->update(['ativo' => false]);

        $pessoas = collect($this->feitos($this->eficiencia)['pessoasDoFiltro']);
        $this->assertSame(['Ana', 'João'], $pessoas->pluck('nome')->sort()->values()->all());
        $this->assertFalse($pessoas->firstWhere('nome', 'João')['ativo']);
    }

    public function test_apagar_o_pedido_ou_a_pessoa_nao_trava_nada(): void
    {
        $this->pedir($this->comercial, ['origem_pessoa_id' => $this->maria->id, 'nome' => 'Maria S.'], $this->eficiencia);
        $pedido = $this->ultimo();

        // A pessoa apagada: fica só o setor, e a lista mostra o nome digitado.
        $this->maria->delete();
        $this->assertNull($pedido->origem()->first()->pessoa_id);
        $this->assertSame('Maria S.', $this->feitos($this->eficiencia)['pedidos']['dados'][0]['solicitante']);

        // O pedido apagado leva a origem junto.
        $pedido->apagar();
        $this->assertSame(0, SolicitacaoOrigem::count());
    }

    public function test_feitos_pelo_setor_pede_a_senha_do_setor(): void
    {
        $this->get(route('solicitacoes.setor.feitos'))->assertRedirect(route('solicitacoes.setor.entrar'));
    }
}
