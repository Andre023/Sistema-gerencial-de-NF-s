<?php

namespace Tests\Feature;

use App\Events\SolicitacaoAtualizada;
use App\Events\SolicitacaoParaVoce;
use App\Events\SolicitacaoPronta;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Pedido de 16/12/2026: quando o setor marca o pedido como resolvido ("pronto"),
 * quem pediu recebe o aviso (cartão verde, som e Windows) na conta do sistema.
 */
class SolicitacoesProntoTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $setor;
    private SolicitacaoPessoa $maria;
    private User $ana;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([SolicitacaoPronta::class, SolicitacaoAtualizada::class, SolicitacaoParaVoce::class]);

        $this->setor = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->maria = $this->setor->pessoas()->create(['nome' => 'Maria']);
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

    private function prontas(User $conta, ?int $depois = null)
    {
        Auth::guard('setor')->logout();
        $r = $this->actingAs($conta)->getJson(route('solicitacoes.prontas', $depois === null ? [] : ['depois' => $depois]))->assertOk();
        // A tela de quem pediu fica no computador dele: o setor resolve em outro.
        Auth::guard('web')->logout();

        return $r;
    }

    public function test_resolver_avisa_ao_vivo_a_conta_de_quem_pediu(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->assertSame($this->ana->id, $pedido->solicitante_user_id);

        $this->resolver($pedido);

        Event::assertDispatched(SolicitacaoPronta::class, fn ($e) => $e->conta === $this->ana->id && $e->solicitacaoId === $pedido->id
            && $e->broadcastOn()[0]->name === 'private-usuario.' . $this->ana->id);
        Event::assertDispatchedTimes(SolicitacaoPronta::class, 1);
    }

    public function test_a_tela_de_quem_pediu_recebe_o_pedido_pronto(): void
    {
        $pedido = $this->pedir($this->ana);

        // A tela acabou de abrir: só a marca de onde partir, e o pedido ainda esperando.
        $inicio = $this->prontas($this->ana)->assertJsonPath('esperando', true)->assertJsonPath('prontas', [])->json('ultimaId');
        $this->assertSame(0, $inicio);

        $this->resolver($pedido);

        $r = $this->prontas($this->ana, $inicio)->assertJsonPath('esperando', false)->assertJsonCount(1, 'prontas');
        $this->assertSame([
            'codigo'   => $pedido->codigo,
            'setor'    => 'Eficiência Operacional',
            'tipo'     => $pedido->tipo,
            'resumo'   => 'Acertar o estoque do café.',
            'resposta' => 'Feito, conferi no ERP.',
            'link'     => route('solicitacoes.publico.acompanhar', $pedido->codigo),
        ], collect($r->json('prontas.0'))->only(['codigo', 'setor', 'tipo', 'resumo', 'resposta', 'link'])->all());
        // Quem fez (Maria) nunca vai para quem pediu.
        $this->assertStringNotContainsString('Maria', json_encode($r->json()));

        // Já avisado: a marca anda e não vem de novo.
        $this->prontas($this->ana, $r->json('ultimaId'))->assertJsonPath('prontas', []);
        // Outra conta não vê o pedido da Ana.
        $this->prontas($this->bruno, 0)->assertJsonPath('prontas', [])->assertJsonPath('ultimaId', 0);
    }

    public function test_reaberto_nao_avisa_e_resolvido_de_novo_avisa_de_novo(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->resolver($pedido);
        $primeiro = $this->prontas($this->ana, 0)->json('ultimaId');

        $this->noSetor('reabrir', $pedido)->assertOk();
        $this->prontas($this->ana, 0)->assertJsonPath('prontas', [])->assertJsonPath('esperando', true);

        $this->resolver($pedido, null);
        $r = $this->prontas($this->ana, $primeiro)->assertJsonCount(1, 'prontas')->assertJsonPath('prontas.0.resposta', null);
        $this->assertGreaterThan($primeiro, $r->json('ultimaId'));
        Event::assertDispatchedTimes(SolicitacaoPronta::class, 2);
    }

    public function test_nao_avisa_pedido_sem_conta_recusado_nem_quem_resolveu_com_a_propria_conta(): void
    {
        // Sem conta: quem pediu acompanha pela página do pedido.
        $this->resolver($this->pedir(null));

        // Recusado não é "pronto".
        $recusado = $this->pedir($this->ana);
        $this->noSetor('recusar', $recusado, ['resposta' => 'Não temos esse produto.'])->assertOk();

        // A Ana pediu ao próprio setor e resolveu com a conta dela aberta: não avisa a si mesma.
        $proprio = $this->pedir($this->ana);
        $this->actingAs($this->ana);
        $this->resolver($proprio);

        Event::assertNotDispatched(SolicitacaoPronta::class);
    }

    public function test_o_que_ficou_pronto_ha_mais_de_tres_dias_nao_avisa(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->resolver($pedido);
        $pedido->eventos()->where('tipo', 'resolvida')->update(['created_at' => now()->subDays(4)]);

        $this->prontas($this->ana, 0)->assertJsonPath('prontas', []);
    }

    public function test_sem_login_nao_entra(): void
    {
        $this->getJson(route('solicitacoes.prontas'))->assertUnauthorized();
    }
}
