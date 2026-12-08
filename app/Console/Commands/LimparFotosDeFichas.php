<?php

namespace App\Console\Commands;

use App\Models\FichaFoto;
use App\Support\Cadastro\FotosDaFicha;
use Illuminate\Console\Command;

/**
 * Apaga as fotos das fichas de cadastro cujo prazo acabou: 14 dias depois de
 * a ficha ser cadastrada ou rejeitada. A ficha e os dados dela ficam; só a
 * imagem sai do disco. Foto de ficha em aberto não tem prazo e nunca sai aqui.
 */
class LimparFotosDeFichas extends Command
{
    protected $signature = 'cadastro:limpar-fotos';

    protected $description = 'Apaga do disco as fotos de fichas resolvidas há mais de 14 dias';

    public function handle(): int
    {
        $fichas = [];
        $quantas = 0;

        FotosDaFicha::vencidas()->chunkById(200, function ($fotos) use (&$fichas, &$quantas) {
            foreach ($fotos as $foto) {
                /** @var FichaFoto $foto */
                $fichas[$foto->ficha_id] = true;
                $foto->apagarComArquivo();
                $quantas++;
            }
        });

        foreach (array_keys($fichas) as $id) {
            FotosDaFicha::recontar($id);
        }

        $this->info("{$quantas} foto(s) de fichas apagada(s).");

        return self::SUCCESS;
    }
}
