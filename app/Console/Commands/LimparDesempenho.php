<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** A faxina do painel de desempenho: apaga as medidas mais velhas que o prazo. */
class LimparDesempenho extends Command
{
    protected $signature = 'desempenho:limpar';

    protected $description = 'Apaga as medidas do painel de desempenho mais velhas que o prazo (config/desempenho.php)';

    public function handle(): int
    {
        $limite = now()->subDays((int) config('desempenho.dias', 30))->format('Y-m-d H:i:s');

        $apagadas = DB::table('desempenho_requisicoes')->where('periodo', '<', $limite)->delete()
            + DB::table('desempenho_consultas_lentas')->where('criado_em', '<', $limite)->delete()
            + DB::table('desempenho_servidor')->where('medido_em', '<', $limite)->delete();

        $this->info("Medidas antigas apagadas: {$apagadas}.");

        return self::SUCCESS;
    }
}
