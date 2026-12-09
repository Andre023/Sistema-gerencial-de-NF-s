<?php

namespace Tests\Feature;

use App\Models\Configuracao;
use App\Models\Fornecedor;
use App\Models\Notificacao;
use App\Models\PerfilAcesso;
use App\Models\User;
use App\Models\UsuarioAcesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Perfis de acesso: o admin monta perfis por setor com as telas de cada um, e
 * cada conta recebe um. O papel segue mandando no que se faz na fila de notas.
 * Conta sem perfil fica exatamente como antes.
 */
class PerfisDeAcessoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function perfil(string $nome, array $telas): PerfilAcesso
    {
        return PerfilAcesso::create(['nome' => $nome, 'telas' => $telas]);
    }

    private function contaCom(string $papel, ?PerfilAcesso $perfil): User
    {
        $user = User::factory()->create(['role' => $papel]);
        if ($perfil) {
            $user->perfisDeAcesso()->attach($perfil->id);
        }

        return $user->fresh();
    }

    // ─── Sem perfil: nada muda ───────────────────────────────────────────────

    public function test_sem_perfil_as_telas_seguem_o_papel_como_antes(): void
    {
        $recebimento = $this->contaCom(User::ROLE_RECEBIMENTO, null);

        $this->actingAs($recebimento)->get('/')->assertRedirect(route('notas.index'));
        $this->actingAs($recebimento)->get(route('notas.index'))->assertOk();
        $this->actingAs($recebimento)->get(route('solicitacoes.index'))->assertOk();
        $this->actingAs($recebimento)->get(route('estatisticas.index'))->assertForbidden();
        $this->assertTrue($recebimento->podeUsarDevolucoes());
        $this->assertFalse($recebimento->podeUsarPadaria());
    }

    // ─── Perfil que só abre Solicitações ─────────────────────────────────────

    public function test_perfil_so_de_solicitacoes_entra_direto_nelas(): void
    {
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, $this->perfil('Só pedidos', ['solicitacoes']));

        $this->actingAs($user)->get('/')->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('solicitacoes.index'));

        $this->actingAs($user)->get(route('solicitacoes.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.can.verFila', false)
                ->where('auth.can.usarSolicitacoes', true)
                ->where('auth.can.usarDevolucoes', false));
    }

    public function test_sem_a_fila_no_perfil_a_fila_fecha(): void
    {
        $user = $this->contaCom(User::ROLE_PRE_LOTE, $this->perfil('Só pedidos', ['solicitacoes']));

        // Abrindo pelo navegador: volta para a tela inicial, com o recado
        $this->actingAs($user)->get(route('notas.index'))
            ->assertRedirect(route('solicitacoes.index'))
            ->assertSessionHas('erro');

        // Pedido da tela e ação: 403
        $this->actingAs($user)->getJson(route('notas.avisos-setor'))->assertForbidden();
        $this->actingAs($user)->post(route('notas.store'), [
            'numero_nota'   => '123',
            'fornecedor_id' => Fornecedor::firstOrCreate(['nome' => 'X'])->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ])->assertForbidden();

        // Configurações (as listas de fornecedores da fila) some junto
        $this->actingAs($user)->get(route('configuracoes.index'))->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($user)->get(route('fornecedores.index'))->assertForbidden();
        $this->assertFalse($user->podeMarcarFornecedores());
    }

    public function test_perfil_sem_solicitacoes_fecha_solicitacoes(): void
    {
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, $this->perfil('Doca', ['notas', 'devolucoes']));

        $this->actingAs($user)->get(route('solicitacoes.index'))->assertRedirect(route('notas.index'));
        $this->assertTrue($user->podeUsarDevolucoes());
    }

    // ─── Com perfil, as telas vêm do perfil ──────────────────────────────────

    public function test_perfil_abre_telas_que_o_papel_sozinho_nao_abria(): void
    {
        Configuracao::definirCampanhaAtiva(true);
        $compras = $this->perfil('Compras', ['notas', 'padaria', 'campanha', 'cadastro', 'solicitacoes', 'estatisticas', 'dossie', 'cotacao']);
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, $compras);

        $this->actingAs($user)->get(route('estatisticas.index'))->assertOk();
        $this->actingAs($user)->get(route('padaria.inicio'))->assertOk();
        $this->assertTrue($user->podeUsarCampanha());
        $this->assertTrue($user->podeUsarCadastro());
        $this->assertTrue($user->podeUsarCotacao());
        $this->assertTrue($user->podeVerDossie());

        // Devoluções não está no perfil: sai, mesmo sendo do recebimento
        $this->assertFalse($user->podeUsarDevolucoes());
        // O papel continua mandando na fila
        $this->assertTrue($user->podeLancarNota());
        $this->assertFalse($user->podeLiberarNota());
    }

    public function test_perfil_fecha_telas_que_o_papel_abria(): void
    {
        $user = $this->contaCom(User::ROLE_COMPRAS, $this->perfil('Compras sem números', ['notas']));
        UsuarioAcesso::create(['user_id' => $user->id, 'padaria' => true]);
        $user = $user->fresh();

        $this->actingAs($user)->get(route('estatisticas.index'))->assertForbidden();
        $this->actingAs($user)->get(route('padaria.inicio'))->assertForbidden();
        $this->assertFalse($user->podeUsarCotacao());
    }

    public function test_campanha_desligada_continua_fechada_mesmo_no_perfil(): void
    {
        Configuracao::definirCampanhaAtiva(false);
        $user = $this->contaCom(User::ROLE_COMPRAS, $this->perfil('Compras', ['notas', 'campanha']));

        $this->assertFalse($user->podeUsarCampanha());
    }

    public function test_visitante_com_perfil_continua_so_olhando(): void
    {
        $user = $this->contaCom(User::ROLE_VISITANTE, $this->perfil('Tudo', ['notas', 'padaria', 'cotacao', 'estatisticas']));

        $this->assertTrue($user->podeVerFila());
        $this->assertTrue($user->podeVerEstatisticas());
        $this->assertFalse($user->podeUsarPadaria());
        $this->assertFalse($user->podeUsarCotacao());
    }

    public function test_admin_ve_tudo_mesmo_com_perfil(): void
    {
        $this->admin->perfisDeAcesso()->attach($this->perfil('Só pedidos', ['solicitacoes'])->id);
        $admin = $this->admin->fresh();

        $this->assertNull($admin->perfilDeAcesso());
        $this->actingAs($admin)->get(route('notas.index'))->assertOk();
        $this->actingAs($admin)->get('/')->assertRedirect(route('notas.index'));
    }

    // ─── Avisos ──────────────────────────────────────────────────────────────

    public function test_quem_nao_ve_a_fila_nao_recebe_aviso_de_nota(): void
    {
        $preLoteComFila = $this->contaCom(User::ROLE_PRE_LOTE, null);
        $preLoteSemFila = $this->contaCom(User::ROLE_PRE_LOTE, $this->perfil('Só pedidos', ['solicitacoes']));
        $recebimento    = $this->contaCom(User::ROLE_RECEBIMENTO, null);

        $this->actingAs($recebimento)->post(route('notas.store'), [
            'numero_nota'   => '5001',
            'fornecedor_id' => Fornecedor::firstOrCreate(['nome' => 'CHUA'])->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ])->assertRedirect();

        $avisos = fn (User $u) => Notificacao::where('user_id', $u->id)->where('tipo', Notificacao::TIPO_LANCADA)->count();
        $this->assertSame(1, $avisos($preLoteComFila));
        $this->assertSame(0, $avisos($preLoteSemFila));
    }

    // ─── Configurações › Perfis de acesso ────────────────────────────────────

    public function test_admin_cria_edita_e_exclui_perfil(): void
    {
        $this->actingAs($this->admin)->get(route('perfis.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Configuracoes/Perfis')->has('telas', 9));

        $this->actingAs($this->admin)->post(route('perfis.store'), [
            'nome' => 'Compras', 'telas' => ['solicitacoes', 'notas', 'inventada'],
        ])->assertSessionHasErrors('telas.2');

        $this->actingAs($this->admin)->post(route('perfis.store'), [
            'nome' => ' Compras ', 'telas' => ['solicitacoes', 'notas', 'notas'],
        ])->assertSessionHasNoErrors();

        $perfil = PerfilAcesso::firstOrFail();
        $this->assertSame('Compras', $perfil->nome);
        $this->assertSame(['notas', 'solicitacoes'], $perfil->telas); // na ordem oficial, sem repetir

        $this->actingAs($this->admin)->post(route('perfis.store'), ['nome' => 'Compras', 'telas' => ['notas']])
            ->assertSessionHasErrors('nome');

        $this->actingAs($this->admin)->patch(route('perfis.update', $perfil), ['nome' => 'Compras', 'telas' => ['padaria']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['padaria'], $perfil->fresh()->telas);

        $this->actingAs($this->admin)->delete(route('perfis.destroy', $perfil))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('perfis_acesso', 0);
    }

    public function test_devolucoes_sem_a_fila_nao_vale(): void
    {
        $this->actingAs($this->admin)->post(route('perfis.store'), ['nome' => 'Doca', 'telas' => ['devolucoes']])
            ->assertSessionHasErrors('telas');

        $this->actingAs($this->admin)->post(route('perfis.store'), ['nome' => 'Doca', 'telas' => ['devolucoes', 'padaria']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['padaria'], PerfilAcesso::firstOrFail()->telas);
    }

    public function test_perfil_em_uso_nao_e_excluido(): void
    {
        $perfil = $this->perfil('Compras', ['notas']);
        $this->contaCom(User::ROLE_COMPRAS, $perfil);

        $this->actingAs($this->admin)->delete(route('perfis.destroy', $perfil))->assertSessionHasErrors('perfil');
        $this->assertDatabaseHas('perfis_acesso', ['id' => $perfil->id]);
    }

    public function test_so_admin_mexe_nos_perfis(): void
    {
        $compras = $this->contaCom(User::ROLE_COMPRAS, null);

        $this->actingAs($compras)->get(route('perfis.index'))->assertForbidden();
        $this->actingAs($compras)->post(route('perfis.store'), ['nome' => 'X', 'telas' => ['notas']])->assertForbidden();
    }

    // ─── Configurações › Usuários ────────────────────────────────────────────

    public function test_usuarios_escolhe_e_tira_o_perfil(): void
    {
        $perfil = $this->perfil('Compras', ['notas', 'cadastro']);

        $this->actingAs($this->admin)->post(route('usuarios.store'), [
            'name' => 'Comprador', 'email' => 'comprador@teste.com',
            'password' => 'senha-forte-1', 'password_confirmation' => 'senha-forte-1',
            'role' => User::ROLE_COMPRAS, 'perfil_acesso_id' => $perfil->id,
            'acesso_padaria' => false, 'acesso_cadastro' => false, 'perfil_cadastro' => 'comprador',
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'comprador@teste.com')->firstOrFail();
        $this->assertSame($perfil->id, $user->perfilDeAcesso()?->id);
        // O Cadastro abre pelo perfil, e a função da pessoa fica
        $this->assertTrue($user->ehCompradorDoCadastro());

        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['perfil_acesso_id' => null])
            ->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->perfilDeAcesso());

        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['perfil_acesso_id' => $perfil->id]);
        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['role' => User::ROLE_ADMIN]);
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->where('user_id', $user->id)->count());
    }

    public function test_usuarios_mostra_os_perfis(): void
    {
        $perfil = $this->perfil('Compras', ['notas']);
        $this->contaCom(User::ROLE_COMPRAS, $perfil);

        $this->actingAs($this->admin)->get(route('usuarios.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('perfis', 1)
                ->where('usuarios', fn ($lista) => collect($lista)->contains('perfil_acesso_id', $perfil->id)));
    }

    public function test_excluir_a_conta_leva_junto_o_perfil_dela(): void
    {
        $user = $this->contaCom(User::ROLE_COMPRAS, $this->perfil('Compras', ['notas']));

        $this->actingAs($this->admin)->delete(route('usuarios.destroy', $user))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->count());
    }
}
