<?php

namespace Tests\Feature;

use App\Events\NovidadeNoPedido;
use App\Events\SolicitacaoAtualizada;
use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Pedidos de 16/12/2026: quem pediu recebe o aviso (cartão, som e Windows) na
 * conta do sistema a cada mudança no pedido: alguém começou a fazer, passou
 * para outra pessoa, voltou para a fila, ficou pronto, foi recusado, foi
 * reaberto ou o administrador corrigiu. Quem fez e quem corrigiu nunca vão.
 */
class SolicitacoesNovidadesTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $setor;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private User $ana;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([NovidadeNoPedido::class, SolicitacaoAtualizada::class, SolicitacaoParaVoce::class]);

        $this->setor = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->maria = $this->setor->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->setor->pessoas()->create(['nome' => 'João']);
        $this->ana = User::factory()->create(['name' => 'Ana Compras', 'role' => User::ROLE_COMPRAS]);
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'role' => User::ROLE_COMPRAS]);
    }

    /** Pede com a conta aberta (ou sem conta) e sai da conta: o setor atende em outro computador. */
    private function pedir(?User $conta): Solicitacao
    {
        if ($conta) {
            $this->actingAs($conta);
        }
        $this->post(route('solicitacoes.publico.enviar', $this->setor->slug), [
            'nome' => 'Ana', 'descricao' => "Acertar o estoque\ndo café.",
        ])->assertRedirect()->assertSessionHasNoErrors();
        Auth::guard('web')->logout();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function noSetor(string $acao, Solicitacao $s, array $dados = [])
    {
        Auth::guard('setor')->login($this->setor);

        return $this->postJson(route("solicitacoes.setor.acoes.$acao", $s), $dados);
    }

    private function resolver(Solicitacao $s, ?string $resposta = 'Feito, conferi no ERP.'): void
    {
        $this->noSetor('assumir', $s, ['pessoa_id' => $this->maria->id])->assertOk();
        $this->noSetor('resolver', $s, ['resposta' => $resposta])->assertOk();
    }

    private function novidades(User $conta, ?int $depois = null)
    {
        Auth::guard('setor')->logout();
        $r = $this->actingAs($conta)->getJson(route('solicitacoes.novidades', $depois === null ? [] : ['depois' => $depois]))->assertOk();
        // A tela de quem pediu fica no computador dele: o setor atende em outro.
        Auth::guard('web')->logout();

        return $r;
    }

    public function test_cada_mudanca_do_setor_avisa_ao_vivo_a_conta_de_quem_pediu(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->assertSame($this->ana->id, $pedido->solicitante_user_id);

        $this->noSetor('assumir', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $this->noSetor('pessoa', $pedido, ['pessoa_id' => $this->joao->id])->assertOk();
        $this->noSetor('devolver', $pedido)->assertOk();
        $this->resolver($pedido);
        $this->noSetor('reabrir', $pedido)->assertOk();
        $this->noSetor('recusar', $pedido, ['resposta' => 'Não temos esse produto.'])->assertOk();

        // assumir, trocar, devolver, assumir, resolver, reabrir, recusar.
        Event::assertDispatchedTimes(NovidadeNoPedido::class, 7);
        Event::assertDispatched(NovidadeNoPedido::class, fn ($e) => $e->conta === $this->ana->id && $e->solicitacaoId === $pedido->id
            && $e->broadcastOn()[0]->name === 'private-usuario.' . $this->ana->id && $e->broadcastAs() === 'NovidadeNoPedido');
    }

    public function test_a_tela_recebe_a_mudanca_mais_recente_de_cada_pedido(): void
    {
        $pedido = $this->pedir($this->ana);

        // A tela acabou de abrir: só a marca de onde partir, e o pedido ainda esperando.
        $inicio = $this->novidades($this->ana)->assertJsonPath('esperando', true)->assertJsonPath('novidades', [])->json('ultimaId');
        $this->assertSame(0, $inicio);

        // Alguém começou a fazer: avisa, sem dizer quem.
        $this->noSetor('assumir', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $r = $this->novidades($this->ana, $inicio)->assertJsonCount(1, 'novidades')
            ->assertJsonPath('novidades.0.evento', 'assumida')
            ->assertJsonPath('novidades.0.status', Solicitacao::EM_ANDAMENTO)
            ->assertJsonPath('novidades.0.resposta', null);
        $this->assertStringNotContainsString('Maria', json_encode($r->json()));

        // Ficou pronto: a tela que não viu o "começou" recebe um cartão só, o mais recente.
        $this->noSetor('resolver', $pedido, ['resposta' => 'Feito, conferi no ERP.'])->assertOk();
        $r = $this->novidades($this->ana, $inicio)->assertJsonPath('esperando', false)->assertJsonCount(1, 'novidades');
        $this->assertSame([
            'evento'   => 'resolvida',
            'status'   => Solicitacao::RESOLVIDA,
            'codigo'   => $pedido->codigo,
            'setor'    => 'Eficiência Operacional',
            'tipo'     => $pedido->tipo,
            'resumo'   => 'Acertar o estoque do café.',
            'resposta' => 'Feito, conferi no ERP.',
            'mudou'    => null,
            'link'     => route('solicitacoes.publico.acompanhar', $pedido->codigo),
        ], collect($r->json('novidades.0'))->only(['evento', 'status', 'codigo', 'setor', 'tipo', 'resumo', 'resposta', 'mudou', 'link'])->all());
        $this->assertStringNotContainsString('Maria', json_encode($r->json()));

        // Já avisado: a marca anda e não vem de novo.
        $this->novidades($this->ana, $r->json('ultimaId'))->assertJsonPath('novidades', []);
        // Outra conta não vê o pedido da Ana.
        $this->novidades($this->bruno, 0)->assertJsonPath('novidades', [])->assertJsonPath('ultimaId', 0);
    }

    public function test_recusado_avisa_com_o_motivo(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->noSetor('recusar', $pedido, ['resposta' => 'Não temos esse produto.'])->assertOk();

        $this->novidades($this->ana, 0)->assertJsonCount(1, 'novidades')
            ->assertJsonPath('novidades.0.evento', 'recusada')
            ->assertJsonPath('novidades.0.status', Solicitacao::RECUSADA)
            ->assertJsonPath('novidades.0.resposta', 'Não temos esse produto.');
    }

    public function test_voltar_para_a_fila_trocar_de_pessoa_e_reabrir_tambem_avisam(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->noSetor('assumir', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $marca = $this->novidades($this->ana, 0)->json('ultimaId');

        $this->noSetor('pessoa', $pedido, ['pessoa_id' => $this->joao->id])->assertOk();
        $r = $this->novidades($this->ana, $marca)->assertJsonPath('novidades.0.evento', 'trocou');
        $this->assertStringNotContainsString('João', json_encode($r->json()));
        $marca = $r->json('ultimaId');

        $this->noSetor('devolver', $pedido)->assertOk();
        $marca = $this->novidades($this->ana, $marca)->assertJsonPath('novidades.0.evento', 'devolvida')
            ->assertJsonPath('novidades.0.status', Solicitacao::ABERTA)->json('ultimaId');

        $this->resolver($pedido);
        $this->noSetor('reabrir', $pedido)->assertOk();
        // Resolvido e reaberto desde a última vez: o cartão é o de agora (reaberto, sem a resposta antiga).
        $this->novidades($this->ana, $marca)->assertJsonCount(1, 'novidades')
            ->assertJsonPath('novidades.0.evento', 'reaberta')
            ->assertJsonPath('novidades.0.resposta', null)
            ->assertJsonPath('esperando', true);
    }

    public function test_correcao_do_administrador_avisa_sem_o_nome_de_quem_corrigiu(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
        $pedido = $this->pedir($this->ana);

        $this->actingAs($admin)->put(route('solicitacoes.todas.update', $pedido), [
            'tipo' => $pedido->tipo_id ?? 'outro', 'solicitante' => $pedido->solicitante_nome, 'descricao' => $pedido->descricao,
            'prioridade' => 'urgente', 'pessoa_id' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        Auth::guard('web')->logout();

        Event::assertDispatched(NovidadeNoPedido::class, fn ($e) => $e->conta === $this->ana->id);
        $r = $this->novidades($this->ana, 0)->assertJsonPath('novidades.0.evento', 'editada')->assertJsonPath('novidades.0.mudou', 'prioridade');
        $this->assertStringNotContainsString('Admin Chefe', json_encode($r->json()));
    }

    public function test_nao_avisa_pedido_sem_conta_nem_quem_mudou_com_a_propria_conta(): void
    {
        // Sem conta: quem pediu acompanha pela página do pedido.
        $this->resolver($this->pedir(null));

        // A Ana pediu ao próprio setor e atendeu com a conta dela aberta: não avisa a si mesma.
        $proprio = $this->pedir($this->ana);
        $this->actingAs($this->ana);
        $this->resolver($proprio);
        $this->actingAs($this->ana);
        $this->noSetor('reabrir', $proprio)->assertOk();

        Event::assertNotDispatched(NovidadeNoPedido::class);
    }

    public function test_quem_esta_na_lista_do_setor_nao_recebe_o_que_ele_mesmo_fez_no_proprio_pedido(): void
    {
        $anaNoSetor = $this->setor->pessoas()->create(['nome' => 'Ana']);
        SolicitacaoPessoaConta::create(['pessoa_id' => $anaNoSetor->id, 'user_id' => $this->ana->id]);
        $pedido = $this->pedir($this->ana);

        // Ela mesma começou a fazer (no computador do setor, sem a conta): não é novidade para ela.
        $this->noSetor('assumir', $pedido, ['pessoa_id' => $anaNoSetor->id])->assertOk();
        $this->novidades($this->ana, 0)->assertJsonPath('novidades', []);

        // A Maria passou a fazer: isso ela não sabia.
        $this->noSetor('pessoa', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $this->novidades($this->ana, 0)->assertJsonCount(1, 'novidades')->assertJsonPath('novidades.0.evento', 'trocou');
    }

    public function test_o_que_mudou_ha_mais_de_tres_dias_nao_avisa(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->resolver($pedido);
        $pedido->eventos()->where('tipo', '!=', 'criada')->update(['created_at' => now()->subDays(4)]);

        $this->novidades($this->ana, 0)->assertJsonPath('novidades', []);
    }

    public function test_o_endereco_antigo_continua_trazendo_so_os_prontos(): void
    {
        // Tela aberta antes desta versão: só conhece o "pedido pronto".
        $pronto = $this->pedir($this->ana);
        $this->resolver($pronto);
        $fazendo = $this->pedir($this->ana);
        $this->noSetor('assumir', $fazendo, ['pessoa_id' => $this->maria->id])->assertOk();

        Auth::guard('setor')->logout();
        $r = $this->actingAs($this->ana)->getJson(route('solicitacoes.prontas', ['depois' => 0]))->assertOk()
            ->assertJsonPath('esperando', true)
            ->assertJsonCount(1, 'prontas')
            ->assertJsonPath('prontas.0.codigo', $pronto->codigo)
            ->assertJsonPath('prontas.0.resposta', 'Feito, conferi no ERP.');
        $this->assertGreaterThan(0, $r->json('ultimaId'));
    }

    public function test_sem_login_nao_entra(): void
    {
        $this->getJson(route('solicitacoes.novidades'))->assertUnauthorized();
        $this->getJson(route('solicitacoes.prontas'))->assertUnauthorized();
    }
}
