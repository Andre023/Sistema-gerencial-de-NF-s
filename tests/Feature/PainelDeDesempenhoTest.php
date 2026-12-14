<?php

namespace Tests\Feature;

use App\Models\Mensagem;
use App\Models\User;
use App\Services\Novidades;
use App\Support\Desempenho\Faixas;
use App\Support\Desempenho\Painel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Painel de desempenho: a medição de cada acesso (middleware), o servidor, o
 * semáforo, o aviso do Hipermon aos admins e a tela (só admin).
 */
class PainelDeDesempenhoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** Uma linha de medidas na última hora, com todos os acessos numa faixa. */
    private function acessos(int $quantos, string $faixa, int $maxMs, int $erros = 0, string $rota = 'notas.index'): void
    {
        DB::table('desempenho_requisicoes')->insert([
            'periodo' => now()->subMinutes(10)->startOfMinute()->format('Y-m-d H:i:s'), 'rota' => $rota, 'metodo' => 'GET',
            'acessos' => $quantos, 'soma_ms' => $quantos * $maxMs, 'max_ms' => $maxMs, 'erros' => $erros, $faixa => $quantos,
            'consultas' => $quantos * 12, 'consultas_ms' => $quantos * 30, 'memoria_max_mb' => 24,
        ]);
    }

    // ─── Medição de cada acesso ──────────────────────────────────────────────

    public function test_cada_acesso_entra_na_conta_da_tela(): void
    {
        config(['desempenho.ativo' => true]);

        $this->actingAs($this->admin)->get(route('notas.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('notas.index'))->assertOk();

        $linha = DB::table('desempenho_requisicoes')->where('rota', 'notas.index')->sole();
        $this->assertSame(2, (int) $linha->acessos);
        $this->assertSame(2, array_sum(array_map(fn ($c) => (int) $linha->$c, Faixas::COLUNAS)));
        $this->assertGreaterThan(0, (int) $linha->consultas);
        $this->assertGreaterThan(0, (int) $linha->memoria_max_mb);
    }

    public function test_consulta_lenta_e_guardada_sem_os_valores(): void
    {
        config(['desempenho.ativo' => true, 'desempenho.consulta_lenta_ms' => 0]);

        $this->actingAs($this->admin)->get(route('notas.index'))->assertOk();

        $lentas = DB::table('desempenho_consultas_lentas')->get();
        $this->assertGreaterThan(0, $lentas->count());
        $this->assertLessThanOrEqual(5, $lentas->count());
        $this->assertSame('notas.index', $lentas->first()->rota);
    }

    public function test_desligado_nao_mede_nada(): void
    {
        config(['desempenho.ativo' => false]);

        $this->actingAs($this->admin)->get(route('notas.index'))->assertOk();

        $this->assertSame(0, DB::table('desempenho_requisicoes')->count());
    }

    public function test_percentis_saem_das_faixas(): void
    {
        $contagens = ['ate_50' => 50, 'ate_100' => 40, 'ate_2000' => 10];

        $this->assertSame(50, Faixas::percentil($contagens, 0.5, 1900));
        $this->assertGreaterThan(1200, Faixas::percentil($contagens, 0.95, 1900));
        $this->assertLessThanOrEqual(1900, Faixas::percentil($contagens, 0.95, 1900));
        $this->assertNull(Faixas::percentil([], 0.5, 0));
        $this->assertSame('ate_300', Faixas::coluna(250.4));
        $this->assertSame('acima_5000', Faixas::coluna(9000));
    }

    // ─── O semáforo e o aviso ────────────────────────────────────────────────

    public function test_tudo_rapido_e_tudo_bem(): void
    {
        $this->acessos(100, 'ate_100', 90);

        $this->assertSame('bom', Painel::situacao()['nivel']);
    }

    public function test_acessos_lentos_e_servidor_apertado_ficam_vermelhos(): void
    {
        $this->acessos(30, 'acima_5000', 6200);
        DB::table('desempenho_servidor')->insert([
            'medido_em' => now()->startOfMinute(), 'memoria_total_mb' => 1000, 'memoria_usada_mb' => 960,
            'disco_total_gb' => 50, 'disco_usado_gb' => 41, 'fila_pendentes' => 0, 'fila_mais_antiga_min' => 0, 'fila_falhas' => 0,
        ]);

        $situacao = Painel::situacao();

        $this->assertSame('lento', $situacao['nivel']);
        $porChave = collect($situacao['motivos'])->keyBy('chave');
        $this->assertSame('lento', $porChave['p95']['nivel']);
        $this->assertSame('lento', $porChave['memoria']['nivel']);
        $this->assertSame('atencao', $porChave['disco']['nivel']);
    }

    public function test_poucos_acessos_nao_acendem_o_p95(): void
    {
        $this->acessos(3, 'acima_5000', 6000);

        $this->assertSame('bom', Painel::situacao()['nivel']);
    }

    public function test_hipermon_avisa_so_os_admins_e_nao_repete(): void
    {
        // Sem escolhidos (ver o teste abaixo), vai para todos os administradores.
        config(['desempenho.avisar_contas' => []]);
        $outro = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $this->acessos(30, 'acima_5000', 6200);
        $hipermon = User::hipermon();

        Painel::medirEAvisar();
        Painel::medirEAvisar();

        $avisos = Mensagem::where('user_id', $hipermon->id)->where('texto', 'like', Novidades::PREFIXO_DESEMPENHO . '%')->get();
        $this->assertCount(1, $avisos, 'um aviso por motivo a cada 3 horas');
        $this->assertTrue($avisos->first()->conversa->temParticipante($this->admin));
        $this->assertFalse($avisos->first()->conversa->temParticipante($outro));

        // E não aparece como "novidade" em Configurações › Novidades
        $this->assertSame([], Novidades::historico());
    }

    public function test_so_os_administradores_escolhidos_recebem_o_aviso(): void
    {
        $escolhido = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $outroAdmin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $naoAdmin = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $hipermon = User::hipermon();
        $quemRecebeu = fn () => Mensagem::where('user_id', $hipermon->id)->where('texto', 'like', Novidades::PREFIXO_DESEMPENHO . '%')->get()
            ->map(fn (Mensagem $m) => $m->conversa->participantes->firstWhere('id', '!=', $hipermon->id)->id)->sort()->values()->all();

        // Só o escolhido; quem não é administrador não recebe nem estando na lista.
        config(['desempenho.avisar_contas' => [$escolhido->id, $naoAdmin->id]]);
        Novidades::avisarAdmins(Novidades::PREFIXO_DESEMPENHO . ' teste 1');
        $this->assertSame([$escolhido->id], $quemRecebeu());

        // Nenhum escolhido é administrador (conta rebaixada): todos os administradores recebem.
        Mensagem::query()->delete();
        config(['desempenho.avisar_contas' => [$naoAdmin->id, 999999]]);
        Novidades::avisarAdmins(Novidades::PREFIXO_DESEMPENHO . ' teste 2');
        $this->assertSame(collect([$this->admin->id, $escolhido->id, $outroAdmin->id])->sort()->values()->all(), $quemRecebeu());

        // O padrão é a lista da produção (Administrador, André e Samuell).
        $this->assertSame([1, 5, 7], (require config_path('desempenho.php'))['avisar_contas']);
    }

    public function test_medir_grava_o_servidor(): void
    {
        $this->artisan('desempenho:medir')->assertSuccessful();

        $medida = DB::table('desempenho_servidor')->sole();
        $this->assertNotNull($medida->fila_pendentes);
        if (is_readable('/proc/meminfo')) {
            $this->assertGreaterThan(0, (int) $medida->memoria_total_mb);
        }
    }

    public function test_limpar_apaga_so_o_que_passou_do_prazo(): void
    {
        $this->acessos(5, 'ate_100', 80);
        DB::table('desempenho_requisicoes')->insert([
            'periodo' => now()->subDays(40)->format('Y-m-d H:i:s'), 'rota' => 'velha', 'metodo' => 'GET', 'acessos' => 1,
        ]);

        $this->artisan('desempenho:limpar')->assertSuccessful();

        $this->assertSame(['notas.index'], DB::table('desempenho_requisicoes')->pluck('rota')->all());
    }

    // ─── A tela ──────────────────────────────────────────────────────────────

    public function test_admin_ve_o_painel_e_os_dados(): void
    {
        $this->acessos(40, 'ate_300', 280);

        $this->actingAs($this->admin)->get(route('configuracoes.desempenho'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Configuracoes/Desempenho')
                ->where('dados.situacao.nivel', 'bom')
                ->where('dados.agora.acessos', 40)
                ->where('dados.telas.0.area', 'Fila de notas'));

        $this->actingAs($this->admin)->getJson(route('configuracoes.desempenho.dados', ['periodo' => '7d']))
            ->assertOk()
            ->assertJsonPath('periodo', '7d')
            ->assertJsonStructure(['situacao', 'agora', 'serie' => [['t', 'acessos', 'tipico_ms', 'p95_ms']], 'servidor', 'telas', 'consultas', 'tabelas', 'limites']);
    }

    public function test_so_admin_abre_o_painel(): void
    {
        $compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->actingAs($compras)->get(route('configuracoes.desempenho'))->assertForbidden();
        $this->actingAs($compras)->getJson(route('configuracoes.desempenho.dados'))->assertForbidden();
    }
}
