<?php

namespace App\Support\Cadastro;

use Carbon\CarbonInterface;

/**
 * Números do painel das fichas. Veio do Hiper Compras (fichaEstatisticas.js).
 *
 * Recebe as fichas do período já lidas (só as colunas que importam) e devolve
 * tudo pronto para a tela: indicadores, tempo até tratar por faixa, espera das
 * pendentes, recebidas × tratadas por dia, mapa de dia da semana × hora, e os
 * quadros por fornecedor e por quem tratou. As horas são as de Brasília.
 */
final class EstatisticasFichas
{
    private const HORA = 3600000;
    private const DIA = 24 * self::HORA;

    public const FAIXAS = [
        ['key' => 'ate1h',  'label' => 'Até 1 hora',     'max' => self::HORA],
        ['key' => 'ate4h',  'label' => '1 a 4 horas',    'max' => 4 * self::HORA],
        ['key' => 'ate1d',  'label' => '4 a 24 horas',   'max' => self::DIA],
        ['key' => 'ate3d',  'label' => '1 a 3 dias',     'max' => 3 * self::DIA],
        ['key' => 'ate7d',  'label' => '3 a 7 dias',     'max' => 7 * self::DIA],
        ['key' => 'mais7d', 'label' => 'Mais de 7 dias', 'max' => PHP_INT_MAX],
    ];

    private static function faixa(int $ms): string
    {
        foreach (self::FAIXAS as $f) {
            if ($ms < $f['max']) {
                return $f['key'];
            }
        }

        return 'mais7d';
    }

    private static function media(array $v): ?float
    {
        return $v ? array_sum($v) / count($v) : null;
    }

    private static function mediana(array $v): ?float
    {
        if (! $v) {
            return null;
        }
        sort($v);
        $meio = intdiv(count($v), 2);

        return count($v) % 2 ? $v[$meio] : ($v[$meio - 1] + $v[$meio]) / 2;
    }

    /**
     * @param  iterable<object>  $fichas  linhas com razao, cnpj, status, created_at, tratado_em, tratado_por
     */
    public static function calcular(iterable $fichas, CarbonInterface $agora, ?CarbonInterface $inicio = null): array
    {
        $agoraMs = $agora->getTimestampMs();
        $tz = 'America/Sao_Paulo';
        $tempos = [];
        $porStatus = ['pendente' => 0, 'espera' => 0, 'cadastrado' => 0, 'rejeitado' => 0];
        $fornecedores = [];
        $responsaveis = [];
        $dias = [];
        $horas = [];
        $tempoFaixas = array_fill_keys(array_column(self::FAIXAS, 'key'), 0);
        $esperaFaixas = $tempoFaixas;
        $maisAntiga = null;
        $total = 0;

        $dia = function (string $chave) use (&$dias) {
            $dias[$chave] ??= ['data' => $chave, 'recebidas' => 0, 'tratadas' => 0];
        };

        foreach ($fichas as $f) {
            $criadaEm = \Carbon\Carbon::parse($f->created_at);
            $criada = $criadaEm->getTimestampMs();
            $total++;

            $status = array_key_exists($f->status, $porStatus) ? $f->status : 'pendente';
            $porStatus[$status]++;

            $cnpj = CnpjFicha::normalizar($f->cnpj ?? '');
            $chave = $cnpj ?: (Texto::chave($f->razao ?? '') ?: 'sem-fornecedor');
            $fornecedores[$chave] ??= [
                'chave' => $chave, 'razao' => ($f->razao ?? '') ?: 'Fornecedor não informado', 'cnpj' => $f->cnpj ?? '',
                'total' => 0, 'pendentes' => 0, 'emEspera' => 0, 'cadastradas' => 0, 'rejeitadas' => 0, 'tempos' => [],
            ];
            $forn = &$fornecedores[$chave];
            if (! $forn['cnpj'] && ($f->cnpj ?? '')) {
                $forn['cnpj'] = $f->cnpj;
            }
            $forn['total']++;

            $local = $criadaEm->copy()->setTimezone($tz);
            $dia($local->toDateString());
            $dias[$local->toDateString()]['recebidas']++;
            $chaveHora = $local->dayOfWeekIso . ':' . $local->hour;
            $horas[$chaveHora] = ($horas[$chaveHora] ?? 0) + 1;

            if ($status === 'pendente') {
                $forn['pendentes']++;
                $esperaFaixas[self::faixa(max(0, $agoraMs - $criada))]++;
                if (! $maisAntiga || $criada < $maisAntiga['criada']) {
                    $maisAntiga = ['criada' => $criada, 'razao' => $forn['razao']];
                }
                unset($forn);
                continue;
            }
            if ($status === 'espera') {
                $forn['emEspera']++;
                unset($forn);
                continue;
            }

            $status === 'cadastrado' ? $forn['cadastradas']++ : $forn['rejeitadas']++;

            if (! $f->tratado_em) {
                unset($forn);
                continue;
            }
            $tratadaEm = \Carbon\Carbon::parse($f->tratado_em);
            $demora = max(0, $tratadaEm->getTimestampMs() - $criada);
            $tempos[] = $demora;
            $forn['tempos'][] = $demora;
            $tempoFaixas[self::faixa($demora)]++;
            $diaTratada = $tratadaEm->copy()->setTimezone($tz)->toDateString();
            $dia($diaTratada);
            $dias[$diaTratada]['tratadas']++;
            unset($forn);

            $nome = trim((string) ($f->tratado_por ?? '')) ?: 'Não identificado';
            $responsaveis[$nome] ??= ['nome' => $nome, 'tratadas' => 0, 'cadastradas' => 0, 'rejeitadas' => 0, 'tempos' => []];
            $responsaveis[$nome]['tratadas']++;
            $status === 'cadastrado' ? $responsaveis[$nome]['cadastradas']++ : $responsaveis[$nome]['rejeitadas']++;
            $responsaveis[$nome]['tempos'][] = $demora;
        }

        ksort($dias);

        $porFornecedor = array_map(function (array $f) {
            $tempos = $f['tempos'];
            unset($f['tempos']);

            return $f + ['tempoMedioMs' => self::media($tempos), 'comTempo' => count($tempos)];
        }, array_values($fornecedores));
        usort($porFornecedor, fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['razao'], $b['razao']));

