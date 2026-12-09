<?php

namespace App\Console\Commands;

use App\Models\CampanhaAcordo;
use App\Support\Campanha\PosicaoDoAcordo;
use App\Support\Campanha\RepetidosDaVirada;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Os fornecedores que estavam nas duas listas da campanha (Hiper Compras e
 * lista de atendidos), e o que ficou valendo na virada: o acordo do Hiper.
 *
 *   php artisan campanha:repetidos                       (a lista na tela)
 *   php artisan campanha:repetidos --csv=arquivo.csv     (a planilha, para o Excel)
 *   php artisan campanha:repetidos --valer-o-dos-atendidos=123
 *       (no fornecedor do acordo 123, que veio da lista de atendidos: passa a
 *        valer ele, e o do Hiper é que fica escondido)
 *
 * Nada é apagado: "escondido" é o acordo excluído da tela, com o motivo nas
 * observações, e a troca pode ser desfeita com o mesmo comando ao contrário.
 */
class RepetidosDaCampanha extends Command
{
    protected $signature = 'campanha:repetidos
        {--csv= : Grava a planilha neste arquivo (separada por ponto e vírgula, abre no Excel)}
        {--valer-o-dos-atendidos= : Id do acordo copiado da lista de atendidos que deve voltar a valer}
        {--valer-o-do-hiper= : Id do acordo do Hiper que deve voltar a valer (desfaz a troca)}';

    protected $description = 'Lista os fornecedores que estavam nas duas listas da campanha e troca qual acordo vale';

    public function handle(): int
    {
        if ($id = $this->option('valer-o-dos-atendidos')) {
            return $this->trocar((int) $id, dosAtendidos: true);
        }
        if ($id = $this->option('valer-o-do-hiper')) {
            return $this->trocar((int) $id, dosAtendidos: false);
        }

        $linhas = RepetidosDaVirada::casos()->map(function (array $caso) {
            /** @var CampanhaAcordo $at */
            $at = $caso['dos_atendidos'];
            $hiper = $caso['do_hiper'];

            return [
                'Fornecedor'                     => $at->fornecedor,
                'Acordo da lista do André (id)'  => $at->id,
                'Comprador (lista do André)'     => $at->comprador_nome,
                'Valor (lista do André)'         => $this->reais(PosicaoDoAcordo::centavos($at->valor)),
                'Recebido (lista do André)'      => $this->reais(PosicaoDoAcordo::recebido($at)),
                'Acordo do Hiper (id)'           => $hiper?->id ?? '-',
                'Comprador (Hiper)'              => $hiper?->comprador_nome ?? '-',
                'Valor (Hiper)'                  => $hiper ? $this->reais(PosicaoDoAcordo::centavos($hiper->valor)) : '-',
                'Recebido (Hiper)'               => $hiper ? $this->reais(PosicaoDoAcordo::recebido($hiper)) : '-',
                'Mesmo valor?'                   => $hiper && PosicaoDoAcordo::centavos($hiper->valor) === PosicaoDoAcordo::centavos($at->valor) ? 'sim' : 'não',
                'Vale'                           => 'o do Hiper',
            ];
        });

        if ($linhas->isEmpty()) {
            $this->info('Nenhum fornecedor nas duas listas da campanha.');

            return self::SUCCESS;
        }

        if ($csv = $this->option('csv')) {
            File::ensureDirectoryExists(dirname($csv));
            $saida = fopen($csv, 'w');
            fwrite($saida, "\xEF\xBB\xBF"); // BOM: o Excel abre com acento certo
            fputcsv($saida, array_keys($linhas->first()), ';');
            foreach ($linhas as $linha) {
                fputcsv($saida, array_values($linha), ';');
            }
            fclose($saida);
            $this->info("✓ Planilha com {$linhas->count()} fornecedor(es) em {$csv}.");
        } else {
            $this->table(['Fornecedor', 'Lista do André', 'Hiper (vale)', 'Mesmo valor?'], $linhas->map(fn ($l) => [
                $l['Fornecedor'],
                "#{$l['Acordo da lista do André (id)']} {$l['Valor (lista do André)']}",
                "#{$l['Acordo do Hiper (id)']} {$l['Valor (Hiper)']}",
                $l['Mesmo valor?'],
            ])->all());
        }

        $this->line('Para valer o da lista do André num fornecedor: php artisan campanha:repetidos --valer-o-dos-atendidos=<id>');

        return self::SUCCESS;
    }

    private function trocar(int $id, bool $dosAtendidos): int
    {
        $escolhido = CampanhaAcordo::find($id);
        $ok = $escolhido && ($dosAtendidos ? $escolhido->atendimento_id : $escolhido->importado_de);
        if (! $ok) {
            $this->error($dosAtendidos ? "O acordo {$id} não veio da lista de atendidos." : "O acordo {$id} não veio do Hiper Compras.");

            return self::FAILURE;
        }

        DB::transaction(function () use ($escolhido, $dosAtendidos) {
            $outros = CampanhaAcordo::visiveis()->where('chave', $escolhido->chave)->where('id', '!=', $escolhido->id)
                ->when($dosAtendidos, fn ($q) => $q->whereNotNull('importado_de'), fn ($q) => $q->whereNotNull('atendimento_id'))
                ->get();

            foreach ($outros as $outro) {
                $outro->update([
                    'excluido_em' => now(),
                    'observacoes' => trim(($outro->observacoes ? "{$outro->observacoes}\n" : '') . "Escondido: vale o acordo #{$escolhido->id} (troca feita em " . now()->format('d/m/Y') . ').'),
                ]);
            }

            $escolhido->update(['excluido_em' => null]);
        });

        $this->info("✓ Para {$escolhido->fornecedor}, agora vale o acordo #{$escolhido->id}" . ($dosAtendidos ? ' (da lista do André).' : ' (do Hiper).'));

        return self::SUCCESS;
    }

    private function reais(int $centavos): string
    {
        return number_format($centavos / 100, 2, ',', '.');
    }
}
