<?php

namespace App\Support\Desempenho;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mede o servidor: memória (e a troca em disco, o "swap"), carga do
 * processador, disco, tamanho do banco e a fila de tarefas.
 *
 * Lê o que o Linux já publica em /proc, sem programa extra rodando: a VM tem
 * 1 GB. Fora do Linux (no Windows, por exemplo) a parte da máquina fica vazia
 * e o resto funciona.
 */
final class Servidor
{
    /** Mede agora e guarda uma linha em desempenho_servidor (uma por minuto). */
    public static function gravar(): array
    {
        $medida = self::medir();
        DB::table('desempenho_servidor')->updateOrInsert(
            ['medido_em' => now()->startOfMinute()->format('Y-m-d H:i:s')],
            $medida,
        );

        return $medida;
    }

    public static function medir(): array
    {
        $memoria = self::memoria();
        $raiz = base_path();
        $total = @disk_total_space($raiz) ?: null;
        $livre = @disk_free_space($raiz) ?: null;

        return [
            'carga'            => self::carga(),
            'cpus'             => self::cpus(),
            'memoria_total_mb' => $memoria['total'] ?? null,
            'memoria_usada_mb' => $memoria['usada'] ?? null,
            'swap_total_mb'    => $memoria['swap_total'] ?? null,
            'swap_usada_mb'    => $memoria['swap_usada'] ?? null,
            'disco_total_gb'   => $total ? round($total / 1073741824, 1) : null,
            'disco_usado_gb'   => $total && $livre !== null ? round(($total - $livre) / 1073741824, 1) : null,
            'banco_mb'         => self::tamanhoDoBanco(),
            ...self::fila(),
        ];
    }

    /** @return array{total?:int, usada?:int, swap_total?:int, swap_usada?:int} */
    private static function memoria(): array
    {
        $texto = @file_get_contents('/proc/meminfo');
        if (! $texto) {
            return [];
        }
        preg_match_all('/^(\w+):\s+(\d+) kB/m', $texto, $m);
        $kb = array_combine($m[1], array_map('intval', $m[2]));
        if (! isset($kb['MemTotal'])) {
            return [];
        }
        // "Usada" = o que os programas ocupam (o cache de disco o Linux devolve quando precisa)
        $disponivel = $kb['MemAvailable'] ?? ($kb['MemFree'] ?? 0);

        return [
            'total'      => intdiv($kb['MemTotal'], 1024),
            'usada'      => intdiv($kb['MemTotal'] - $disponivel, 1024),
            'swap_total' => intdiv($kb['SwapTotal'] ?? 0, 1024),
            'swap_usada' => intdiv(($kb['SwapTotal'] ?? 0) - ($kb['SwapFree'] ?? 0), 1024),
        ];
    }

    private static function carga(): ?float
    {
        $texto = @file_get_contents('/proc/loadavg');

        return $texto ? round((float) explode(' ', $texto)[0], 2) : null;
    }

    private static function cpus(): ?int
    {
        $texto = @file_get_contents('/proc/cpuinfo');
        $n = $texto ? preg_match_all('/^processor\s*:/m', $texto) : 0;

        return $n ?: null;
    }

    private static function tamanhoDoBanco(): ?float
    {
        try {
            if (DB::getDriverName() === 'mysql') {
                $bytes = DB::selectOne(
                    'SELECT SUM(data_length + index_length) AS bytes FROM information_schema.tables WHERE table_schema = ?',
                    [DB::connection()->getDatabaseName()],
                )->bytes;

                return round(((float) $bytes) / 1048576, 1);
            }
            $arquivo = DB::connection()->getDatabaseName();

            return is_file($arquivo) ? round(filesize($arquivo) / 1048576, 1) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{fila_pendentes:?int, fila_mais_antiga_min:?int, fila_falhas:?int} */
    private static function fila(): array
    {
        try {
            $maisAntiga = DB::table('jobs')->min('available_at');

            return [
                'fila_pendentes'       => DB::table('jobs')->count(),
                'fila_mais_antiga_min' => $maisAntiga ? max(0, intdiv(time() - (int) $maisAntiga, 60)) : 0,
                'fila_falhas'          => DB::table('failed_jobs')->count(),
            ];
        } catch (Throwable) {
            return ['fila_pendentes' => null, 'fila_mais_antiga_min' => null, 'fila_falhas' => null];
        }
    }
}