        $porResponsavel = array_map(function (array $r) {
            $tempos = $r['tempos'];
            unset($r['tempos']);

            return $r + ['tempoMedioMs' => self::media($tempos)];
        }, array_values($responsaveis));
        usort($porResponsavel, fn($a, $b) => $b['tratadas'] <=> $a['tratadas'] ?: strcmp($a['nome'], $b['nome']));

        return [
            'agora'  => $agora->toIso8601String(),
            'inicio' => $inicio?->toIso8601String(),
            'kpis'   => [
                'total'                   => $total,
                'pendentes'               => $porStatus['pendente'],
                'emEspera'                => $porStatus['espera'],
                'cadastradas'             => $porStatus['cadastrado'],
                'rejeitadas'              => $porStatus['rejeitado'],
                'tratadas'                => $porStatus['cadastrado'] + $porStatus['rejeitado'],
                'fornecedores'            => count($fornecedores),
                'tempoMedioMs'            => self::media($tempos),
                'tempoMedianoMs'          => self::mediana($tempos),
                'maisRapidaMs'            => $tempos ? min($tempos) : null,
                'maisLentaMs'             => $tempos ? max($tempos) : null,
                'comTempo'                => count($tempos),
                'maisAntigaPendenteMs'    => $maisAntiga ? max(0, $agoraMs - $maisAntiga['criada']) : null,
                'maisAntigaPendenteRazao' => $maisAntiga['razao'] ?? '',
            ],
            'porStatus'    => $porStatus,
            'porDia'       => array_values($dias),
            'porHora'      => collect($horas)->map(function (int $t, string $chave) {
                [$diaSemana, $hora] = array_map('intval', explode(':', $chave));

                return ['diaSemana' => $diaSemana, 'hora' => $hora, 'total' => $t];
            })->values()->all(),
            'tempoFaixas'  => array_map(fn($f) => ['key' => $f['key'], 'label' => $f['label'], 'total' => $tempoFaixas[$f['key']]], self::FAIXAS),
            'esperaFaixas' => array_map(fn($f) => ['key' => $f['key'], 'label' => $f['label'], 'total' => $esperaFaixas[$f['key']]], self::FAIXAS),
            'porFornecedor'  => $porFornecedor,
            'porResponsavel' => $porResponsavel,
        ];
    }
}
