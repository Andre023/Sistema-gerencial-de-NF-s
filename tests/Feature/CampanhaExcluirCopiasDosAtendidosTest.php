<?php

namespace Tests\Feature;

use App\Console\Commands\ExcluirCopiasDosAtendidos;
use App\Models\CampanhaAcordo;
use App\Models\CampanhaAtendimento;
use App\Models\CampanhaNota;
use App\Models\User;
use App\Support\Campanha\RepetidosDaVirada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * campanha:excluir-copias-dos-atendidos (11/12/2026): o total da campanha
 * dobrou porque a lista de atendidos (metas da carta) virou acordo na virada.
 * Saem as cópias que ninguém mexeu depois da virada; ficam as do Hiper, as
 * mexidas depois e as cadastradas no sistema.
 */
class CampanhaExcluirCopiasDosAtendidosTest extends TestCase
{
    use RefreshDatabase;

    private const VIRADA = '2026-12-09 12:54:30';

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Ana Compras']);
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(17, 0));
    }

    /** Uma cópia da lista de atendidos como o trazer-atendidos deixou (carimbos da lista, não da cópia). */
    private function copia(string $fornecedor, float $valor, array $extra = []): CampanhaAcordo
    {
        $at = CampanhaAtendimento::create(['user_id' => $this->ana->id, 'fornecedor' => $fornecedor, 'chave' => Str::upper($fornecedor),
            'faturamento' => $valor * 50, 'investimento' => $valor, 'pago' => 0]);

        return CampanhaAcordo::create(array_merge([
            'fornecedor' => $fornecedor, 'chave' => Str::upper($fornecedor), 'comprador_id' => $this->ana->id, 'comprador_nome' => 'Ana Compras',
            'valor' => $valor, 'faturamento' => $valor * 50, 'observacoes' => 'Copiado da lista de atendidos da campanha.',
            'atendimento_id' => $at->id, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-11-10 09:00:00',
        ], $extra));
    }

    /** O estado depois da virada: um repetido escondido (marca o momento), o acordo do Hiper e as cópias. */
    private function cenario(): array
    {
        $this->copia('Repetido', 999, ['excluido_em' => self::VIRADA,
            'observacoes' => RepetidosDaVirada::comMotivo('Copiado da lista de atendidos da campanha.', 1)]);

        $hiper = CampanhaAcordo::create(['fornecedor' => 'Do Hiper', 'chave' => 'DO HIPER', 'valor' => 500, 'importado_de' => str_repeat('h', 24),
            'created_at' => '2026-10-02 10:00:00', 'updated_at' => '2026-10-02 10:00:00']);
        $novo = CampanhaAcordo::create(['fornecedor' => 'Cadastrado Depois', 'chave' => 'CADASTRADO DEPOIS', 'valor' => 700,
            'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-10 15:00:00']);

        $intocada = $this->copia('Intocada', 2000);
        $comParcelaDaLista = $this->copia('Com Parcela Da Lista', 1000);
        $comParcelaDaLista->pagamentos()->create(['uuid' => (string) Str::uuid(), 'valor' => 100, 'data' => '2026-10-20', 'forma' => 'outro',
            'importado_de' => 'atendimento-parcela:1', 'created_at' => '2026-10-20 10:00:00', 'updated_at' => '2026-10-20 10:00:00']);

        $editada = $this->copia('Editada Depois', 3000, ['updated_at' => '2026-12-10 11:00:00']);
        $comPagamento = $this->copia('Com Pagamento Novo', 4000);
        $comPagamento->pagamentos()->create(['uuid' => (string) Str::uuid(), 'valor' => 400, 'data' => '2026-12-10', 'forma' => 'pix']);
        $comNota = $this->copia('Com Nota', 5000);
        CampanhaNota::create(['acordo_id' => $comNota->id, 'fornecedor_nome' => 'Com Nota', 'data_compra' => '2026-12-10', 'valor_abatido' => 50]);
        $comPlano = $this->copia('Com Plano', 6000);
        $comPlano->parcelas()->create(['ordem' => 1, 'valor' => 6000, 'vencimento' => '2027-01-10', 'forma' => 'boleto']);

        return compact('hiper', 'novo', 'intocada', 'comParcelaDaLista', 'editada', 'comPagamento', 'comNota', 'comPlano');
    }

    public function test_simular_nao_grava_e_mostra_o_total_previsto(): void
    {
        $this->cenario();
        $antes = CampanhaAcordo::orderBy('id')->get()->toArray();

        $this->artisan('campanha:excluir-copias-dos-atendidos', ['--simular' => true])
            ->expectsOutputToContain('09/12/2026 12:54:30')
            ->expectsOutputToContain('R$ 22.200,00')   // visíveis antes: 500 + 700 + 2000 + 1000 + 3000 + 4000 + 5000 + 6000
            ->expectsOutputToContain('R$ 19.200,00')   // depois: saem a intocada e a da parcela da lista
            ->expectsOutputToContain('Simulação: nada foi gravado.')
            ->assertSuccessful();

        $this->assertEquals($antes, CampanhaAcordo::orderBy('id')->get()->toArray());
    }

    public function test_exclui_so_as_copias_que_ninguem_mexeu_e_desfazer_volta_igual(): void
    {
        $c = $this->cenario();
        $antes = CampanhaAcordo::orderBy('id')->get()->keyBy('id');
        $atendidos = \DB::table('campanha_atendimentos')->orderBy('id')->get()->toArray();
        $csv = storage_path('framework/testing/excluir-copias.csv');

        $this->artisan('campanha:excluir-copias-dos-atendidos', ['--csv' => $csv])->assertSuccessful();

        foreach (['intocada', 'comParcelaDaLista'] as $sai) {
            $a = $c[$sai]->fresh();
            $this->assertNotNull($a->excluido_em, "{$sai} sai da conta.");
            $this->assertStringContainsString(ExcluirCopiasDosAtendidos::MOTIVO, $a->observacoes);
            $this->assertStringStartsWith('Copiado da lista de atendidos da campanha.', $a->observacoes);
            $this->assertEquals($antes[$a->id]->updated_at, $a->updated_at, 'O carimbo não muda: é ele que diz quem mexeu depois.');
            $this->assertTrue($a->ativo, 'Só esconde; ativo fica como estava.');
        }
        foreach (['hiper', 'novo', 'editada', 'comPagamento', 'comNota', 'comPlano'] as $fica) {
            $this->assertEquals($antes[$c[$fica]->id]->toArray(), $c[$fica]->fresh()->toArray(), "{$fica} fica como estava.");
        }
        $this->assertEquals(19200, CampanhaAcordo::visiveis()->sum('valor'));
        $this->assertEquals($atendidos, \DB::table('campanha_atendimentos')->orderBy('id')->get()->toArray(), 'A lista original não muda.');

        $planilha = file_get_contents($csv);
        $this->assertStringContainsString('Intocada', $planilha);
        $this->assertStringContainsString('Fica: tem nota da campanha ligada', $planilha);
        $this->assertStringContainsString('Fica: foi editado em 10/12/2026 11:00', $planilha);
        unlink($csv);

        // Rodar de novo não mexe em mais nada.
        $this->artisan('campanha:excluir-copias-dos-atendidos')->assertSuccessful();
        $this->assertEquals(19200, CampanhaAcordo::visiveis()->sum('valor'));

        // A volta deixa tudo como antes, inclusive as observações e os carimbos.
        $this->artisan('campanha:excluir-copias-dos-atendidos', ['--desfazer' => true])
            ->expectsOutputToContain('2 acordo(s) voltaram')->assertSuccessful();
        foreach (CampanhaAcordo::orderBy('id')->get() as $a) {
            $this->assertEquals($antes[$a->id]->toArray(), $a->toArray());
        }
    }

    public function test_sem_o_momento_da_virada_pede_o_corte(): void
    {
        $copia = $this->copia('Sem Virada', 1000);

        $this->artisan('campanha:excluir-copias-dos-atendidos')->expectsOutputToContain('--corte')->assertFailed();
        $this->assertNull($copia->fresh()->excluido_em);

        $this->artisan('campanha:excluir-copias-dos-atendidos', ['--corte' => self::VIRADA])->assertSuccessful();
        $this->assertNotNull($copia->fresh()->excluido_em);
    }
}
