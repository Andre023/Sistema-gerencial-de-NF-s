<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A prova de que nenhum dado que já existia mudou.
 *
 *   php artisan dados:conferir --salvar=arquivo.json     (antes)
 *   php artisan dados:conferir --comparar=arquivo.json   (depois)
 *
 * "Salvar" tira uma fotografia de cada tabela do banco: a estrutura (colunas e
 * índices) e o conteúdo (quantas linhas e uma impressão digital de todas elas,
 * calculada linha a linha). "Comparar" tira a fotografia de novo e confere,
 * tabela por tabela, que nada do que existia antes mudou: nenhuma tabela
 * sumiu, nenhuma coluna mudou, nenhuma linha entrou, saiu ou foi alterada.
 * Tabelas novas aparecem listadas, e podem.
 *
 * O deploy.sh usa as duas pontas em volta das migrations, com o site em
 * manutenção (ninguém mexendo). Se a comparação acusa diferença, o deploy para
 * e o site fica em manutenção até alguém olhar.
 *
 * Exceções, que mudam sozinhas e não são dado de ninguém: sessões, cache e a
 * fila de tarefas (só a estrutura delas é conferida); e `migrations`, que
 * PRECISA ganhar linhas (as antigas têm de continuar lá). --permitir=a,b_*
 * libera o conteúdo de outras tabelas (é o que a importação do Hiper usa para
 * as tabelas que ela preenche).
 *
 * Só lê o banco. Lê em pedaços de 1.000 linhas: a VM tem 1 GB.
 */
class ConferirDados extends Command
{
    protected $signature = 'dados:conferir
        {--salvar= : Arquivo onde guardar a fotografia de agora (antes de mexer)}
        {--comparar= : Fotografia de antes, para conferir que nada mudou}
        {--permitir= : Tabelas cujo conteúdo pode mudar, separadas por vírgula (aceita *)}';

    protected $description = 'Fotografa as tabelas do banco e confere depois que nada do que existia mudou';

    /** Mudam sozinhas e não são dado de ninguém: só a estrutura é conferida. */
    private const VOLATEIS = [
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        // As medidas do painel de desempenho
        'desempenho_requisicoes', 'desempenho_consultas_lentas', 'desempenho_servidor',
    ];

