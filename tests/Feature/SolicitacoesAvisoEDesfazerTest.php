<?php

namespace Tests\Feature;

use App\Events\SolicitacaoAtualizada;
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
 * Pedidos de 14/12/2026:
 *   • defeito: pedido para uma pessoa avisava todo computador logado no setor;
 *   • quem pediu desfaz o pedido enquanto ninguém do setor começou a fazer;
 *   • Acerto de estoque (tipo do ERP) é sempre urgente, sem perguntar.
 */
class SolicitacoesAvisoEDesfazerTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private User $contaMaria;
    private User $contaJoao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $this->contaMaria = User::factory()->create(['name' => 'Maria Souza', 'role' => User::ROLE_COMPRAS]);
        $this->contaJoao = User::factory()->create(['name' => 'João Alves', 'role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->maria->id, 'user_id' => $this->contaMaria->id]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->joao->id, 'user_id' => $this->contaJoao->id]);
    }

    private function pedir(array $dados = [], ?SolicitacaoSetor $setor = null): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', ($setor ?? $this->eficiencia)->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café.',
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function comoSetor(SolicitacaoSetor $setor): static
    {
        Auth::guard('setor')->login($setor);

        return $this;
    }

    /** @return list<int> os pedidos que este navegador anuncia */
    private function anunciados(): array
    {
        return array_column($this->getJson(route('solicitacoes.setor.avisos', ['depois' => 0]))->assertOk()->json('novas'), 'id');
    }

    // ─── O aviso do setor ────────────────────────────────────────────────────

    public function test_pedido_para_uma_pessoa_so_avisa_quem_e_ela(): void
    {
        $paraMaria = $this->pedir(['pessoa_id' => $this->maria->id]);
        $paraQualquer = $this->pedir();

        // Só com a senha do setor (computador dividido): avisa só o pedido para qualquer pessoa.
        $this->comoSetor($this->eficiencia);
        $this->assertSame([$paraQualquer->id], $this->anunciados());
        // A lista recarrega pelos dois: o mais novo continua contando.
        $this->getJson(route('solicitacoes.setor.avisos', ['depois' => 0]))->assertJsonPath('ultimaId', $paraQualquer->id)->assertJsonPath('abertas', 2);

        // Com a conta da Maria aberta junto: os dois, o dela marcado.
        $this->actingAs($this->contaMaria);
        $this->assertSame([$paraMaria->id, $paraQualquer->id], $this->anunciados());
        $this->getJson(route('solicitacoes.setor.avisos', ['depois' => 0]))
            ->assertJsonPath('novas.0.paraVoce', true)->assertJsonPath('novas.0.paraQuem', 'Maria')
            ->assertJsonPath('novas.1.paraVoce', false);

        // Com a conta do João: não recebe o da Maria.
        $this->actingAs($this->contaJoao);
        $this->assertSame([$paraQualquer->id], $this->anunciados());

        // Conta de outro setor junto com este: como o computador dividido.
        $pedro = $this->comercial->pessoas()->create(['nome' => 'Pedro']);
        $contaPedro = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $pedro->id, 'user_id' => $contaPedro->id]);
        $this->actingAs($contaPedro);
        $this->assertSame([$paraQualquer->id], $this->anunciados());

        // Pela conta (sem a senha do setor) a regra já era essa: só a escolhida.
        Auth::guard('setor')->logout();
        $this->actingAs($this->contaJoao)->getJson(route('solicitacoes.avisos', ['depois' => 0]))->assertOk()->assertJsonCount(1, 'novas')
            ->assertJsonPath('novas.0.id', $paraQualquer->id);
        $this->actingAs($this->contaMaria)->getJson(route('solicitacoes.avisos', ['depois' => 0]))->assertJsonCount(2, 'novas');
    }

    // ─── Desfazer o pedido ───────────────────────────────────────────────────

    public function test_quem_pediu_desfaz_enquanto_ninguem_pegou(): void
    {
        Event::fake([SolicitacaoAtualizada::class]);
        $s = $this->pedir(['pessoa_id' => $this->maria->id, 'prioridade' => 'alta']);

        $this->post(route('solicitacoes.publico.desfazer', strtolower(Solicitacao::codigoLegivel($s->codigo))))
            ->assertRedirect(route('solicitacoes.publico.formulario', $this->eficiencia->slug))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'desfeito'));

        $this->assertDatabaseMissing('solicitacoes', ['id' => $s->id]);
        $this->assertDatabaseMissing('solicitacao_detalhes', ['solicitacao_id' => $s->id]);
        $this->assertDatabaseMissing('solicitacao_eventos', ['solicitacao_id' => $s->id]);
        // A fila do setor fica sabendo na hora.
        Event::assertDispatched(SolicitacaoAtualizada::class, fn ($e) => $e->evento === 'desfeita' && $e->solicitacaoId === $s->id);
        // O que ele era não se perde: fica no log, não aparece mais em lugar nenhum.
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))->assertNotFound();
        $this->post(route('solicitacoes.publico.desfazer', $s->codigo))->assertNotFound();
        $this->post(route('solicitacoes.publico.desfazer', 'ZZZZ-ZZZZ'))->assertNotFound();
        // Nada mais foi apagado.
        $this->assertSame(2, $this->eficiencia->pessoas()->count());
    }

    public function test_depois_que_alguem_pegou_nao_desfaz(): void
    {
        $s = $this->pedir();
        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertOk();

        $this->post(route('solicitacoes.publico.desfazer', $s->codigo))
            ->assertSessionHasErrors(['desfazer' => 'Alguém do setor já começou a fazer este pedido: não dá mais para desfazer. Se precisar, fale com o setor.']);
        $this->assertSame(Solicitacao::EM_ANDAMENTO, $s->fresh()->status);

        // Devolvido para a fila, ninguém está fazendo: volta a poder desfazer.
        $this->postJson(route('solicitacoes.setor.acoes.devolver', $s))->assertOk();
        $this->post(route('solicitacoes.publico.desfazer', $s->codigo))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($s->fresh());

        // Resolvido ou recusado: não.
        $outro = $this->pedir();
        $this->postJson(route('solicitacoes.setor.acoes.recusar', $outro), ['resposta' => 'Não é com a gente.'])->assertOk();
        $this->post(route('solicitacoes.publico.desfazer', $outro->codigo))->assertSessionHasErrors('desfazer');
        $this->assertNotNull($outro->fresh());
    }

    public function test_feitos_por_mim_desfaz_e_continua_na_lista(): void
    {
        $conta = User::factory()->create(['role' => User::ROLE_SOLICITANTE]);
        $this->actingAs($conta);
        $s = $this->pedir();
        $this->assertSame($conta->id, (int) $s->solicitante_user_id);

        $this->from(route('solicitacoes.index'))
            ->post(route('solicitacoes.publico.desfazer', $s->codigo), ['voltar' => 'lista'])
            ->assertRedirect(route('solicitacoes.index'))->assertSessionHas('sucesso');
        $this->assertNull($s->fresh());
    }

    public function test_o_setor_que_tenta_pegar_um_pedido_desfeito_fica_sabendo(): void
    {
        $s = $this->pedir();
        $this->post(route('solicitacoes.publico.desfazer', $s->codigo))->assertRedirect();

        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.assumir', $s->id), ['pessoa_id' => $this->maria->id])->assertNotFound();
    }

    // ─── Acerto de estoque é sempre urgente ──────────────────────────────────

    public function test_acerto_de_estoque_e_sempre_urgente(): void
    {
        $acerto = $this->eficiencia->tipos()->create(['nome' => 'Acerto de estoque']);
        $acerto->usarFormatoDoErp(true);
        $etiqueta = $this->eficiencia->tipos()->create(['nome' => 'Etiqueta']);

        // Mesmo mandando outra prioridade (tela antiga), ou nenhuma: urgente.
        $this->assertSame('urgente', $this->pedir(['tipo' => $acerto->id, 'descricao' => '123;4', 'prioridade' => 'baixa'])->prioridade());
        $this->assertSame('urgente', $this->pedir(['tipo' => $acerto->id, 'descricao' => '123;4'])->prioridade());

        // Os outros tipos continuam com a escolha de quem pede.
        $this->assertSame('baixa', $this->pedir(['tipo' => $etiqueta->id, 'prioridade' => 'baixa'])->prioridade());
        $comum = $this->pedir(['tipo' => 'outro']);
        $this->assertSame('normal', $comum->prioridade());

        // Na correção do administrador: virou Acerto de estoque, virou urgente.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->put(route('solicitacoes.todas.update', $comum), [
            'tipo' => $acerto->id, 'solicitante' => 'Carlos Comprador', 'descricao' => '789;2', 'prioridade' => 'baixa', 'pessoa_id' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('urgente', $comum->fresh()->prioridade());
        $this->assertSame('00000000000789;0000002.000', $comum->fresh()->descricao);
    }
}
