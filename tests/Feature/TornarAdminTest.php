<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** usuarios:tornar-admin — o passo à mão do dia do merge. */
class TornarAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_conta_vira_admin_e_o_perfil_sai_junto(): void
    {
        $conta = User::factory()->create(['role' => User::ROLE_COMPRAS, 'email' => 'pessoa@empresa.test']);
        $this->assertNotNull($conta->perfilDeAcesso());

        $this->artisan('usuarios:tornar-admin', ['email' => '  PESSOA@Empresa.test '])
            ->expectsOutputToContain('papel compras → admin')
            ->assertSuccessful();

        $conta = $conta->fresh();
        $this->assertTrue($conta->isAdmin());
        $this->assertSame(0, DB::table('usuario_perfil_acesso')->where('user_id', $conta->id)->count());
        $this->actingAs($conta)->get(route('perfis.index'))->assertOk();
    }

    public function test_quem_ja_e_admin_fica_como_esta(): void
    {
        User::factory()->create(['role' => User::ROLE_ADMIN, 'email' => 'chefe@empresa.test']);

        $this->artisan('usuarios:tornar-admin', ['email' => 'chefe@empresa.test'])
            ->expectsOutputToContain('já é admin')
            ->assertSuccessful();
    }

    public function test_email_que_nao_existe_e_o_hipermon_sao_recusados(): void
    {
        $this->artisan('usuarios:tornar-admin', ['email' => 'ninguem@empresa.test'])->assertFailed();
        $this->artisan('usuarios:tornar-admin', ['email' => User::HIPERMON_EMAIL])->assertFailed();

        $this->assertFalse(User::hipermon()->fresh()->isAdmin());
    }
}