    public function handle(): int
    {
        $salvar = $this->option('salvar');
        $comparar = $this->option('comparar');

        if (! $salvar && ! $comparar) {
            $this->error('Use --salvar=arquivo.json (antes) ou --comparar=arquivo.json (depois).');

            return self::FAILURE;
        }

        $inicio = microtime(true);
        $this->line('→ Fotografando as tabelas do banco (só leitura)...');
        $agora = $this->fotografia();
        $this->line(sprintf('  %d tabelas, %s linhas, em %.1f s.', count($agora['tabelas']), number_format(array_sum(array_column($agora['tabelas'], 'linhas')), 0, ',', '.'), microtime(true) - $inicio));

        if ($salvar) {
            File::ensureDirectoryExists(dirname($salvar));
            File::put($salvar, json_encode($agora, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->info("✓ Fotografia guardada em {$salvar}.");

            return self::SUCCESS;
        }

        if (! is_file($comparar)) {
            $this->error("Não achei a fotografia de antes: {$comparar}");

            return self::FAILURE;
        }

        return $this->comparar(json_decode(File::get($comparar), true), $agora);
    }

    private function comparar(array $antes, array $agora): int
    {
        $permitidas = array_filter(array_map('trim', explode(',', (string) $this->option('permitir'))));
        $podeMudar = fn (string $t) => in_array($t, self::VOLATEIS, true)
            || collect($permitidas)->contains(fn ($p) => Str::is($p, $t));

        $erros = [];
        $iguais = 0;

        foreach ($antes['tabelas'] as $tabela => $foto) {
            $hoje = $agora['tabelas'][$tabela] ?? null;

            if (! $hoje) {
                $erros[] = "{$tabela}: a tabela SUMIU.";
                continue;
            }

            if ($hoje['estrutura'] !== $foto['estrutura']) {
                $erros[] = "{$tabela}: a estrutura mudou (colunas ou índices). " . $this->diferencaDeColunas($foto['colunas'], $hoje['colunas']);
                continue;
            }

            if ($tabela === 'migrations') {
                $sumiram = array_diff($foto['migrations'], $hoje['migrations']);
                if ($sumiram) {
                    $erros[] = 'migrations: sumiram registros de migrations antigas: ' . implode(', ', $sumiram);
                    continue;
                }
                $novas = array_values(array_diff($hoje['migrations'], $foto['migrations']));
                if ($novas) {
                    $this->line('  Migrations novas aplicadas: ' . implode(', ', $novas));
                }
                $iguais++;
                continue;
            }

            if ($podeMudar($tabela)) {
                $iguais++;
                continue;
            }

            if ($hoje['linhas'] !== $foto['linhas']) {
                $erros[] = "{$tabela}: tinha {$foto['linhas']} linhas, agora tem {$hoje['linhas']}.";
            } elseif ($hoje['digital'] !== $foto['digital']) {
                $erros[] = "{$tabela}: as {$foto['linhas']} linhas são as mesmas em número, mas o conteúdo mudou.";
            } else {
                $iguais++;
            }
        }

        $novas = array_values(array_diff(array_keys($agora['tabelas']), array_keys($antes['tabelas'])));
        if ($novas) {
            $this->line('  Tabelas novas (podem): ' . implode(', ', $novas));
        }

        if ($erros) {
            $this->newLine();
            foreach ($erros as $erro) {
                $this->error("  ✗ {$erro}");
            }
            $this->error('✗ ' . count($erros) . ' tabela(s) que já existiam mudaram. Pare e confira antes de seguir.');

            return self::FAILURE;
        }

        $this->info("✓ Nada do que já existia mudou: as {$iguais} tabelas de antes estão iguais (estrutura e conteúdo, linha a linha).");

        return self::SUCCESS;
    }

    // ─── A fotografia ────────────────────────────────────────────────────────

    private function fotografia(): array
    {
        $tabelas = [];

        foreach ($this->tabelasDoBanco() as $tabela) {
            $colunas = collect(Schema::getColumns($tabela))
                ->map(fn ($c) => [$c['name'], $c['type'], (bool) $c['nullable'], $c['default'], (bool) ($c['auto_increment'] ?? false)])
                ->all();
            $indices = collect(Schema::getIndexes($tabela))
                ->map(fn ($i) => [$i['name'], $i['columns'], (bool) $i['unique'], (bool) $i['primary']])
                ->sortBy(fn ($i) => $i[0])->values()->all();

            $foto = [
                'colunas'   => array_map(fn ($c) => "{$c[0]} {$c[1]}" . ($c[2] ? ' null' : ''), $colunas),
                'estrutura' => sha1(json_encode([$colunas, $indices])),
                'linhas'    => DB::table($tabela)->count(),
            ];

            if ($tabela === 'migrations') {
                $foto['migrations'] = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
            } elseif (! in_array($tabela, self::VOLATEIS, true)) {
                $foto['digital'] = $this->digital($tabela, $colunas, $indices);
            }

            $tabelas[$tabela] = $foto;
        }

        ksort($tabelas);

        return ['banco' => DB::connection()->getDatabaseName(), 'em' => now()->toIso8601String(), 'tabelas' => $tabelas];
    }

    /** As tabelas deste banco (no MySQL, só as do banco em uso, não as de outros bancos do servidor). */
    private function tabelasDoBanco(): array
    {
        $schema = DB::getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;

        return collect(Schema::getTables($schema))
            ->pluck('name')
            ->reject(fn ($n) => str_starts_with($n, 'sqlite_'))
            ->unique()->values()->all();
    }

    /**
     * A impressão digital do conteúdo: um hash de todas as linhas, na ordem da
     * chave primária. Lê em pedaços, sem carregar a tabela inteira na memória.
     */
    private function digital(string $tabela, array $colunas, array $indices): string
    {
        $nomes = array_column($colunas, 0);
        $primaria = collect($indices)->firstWhere(3, true)[1] ?? null;
        $hash = hash_init('sha1');

        $porId = $primaria && count($primaria) === 1
            && collect($colunas)->contains(fn ($c) => $c[0] === $primaria[0] && $c[4]);

        if ($porId) {
            foreach (DB::table($tabela)->select($nomes)->lazyById(1000, $primaria[0]) as $linha) {
                hash_update($hash, json_encode(array_values((array) $linha)) . "\n");
            }
        } else {
            $ordem = $primaria ?: $nomes;
            $consulta = DB::table($tabela)->select($nomes);
            foreach ($ordem as $coluna) {
                $consulta->orderBy($coluna);
            }
            $consulta->chunk(1000, function ($linhas) use ($hash) {
                foreach ($linhas as $linha) {
                    hash_update($hash, json_encode(array_values((array) $linha)) . "\n");
                }
            });
        }

        return hash_final($hash);
    }

    private function diferencaDeColunas(array $antes, array $agora): string
    {
        $sairam = array_diff($antes, $agora);
        $entraram = array_diff($agora, $antes);
        $partes = [];
        if ($sairam) {
            $partes[] = 'antes: ' . implode(', ', $sairam);
        }
        if ($entraram) {
            $partes[] = 'agora: ' . implode(', ', $entraram);
        }

        return $partes ? '(' . implode(' | ', $partes) . ')' : '(índices)';
    }
}
