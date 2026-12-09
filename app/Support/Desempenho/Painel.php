<?php

namespace App\Support\Desempenho;

use App\Services\Novidades;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Os números do painel de desempenho e o semáforo (tudo bem / atenção / lento).
 *
 * As contas grandes são feitas no banco (somas por janela de 5 minutos), e só
 * o resultado chega ao PHP: 30 dias são no máximo 8.640 linhas.
 */
final class Painel
{
    /** Período => [duração em horas, tamanho de cada ponto do gráfico em minutos] */
    public const PERIODOS = [
        '1h'  => [1, 5],
        '24h' => [24, 15],
        '7d'  => [168, 60],
        '30d' => [720, 360],
    ];

    /** O nome que as pessoas conhecem, pelo começo do nome da rota. */
    private const AREAS = [
        'notas.' => 'Fila de notas', 'devolucoes.' => 'Devoluções', 'padaria.' => 'Padaria',
        'campanha.' => 'Campanha', 'cadastro.' => 'Cadastro de produtos', 'ficha-publica.' => 'Ficha pública',
 'conversas.' => 'Chat', 'notificacoes.' => 'Sino',
        'estatisticas.' => 'Estatísticas', 'dossie.' => 'Fornecedores', 'cotacao.' => 'Cotação',
        'configuracoes.' => 'Configurações', 'usuarios.' => 'Configurações', 'perfis.' => 'Configurações',
        'fornecedores.' => 'Configurações', 'prioridades.' => 'Prioridades', 'profile.' => 'Perfil da conta',
        'hiper.' => 'Histórico do Hiper', 'login' => 'Entrar', '/login' => 'Entrar', 'logout' => 'Sair', '/logout' => 'Sair',
        'dashboard' => 'Início', 'password.' => 'Senha', '/setor' => 'Painel do setor', 'solicitacoes.setor.' => 'Painel do setor',
        'solicitacoes.publico.' => 'Pedido sem login', 'solicitacoes.' => 'Solicitações',
        '/broadcasting' => 'Tempo real (avisos ao vivo)',
    ];

    public static function dados(string $periodo): array
    {
        [$horas, $passo] = self::PERIODOS[$periodo] ?? self::PERIODOS['24h'];
        $fim = CarbonImmutable::now();
        $inicio = $fim->subHours($horas);

        return [
            'periodo'   => array_key_exists($periodo, self::PERIODOS) ? $periodo : '24h',
            'situacao'  => self::situacao(),
            'agora'     => self::agora(),
            'serie'     => self::serie($inicio, $fim, $passo),
            'servidor'  => self::servidor($inicio, $fim, $passo),
            'telas'     => self::telas($inicio),
            'consultas' => self::consultasLentas($inicio),
            'tabelas'   => self::tabelas(),
            'limites'   => config('desempenho.limites'),
            'medidoEm'  => $fim->toIso8601String(),
        ];
    }

    // ─── O semáforo ──────────────────────────────────────────────────────────

