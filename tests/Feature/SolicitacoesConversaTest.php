<?php

namespace Tests\Feature;

use App\Events\NovidadeNoPedido;
use App\Events\SolicitacaoAtualizada;
use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoComentario;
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
 * Pedido de 16/12/2026: comentários nas solicitações, para quem pediu, o setor
 * e o administrador conversarem e resolverem pelo próprio pedido. Dá para
 * comentar sempre (até resolvido ou recusado), e cada comentário avisa o lado
 * de lá: o setor (a fila e quem está fazendo) ou quem pediu.
 */
class SolicitacoesConversaTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private SolicitacaoPessoa $carla;
    private User $ana;
    private User $contaDaMaria;
    private User $contaDoJoao;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([NovidadeNoPedido::class, SolicitacaoAtualizada::class, SolicitacaoParaVoce::class]);

        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $this->carla = $this->comercial->pessoas()->create(['nome' => 'Carla']);
        $this->ana = User::factory()->create(['name' => 'Ana Compras', 'role' => User::ROLE_COMPRAS]);
        $this->contaDaMaria = User::factory()->create(['name' => 'Maria Souza', 'role' => User::ROLE_COMPRAS]);
        $this->contaDoJoao = User::factory()->create(['name' => 'João Lima', 'role' => User::ROLE_COMPRAS]);
        $this->admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->maria->id, 'user_id' => $this->contaDaMaria->id]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->joao->id, 'user_id' => $this->contaDoJoao->id]);
    }

    private function sairDeTudo(): void
    {
        Auth::guard('setor')->logout();
        Auth::guard('web')->logout();
        $this->flushSession();
    }

    /** Entra com a senha do setor, com a sessão limpa (a marca de outro setor derrubaria o login). */
    private function comoSetor(SolicitacaoSetor $setor): void
    {
        $this->sairDeTudo();
        Auth::guard('setor')->login($setor);
    }

    /** Pede ao Eficiência com a conta (ou sem nada) e sai: o setor atende em outro computador. */
    private function pedir(?User $conta = null, array $dados = []): Solicitacao
    {
        $this->sairDeTudo();
        if ($conta) {
            $this->actingAs($conta);
        }
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), array_merge([
            'nome' => 'Ana', 'descricao' => 'Acertar o estoque do café.',
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();
        $this->sairDeTudo();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function noSetor(string $acao, Solicitacao $s, array $dados = [])
    {
        $this->comoSetor($this->eficiencia);

        return $this->postJson(route("solicitacoes.setor.acoes.$acao", $s), $dados);
    }

    /** O setor comenta, na fila, dizendo quem está escrevendo. */
    private function setorComenta(Solicitacao $s, string $texto, ?SolicitacaoPessoa $quem = null)
    {
        $this->comoSetor($this->eficiencia);

        return $this->postJson(route('solicitacoes.setor.comentar', $s), ['texto' => $texto, 'pessoa_id' => ($quem ?? $this->maria)->id]);
    }

    /** Quem pediu comenta pela página do pedido (sem conta: com o nome). */
    private function quemPediuComenta(Solicitacao $s, string $texto, ?User $conta = null, string $nome = 'Ana')
    {
        $this->sairDeTudo();
        if ($conta) {
            $this->actingAs($conta);
        }

        return $this->postJson(route('solicitacoes.publico.comentar', $s->codigo), ['texto' => $texto, 'nome' => $nome]);
    }

    public function test_quem_pediu_sem_conta_comenta_pelo_link_dizendo_o_nome(): void
    {
        $pedido = $this->pedir();

        $this->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertOk()
            ->assertJsonPath('comentarios', [])
            ->assertJsonPath('voz.pode', true)
            ->assertJsonPath('voz.lado', 'quem_pediu')
            ->assertJsonPath('voz.pergunta', 'nome')
            ->assertJsonPath('voz.nome', 'Ana');

        $this->postJson(route('solicitacoes.publico.comentar', $pedido->codigo), ['texto' => 'É a loja 2.'])
            ->assertStatus(422)->assertJsonValidationErrors('nome');
        $this->quemPediuComenta($pedido, '   ', null)->assertStatus(422)->assertJsonValidationErrors('texto');
        $this->quemPediuComenta($pedido, str_repeat('a', 1001))->assertStatus(422)->assertJsonValidationErrors('texto');

        $this->quemPediuComenta($pedido, "É a loja 2.\nObrigada!", null, '  Ana   Paula ')->assertOk()
            ->assertJsonCount(1, 'comentarios')
            ->assertJsonPath('comentarios.0.lado', 'quem_pediu')
            ->assertJsonPath('comentarios.0.nome', 'Ana Paula')
            ->assertJsonPath('comentarios.0.detalhe', 'quem pediu')
            ->assertJsonPath('comentarios.0.texto', "É a loja 2.\nObrigada!");

        // O comentário de quem pediu não entra no histórico (não há o que avisar a quem pediu)…
        $this->assertSame(0, $pedido->eventos()->where('tipo', 'comentario')->count());
        Event::assertNotDispatched(NovidadeNoPedido::class);
        // …e a fila do setor aberta recarrega.
        Event::assertDispatched(SolicitacaoAtualizada::class, fn ($e) => $e->evento === 'comentario' && $e->solicitacaoId === $pedido->id);
    }

    public function test_o_setor_comenta_dizendo_quem_escreve_e_quem_pediu_ve_so_o_nome_do_setor(): void
    {
        $pedido = $this->pedir($this->ana);

        $this->comoSetor($this->eficiencia);
        $this->getJson(route('solicitacoes.setor.conversa', $pedido))->assertOk()
            ->assertJsonPath('voz.lado', 'setor')
            ->assertJsonPath('voz.pergunta', 'pessoa')
            ->assertJsonPath('voz.setor', 'Eficiência Operacional')
            ->assertJsonCount(2, 'voz.pessoas');
        $this->postJson(route('solicitacoes.setor.comentar', $pedido), ['texto' => 'Qual loja?'])
            ->assertStatus(422)->assertJsonValidationErrors('pessoa_id');
        $this->postJson(route('solicitacoes.setor.comentar', $pedido), ['texto' => 'Qual loja?', 'pessoa_id' => $this->carla->id])
            ->assertStatus(422)->assertJsonValidationErrors('pessoa_id');

        $this->setorComenta($pedido, 'Qual loja?')->assertOk()
            ->assertJsonPath('comentarios.0.nome', 'Maria')
            ->assertJsonPath('comentarios.0.detalhe', 'Eficiência Operacional');

        $comentario = SolicitacaoComentario::firstOrFail();
        $this->assertSame([SolicitacaoComentario::SETOR, 'Maria', $this->maria->id], [$comentario->lado, $comentario->nome, $comentario->pessoa_id]);

        // Quem pediu vê o nome do setor, nunca o de quem escreveu.
        $this->sairDeTudo();
        $r = $this->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertOk()
            ->assertJsonPath('comentarios.0.nome', 'Eficiência Operacional')
            ->assertJsonPath('comentarios.0.detalhe', null);
        $this->assertStringNotContainsString('Maria', json_encode($r->json('comentarios')));

        // O comentário do setor deixa a linha no histórico (o aviso de quem pediu), que a fila não repete.
        $this->assertSame(1, $pedido->eventos()->where('tipo', 'comentario')->where('pessoa_id', $this->maria->id)->count());
        $this->comoSetor($this->eficiencia);
        $this->get(route('solicitacoes.setor.painel', ['aba' => 'todas']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('solicitacoes.dados.0.eventos', fn ($eventos) => collect($eventos)->pluck('tipo')->all() === ['criada'])
                ->where('solicitacoes.dados.0.conversa', ['total' => 1, 'ultimoLado' => 'setor']));
    }

    public function test_quem_pediu_com_conta_recebe_o_aviso_do_comentario_do_setor(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->actingAs($this->ana);
        $inicio = $this->getJson(route('solicitacoes.novidades'))->assertOk()->json('ultimaId');

        $this->setorComenta($pedido, 'Qual loja? Não veio no pedido.')->assertOk();
        Event::assertDispatched(NovidadeNoPedido::class, fn ($e) => $e->conta === $this->ana->id && $e->solicitacaoId === $pedido->id);

        $this->sairDeTudo();
        $r = $this->actingAs($this->ana)->getJson(route('solicitacoes.novidades', ['depois' => $inicio]))->assertOk()
            ->assertJsonCount(1, 'novidades')
            ->assertJsonPath('novidades.0.evento', 'comentario')
            ->assertJsonPath('novidades.0.comentario.nome', 'Eficiência Operacional')
            ->assertJsonPath('novidades.0.comentario.texto', 'Qual loja? Não veio no pedido.')
            ->assertJsonPath('novidades.0.link', route('solicitacoes.publico.acompanhar', ['codigo' => $pedido->codigo, 'comentar' => 1]));
        $this->assertStringNotContainsString('Maria', json_encode($r->json()));

        // A resposta de quem pediu não avisa a ela mesma.
        $this->quemPediuComenta($pedido, 'Loja 2.', $this->ana)->assertOk()->assertJsonPath('voz.pergunta', null)
            ->assertJsonPath('comentarios.1.nome', 'Ana Compras');
        Event::assertDispatchedTimes(NovidadeNoPedido::class, 1);
    }

    public function test_os_computadores_do_setor_recebem_o_aviso_do_comentario_de_quem_pediu(): void
    {
        $pedido = $this->pedir();

        $this->comoSetor($this->eficiencia);
        $marca = $this->getJson(route('solicitacoes.setor.avisos'))->assertOk()->assertJsonPath('comentarios', [])->json('ultimoComentario');

        $this->quemPediuComenta($pedido, 'Esqueci: é a loja 2.')->assertOk();
        $this->setorComenta($pedido, 'Anotado.')->assertOk();

        // Só o de quem pediu: o do próprio setor não avisa o setor.
        $this->comoSetor($this->eficiencia);
        $this->getJson(route('solicitacoes.setor.avisos', ['comentarioDepois' => $marca]))->assertOk()
            ->assertJsonCount(1, 'comentarios')
            ->assertJsonPath('comentarios.0.id', $pedido->id)
            ->assertJsonPath('comentarios.0.codigo', $pedido->codigo)
            ->assertJsonPath('comentarios.0.comentario.nome', 'Ana')
            ->assertJsonPath('comentarios.0.comentario.detalhe', 'quem pediu')
            ->assertJsonPath('comentarios.0.comentario.texto', 'Esqueci: é a loja 2.');

        // Outro setor não fica sabendo.
        $this->comoSetor($this->comercial);
        $this->getJson(route('solicitacoes.setor.avisos', ['comentarioDepois' => 0]))->assertOk()->assertJsonPath('comentarios', []);
    }

    public function test_a_conta_de_quem_esta_fazendo_recebe_o_aviso_e_os_outros_nao(): void
    {
        $pedido = $this->pedir();

        // Ninguém pegou nem foi escolhido: todos do setor.
        $this->quemPediuComenta($pedido, 'Alguém viu?')->assertOk();
        Event::assertDispatched(SolicitacaoParaVoce::class, fn ($e) => $e->solicitacaoId === $pedido->id
            && collect($e->contas)->sort()->values()->all() === collect([$this->contaDaMaria->id, $this->contaDoJoao->id])->sort()->values()->all());

        // A Maria pegou: só a conta dela.
        $this->noSetor('assumir', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $this->sairDeTudo();
        $marcaDoJoao = $this->actingAs($this->contaDoJoao)->getJson(route('solicitacoes.avisos'))->assertOk()->json('ultimoComentario');
        $marcaDaMaria = $this->actingAs($this->contaDaMaria)->getJson(route('solicitacoes.avisos'))->assertOk()->json('ultimoComentario');
        Event::fake([NovidadeNoPedido::class, SolicitacaoAtualizada::class, SolicitacaoParaVoce::class]);

        $this->quemPediuComenta($pedido, 'Precisa até sexta.')->assertOk();
        Event::assertDispatched(SolicitacaoParaVoce::class, fn ($e) => $e->contas === [$this->contaDaMaria->id]);

        $this->sairDeTudo();
        $this->actingAs($this->contaDaMaria)->getJson(route('solicitacoes.avisos', ['comentarioDepois' => $marcaDaMaria]))->assertOk()
            ->assertJsonCount(1, 'comentarios')->assertJsonPath('comentarios.0.comentario.texto', 'Precisa até sexta.');
        $this->sairDeTudo();
        $this->actingAs($this->contaDoJoao)->getJson(route('solicitacoes.avisos', ['comentarioDepois' => $marcaDoJoao]))->assertOk()
            ->assertJsonPath('comentarios', []);
    }

    public function test_quem_pediu_escolheu_uma_pessoa_e_ninguem_pegou_avisa_a_escolhida(): void
    {
        $pedido = $this->pedir(null, ['pessoa_id' => $this->joao->id]);

        $this->quemPediuComenta($pedido, 'João, é urgente.')->assertOk();
        Event::assertDispatched(SolicitacaoParaVoce::class, fn ($e) => $e->contas === [$this->contaDoJoao->id]);
    }

    public function test_a_conta_de_quem_esta_no_setor_comenta_como_o_setor(): void
    {
        $pedido = $this->pedir($this->ana);

        $this->actingAs($this->contaDaMaria);
        $this->getJson(route('solicitacoes.conversa', $pedido))->assertOk()
            ->assertJsonPath('voz.lado', 'setor')->assertJsonPath('voz.pergunta', null)->assertJsonPath('voz.nome', 'Maria');
        $this->postJson(route('solicitacoes.comentar', $pedido), ['texto' => 'Vou ver isso hoje.'])->assertOk()
            ->assertJsonPath('comentarios.0.nome', 'Maria')->assertJsonPath('comentarios.0.lado', 'setor');
        $this->assertSame($this->maria->id, SolicitacaoComentario::firstOrFail()->pessoa_id);
        Event::assertDispatched(NovidadeNoPedido::class, fn ($e) => $e->conta === $this->ana->id);

        // Quem não está no setor do pedido não entra por aqui.
        $this->sairDeTudo();
        $this->actingAs($this->ana)->postJson(route('solicitacoes.comentar', $pedido), ['texto' => 'Oi'])->assertNotFound();
        $outro = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->carla->id, 'user_id' => $outro->id]);
        $this->sairDeTudo();
        $this->actingAs($outro)->getJson(route('solicitacoes.conversa', $pedido))->assertNotFound();
    }

    public function test_quem_e_do_setor_que_atende_so_le_na_pagina_do_pedido(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->quemPediuComenta($pedido, 'Oi, setor.', $this->ana)->assertOk();

        $this->sairDeTudo();
        $this->actingAs($this->contaDaMaria)->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertOk()
            ->assertJsonCount(1, 'comentarios')
            ->assertJsonPath('voz.pode', false)
            ->assertJsonPath('voz.link', route('solicitacoes.index', ['ver' => 'fila', 'aba' => 'todas', 'busca' => $pedido->codigo, 'abrir' => $pedido->codigo]));
        $this->postJson(route('solicitacoes.publico.comentar', $pedido->codigo), ['texto' => 'Respondendo como quem pediu?'])->assertForbidden();

        $this->comoSetor($this->eficiencia);
        $this->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertOk()
            ->assertJsonPath('voz.pode', false)
            ->assertJsonPath('voz.link', route('solicitacoes.setor.painel', ['aba' => 'todas', 'busca' => $pedido->codigo, 'abrir' => $pedido->codigo]));

        $this->assertSame(1, SolicitacaoComentario::count());
    }

    public function test_o_computador_do_setor_que_pediu_comenta_como_quem_pediu_dizendo_quem_escreve(): void
    {
        // A Carla pediu no computador do Comercial.
        $this->comoSetor($this->comercial);
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carla', 'descricao' => 'Rever o preço do arroz.', 'origem_pessoa_id' => $this->carla->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $pedido = Solicitacao::latest('id')->firstOrFail();

        $this->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertOk()
            ->assertJsonPath('voz.pode', true)->assertJsonPath('voz.lado', 'quem_pediu')
            ->assertJsonPath('voz.pergunta', 'pessoa')->assertJsonPath('voz.pessoas.0.nome', 'Carla');
        $this->postJson(route('solicitacoes.publico.comentar', $pedido->codigo), ['texto' => 'Alguma novidade?'])
            ->assertStatus(422)->assertJsonValidationErrors('pessoa_id');
        // Pessoa de outro setor não vale.
        $this->postJson(route('solicitacoes.publico.comentar', $pedido->codigo), ['texto' => 'Alguma novidade?', 'pessoa_id' => $this->maria->id])
            ->assertStatus(422)->assertJsonValidationErrors('pessoa_id');
        $this->postJson(route('solicitacoes.publico.comentar', $pedido->codigo), ['texto' => 'Alguma novidade?', 'pessoa_id' => $this->carla->id])
            ->assertOk()->assertJsonPath('comentarios.0.nome', 'Carla')->assertJsonPath('comentarios.0.lado', 'quem_pediu');

        $this->assertSame($this->carla->id, SolicitacaoComentario::firstOrFail()->pessoa_id);
    }

    public function test_o_administrador_comenta_e_os_dois_lados_ficam_sabendo(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->comoSetor($this->eficiencia);
        $marca = $this->getJson(route('solicitacoes.setor.avisos'))->json('ultimoComentario');

        $this->sairDeTudo();
        $this->actingAs($this->ana)->postJson(route('solicitacoes.todas.comentar', $pedido), ['texto' => 'Oi'])->assertForbidden();
        $this->sairDeTudo();
        $this->actingAs($this->admin)->postJson(route('solicitacoes.todas.comentar', $pedido), ['texto' => 'Setor, prioridade para este.'])
            ->assertOk()->assertJsonPath('comentarios.0.nome', 'Admin Chefe')->assertJsonPath('comentarios.0.detalhe', 'administrador');

        // Quem pediu: avisada, vendo "Administrador do sistema".
        Event::assertDispatched(NovidadeNoPedido::class, fn ($e) => $e->conta === $this->ana->id);
        $this->sairDeTudo();
        $this->getJson(route('solicitacoes.publico.conversa', $pedido->codigo))->assertJsonPath('comentarios.0.nome', 'Administrador do sistema');
        // O setor: o aviso na fila e nas contas (ninguém pegou: todos).
        $this->comoSetor($this->eficiencia);
        $this->getJson(route('solicitacoes.setor.avisos', ['comentarioDepois' => $marca]))
            ->assertJsonCount(1, 'comentarios')->assertJsonPath('comentarios.0.comentario.nome', 'Admin Chefe');
        Event::assertDispatched(SolicitacaoParaVoce::class, fn ($e) => count($e->contas) === 2);
    }

    public function test_da_para_comentar_depois_de_resolvido_e_o_comentario_nao_muda_a_situacao(): void
    {
        $pedido = $this->pedir();
        $this->noSetor('assumir', $pedido, ['pessoa_id' => $this->maria->id])->assertOk();
        $this->noSetor('resolver', $pedido, ['resposta' => 'Feito.'])->assertOk();

        $this->quemPediuComenta($pedido, 'Chegou só metade.')->assertOk();
        $this->setorComenta($pedido, 'Vou reabrir e ver.')->assertOk();

        $this->assertSame(Solicitacao::RESOLVIDA, $pedido->fresh()->status);
        $this->assertSame(2, $pedido->comentarios()->count());
    }

    public function test_a_fila_de_um_setor_nao_comenta_no_pedido_de_outro(): void
    {
        $pedido = $this->pedir();

        $this->comoSetor($this->comercial);
        $this->getJson(route('solicitacoes.setor.conversa', $pedido))->assertNotFound();
        $this->postJson(route('solicitacoes.setor.comentar', $pedido), ['texto' => 'Oi', 'pessoa_id' => $this->carla->id])->assertNotFound();
        // Sem o login do setor, nem entra.
        $this->sairDeTudo();
        $this->postJson(route('solicitacoes.setor.comentar', $pedido), ['texto' => 'Oi'])->assertUnauthorized();
        $this->assertSame(0, SolicitacaoComentario::count());
    }

    public function test_setor_sem_lista_de_pessoas_comenta_com_o_nome_do_setor(): void
    {
        $outro = SolicitacaoSetor::create(['nome' => 'Fiscal', 'slug' => 'fiscal', 'password' => 'senha-fiscal']);
        $this->sairDeTudo();
        $this->post(route('solicitacoes.publico.enviar', $outro->slug), ['nome' => 'Ana', 'descricao' => 'Ver a nota.'])->assertRedirect();
        $pedido = Solicitacao::latest('id')->firstOrFail();

        $this->comoSetor($outro);
        $this->postJson(route('solicitacoes.setor.comentar', $pedido), ['texto' => 'Qual nota?'])->assertOk()
            ->assertJsonPath('comentarios.0.nome', 'Fiscal');
    }

    public function test_desfazer_o_pedido_apaga_os_comentarios(): void
    {
        $pedido = $this->pedir();
        $this->quemPediuComenta($pedido, 'Errei a loja.')->assertOk();

        $this->sairDeTudo();
        $this->post(route('solicitacoes.publico.desfazer', $pedido->codigo))->assertRedirect();

        $this->assertNull($pedido->fresh());
        $this->assertSame(0, SolicitacaoComentario::count());
    }

    public function test_as_listas_e_a_pagina_do_pedido_trazem_a_conversa(): void
    {
        $pedido = $this->pedir($this->ana);
        $this->setorComenta($pedido, 'Qual loja?')->assertOk();
        $this->quemPediuComenta($pedido, 'Loja 2.', $this->ana)->assertOk();

        // "Feitos por mim": quantos comentários, e o último é de quem pediu.
        $this->sairDeTudo();
        $this->actingAs($this->ana)->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pedidos.dados.0.conversa', ['total' => 2, 'ultimoLado' => 'quem_pediu']));

        // A página do pedido já vem com a conversa e com quem escreve.
        $this->get(route('solicitacoes.publico.acompanhar', $pedido->codigo))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->has('conversa.comentarios', 2)
                ->where('conversa.comentarios.0.nome', 'Eficiência Operacional')
                ->where('conversa.voz.lado', 'quem_pediu')
                ->where('conversa.voz.nome', 'Ana Compras'));

        // Todas as solicitações (administrador): também o resumo.
        $this->sairDeTudo();
        $this->actingAs($this->admin)->get(route('solicitacoes.todas.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('solicitacoes.dados.0.conversa.total', 2));
    }
}
