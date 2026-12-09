<?php

namespace App\Support\Desempenho;

/**
 * As faixas de tempo de resposta (em ms) e a estimativa dos percentis.
 *
 * Guardar o tempo de cada acesso custaria uma linha por clique; guardar só a
 * média esconde justamente os acessos lentos. O meio-termo: contar quantos
 * acessos caíram em cada faixa (até 50 ms, até 100 ms...). Com isso dá para
 * estimar o tempo "típico" (mediana) e o dos 5% mais lentos (p95) com boa
 * precisão, interpolando dentro da faixa.
 */
final class Faixas
{
    /** Limite superior de cada faixa, em ms (a última vai até o máximo medido). */
    public const LIMITES = [50, 100, 200, 300, 500, 800, 1200, 2000, 3000, 5000];

    public const COLUNAS = ['ate_50', 'ate_100', 'ate_200', 'ate_300', 'ate_500', 'ate_800', 'ate_1200', 'ate_2000', 'ate_3000', 'ate_5000', 'acima_5000'];

    /** A coluna da faixa em que um tempo cai. */
    public static function coluna(float $ms): string
    {
        foreach (self::LIMITES as $i => $limite) {
            if ($ms <= $limite) {
                return self::COLUNAS[$i];
            }
        }

        return 'acima_5000';
    }

    /**
     * O percentil (0.5 = típico, 0.95 = os 5% mais lentos), estimado das faixas.
     *
     * @param  array<string,int|string>  $contagens  coluna => quantos
     */
    public static function percentil(array $contagens, float $q, int $maxMs): ?int
    {
        $total = array_sum(array_map(fn ($c) => (int) ($contagens[$c] ?? 0), self::COLUNAS));
        if ($total === 0) {
            return null;
        }

        $alvo = $q * $total;
        $acumulado = 0;
        $inicio = 0;

        foreach (self::COLUNAS as $i => $coluna) {
            $n = (int) ($contagens[$coluna] ?? 0);
            $fim = self::LIMITES[$i] ?? max($maxMs, 5000);

            if ($n > 0 && $acumulado + $n >= $alvo) {
                $dentro = ($alvo - $acumulado) / $n;
                $estimado = $inicio + $dentro * ($fim - $inicio);

                // Nunca acima do maior tempo medido de verdade
                return (int) round($maxMs > 0 ? min($estimado, $maxMs) : $estimado);
            }

            $acumulado += $n;
            $inicio = $fim;
        }

        return $maxMs;
    }
}
