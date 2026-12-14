<?php

namespace Tests\Feature;

use App\Jobs\AtualizarSinos;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\Notificacao;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Exceptions;
use Pusher\ApiErrorException;
use Pusher\Pusher;
use Tests\TestCase;

/**
 * O Reverb recusa o pedido HTTP maior que 10.000 bytes ("Payload too large").
 * Com 10 sinos de ~5.000 bytes num lote só, o lote inteiro era recusado e
 * ninguém nele recebia o sino ao vivo (14/12/2026: mais de 1.700 erros num dia).
 */
class SinoTamanhoDoLoteTest extends TestCase
{
    use RefreshDatabase;

    /** Corpo de cada chamada que chegou ao "Reverb" de mentira. */
    private array $corpos = [];

    private function usarReverbDeMentira(): void
    {
        $corpos = &$this->corpos;

        // O Pusher de verdade monta o corpo; só a ida pela rede é trocada por
        // uma conta que recusa como o Reverb recusa (pedido inteiro > 10.000).
        $pusher = new class('chave', 'segredo', '1', $corpos) extends Pusher {
            public function __construct(string $k, string $s, string $a, private array &$corpos)
            {
                parent::__construct($k, $s, $a);
            }

            public function post(string $path, $body, array $params = [])
            {
                if (strlen($body) + 600 > 10_000) {
                    throw new ApiErrorException('Payload too large.', 413);
                }
                $this->corpos[] = $body;

                return (object) [];
            }
        };

        Broadcast::extend('reverb-de-mentira', fn() => new PusherBroadcaster($pusher));
        config([
            'broadcasting.default' => 'reverb-de-mentira',
            'broadcasting.connections.reverb-de-mentira' => ['driver' => 'reverb-de-mentira'],
        ]);
    }

    /** Uma pessoa com a lista do sino cheia de nomes compridos (~5.000 bytes). */
    private function pessoaComSinoCheio(int $i): User
    {
        $user = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        for ($n = 0; $n < Notificacao::LIMITE_LISTA; $n++) {
            $nota = Nota::create([
                'numero_nota'   => (string) (10_000 + $i * 100 + $n),
                'fornecedor_id' => Fornecedor::create(['nome' => "DISTRIBUIDORA DE ALIMENTOS E BEBIDAS AÇÃO {$i}-{$n} LTDA"])->id,
                'user_id'       => $user->id,
                'loja'          => 1,
                'origem'        => 'recebimento',
            ]);
            Notificacao::create([
                'user_id' => $user->id, 'nota_id' => $nota->id,
                'tipo' => Notificacao::TIPO_DIVERGENCIA,
                'dados' => ['tipos' => ['custo', 'cadastro'], 'autor' => 'Fulano de Tal da Silva'],
            ]);
        }

        return $user;
    }

    public function test_dez_sinos_cheios_chegam_todos_sem_passar_do_limite(): void
    {
        $this->usarReverbDeMentira();
        $pessoas = collect(range(1, 10))->map(fn($i) => $this->pessoaComSinoCheio($i));

        // Do jeito antigo (um lote de 10), esse corpo passava de 10.000 bytes.
        $antigo = json_encode(['batch' => $pessoas->map(fn($u) => [
            'name' => 'NotificacoesAtualizadas',
            'data' => json_encode(\App\Services\Notificador::paraUsuario($u)),
            'channel' => 'private-usuario.' . $u->id,
        ])->all()]);
        $this->assertGreaterThan(10_000, strlen($antigo));

        Exceptions::fake();

        (new AtualizarSinos($pessoas->pluck('id')->all()))->handle();

        Exceptions::assertNothingReported();
        $this->assertGreaterThan(1, count($this->corpos), 'foi dividido em mais de um lote');

        $canais = [];
        foreach ($this->corpos as $corpo) {
            $this->assertLessThanOrEqual(AtualizarSinos::limiteDoCorpo(), strlen($corpo));
            $lote = json_decode($corpo, true)['batch'];
            $this->assertLessThanOrEqual(10, count($lote));
            foreach ($lote as $evento) {
                $canais[] = $evento['channel'];
                // A lista chega inteira: cada sino coube sozinho.
                $this->assertCount(Notificacao::LIMITE_LISTA, json_decode($evento['data'], true)['itens']);
            }
        }

        $esperados = $pessoas->map(fn($u) => 'private-usuario.' . $u->id)->sort()->values()->all();
        sort($canais);
        $this->assertSame($esperados, $canais, 'cada pessoa recebeu o seu sino, uma vez');
    }

    public function test_um_lote_recusado_nao_impede_os_outros(): void
    {
        $this->usarReverbDeMentira();
        $pessoas = collect(range(1, 3))->map(fn($i) => $this->pessoaComSinoCheio($i));

        // O primeiro lote é recusado; os outros não podem ir junto com ele.
        $tentativas = 0;
        $pusher = new class('chave', 'segredo', '1', $tentativas) extends Pusher {
            public function __construct(string $k, string $s, string $a, private int &$tentativas)
            {
                parent::__construct($k, $s, $a);
            }

            public function post(string $path, $body, array $params = [])
            {
                if (++$this->tentativas === 1) {
                    throw new ApiErrorException('Payload too large.', 413);
                }

                return (object) [];
            }
        };
        Broadcast::extend('reverb-de-mentira', fn() => new PusherBroadcaster($pusher));
        Broadcast::purge('reverb-de-mentira');

        Exceptions::fake();

        (new AtualizarSinos($pessoas->pluck('id')->all()))->handle();

        // O erro fica no log, e os outros lotes seguiram mesmo assim.
        Exceptions::assertReported(fn(ApiErrorException $e) => $e->getMessage() === 'Payload too large.');
        $this->assertGreaterThan(1, $tentativas);
    }

    public function test_um_sino_que_nao_cabe_sozinho_vai_com_a_lista_encurtada(): void
    {
        $itens = array_fill(0, 15, ['fornecedor' => str_repeat('X', 400)]);
        $evento = ['channel' => 'private-usuario.1', 'name' => 'NotificacoesAtualizadas', 'data' => ['pendentes' => 15, 'itens' => $itens, 'ativas' => true]];

        $lotes = AtualizarSinos::lotes([$evento], 3_000);

        $this->assertCount(1, $lotes);
        $enviado = $lotes[0][0];
        $this->assertSame(15, $enviado['data']['pendentes'], 'o contador continua certo');
        $this->assertNotEmpty($enviado['data']['itens']);
        $this->assertLessThan(15, count($enviado['data']['itens']));
        $this->assertLessThanOrEqual(3_000, strlen(json_encode(['batch' => [[
            'name' => $enviado['name'], 'data' => json_encode($enviado['data']), 'channel' => $enviado['channel'],
        ]]])));
    }
}