    /**
     * Como está o sistema agora: o pior nível entre os motivos, e os motivos em
     * linguagem de gente. Olha a última hora de acessos e a última medida do
     * servidor.
     *
     * @return array{nivel:string, motivos:list<array{chave:string,nivel:string,texto:string}>}
     */
    public static function situacao(): array
    {
        $l = config('desempenho.limites');
        $hora = self::resumo(CarbonImmutable::now()->subHour());
        $srv = DB::table('desempenho_servidor')->where('medido_em', '>=', now()->subMinutes(30))->orderByDesc('medido_em')->first();
        $motivos = [];
        $add = function (string $chave, bool $lento, bool $atencao, string $texto) use (&$motivos) {
            if ($lento || $atencao) {
                $motivos[] = ['chave' => $chave, 'nivel' => $lento ? 'lento' : 'atencao', 'texto' => $texto];
            }
        };

        if ($hora['acessos'] >= $l['acessos_minimos'] && $hora['p95_ms'] !== null) {
            $add('p95', $hora['p95_ms'] >= $l['p95_lento_ms'], $hora['p95_ms'] >= $l['p95_atencao_ms'],
                'Os 5% acessos mais lentos da última hora levaram ' . self::tempo($hora['p95_ms']) . ' ou mais.');
        }
        if ($hora['acessos'] > 0) {
            $pct = 100 * $hora['erros'] / $hora['acessos'];
            $add('erros', $pct >= $l['erros_lento_pct'], $pct >= $l['erros_atencao_pct'],
                "{$hora['erros']} acesso(s) com erro do servidor na última hora (" . number_format($pct, 1, ',', '') . '%).');
        }
        if ($srv && $srv->memoria_total_mb) {
            $pct = 100 * $srv->memoria_usada_mb / $srv->memoria_total_mb;
            $add('memoria', $pct >= $l['memoria_lento_pct'], $pct >= $l['memoria_atencao_pct'],
                'Memória do servidor em ' . round($pct) . "% ({$srv->memoria_usada_mb} de {$srv->memoria_total_mb} MB).");
        }
        if ($srv && $srv->disco_total_gb > 0) {
            $pct = 100 * $srv->disco_usado_gb / $srv->disco_total_gb;
            $add('disco', $pct >= $l['disco_lento_pct'], $pct >= $l['disco_atencao_pct'],
                'Disco em ' . round($pct) . '% (' . number_format((float) $srv->disco_usado_gb, 1, ',', '') . ' de ' . number_format((float) $srv->disco_total_gb, 1, ',', '') . ' GB).');
        }
        if ($srv && $srv->fila_mais_antiga_min !== null && $srv->fila_pendentes > 0) {
            $add('fila', $srv->fila_mais_antiga_min >= 3 * $l['fila_parada_min'], $srv->fila_mais_antiga_min >= $l['fila_parada_min'],
                "Fila de tarefas parada: {$srv->fila_pendentes} esperando, a mais antiga há {$srv->fila_mais_antiga_min} min (avisos do sino podem atrasar).");
        }

        $nivel = collect($motivos)->contains('nivel', 'lento') ? 'lento' : ($motivos ? 'atencao' : 'bom');

        return ['nivel' => $nivel, 'motivos' => $motivos];
    }

