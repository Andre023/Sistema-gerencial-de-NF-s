<?php

namespace App\Console\Commands;

use App\Support\Desempenho\Painel;
use Illuminate\Console\Command;

/**
 * Mede o servidor (memória, disco, carga, banco, fila) e, se algo está
 * vermelho, o Hipermon avisa os administradores. Roda a cada 5 minutos pelo
 * agendador (routes/console.php).
 */
class MedirDesempenho extends Command
{
    protected $signature = 'desempenho:medir';

    protected $description = 'Mede o servidor para o painel de desempenho e avisa os admins se estiver lento';

    public function handle(): int
    {
        Painel::medirEAvisar();
        $situacao = Painel::situacao();
        $this->line('Situação: ' . ['bom' => 'tudo bem', 'atencao' => 'atenção', 'lento' => 'LENTO'][$situacao['nivel']]);
        foreach ($situacao['motivos'] as $motivo) {
            $this->line("  • {$motivo['texto']}");
        }

        return self::SUCCESS;
    }
}
