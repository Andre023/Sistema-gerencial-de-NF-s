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
 * Conta sem perfil (e o Solicitante) só vê as Solicitações; o admin vê tudo.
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

    /** Conta com o perfil dado (ou sem perfil nenhum). */
    private function contaCom(string $papel, ?PerfilAcesso $perfil): User
    {
        $user = User::factory()->semPerfil()->create(['role' => $papel]);
        if ($perfil) {
            $user->perfisDeAcesso()->attach($perfil->id);
        }

        return $user->fresh();
    }

    // ─── Sem perfil e Solicitante: só Solicitações ───────────────────────────

    public function test_conta_sem_perfil_so_ve_solicitacoes(): void
    {
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, null);

        $this->actingAs($user)->get('/')->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($user)->get(route('solicitacoes.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.can.verFila', false)
                ->where('auth.can.usarSolicitacoes', true)
                ->where('auth.can.usarDevolucoes', false)
                ->where('auth.can.usarPadaria', false));

        $this->actingAs($user)->get(route('notas.index'))
            ->assertRedirect(route('solicitacoes.index'))
            ->assertSessionHas('erro');
        $this->actingAs($user)->get(route('estatisticas.index'))->assertForbidden();
    }

    public function test_visitante_sem_perfil_so_ve_solicitacoes(): void
    {
        $user = $this->contaCom(User::ROLE_VISITANTE, null);

        $this->actingAs($user)->get('/')->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($user)->get(route('notas.index'))->assertRedirect(route('solicitacoes.index'));
    }

    public function test_solicitante_so_ve_solicitacoes_mesmo_com_perfil(): void
    {
        $solicitante = $this->contaCom(User::ROLE_SOLICITANTE, $this->perfil('Tudo', ['notas', 'padaria', 'solicitacoes']));

        $this->assertNull($solicitante->perfilDeAcesso());
        $this->actingAs($solicitante)->get('/')->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($solicitante)->get(route('solicitacoes.index'))->assertOk();
        $this->actingAs($solicitante)->get(route('notas.index'))->assertRedirect(route('solicitacoes.index'));
        $this->actingAs($solicitante)->get(route('padaria.inicio'))->assertForbidden();
        $this->assertFalse($solicitante->podeLancarNota());
        $this->assertFalse($solicitante->podeMarcarFornecedores());
    }

    public function test_sem_a_fila_no_perfil_as_acoes_da_fila_dao_403(): void
    {
        $user = $this->contaCom(User::ROLE_PRE_LOTE, null);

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
    }

    // ─── Perfil-padrão do papel: o acesso de antes dos perfis ────────────────

    public function test_perfil_padrao_do_papel_e_o_acesso_de_antes(): void
    {
        Configuracao::definirCampanhaAtiva(true);

        $recebimento = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $compras     = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $visitante   = User::factory()->create(['role' => User::ROLE_VISITANTE]);

        $this->assertSame('Recebimento', $recebimento->perfilDeAcesso()->nome);
        $this->assertTrue($recebimento->podeVerFila());
        $this->assertTrue($recebimento->podeUsarDevolucoes());
        $this->assertFalse($recebimento->podeVerEstatisticas());

        $this->assertTrue($compras->podeVerEstatisticas());
        $this->assertTrue($compras->podeUsarCampanha());
        $this->assertTrue($compras->podeUsarCotacao());
        $this->assertFalse($compras->podeUsarDevolucoes());
        $this->assertFalse($compras->podeUsarPadaria());

        $this->assertTrue($visitante->podeVerFila());
        $this->assertFalse($visitante->podeInteragir());
        $this->actingAs($visitante)->get('/')->assertRedirect(route('notas.index'));
    }

    public function test_perfis_iniciais_dao_a_cada_conta_o_acesso_que_ela_tinha(): void
    {
        $rec1 = $this->contaCom(User::ROLE_RECEBIMENTO, null);
        $rec2 = $this->contaCom(User::ROLE_RECEBIMENTO, null);
        $padeira = $this->contaCom(User::ROLE_RECEBIMENTO, null);
        UsuarioAcesso::create(['user_id' => $padeira->id, 'padaria' => true]);
        $compras = $this->contaCom(User::ROLE_COMPRAS, null);
        UsuarioAcesso::create(['user_id' => $compras->id, 'cadastro' => true, 'perfil_cadastro' => 'comprador']);
        $visitante = $this->contaCom(User::ROLE_VISITANTE, null);
        UsuarioAcesso::create(['user_id' => $visitante->id, 'padaria' => true]);
        $jaTinha = $this->contaCom(User::ROLE_PRE_LOTE, $escolhido = $this->perfil('Escolhido', ['solicitacoes']));

        (require database_path('migrations/2026_12_13_100100_perfis_iniciais.php'))->up();

        $nome = fn (User $u) => $u->fresh()->perfilDeAcesso()?->nome;
        $this->assertSame('Recebimento', $nome($rec1));
        $this->assertSame('Recebimento', $nome($rec2));
        $this->assertSame('Recebimento + Padaria', $nome($padeira));
        $this->assertSame('Compras + Cadastro', $nome($compras));
        $this->assertSame('Visitante', $nome($visitante));   // visitante nunca teve Padaria
        $this->assertSame('Escolhido', $nome($jaTinha));     // quem já tinha perfil fica como está
        $this->assertNull($this->admin->fresh()->perfilDeAcesso());

        $this->assertSame(['notas', 'devolucoes', 'padaria', 'solicitacoes'], PerfilAcesso::where('nome', 'Recebimento + Padaria')->value('telas'));
        $this->assertSame(['notas', 'campanha', 'cadastro', 'solicitacoes', 'estatisticas', 'dossie', 'cotacao'], PerfilAcesso::where('nome', 'Compras + Cadastro')->value('telas'));
        $this->assertTrue($compras->fresh()->ehCompradorDoCadastro());
        $this->assertTrue($padeira->fresh()->podeUsarPadaria());
        $this->assertFalse($visitante->fresh()->podeUsarPadaria());
    }

    // ─── Com perfil, as telas vêm do perfil ──────────────────────────────────

    public function test_perfil_abre_telas_que_o_papel_sozinho_nao_abria(): void
    {
        Configuracao::definirCampanhaAtiva(true);
        $perfil = $this->perfil('Setor Compras', ['notas', 'padaria', 'campanha', 'cadastro', 'solicitacoes', 'estatisticas', 'dossie', 'cotacao']);
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, $perfil);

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

    public function test_perfil_sem_solicitacoes_fecha_solicitacoes(): void
    {
        $user = $this->contaCom(User::ROLE_RECEBIMENTO, $this->perfil('Doca', ['notas', 'devolucoes']));

        $this->actingAs($user)->get(route('solicitacoes.index'))->assertRedirect(route('notas.index'));
        $this->assertTrue($user->podeUsarDevolucoes());
    }

    public function test_campanha_desligada_continua_fechada_mesmo_no_perfil(): void
    {
        Configuracao::definirCampanhaAtiva(false);
        $user = $this->contaCom(User::ROLE_COMPRAS, $this->perfil('Setor Compras', ['notas', 'campanha']));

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
        $preLoteComFila = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
        $preLoteSemFila = $this->contaCom(User::ROLE_PRE_LOTE, null);
        $recebimento    = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);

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
            // 9: Caminhões saiu dos perfis em 17/12/2026 (é liberada por pessoa em Configurações › Caminhões).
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
        $perfil = $this->perfil('Setor Compras', ['notas']);
        $this->contaCom(User::ROLE_COMPRAS, $perfil);

        $this->actingAs($this->admin)->delete(route('perfis.destroy', $perfil))->assertSessionHasErrors('perfil');
        $this->assertDatabaseHas('perfis_acesso', ['id' => $perfil->id]);
    }

    public function test_so_admin_mexe_nos_perfis(): void
    {
        $compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->actingAs($compras)->get(route('perfis.index'))->assertForbidden();
        $this->actingAs($compras)->post(route('perfis.store'), ['nome' => 'X', 'telas' => ['notas']])->assertForbidden();
    }

    // ─── Configurações › Usuários ────────────────────────────────────────────

    public function test_usuarios_escolhe_e_tira_o_perfil(): void
    {
        $perfil = $this->perfil('Setor Compras', ['notas', 'cadastro']);

        $this->actingAs($this->admin)->post(route('usuarios.store'), [
            'name' => 'Comprador', 'email' => 'comprador@teste.com',
            'password' => 'senha-forte-1', 'password_confirmation' => 'senha-forte-1',
            'role' => User::ROLE_COMPRAS, 'perfil_acesso_id' => $perfil->id, 'perfil_cadastro' => 'comprador',
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'comprador@teste.com')->firstOrFail();
        $this->assertSame($perfil->id, $user->perfilDeAcesso()?->id);
        // O Cadastro abre pelo perfil, e a função é da pessoa
        $this->assertTrue($user->ehCompradorDoCadastro());

        // Sem perfil: só Solicitações, e a função no Cadastro some junto
        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['perfil_acesso_id' => null])
            ->assertSessionHasNoErrors();
        $user = $user->fresh();
        $this->assertNull($user->perfilDeAcesso());
        $this->assertNull($user->acesso->perfil_cadastro);

        // Virar admin apaga o perfil
        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['perfil_acesso_id' => $perfil->id]);
        $this->actingAs($this->admin)->patch(route('usuarios.update', $user), ['role' => User::ROLE_ADMIN]);
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->where('user_id', $user->id)->count());
    }

    public function test_criar_solicitante_ignora_o_perfil(): void
    {
        $perfil = $this->perfil('Setor Compras', ['notas']);

        $this->actingAs($this->admin)->post(route('usuarios.store'), [
            'name' => 'Pessoa da loja', 'email' => 'loja@teste.com',
            'password' => 'senha-forte-1', 'password_confirmation' => 'senha-forte-1',
            'role' => User::ROLE_SOLICITANTE, 'perfil_acesso_id' => $perfil->id,
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'loja@teste.com')->firstOrFail();
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->where('user_id', $user->id)->count());
        $this->actingAs($user)->get('/')->assertRedirect(route('solicitacoes.index'));
    }

    public function test_usuarios_mostra_os_perfis(): void
    {
        $perfil = $this->perfil('Setor Compras', ['notas']);
        $this->contaCom(User::ROLE_COMPRAS, $perfil);

        $this->actingAs($this->admin)->get(route('usuarios.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('papeis', fn ($papeis) => collect($papeis)->contains(User::ROLE_SOLICITANTE))
                ->where('perfis', fn ($perfis) => collect($perfis)->contains('nome', 'Setor Compras'))
                ->where('usuarios', fn ($lista) => collect($lista)->contains('perfil_acesso_id', $perfil->id)));
    }

    public function test_excluir_a_conta_leva_junto_o_perfil_dela(): void
    {
        $user = $this->contaCom(User::ROLE_COMPRAS, $this->perfil('Setor Compras', ['notas']));

        $this->actingAs($this->admin)->delete(route('usuarios.destroy', $user))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->where('user_id', $user->id)->count());
    }
}
