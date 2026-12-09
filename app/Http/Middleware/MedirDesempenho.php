<?php

namespace App\Http\Middleware;

use App\Support\Desempenho\Faixas;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Mede cada acesso para o painel de desempenho: quanto tempo levou, quantas
 * consultas ao banco fez, quanta memória usou e se deu erro.
 *
 * Quase de graça para quem usa: a gravação acontece no terminate(), DEPOIS de
 * a resposta já ter ido para o navegador (o PHP-FPM entrega a página e só
 * então roda isto). É uma consulta só: soma o acesso na linha da tela daquela
 * janela de 5 minutos. Falha aqui nunca derruba nada: o acesso já foi servido.
 */
class MedirDesempenho
{
    private int $consultas = 0;

    private float $consultasMs = 0;

    /** @var list<array{ms:int, sql:string}> */
    private array $lentas = [];

    private bool $medindo = false;

    private bool $ouvindo = false;

    /**
     * É um singleton (AppServiceProvider): o terminate() precisa da MESMA
     * instância que contou as consultas no handle().
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('desempenho.ativo')) {
            $this->medindo = true;
            $this->consultas = 0;
            $this->consultasMs = 0;
            $this->lentas = [];

            if (! $this->ouvindo) {
                $this->ouvindo = true;
                $this->ouvirConsultas((int) config('desempenho.consulta_lenta_ms', 300));
            }
        }

        return $next($request);
    }

    private function ouvirConsultas(int $limite): void
    {
        DB::listen(function (QueryExecuted $consulta) use ($limite) {
                if (! $this->medindo) {
                    return;
                }
                $this->consultas++;
                $this->consultasMs += $consulta->time;
                if ($consulta->time >= $limite && count($this->lentas) < 5) {
                    $this->lentas[] = ['ms' => (int) round($consulta->time), 'sql' => mb_substr($consulta->sql, 0, 2000)];
                }
            });
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->medindo) {
            return;
        }
        // Daqui em diante as consultas são as do próprio registro: não contam.
        $this->medindo = false;

        try {
            $inicio = defined('LARAVEL_START') ? LARAVEL_START : (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
            $ms = max(0, (microtime(true) - $inicio) * 1000);
            $rota = $this->rota($request);
            $agora = now();
            $periodo = $agora->copy()->setMinute(intdiv($agora->minute, 5) * 5)->setSecond(0)->format('Y-m-d H:i:s');
            $erro = $response->getStatusCode() >= 500 ? 1 : 0;
            $faixa = Faixas::coluna($ms);
            $memoria = (int) ceil(memory_get_peak_usage(true) / 1048576);

            $chave = ['periodo' => $periodo, 'rota' => $rota, 'metodo' => $request->method()];
            $somar = fn () => DB::table('desempenho_requisicoes')->where($chave)->update([
                'acessos'        => DB::raw('acessos + 1'),
                'soma_ms'        => DB::raw('soma_ms + ' . (int) round($ms)),
                'max_ms'         => DB::raw('CASE WHEN max_ms < ' . (int) round($ms) . ' THEN ' . (int) round($ms) . ' ELSE max_ms END'),
                'erros'          => DB::raw("erros + {$erro}"),
                $faixa           => DB::raw("{$faixa} + 1"),
                'consultas'      => DB::raw('consultas + ' . $this->consultas),
                'consultas_ms'   => DB::raw('consultas_ms + ' . (int) round($this->consultasMs)),
                'memoria_max_mb' => DB::raw("CASE WHEN memoria_max_mb < {$memoria} THEN {$memoria} ELSE memoria_max_mb END"),
            ]);

            if (! $somar()) {
                try {
                    DB::table('desempenho_requisicoes')->insert($chave + [
                        'acessos' => 1, 'soma_ms' => (int) round($ms), 'max_ms' => (int) round($ms), 'erros' => $erro,
                        $faixa => 1, 'consultas' => $this->consultas, 'consultas_ms' => (int) round($this->consultasMs),
                        'memoria_max_mb' => $memoria,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Outro acesso da mesma tela criou a linha no mesmo instante
                    $somar();
                }
            }

            foreach ($this->lentas as $lenta) {
                DB::table('desempenho_consultas_lentas')->insert([
                    'criado_em' => $agora, 'ms' => $lenta['ms'], 'rota' => $rota, 'consulta' => $lenta['sql'],
                ]);
            }
        } catch (Throwable) {
            // Medir nunca pode atrapalhar: sem a tabela (no meio de um deploy) ou
            // com o banco ocupado, o acesso só não entra na conta.
        }
    }

    /** O nome da rota, ou o caminho com {parâmetros} (nunca ids nem dados). */
    private function rota(Request $request): string
    {
        $rota = $request->route();
        $nome = $rota?->getName() ?: ($rota ? '/' . ltrim($rota->uri(), '/') : 'sem rota');

        return mb_substr($nome, 0, 150);
    }
}
