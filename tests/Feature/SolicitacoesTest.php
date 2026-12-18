<?php

namespace Tests\Feature;

use App\Events\SolicitacaoAtualizada;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Models\User;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: o balcão de pedidos entre setores. Quem pede sem login, o
 * painel do setor (com a senha dividida), quem está fazendo (só o setor vê) e
 * os setores do administrador.
 */
class SolicitacoesTest extends TestCase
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

    private function pedir(SolicitacaoSetor $setor, array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $setor->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café 500g na loja 02.',
        ], $dados))->assertRedirect();

        return Solicitacao::latest('id')->firstOrFail();
    }

    /**
     * Entra como setor sem o actingAs(..., 'setor'): o actingAs troca o guard
     * PADRÃO da requisição, e no uso real o padrão continua sendo a conta do
     * sistema (o painel não usa auth:setor).
     */
    private function comoSetor(SolicitacaoSetor $setor): static
    {
        Auth::guard('setor')->login($setor);

        return $this;
    }

    public function test_so_cria_tabelas_novas(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_12_100000_create_solicitacoes.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertSame(5, substr_count($arquivo, 'Schema::create('));
    }

    public function test_quem_pede_sem_login_recebe_o_link_do_pedido(): void
    {
        Event::fake([SolicitacaoAtualizada::class]);

        $this->get(route('solicitacoes.publico.setores'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Publico/Setores')->has('setores', 2));
        $this->get(route('solicitacoes.publico.formulario', 'eficiencia-operacional'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Publico/Formulario')->where('setor.nome', 'Eficiência Operacional')->where('conta', null));

        $resposta = $this->post(route('solicitacoes.publico.enviar', 'eficiencia-operacional'), [
            'nome' => '  Carlos   Comprador ', 'descricao' => "Acertar o estoque\ndo café.",
        ]);

        $s = Solicitacao::firstOrFail();
        $resposta->assertRedirect(route('solicitacoes.publico.acompanhar', $s->codigo))->assertSessionHas('solicitacao_nova', $s->codigo);
        $this->assertSame('Carlos Comprador', $s->solicitante_nome);
        $this->assertSame(Solicitacao::ABERTA, $s->status);
        $this->assertNull($s->solicitante_user_id);
        $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{8}$/', $s->codigo);
        $this->assertSame(['criada'], $s->eventos()->pluck('tipo')->all());
        Event::assertDispatched(SolicitacaoAtualizada::class, fn ($e) => $e->setorId === $this->eficiencia->id && $e->evento === 'criada');

        // O código vale com minúsculas e traço, como a pessoa digitar.
        $digitado = strtolower(substr($s->codigo, 0, 4) . '-' . substr($s->codigo, 4));
        $this->get(route('solicitacoes.publico.acompanhar', $digitado))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Publico/Acompanhar')->where('solicitacao.status', 'aberta'));
        $this->get(route('solicitacoes.publico.buscar', ['codigo' => $digitado]))->assertRedirect(route('solicitacoes.publico.acompanhar', $s->codigo));
        $this->get(route('solicitacoes.publico.acompanhar', 'ZZZZZZZZ'))->assertNotFound();
    }

    public function test_formulario_pede_nome_descricao_e_tipo_quando_o_setor_tem_tipos(): void
    {
        $this->post(route('solicitacoes.publico.enviar', 'comercial'), ['nome' => '   ', 'descricao' => ''])
            ->assertSessionHasErrors(['nome', 'descricao']);

        $tipo = $this->comercial->tipos()->create(['nome' => 'Acerto de estoque']);
        $this->post(route('solicitacoes.publico.enviar', 'comercial'), ['nome' => 'Ana', 'descricao' => 'Algo'])
            ->assertSessionHasErrors('tipo');
        $this->post(route('solicitacoes.publico.enviar', 'comercial'), ['nome' => 'Ana', 'descricao' => 'Algo', 'tipo' => 999])
            ->assertSessionHasErrors('tipo');

        $this->assertSame('Acerto de estoque', $this->pedir($this->comercial, ['tipo' => $tipo->id])->tipo);
        $outro = $this->pedir($this->comercial, ['tipo' => 'outro']);
        $this->assertNull($outro->tipo);
        $this->assertNull($outro->tipo_id);
    }

    public function test_robo_no_campo_isca_e_setor_desativado_nao_gravam(): void
    {
        $this->post(route('solicitacoes.publico.enviar', 'comercial'), ['nome' => 'Bot', 'descricao' => 'spam', 'website' => 'http://x'])
            ->assertRedirect();
        $this->comercial->update(['ativo' => false]);
        $this->get(route('solicitacoes.publico.formulario', 'comercial'))->assertNotFound();
        $this->post(route('solicitacoes.publico.enviar', 'comercial'), ['nome' => 'Ana', 'descricao' => 'Algo'])->assertNotFound();

        $this->assertSame(0, Solicitacao::count());
    }

    public function test_quem_pediu_nunca_ve_quem_esta_fazendo(): void
    {
        $s = $this->pedir($this->eficiencia);
        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertOk();
        Auth::guard('setor')->logout();

        $pagina = $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('solicitacao.status', 'em_andamento')->missing('solicitacao.pessoa')->missing('solicitacao.eventos'));
        $this->assertStringNotContainsString('Maria', $pagina->getContent());

        $situacoes = $this->postJson(route('solicitacoes.publico.situacoes'), ['codigos' => [$s->codigo, 'NAOEXISTE']])->assertOk();
        $this->assertCount(1, $situacoes->json('solicitacoes'));
        $this->assertStringNotContainsString('Maria', $situacoes->getContent());
    }

    public function test_login_do_setor_com_a_senha_dividida(): void
    {
        $this->get(route('solicitacoes.setor.painel'))->assertRedirect(route('solicitacoes.setor.entrar'));
        $this->getJson(route('solicitacoes.setor.avisos'))->assertUnauthorized();

        // A conta do sistema (mesmo admin) não abre o painel de um setor.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('solicitacoes.setor.painel'))->assertRedirect(route('solicitacoes.setor.entrar'));

        $this->post(route('solicitacoes.setor.autenticar'), ['setor' => $this->eficiencia->id, 'senha' => 'senha-com'])->assertSessionHasErrors('senha');
        $this->post(route('solicitacoes.setor.autenticar'), ['setor' => $this->eficiencia->id, 'senha' => 'senha-eo'])
            ->assertRedirect(route('solicitacoes.setor.painel'));
        $this->assertSame($this->eficiencia->id, Auth::guard('setor')->id());
        // A conta do sistema continua logada junto: são dois logins à parte.
        $this->assertSame($admin->id, Auth::guard('web')->id());

        $this->get(route('solicitacoes.setor.painel'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Setor/Painel')->where('setor.nome', 'Eficiência Operacional')->has('pessoas', 2));

        $this->post(route('solicitacoes.setor.sair'))->assertRedirect(route('solicitacoes.setor.entrar'));
        $this->assertNull(Auth::guard('setor')->user());
        $this->assertSame($admin->id, Auth::guard('web')->id());
    }

    public function test_setor_desativado_nao_entra(): void
    {
        $this->comercial->update(['ativo' => false]);
        $this->post(route('solicitacoes.setor.autenticar'), ['setor' => $this->comercial->id, 'senha' => 'senha-com'])->assertSessionHasErrors('senha');

        $this->comoSetor($this->comercial)->get(route('solicitacoes.setor.painel'))->assertRedirect(route('solicitacoes.setor.entrar'));
    }

    public function test_cada_setor_so_ve_e_mexe_nos_proprios_pedidos(): void
    {
        $nosso = $this->pedir($this->eficiencia);
        $deles = $this->pedir($this->comercial, ['descricao' => 'Pedido do comercial']);

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel', ['aba' => 'todas']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('solicitacoes.dados', 1)->where('solicitacoes.dados.0.codigo', $nosso->codigo));

        $this->postJson(route('solicitacoes.setor.acoes.assumir', $deles), ['pessoa_id' => $this->maria->id])->assertNotFound();
        $this->postJson(route('solicitacoes.setor.acoes.recusar', $deles), ['resposta' => 'não'])->assertNotFound();
        $this->assertSame(Solicitacao::ABERTA, $deles->fresh()->status);
    }

    public function test_estou_fazendo_resolvido_e_reabrir(): void
    {
        Event::fake([SolicitacaoAtualizada::class]);
        $s = $this->pedir($this->eficiencia);
        $outraPessoa = $this->comercial->pessoas()->create(['nome' => 'Pedro']);
        $this->comoSetor($this->eficiencia);

        // Com a lista de pessoas, dizer quem vai fazer é obrigatório, e só vale gente do setor.
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $s))->assertJsonValidationErrors('pessoa_id');
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $outraPessoa->id])->assertJsonValidationErrors('pessoa_id');
        $this->maria->update(['ativo' => false]);
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertJsonValidationErrors('pessoa_id');
        $this->maria->update(['ativo' => true]);

        $this->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertOk()
            ->assertJsonPath('solicitacao.status', 'em_andamento')->assertJsonPath('solicitacao.pessoa.nome', 'Maria');

        // Outro computador do setor clica "Estou fazendo" logo depois: fica sabendo quem pegou.
        $this->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->joao->id])->assertStatus(409)
            ->assertJsonPath('message', 'Maria já está fazendo este pedido. A lista foi atualizada.');
        $this->assertSame($this->maria->id, $s->fresh()->pessoa_id);

        $this->postJson(route('solicitacoes.setor.acoes.pessoa', $s), ['pessoa_id' => $this->joao->id])->assertOk()
            ->assertJsonPath('solicitacao.pessoa.nome', 'João');
        $this->postJson(route('solicitacoes.setor.acoes.resolver', $s), ['resposta' => 'Estoque acertado.'])->assertOk()
            ->assertJsonPath('solicitacao.status', 'resolvida');
        $this->postJson(route('solicitacoes.setor.acoes.resolver', $s))->assertStatus(409);

        $fresca = $s->fresh();
        $this->assertNotNull($fresca->concluida_em);
        $this->assertSame(['criada', 'assumida', 'trocou', 'resolvida'], $fresca->eventos()->pluck('tipo')->all());
        $this->assertSame('João', $fresca->eventos()->where('tipo', 'resolvida')->first()->pessoa->nome);

        Auth::guard('setor')->logout();
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))
            ->assertInertia(fn (Assert $p) => $p->where('solicitacao.status', 'resolvida')->where('solicitacao.resposta', 'Estoque acertado.'));

        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.reabrir', $s))->assertOk()
            ->assertJsonPath('solicitacao.status', 'aberta')->assertJsonPath('solicitacao.pessoa', null)->assertJsonPath('solicitacao.resposta', null);

        Event::assertDispatched(SolicitacaoAtualizada::class, fn ($e) => $e->evento === 'resolvida');
    }

    public function test_devolver_para_a_fila_e_recusar_com_motivo(): void
    {
        $s = $this->pedir($this->eficiencia);
        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertOk();
        $this->postJson(route('solicitacoes.setor.acoes.devolver', $s))->assertOk()
            ->assertJsonPath('solicitacao.status', 'aberta')->assertJsonPath('solicitacao.pessoa', null);

        $this->postJson(route('solicitacoes.setor.acoes.recusar', $s), ['resposta' => '   '])->assertJsonValidationErrors('resposta');
        $this->postJson(route('solicitacoes.setor.acoes.recusar', $s), ['resposta' => 'Não é deste setor.'])->assertOk()
            ->assertJsonPath('solicitacao.status', 'recusada');
        $this->assertSame('Não é deste setor.', $s->fresh()->resposta);
    }

    public function test_setor_sem_lista_de_pessoas_assume_sem_nome(): void
    {
        $s = $this->pedir($this->comercial);
        $this->comoSetor($this->comercial)->postJson(route('solicitacoes.setor.acoes.assumir', $s))->assertOk()
            ->assertJsonPath('solicitacao.status', 'em_andamento')->assertJsonPath('solicitacao.pessoa', null);
    }

    public function test_senha_trocada_tira_quem_entrou_com_a_antiga(): void
    {
        $this->eficiencia->setRememberToken('token-antigo');
        $this->eficiencia->save();

        // Sessão aberta com a senha antiga (a marca da sessão é a da senha de antes).
        $this->comoSetor($this->eficiencia)->withSession(['solicitacoes_setor_marca' => hash('sha256', $this->eficiencia->password)])
            ->get(route('solicitacoes.setor.painel'))->assertOk();

        SessaoDoSetor::trocarSenha($this->eficiencia->fresh(), 'senha-nova');
        $fresco = $this->eficiencia->fresh();
        $this->assertTrue(Hash::check('senha-nova', $fresco->password));
        $this->assertNotSame('token-antigo', $fresco->getRememberToken());

        $this->comoSetor($fresco)->withSession(['solicitacoes_setor_marca' => hash('sha256', $this->eficiencia->password)])
            ->get(route('solicitacoes.setor.painel'))->assertRedirect(route('solicitacoes.setor.entrar'));
        $this->assertNull(Auth::guard('setor')->user());
    }

    public function test_avisos_contam_a_fila_e_trazem_so_os_pedidos_novos(): void
    {
        $primeiro = $this->pedir($this->eficiencia);
        $this->comoSetor($this->eficiencia);

        // Sem "depois", a tela só fica sabendo de onde partir: nada para anunciar.
        $this->getJson(route('solicitacoes.setor.avisos'))->assertOk()
            ->assertJsonPath('abertas', 1)->assertJsonPath('ultimaId', $primeiro->id)->assertJsonCount(0, 'novas');

        $segundo = $this->pedir($this->eficiencia, ['nome' => 'Ana', 'descricao' => 'Outro pedido']);
        $this->pedir($this->comercial);
        $this->getJson(route('solicitacoes.setor.avisos', ['depois' => $primeiro->id]))->assertOk()
            ->assertJsonPath('abertas', 2)->assertJsonCount(1, 'novas')
            ->assertJsonPath('novas.0.id', $segundo->id)->assertJsonPath('novas.0.solicitante', 'Ana');
    }

    public function test_ajustes_das_pessoas_e_dos_tipos(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $novaPessoa = route('configuracoes.pessoas-setores.pessoas.store', $this->eficiencia);

        $this->post($novaPessoa, ['pessoa' => '  maria '])->assertSessionHasErrors('pessoa');
        $this->post($novaPessoa, ['pessoa' => 'Carla'])->assertRedirect();
        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $this->maria), ['ativo' => false])->assertRedirect();
        $this->assertFalse($this->maria->fresh()->ativo);

        // Quem saiu da lista e volta com o mesmo nome é reativado, e não duplicado.
        $this->post($novaPessoa, ['pessoa' => 'Maria'])->assertRedirect();
        $this->assertTrue($this->maria->fresh()->ativo);
        $this->assertSame(3, $this->eficiencia->pessoas()->count());

        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $this->joao), ['nome' => 'carla'])->assertSessionHasErrors('nome');
        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $this->joao), ['nome' => 'João Pedro'])->assertRedirect();
        $this->assertSame('João Pedro', $this->joao->fresh()->nome);

        $this->post(route('solicitacoes.setores.tipos.store', $this->eficiencia), ['tipo' => 'Acerto de estoque'])->assertRedirect();
        $this->assertSame(['Acerto de estoque'], array_column($this->eficiencia->tiposAtivos(), 'nome'));
        $this->post(route('solicitacoes.setores.tipos.store', $this->eficiencia), ['tipo' => ' acerto  de ESTOQUE'])->assertSessionHasErrors('tipo');

        // Tipo de outro setor pelo endereço deste: 404, como se não existisse.
        $tipoDeles = SolicitacaoTipo::create(['setor_id' => $this->comercial->id, 'nome' => 'Preço']);
        $this->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $tipoDeles]), ['ativo' => false])->assertNotFound();
        $this->assertTrue((bool) $tipoDeles->fresh()->ativo);
        $this->patch(route('solicitacoes.setores.tipos.update', [$this->comercial, $tipoDeles]), ['nome' => 'Preço errado'])->assertRedirect();
        $this->assertSame('Preço errado', $tipoDeles->fresh()->nome);

        // Setor desativado não tem ajustes.
        $this->comercial->update(['ativo' => false]);
        $this->get(route('solicitacoes.setores.ajustes', $this->comercial))->assertNotFound();
        $this->post(route('solicitacoes.setores.tipos.store', $this->comercial), ['tipo' => 'Outro'])->assertNotFound();
        $this->assertSame(1, $this->comercial->tipos()->count());
    }

    /**
     * Os ajustes (pessoas e tipos de pedido) são só do administrador do sistema
     * (pedido de 14/12/2026): quem entra com a senha do setor, e conta que não é
     * de administrador, não veem nem mexem, por nenhum endereço.
     */
    public function test_so_o_administrador_ve_os_ajustes_do_setor(): void
    {
        $tipo = $this->eficiencia->tipos()->create(['nome' => 'Etiqueta']);
        $rotas = [
            ['get', route('solicitacoes.setores.ajustes', $this->eficiencia), []],
            ['post', route('solicitacoes.setores.tipos.store', $this->eficiencia), ['tipo' => 'Preço']],
            ['patch', route('solicitacoes.setores.tipos.update', [$this->eficiencia, $tipo]), ['ativo' => false, 'erp' => true]],
            ['post', route('configuracoes.pessoas-setores.pessoas.store', $this->eficiencia), ['pessoa' => 'Carla']],
            ['patch', route('configuracoes.pessoas-setores.pessoas.update', $this->maria), ['ativo' => false]],
            ['get', route('configuracoes.pessoas-setores.contas', ['nome' => 'maria']), []],
        ];
        $nadaMudou = function () use ($tipo) {
            $this->assertSame(['Etiqueta'], $this->eficiencia->tipos()->pluck('nome')->all());
            $this->assertTrue((bool) $tipo->fresh()->ativo);
            $this->assertFalse($tipo->fresh()->temFormatoDoErp());
            $this->assertSame(['João', 'Maria'], $this->eficiencia->pessoas()->where('ativo', true)->orderBy('nome')->pluck('nome')->all());
        };

        // 1. Só com a senha do setor: a fila sem os ajustes; o endereço antigo volta para a fila.
        $this->comoSetor($this->eficiencia);
        $this->get(route('solicitacoes.setor.painel'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.user', null)->where('auth.can', null));
        $this->get(route('solicitacoes.setor.ajustes'))->assertRedirect(route('solicitacoes.setor.painel'));
        foreach ($rotas as [$metodo, $url, $dados]) {
            $this->{$metodo}($url, $dados)->assertRedirect(route('login'));
        }
        // Os endereços de mexer na lista que ficavam no painel do setor não existem mais.
        $this->post('/setor/pessoas', ['pessoa' => 'Carla'])->assertNotFound();
        $this->patch('/setor/pessoas/' . $this->maria->id, ['ativo' => false])->assertNotFound();
        $this->post('/setor/tipos', ['tipo' => 'Preço'])->assertNotFound();
        $this->patch('/setor/tipos/' . $tipo->id, ['erp' => true])->assertNotFound();
        $nadaMudou();

        // 2. Conta que não é de administrador, mesmo ligada ao setor e com o setor aberto junto.
        $conta = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->maria->id, 'user_id' => $conta->id]);
        $this->actingAs($conta);
        $this->get(route('solicitacoes.setor.painel'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.can.gerenciarSolicitacoes', false));
        $this->get(route('solicitacoes.setor.ajustes'))->assertRedirect(route('solicitacoes.setor.painel'));
        foreach ($rotas as [$metodo, $url, $dados]) {
            $this->{$metodo}($url, $dados)->assertForbidden();
        }
        $nadaMudou();

        // 3. O administrador: a aba aparece, o endereço antigo leva aos ajustes deste setor, e a tela abre.
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->get(route('solicitacoes.setor.painel'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.can.gerenciarSolicitacoes', true));
        $this->get(route('solicitacoes.setor.ajustes'))->assertRedirect(route('solicitacoes.setores.ajustes', $this->eficiencia));
        $this->get(route('solicitacoes.setores.ajustes', $this->eficiencia))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Solicitacoes/AjustesDoSetor')
            ->where('setor.nome', 'Eficiência Operacional')
            ->has('pessoas', 2)
            ->where('tipos.0.nome', 'Etiqueta'));
        // E o painel de setores mostra o caminho para os ajustes.
        $this->get(route('solicitacoes.setores.index'))->assertOk();
    }

    public function test_admin_cria_setores_e_troca_senhas(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $comprador = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->actingAs($comprador)->get(route('solicitacoes.setores.index'))->assertForbidden();
        $this->actingAs($comprador)->post(route('solicitacoes.setores.store'), ['nome' => 'TI', 'senha' => '123456'])->assertForbidden();

        $this->actingAs($admin)->get(route('solicitacoes.setores.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Setores')->has('setores', 2));
        $this->post(route('solicitacoes.setores.store'), ['nome' => 'Comercial', 'senha' => '123456'])->assertSessionHasErrors('nome');
        $this->post(route('solicitacoes.setores.store'), ['nome' => 'Eficiência  Operacional 2', 'senha' => '123'])->assertSessionHasErrors('senha');
        $this->post(route('solicitacoes.setores.store'), ['nome' => 'Prevenção de Perdas', 'senha' => 'segredo1'])->assertRedirect();

        $novo = SolicitacaoSetor::where('nome', 'Prevenção de Perdas')->firstOrFail();
        $this->assertSame('prevencao-de-perdas', $novo->slug);
        $this->assertTrue(Hash::check('segredo1', $novo->password));

        // Renomear não muda o link (que já foi passado adiante).
        $this->patch(route('solicitacoes.setores.update', $novo), ['nome' => 'Prevenção'])->assertRedirect();
        $this->assertSame('prevencao-de-perdas', $novo->fresh()->slug);

        $this->put(route('solicitacoes.setores.senha', $novo), ['senha' => 'outra-senha'])->assertRedirect();
        $this->assertTrue(Hash::check('outra-senha', $novo->fresh()->password));
        $this->patch(route('solicitacoes.setores.update', $novo), ['ativo' => false])->assertRedirect();
        $this->assertFalse($novo->fresh()->ativo);
    }

    public function test_pedido_feito_logado_aparece_em_meus_pedidos(): void
    {
        $ana = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Ana Compras']);
        $bruno = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->actingAs($ana)->get(route('solicitacoes.publico.formulario', 'comercial'))
            ->assertInertia(fn (Assert $p) => $p->where('conta.nome', 'Ana Compras'));
        $s = $this->pedir($this->comercial, ['nome' => 'Ana Compras']);
        $this->assertSame($ana->id, $s->solicitante_user_id);

        $this->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Index')->where('ver', 'meus')
                ->has('pedidos.dados', 1)->where('pedidos.dados.0.codigo', $s->codigo)
                ->where('pedidos.dados.0.fazendo', null)->where('pedidos.dados.0.eventos.0.tipo', 'criada'));
        $this->actingAs($bruno)->get(route('solicitacoes.index'))
            ->assertInertia(fn (Assert $p) => $p->has('pedidos.dados', 0));
    }

    // ── Tudo numa tela só (18/12/2026) ────────────────────────────────────────

    public function test_quem_pediu_pela_conta_ve_quem_esta_fazendo_e_o_historico(): void
    {
        $ana = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Ana Compras']);
        $this->actingAs($ana);
        $s = $this->pedir($this->eficiencia, ['nome' => 'Ana Compras']);
        $this->comoSetor($this->eficiencia)->postJson(route('solicitacoes.setor.acoes.assumir', $s), ['pessoa_id' => $this->maria->id])->assertOk();
        Auth::guard('setor')->logout();

        // Na tela de Solicitações da conta: com os nomes (decisão dele).
        $this->actingAs($ana)->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pedidos.dados.0.fazendo', 'Maria')
                ->where('pedidos.dados.0.eventos', fn ($e) => collect($e)->pluck('tipo')->all() === ['criada', 'assumida']
                    && collect($e)->firstWhere('tipo', 'assumida')['pessoa'] === 'Maria'));

        // A página pública do pedido (sem conta) continua sem nomes.
        auth()->logout();
        $pagina = $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->missing('solicitacao.pessoa')->missing('solicitacao.eventos'));
        $this->assertStringNotContainsString('Maria', $pagina->getContent());
    }

    public function test_novo_pedido_na_tela_de_solicitacoes(): void
    {
        $ana = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Ana Compras']);

        // A janela busca o formulário do setor (o mesmo da página pública).
        $this->actingAs($ana)->getJson(route('solicitacoes.novo', 'eficiencia-operacional'))->assertOk()
            ->assertJsonPath('setor.nome', 'Eficiência Operacional')
            ->assertJsonPath('conta.nome', 'Ana Compras')
            ->assertJsonPath('pessoas.0.nome', 'João');
        $this->getJson(route('solicitacoes.novo', 'nao-existe'))->assertNotFound();
        $this->eficiencia->update(['ativo' => false]);
        $this->getJson(route('solicitacoes.novo', 'eficiencia-operacional'))->assertNotFound();
        $this->eficiencia->update(['ativo' => true]);

        // Enviado da janela: volta para a lista, com o pedido novo aberto.
        $r = $this->post(route('solicitacoes.publico.enviar', 'eficiencia-operacional'), [
            'nome' => 'Ana Compras', 'descricao' => 'Conferir o preço do café.', 'voltar_para_lista' => 1,
        ]);
        $s = Solicitacao::latest('id')->firstOrFail();
        $r->assertRedirect(route('solicitacoes.index', ['abrir' => $s->codigo, 'novo' => 1]))->assertSessionHas('sucesso');
        $this->assertSame($ana->id, $s->solicitante_user_id);

        // Sem conta, o "voltar para a lista" não vale: vai para a página do pedido, como sempre.
        auth()->logout();
        $this->post(route('solicitacoes.publico.enviar', 'eficiencia-operacional'), [
            'nome' => 'Carlos', 'descricao' => 'Outro pedido.', 'voltar_para_lista' => 1,
        ])->assertRedirect(route('solicitacoes.publico.acompanhar', Solicitacao::latest('id')->first()->codigo));
        $this->getJson(route('solicitacoes.novo', 'eficiencia-operacional'))->assertUnauthorized();
    }

    public function test_setor_logado_aparece_na_barra_do_sistema(): void
    {
        $ana = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $this->pedir($this->eficiencia);

        $this->actingAs($ana)->get(route('solicitacoes.index'))
            ->assertInertia(fn (Assert $p) => $p->where('setorSolicitacoes', null));

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.index'))
            ->assertInertia(fn (Assert $p) => $p->where('setorSolicitacoes.nome', 'Eficiência Operacional')->where('setorSolicitacoes.abertas', 1));
    }

    /**
     * O caminho de volta (09/12/2026): as páginas de pedido e a fila do setor
     * ficam fora da barra do sistema. As telas mostram "Tela inicial" quando o
     * navegador tem conta no sistema e "Fila do setor" quando entrou como setor;
     * para isso as duas informações precisam chegar a essas páginas.
     */
    public function test_paginas_fora_da_barra_sabem_o_caminho_de_volta(): void
    {
        // Ninguém conectado: nem conta nem setor (as telas não mostram os links)
        $this->get(route('solicitacoes.publico.setores'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Solicitacoes/Publico/Setores')
                ->where('auth.user', null)->where('setorSolicitacoes', null));

        // Conta do sistema + setor no mesmo navegador
        $solicitante = User::factory()->create(['role' => User::ROLE_SOLICITANTE]);
        $this->actingAs($solicitante)->comoSetor($this->eficiencia);

        foreach ([
            route('solicitacoes.publico.setores'),
            route('solicitacoes.publico.formulario', 'comercial'),
            route('solicitacoes.publico.buscar'),
            route('solicitacoes.setor.painel'),
        ] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('auth.user.id', $solicitante->id)
                ->where('setorSolicitacoes.nome', 'Eficiência Operacional'));
        }

        // "Tela inicial" leva cada conta à tela dela: quem só pede vai para Solicitações
        $this->get(route('dashboard'))->assertRedirect(route('solicitacoes.index'));
        $this->get(route('solicitacoes.index'))->assertOk();
    }

    /** "Nova solicitação" na fila do setor abre a escolha do setor, e o pedido feito de lá entra normal. */
    public function test_nova_solicitacao_a_partir_da_fila_do_setor(): void
    {
        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel'))->assertOk();
        $this->get(route('solicitacoes.publico.setores'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('setores', 2));

        $s = $this->pedir($this->eficiencia, ['nome' => 'Maria']);
        $this->assertSame($this->eficiencia->id, $s->setor_id);
        $this->get(route('solicitacoes.setor.painel'))->assertOk();
    }
}
