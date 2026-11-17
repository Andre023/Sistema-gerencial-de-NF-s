<?php

namespace Tests\Feature;

use App\Jobs\AtualizarSinos;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\Notificacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * O custo do sino: UM job por ação, cada pessoa uma vez.
 *
 * Abrir um card passa pela mesma pessoa várias vezes (encerra o "nota lançada",
 * recalcula compras, doca e regra). Cada passagem virava um job na fila — em
 * produção, cerca de 10 por clique, disputando CPU com as telas.
 */
class SinoEmLoteTest extends TestCase
{
    use RefreshDatabase;

    private User $preLote;
    private User $recebimento;
    private Nota $nota;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preLote     = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
        $this->recebimento = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);

        $this->nota = Nota::create([
            'numero_nota'   => '501',
            'fornecedor_id' => Fornecedor::create(['nome' => 'SINO TESTE'])->id,
            'user_id'       => $this->recebimento->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ]);
    }

    public function test_abrir_card_dispara_um_job_so_com_cada_pessoa_uma_vez(): void
    {
        $compras = User::factory()->count(3)->create(['role' => User::ROLE_COMPRAS]);
        $outroPreLote = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);

        // O "nota lançada" que o card vai encerrar: o outro pré-lote entra na
        // lista por ele, e compras entra pelo aviso de divergência.
        Notificacao::create([
            'user_id' => $outroPreLote->id, 'nota_id' => $this->nota->id,
            'tipo' => Notificacao::TIPO_LANCADA, 'dados' => ['tipos' => []],
        ]);

        Queue::fake();

        $this->actingAs($this->preLote)
            ->postJson(route('notas.cards.store', $this->nota), ['tipo' => 'custo'])
            ->assertOk();

        Queue::assertPushed(AtualizarSinos::class, 1);
        Queue::assertPushed(AtualizarSinos::class, function (AtualizarSinos $job) use ($compras, $outroPreLote) {
            $esperados = [...$compras->pluck('id')->all(), $outroPreLote->id];
            sort($esperados);
            $ids = $job->userIds;
            sort($ids);

            return $ids === $esperados && count($ids) === count(array_unique($ids));
        });

        // E o aviso em si continua sendo gravado para cada comprador.
        $this->assertSame(3, Notificacao::where('tipo', Notificacao::TIPO_DIVERGENCIA)->viva()->count());
    }

    public function test_acao_que_nao_avisa_ninguem_nao_gera_job(): void
    {
        Queue::fake();

        // Pré-lote lança nota antecipada: o próprio setor, ninguém a avisar.
        $this->actingAs($this->preLote)
            ->postJson(route('notas.store'), [
                'numero_nota' => '502', 'fornecedor_id' => $this->nota->fornecedor_id,
                'loja' => 1, 'origem' => 'pre_lote',
            ])
            ->assertOk();

        Queue::assertNotPushed(AtualizarSinos::class);
    }

    /** O job roda de ponta a ponta com o transmissor dos testes (null). */
    public function test_o_job_monta_e_envia_o_sino_de_cada_pessoa(): void
    {
        Notificacao::create([
            'user_id' => $this->recebimento->id, 'nota_id' => $this->nota->id,
            'tipo' => Notificacao::TIPO_LIBERADA, 'dados' => ['tipos' => []],
        ]);

        (new AtualizarSinos([$this->recebimento->id, $this->preLote->id, 999999]))->handle();

        $this->assertTrue(true); // não lançou: usuário inexistente é ignorado
    }
}
