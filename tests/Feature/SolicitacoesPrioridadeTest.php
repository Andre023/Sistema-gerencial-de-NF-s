<?php

namespace Tests\Feature;

use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: prioridade, a pessoa que precisa atender (escolhida por quem
 * pede), os avisos na tela da conta de quem está na lista do setor e a aba
 * Configurações › Pessoas dos setores.
 */
class SolicitacoesPrioridadeTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private SolicitacaoPessoa $ana;
    private User $contaMaria;
    private User $contaJoao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $this->ana = $this->comercial->pessoas()->create(['nome' => 'Ana']);

        $this->contaMaria = User::factory()->create(['name' => 'Maria Souza', 'role' => User::ROLE_COMPRAS]);
        $this->contaJoao = User::factory()->create(['name' => 'João Alves', 'role' => User::ROLE_PRE_LOTE]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->maria->id, 'user_id' => $this->contaMaria->id]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->joao->id, 'user_id' => $this->contaJoao->id]);
    }

    private function pedir(SolicitacaoSetor $setor, array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $setor->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café 500g na loja 02.',
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function comoSetor(SolicitacaoSetor $setor): static
    {
        $this->flushSession();
        Auth::guard('setor')->login($setor);

        return $this;
    }

    public function test_so_cria_tabela_nova(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_16_100000_create_solicitacao_detalhes.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
        $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
    }

    // ─── Formulário: prioridade e quem precisa atender ───────────────────────

    public function test_formulario_mostra_as_pessoas_da_lista_do_setor(): void
    {
        $this->eficiencia->pessoas()->create(['nome' => 'Saiu', 'ativo' => false]);

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Publico/Formulario')
                ->where('pessoas', [['id' => $this->joao->id, 'nome' => 'João'], ['id' => $this->maria->id, 'nome' => 'Maria']]));
    }

    public function test_pedido_guarda_a_prioridade_e_a_pessoa_escolhida(): void
    {
        $s = $this->pedir($this->eficiencia, ['prioridade' => 'urgente', 'pessoa_id' => $this->maria->id]);

        $this->assertSame('urgente', $s->detalhe->prioridade);
        $this->assertSame($this->maria->id, $s->detalhe->pessoa_id);
        // Quem está FAZENDO continua vazio: escolher a pessoa não é assumir.
        $this->assertNull($s->pessoa_id);
        $this->assertSame(Solicitacao::ABERTA, $s->status);

        // Quem pediu vê de volta o que escolheu.
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))
            ->assertInertia(fn (Assert $page) => $page->where('solicitacao.prioridade', 'urgente')->where('solicitacao.paraQuem', 'Maria')
                ->missing('solicitacao.pessoa'));
    }

    public function test_sem_escolher_e_prioridade_normal_para_qualquer_pessoa(): void
    {
        $s = $this->pedir($this->eficiencia);

        $this->assertSame('normal', $s->detalhe->prioridade);
        $this->assertNull($s->detalhe->pessoa_id);
        $this->assertSame('normal', $s->paraPublico()['prioridade']);
        $this->assertNull($s->paraPublico()['paraQuem']);
    }

    public function test_pedido_antigo_sem_detalhe_conta_como_normal(): void
    {
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'descricao' => 'Pedido de antes',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);

        $this->assertSame('normal', $antigo->paraPublico()['prioridade']);
        $this->assertNull($antigo->paraSetor()['paraPessoaId']);
    }

    public function test_recusa_prioridade_desconhecida_e_pessoa_que_nao_esta_na_lista(): void
    {
        $url = route('solicitacoes.publico.enviar', $this->eficiencia->slug);
        $base = ['nome' => 'Carlos', 'descricao' => 'Preciso de ajuda.'];
        $saiu = $this->eficiencia->pessoas()->create(['nome' => 'Saiu', 'ativo' => false]);

        $this->post($url, $base + ['prioridade' => 'altissima'])->assertSessionHasErrors('prioridade');
        $this->post($url, $base + ['pessoa_id' => $this->ana->id])->assertSessionHasErrors('pessoa_id');   // de outro setor
        $this->post($url, $base + ['pessoa_id' => $saiu->id])->assertSessionHasErrors('pessoa_id');        // fora da lista
        $this->post($url, $base + ['pessoa_id' => ['x']])->assertSessionHasErrors('pessoa_id');

        $this->assertSame(0, Solicitacao::count());
    }

    // ─── A fila e os avisos do setor ─────────────────────────────────────────

    public function test_na_fila_urgente_vem_primeiro_e_o_que_esta_sendo_feito_depois(): void
    {
        $normal = $this->pedir($this->eficiencia, ['prioridade' => 'normal']);
        $baixa = $this->pedir($this->eficiencia, ['prioridade' => 'baixa']);
        $urgente = $this->pedir($this->eficiencia, ['prioridade' => 'urgente']);
        $alta = $this->pedir($this->eficiencia, ['prioridade' => 'alta']);
        $fazendo = $this->pedir($this->eficiencia, ['prioridade' => 'urgente']);
        $fazendo->update(['status' => Solicitacao::EM_ANDAMENTO, 'pessoa_id' => $this->joao->id]);

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('solicitacoes.dados', fn ($dados) => collect($dados)->pluck('codigo')->all() === [
                    $urgente->codigo, $alta->codigo, $normal->codigo, $baixa->codigo, $fazendo->codigo,
                ])
                ->where('solicitacoes.dados.0.prioridade', 'urgente'));
    }

    public function test_fila_mostra_para_quem_e(): void
    {
        $s = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id, 'prioridade' => 'alta']);

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel'))
            ->assertInertia(fn (Assert $page) => $page->where('solicitacoes.dados.0.codigo', $s->codigo)
                ->where('solicitacoes.dados.0.paraQuem', 'Maria')
                ->where('solicitacoes.dados.0.paraPessoaId', $this->maria->id));
    }

    public function test_aviso_do_setor_leva_a_prioridade_e_para_quem_e(): void
    {
        $s = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id, 'prioridade' => 'urgente']);

        // Pedido para a Maria: no navegador do setor, o aviso só aparece com a conta dela aberta junto
        // (desde 14/12/2026; antes chegava em todo computador do setor). Ver SolicitacoesAvisoEDesfazerTest.
        $this->comoSetor($this->eficiencia)->getJson(route('solicitacoes.setor.avisos', ['depois' => 0]))->assertOk()->assertJsonCount(0, 'novas');

        $this->actingAs($this->contaMaria)->getJson(route('solicitacoes.setor.avisos', ['depois' => 0]))->assertOk()
            ->assertJsonPath('novas.0.id', $s->id)
            ->assertJsonPath('novas.0.prioridade', 'urgente')
            ->assertJsonPath('novas.0.paraQuem', 'Maria')
            ->assertJsonPath('novas.0.paraVoce', true);
    }

    // ─── Avisos na tela da conta ─────────────────────────────────────────────

    public function test_pedido_para_uma_pessoa_avisa_so_a_conta_dela(): void
    {
        Event::fake([SolicitacaoParaVoce::class]);

        $s = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id]);

        Event::assertDispatched(SolicitacaoParaVoce::class, fn (SolicitacaoParaVoce $e) => $e->contas === [$this->contaMaria->id] && $e->solicitacaoId === $s->id);
        Event::assertDispatchedTimes(SolicitacaoParaVoce::class, 1);
    }

    public function test_pedido_sem_pessoa_avisa_todas_as_contas_do_setor(): void
    {
        Event::fake([SolicitacaoParaVoce::class]);

        $this->pedir($this->eficiencia);

        Event::assertDispatched(SolicitacaoParaVoce::class, function (SolicitacaoParaVoce $e) {
            $contas = $e->contas;
            sort($contas);
            $esperadas = [$this->contaMaria->id, $this->contaJoao->id];
            sort($esperadas);

            return $contas === $esperadas;
        });
    }

    public function test_pedido_para_pessoa_sem_conta_nao_avisa_conta_nenhuma(): void
    {
        Event::fake([SolicitacaoParaVoce::class]);

        $this->pedir($this->comercial, ['pessoa_id' => $this->ana->id]);

        Event::assertNotDispatched(SolicitacaoParaVoce::class);
    }

    public function test_aviso_da_conta_vai_pelo_canal_pessoal(): void
    {
        $evento = new SolicitacaoParaVoce([$this->contaMaria->id, $this->contaJoao->id], 9);

        $this->assertEquals(
            [new PrivateChannel('usuario.' . $this->contaMaria->id), new PrivateChannel('usuario.' . $this->contaJoao->id)],
            $evento->broadcastOn(),
        );
        $this->assertSame(['id' => 9], $evento->broadcastWith());
    }

    public function test_a_conta_ve_os_pedidos_para_ela_e_os_do_setor_sem_ninguem(): void
    {
        $paraMaria = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id, 'prioridade' => 'urgente']);
        $semNinguem = $this->pedir($this->eficiencia);
        $paraJoao = $this->pedir($this->eficiencia, ['pessoa_id' => $this->joao->id]);
        $outroSetor = $this->pedir($this->comercial);

        // Sem "depois": só diz de onde partir.
        $this->actingAs($this->contaMaria)->getJson(route('solicitacoes.avisos'))->assertOk()
            ->assertJsonPath('setor', 'Eficiência Operacional')
            ->assertJsonPath('novas', [])
            ->assertJsonPath('ultimaId', $paraJoao->id);

        $novas = $this->actingAs($this->contaMaria)->getJson(route('solicitacoes.avisos', ['depois' => 0]))->assertOk()->json('novas');
        $this->assertSame([$paraMaria->id, $semNinguem->id], array_column($novas, 'id'));
        $this->assertSame('urgente', $novas[0]['prioridade']);
        $this->assertTrue($novas[0]['paraVoce']);
        $this->assertFalse($novas[1]['paraVoce']);
        $this->assertNotContains($outroSetor->id, array_column($novas, 'id'));
    }

    public function test_conta_fora_dos_setores_nao_recebe_aviso(): void
    {
        $this->pedir($this->eficiencia);

        $this->getJson(route('solicitacoes.avisos'))->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(route('solicitacoes.avisos', ['depois' => 0]))->assertOk()
            ->assertJsonPath('setor', null)->assertJsonPath('novas', []);
    }

    public function test_quem_sai_da_lista_para_de_receber(): void
    {
        $this->joao->update(['ativo' => false]); // solta a conta

        $this->actingAs($this->contaJoao)->getJson(route('solicitacoes.avisos', ['depois' => 0]))->assertJsonPath('setor', null);
    }

    public function test_toda_tela_sabe_o_setor_da_conta(): void
    {
        $this->actingAs($this->contaMaria)->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('contaNoSetor', [
                'pessoaId' => $this->maria->id, 'setorId' => $this->eficiencia->id, 'setorNome' => 'Eficiência Operacional',
            ]));

        $this->actingAs(User::factory()->create())->get(route('solicitacoes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('contaNoSetor', null)->where('noSetor', null));
    }

    /**
     * "Para mim" (14/12/2026): os pedidos em que quem pediu escolheu a pessoa e
     * os que ela está fazendo, urgente primeiro. Os do setor sem ninguém
     * escolhido ficam na "Fila do setor".
     */
    public function test_para_mim_lista_os_pedidos_escolhidos_para_a_conta_e_os_que_ela_faz(): void
    {
        $normal = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id]);
        $urgente = $this->pedir($this->eficiencia, ['prioridade' => 'urgente', 'pessoa_id' => $this->maria->id]);
        $semNinguem = $this->pedir($this->eficiencia);
        $paraJoao = $this->pedir($this->eficiencia, ['pessoa_id' => $this->joao->id]);
        $resolvido = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id]);
        $resolvido->update(['status' => Solicitacao::RESOLVIDA]);
        // Maria assumiu um pedido que era do setor: também é dela.
        $semNinguem->update(['status' => Solicitacao::EM_ANDAMENTO, 'pessoa_id' => $this->maria->id]);

        $this->actingAs($this->contaMaria)->get(route('solicitacoes.index', ['ver' => 'para-mim']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ver', 'para-mim')
                ->where('noSetor.setor', 'Eficiência Operacional')
                ->where('filtros.aba', 'abertas')
                ->where('pedidos.dados', fn ($pedidos) => collect($pedidos)->pluck('codigo')->all() === [$urgente->codigo, $normal->codigo, $semNinguem->codigo])
                ->where('pedidos.dados.0.paraVoce', true)
                ->where('pedidos.dados.2.paraVoce', false)
                ->where('pedidos.dados.2.fazendo', 'Maria'));

        // Na aba "Todas", o resolvido também; o do João, nunca.
        $this->get(route('solicitacoes.index', ['ver' => 'para-mim', 'aba' => 'todas']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pedidos.total', 4)
                ->where('pedidos.dados', fn ($pedidos) => ! collect($pedidos)->pluck('codigo')->contains($paraJoao->codigo)));
    }

    // ─── Configurações › Pessoas dos setores ─────────────────────────────────

    public function test_so_o_administrador_abre_a_aba(): void
    {
        $this->get(route('configuracoes.pessoas-setores.index'))->assertRedirect(route('login'));
        $this->actingAs($this->contaMaria)->get(route('configuracoes.pessoas-setores.index'))->assertForbidden();
        $this->actingAs($this->contaMaria)->post(route('configuracoes.pessoas-setores.pessoas.store', $this->comercial), ['pessoa' => 'X'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))->get(route('configuracoes.pessoas-setores.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Configuracoes/PessoasDosSetores')
                ->where('setores.0.nome', 'Comercial')
                ->where('setores.1.nome', 'Eficiência Operacional')
                ->where('setores.1.pessoas.1.nome', 'Maria')
                ->where('setores.1.pessoas.1.conta.nome', 'Maria Souza'));
    }

    public function test_administrador_poe_pessoa_ja_ligada_a_conta(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $nova = User::factory()->create(['name' => 'Beatriz Lima']);

        $this->actingAs($admin)->post(route('configuracoes.pessoas-setores.pessoas.store', $this->comercial), ['pessoa' => 'Beatriz', 'user_id' => $nova->id])
            ->assertSessionHasNoErrors();

        $beatriz = $this->comercial->pessoas()->where('nome', 'Beatriz')->firstOrFail();
        $this->assertSame($nova->id, $beatriz->vinculo->user_id);
    }

    public function test_administrador_segue_a_regra_uma_conta_um_setor(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('configuracoes.pessoas-setores.pessoas.conta', $this->ana), ['user_id' => $this->contaMaria->id])
            ->assertSessionHasErrors(['user_id' => 'A conta de Maria Souza já está no setor Eficiência Operacional. Uma conta fica em um setor só.']);
        $this->assertNull($this->ana->fresh()->vinculo);
    }

    public function test_administrador_liga_solta_e_tira_da_lista(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $livre = User::factory()->create(['name' => 'Ana Paula']);

        $this->actingAs($admin)->put(route('configuracoes.pessoas-setores.pessoas.conta', $this->ana), ['user_id' => $livre->id])->assertSessionHasNoErrors();
        $this->assertSame($livre->id, $this->ana->fresh()->vinculo->user_id);

        $this->actingAs($admin)->delete(route('configuracoes.pessoas-setores.pessoas.conta', $this->ana))->assertSessionHasNoErrors();
        $this->assertNull($this->ana->fresh()->vinculo);

        // Quem sai da lista solta a conta.
        $this->actingAs($admin)->patch(route('configuracoes.pessoas-setores.pessoas.update', $this->maria), ['ativo' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->maria->fresh()->ativo);
        $this->assertNull($this->maria->fresh()->vinculo);
    }

    public function test_administrador_ve_as_contas_livres_com_nome_parecido(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Admin']);
        User::factory()->create(['name' => 'Mariana Souza']);

        $nomes = array_column($this->actingAs($admin)->getJson(route('configuracoes.pessoas-setores.contas', ['nome' => 'maria']))->assertOk()->json('contas'), 'nome');

        // "Maria Souza" já está num setor: não aparece.
        $this->assertSame(['Mariana Souza'], $nomes);
    }

    public function test_setor_desativado_nao_recebe_pessoa_pela_aba(): void
    {
        $this->comercial->update(['ativo' => false]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->post(route('configuracoes.pessoas-setores.pessoas.store', $this->comercial), ['pessoa' => 'Beatriz'])->assertNotFound();
    }
}