    /**
     * Chamado a cada 5 minutos (routes/console.php): mede o servidor e, se
     * algo está vermelho, o Hipermon avisa os administradores no chat — no
     * máximo uma vez a cada X horas por motivo, para não virar barulho.
     */
    public static function medirEAvisar(): void
    {
        Servidor::gravar();

        $novos = collect(self::situacao()['motivos'])
            ->where('nivel', 'lento')
            ->filter(fn ($m) => Cache::add('desempenho:aviso:' . $m['chave'], true, now()->addHours((int) config('desempenho.aviso_a_cada_horas', 3))))
            ->values();

        if ($novos->isEmpty()) {
            return;
        }

        $texto = Novidades::PREFIXO_DESEMPENHO . " O sistema está lento ou perto do limite:\n"
            . $novos->map(fn ($m) => '• ' . $m['texto'])->implode("\n")
            . "\nVeja em Configurações › Desempenho.";

        try {
            Novidades::avisarAdmins($texto);
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ─── Os números ──────────────────────────────────────────────────────────

    /** Acessos, erros, típico e p95 desde um instante (todas as telas). */
    private static function resumo(CarbonImmutable $desde): array
    {
        $linha = (array) DB::table('desempenho_requisicoes')
            ->where('periodo', '>=', $desde->format('Y-m-d H:i:s'))
            ->selectRaw(self::somas())
            ->first();

        return self::percentis($linha);
    }

    private static function agora(): array
    {
        $hora = self::resumo(CarbonImmutable::now()->subHour());
        $srv = DB::table('desempenho_servidor')->orderByDesc('medido_em')->first();

        return [
            'acessos'   => $hora['acessos'],
            'erros'     => $hora['erros'],
            'tipico_ms' => $hora['tipico_ms'],
            'p95_ms'    => $hora['p95_ms'],
            'servidor'  => $srv ? [
                'medido_em'   => CarbonImmutable::parse($srv->medido_em)->toIso8601String(),
                'carga'       => $srv->carga !== null ? (float) $srv->carga : null,
                'cpus'        => $srv->cpus,
                'memoria'     => $srv->memoria_total_mb ? ['usada' => $srv->memoria_usada_mb, 'total' => $srv->memoria_total_mb] : null,
                'swap'        => $srv->swap_total_mb ? ['usada' => $srv->swap_usada_mb, 'total' => $srv->swap_total_mb] : null,
                'disco'       => $srv->disco_total_gb ? ['usado' => (float) $srv->disco_usado_gb, 'total' => (float) $srv->disco_total_gb] : null,
                'banco_mb'    => $srv->banco_mb !== null ? (float) $srv->banco_mb : null,
                'fila'        => ['pendentes' => $srv->fila_pendentes, 'mais_antiga_min' => $srv->fila_mais_antiga_min, 'falhas' => $srv->fila_falhas],
            ] : null,
        ];
    }

    /** Os pontos do gráfico de tempo de resposta: típico e p95 por janela. */
    private static function serie(CarbonImmutable $inicio, CarbonImmutable $fim, int $passo): array
    {
        $linhas = DB::table('desempenho_requisicoes')
            ->where('periodo', '>=', $inicio->format('Y-m-d H:i:s'))
            ->groupBy('periodo')
            ->orderBy('periodo')
            ->selectRaw('periodo, ' . self::somas())
            ->get();

        $grupos = [];
        foreach ($linhas as $l) {
            $chave = self::janela(CarbonImmutable::parse($l->periodo), $passo);
            $grupos[$chave] = self::juntar($grupos[$chave] ?? null, (array) $l);
        }

        $pontos = [];
        for ($t = self::janela($inicio, $passo); $t <= $fim->getTimestamp(); $t += $passo * 60) {
            $p = isset($grupos[$t]) ? self::percentis($grupos[$t]) : null;
            $pontos[] = [
                't'         => CarbonImmutable::createFromTimestamp($t, config('app.timezone'))->toIso8601String(),
                'acessos'   => $p['acessos'] ?? 0,
                'erros'     => $p['erros'] ?? 0,
                'tipico_ms' => $p['tipico_ms'] ?? null,
                'p95_ms'    => $p['p95_ms'] ?? null,
            ];
        }

        return $pontos;
    }

    /** Memória, carga e disco, na mesma janela do gráfico (média de cada janela). */
    private static function servidor(CarbonImmutable $inicio, CarbonImmutable $fim, int $passo): array
    {
        $linhas = DB::table('desempenho_servidor')->where('medido_em', '>=', $inicio->format('Y-m-d H:i:s'))->orderBy('medido_em')->get();

        $grupos = [];
        foreach ($linhas as $l) {
            $chave = self::janela(CarbonImmutable::parse($l->medido_em), $passo);
            $g = $grupos[$chave] ?? ['n' => 0, 'mem' => 0, 'memN' => 0, 'carga' => null];
            $g['n']++;
            if ($l->memoria_total_mb) {
                $g['mem'] += 100 * $l->memoria_usada_mb / $l->memoria_total_mb;
                $g['memN']++;
            }
            if ($l->carga !== null) {
                $g['carga'] = max($g['carga'] ?? 0, (float) $l->carga);
            }
            $grupos[$chave] = $g;
        }

        $pontos = [];
        for ($t = self::janela($inicio, $passo); $t <= $fim->getTimestamp(); $t += $passo * 60) {
            $g = $grupos[$t] ?? null;
            $pontos[] = [
                't'           => CarbonImmutable::createFromTimestamp($t, config('app.timezone'))->toIso8601String(),
                'memoria_pct' => $g && $g['memN'] ? round($g['mem'] / $g['memN'], 1) : null,
                'carga'       => $g['carga'] ?? null,
            ];
        }

        return $pontos;
    }

    /** As telas mais lentas do período (pelos 5% acessos mais lentos). */
    private static function telas(CarbonImmutable $inicio): array
    {
        return DB::table('desempenho_requisicoes')
            ->where('periodo', '>=', $inicio->format('Y-m-d H:i:s'))
            ->groupBy('rota', 'metodo')
            ->selectRaw('rota, metodo, ' . self::somas())
            ->get()
            ->map(function ($l) {
                $p = self::percentis((array) $l);

                return [
                    'rota'                => $l->rota,
                    'metodo'              => $l->metodo,
                    'area'                => self::area($l->rota),
                    'acessos'             => $p['acessos'],
                    'erros'               => $p['erros'],
                    'tipico_ms'           => $p['tipico_ms'],
                    'p95_ms'              => $p['p95_ms'],
                    'max_ms'              => (int) $l->max_ms,
                    'consultas_por_acesso' => $p['acessos'] ? round($l->consultas / $p['acessos'], 1) : 0,
                    'banco_ms_por_acesso' => $p['acessos'] ? (int) round($l->consultas_ms / $p['acessos']) : 0,
                    'memoria_max_mb'      => (int) $l->memoria_max_mb,
                ];
            })
            ->sortByDesc(fn ($t) => [$t['p95_ms'] ?? 0, $t['acessos']])
            ->take(12)
            ->values()
            ->all();
    }

    private static function consultasLentas(CarbonImmutable $inicio): array
    {
        return DB::table('desempenho_consultas_lentas')
            ->where('criado_em', '>=', $inicio->format('Y-m-d H:i:s'))
            ->groupBy('consulta', 'rota')
            ->selectRaw('consulta, rota, COUNT(*) as vezes, MAX(ms) as max_ms, ROUND(AVG(ms)) as media_ms, MAX(criado_em) as ultima')
            ->orderByDesc('ultima')
            ->limit(15)
            ->get()
            ->map(fn ($c) => [
                'sql'      => $c->consulta,
                'rota'     => $c->rota,
                'area'     => self::area($c->rota),
                'vezes'    => (int) $c->vezes,
                'max_ms'   => (int) $c->max_ms,
                'media_ms' => (int) $c->media_ms,
                'ultima'   => CarbonImmutable::parse($c->ultima)->toIso8601String(),
            ])
            ->all();
    }

    /** As maiores tabelas do banco (só no MySQL). */
    private static function tabelas(): array
    {
        if (DB::getDriverName() !== 'mysql') {
            return [];
        }

        return collect(DB::select(
            'SELECT table_name AS nome, table_rows AS linhas, ROUND((data_length + index_length) / 1048576, 1) AS mb
               FROM information_schema.tables WHERE table_schema = ? ORDER BY (data_length + index_length) DESC LIMIT 8',
            [DB::connection()->getDatabaseName()],
        ))->map(fn ($t) => ['nome' => $t->nome, 'linhas' => (int) $t->linhas, 'mb' => (float) $t->mb])->all();
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private static function somas(): string
    {
        $faixas = collect(Faixas::COLUNAS)->map(fn ($c) => "SUM({$c}) as {$c}")->implode(', ');

        return "SUM(acessos) as acessos, SUM(erros) as erros, SUM(soma_ms) as soma_ms, MAX(max_ms) as max_ms, SUM(consultas) as consultas, SUM(consultas_ms) as consultas_ms, MAX(memoria_max_mb) as memoria_max_mb, {$faixas}";
    }

    private static function juntar(?array $a, array $b): array
    {
        if (! $a) {
            return $b;
        }
        foreach ($b as $k => $v) {
            if ($k === 'periodo') {
                continue;
            }
            $a[$k] = in_array($k, ['max_ms', 'memoria_max_mb'], true) ? max((int) $a[$k], (int) $v) : (int) $a[$k] + (int) $v;
        }

        return $a;
    }

    private static function percentis(array $l): array
    {
        $max = (int) ($l['max_ms'] ?? 0);

        return [
            'acessos'   => (int) ($l['acessos'] ?? 0),
            'erros'     => (int) ($l['erros'] ?? 0),
            'tipico_ms' => Faixas::percentil($l, 0.5, $max),
            'p95_ms'    => Faixas::percentil($l, 0.95, $max),
        ];
    }

    /** O início da janela de N minutos em que o instante cai (como timestamp). */
    private static function janela(CarbonImmutable $t, int $minutos): int
    {
        $segundos = $minutos * 60;
        $local = $t->getTimestamp() + $t->getOffset();

        return intdiv($local, $segundos) * $segundos - $t->getOffset();
    }

    private static function area(string $rota): string
    {
        foreach (self::AREAS as $prefixo => $nome) {
            if (str_starts_with($rota, $prefixo)) {
                return $nome;
            }
        }

        return 'Outras';
    }

    private static function tempo(int $ms): string
    {
        return $ms >= 1000 ? number_format($ms / 1000, 1, ',', '') . ' s' : "{$ms} ms";
    }
}
