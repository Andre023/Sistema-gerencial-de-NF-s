<?php

namespace App\Console\Commands;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaNota;
use App\Support\Campanha\PosicaoDoAcordo;
use App\Support\Campanha\RepetidosDaVirada;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Tira da conta da campanha os acordos que vieram da lista de atendidos do
 * André (campanha:trazer-atendidos), menos os que alguém mexeu depois da virada.
 *
 * Por quê (11/12/2026): depois da virada o "valor dos acordos" passou de 2
 * milhões, contra menos de 800 mil antes. A lista de atendidos guardava a META
 * da carta (2% do faturamento, calculada sozinha) de cada fornecedor que a
 * recebeu, e não um acordo fechado; e vários eram o mesmo fornecedor de um
 * acordo do Hiper com o nome escrito de outro jeito. Decisão do Samuell:
 * "exclua tudo o que for de André, deixe o que foi mudado depois de 09/12 e o
 * que foi trazido do Hiper Compras".
 *
 * - Excluir é o mesmo da tela e da virada (RepetidosDaVirada): excluido_em
 *   preenchido e o motivo nas observações. Nada é apagado; `ativo` não muda.
 * - Fica (é de alguém agora) a cópia que, depois da virada, foi editada, ganhou
 *   nota, plano de parcelas, pagamento lançado no sistema ou estorno.
 * - A virada é o momento em que ela escondeu os repetidos; --corte troca.
 * - Os carimbos de data (updated_at) não mudam, nem na volta: são eles que dizem
 *   o que uma pessoa mexeu depois da virada.
 * - --desfazer volta exatamente os que este comando excluiu.
 * - A lista de atendidos original (campanha_atendimentos) não muda.
 */
class ExcluirCopiasDosAtendidos extends Command
{
    public const MOTIVO = 'Excluído depois da virada: veio da lista de atendidos (meta da carta), não de um acordo fechado';

    protected $signature = 'campanha:excluir-copias-dos-atendidos
        {--simular : Mostra o que seria excluído e o que fica, sem gravar nada}
        {--desfazer : Volta os acordos que este comando excluiu}
        {--corte= : Momento da virada (AAAA-MM-DD HH:MM:SS, horário de Brasília); sem ele, o de quando a virada escondeu os repetidos}
        {--csv= : Grava a planilha do que foi excluído e do que ficou (separada por ponto e vírgula, abre no Excel)}';

    protected $description = 'Tira da conta da campanha os acordos copiados da lista de atendidos que ninguém mexeu depois da virada';

    public function handle(): int
    {
        return $this->option('desfazer') ? $this->desfazer() : $this->excluir();
    }

    private function excluir(): int
    {
        $corte = $this->corte();
        if (! $corte) {
            $this->error('Não achei o momento da virada (nenhum repetido escondido). Informe --corte="AAAA-MM-DD HH:MM:SS".');

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $antes = $this->totalVisivel();

        $copias = CampanhaAcordo::visiveis()->whereNotNull('atendimento_id')
            ->with(['parcelas', 'pagamentos'])->withCount('notas')->orderBy('fornecedor')->get();

        $linhas = $copias->map(fn (CampanhaAcordo $a) => ['acordo' => $a, 'fica' => $this->mexidoDepois($a, $corte)]);
        $sai = $linhas->filter(fn ($l) => ! $l['fica'])->pluck('acordo');

        if (! $simular && $sai->isNotEmpty()) {
            DB::transaction(fn () => CampanhaAcordo::withoutTimestamps(fn () => $sai->each(fn (CampanhaAcordo $a) => $a->update([
                'excluido_em' => now(),
                'observacoes' => trim(($a->observacoes ? "{$a->observacoes}\n" : '') . self::MOTIVO . ' (' . now()->format('d/m/Y H:i') . ').'),
            ]))));
        }

        $this->table(['O quê', 'Quantos', 'Valor'], [
            ['Momento da virada (corte)', $corte->format('d/m/Y H:i:s'), ''],
            ['Acordos visíveis copiados da lista de atendidos', $copias->count(), $this->reais($this->soma($copias))],
            [$simular ? 'Seriam excluídos' : 'Excluídos', $sai->count(), $this->reais($this->soma($sai))],
            ['Ficam (mexidos depois da virada)', $copias->count() - $sai->count(), $this->reais($this->soma($copias) - $this->soma($sai))],
            ['Valor dos acordos visíveis antes', '', $this->reais($antes)],
            [$simular ? 'Valor dos acordos visíveis depois (previsto)' : 'Valor dos acordos visíveis depois', '', $this->reais($antes - $this->soma($sai))],
        ]);

        foreach ($linhas->filter(fn ($l) => $l['fica']) as $l) {
            $this->warn("Fica: #{$l['acordo']->id} {$l['acordo']->fornecedor} ({$l['acordo']->comprador_nome}): {$l['fica']}.");
        }

        if ($csv = $this->option('csv')) {
            $this->planilha($csv, $linhas, $simular);
        }

        $this->info($simular ? 'Simulação: nada foi gravado.' : 'Pronto. Para voltar: php artisan campanha:excluir-copias-dos-atendidos --desfazer');

        return self::SUCCESS;
    }

    private function desfazer(): int
    {
        $excluidos = CampanhaAcordo::whereNotNull('excluido_em')->whereNotNull('atendimento_id')
            ->where('observacoes', 'like', '%' . self::MOTIVO . '%')->get();

        if ($this->option('simular')) {
            $this->info("Simulação: {$excluidos->count()} acordo(s) voltariam ({$this->reais($this->soma($excluidos))}). Nada foi gravado.");

            return self::SUCCESS;
        }

        DB::transaction(fn () => CampanhaAcordo::withoutTimestamps(fn () => $excluidos->each(fn (CampanhaAcordo $a) => $a->update([
            'excluido_em' => null,
            'observacoes' => $this->semMotivo($a->observacoes),
        ]))));

        $this->info("✓ {$excluidos->count()} acordo(s) voltaram ({$this->reais($this->soma($excluidos))}).");

        return self::SUCCESS;
    }

    /** Por que a cópia fica (mexida depois da virada), ou null se ninguém mexeu. */
    private function mexidoDepois(CampanhaAcordo $a, Carbon $corte): ?string
    {
        return match (true) {
            $a->notas_count > 0                                     => 'tem nota da campanha ligada',
            $a->parcelas->isNotEmpty()                              => 'ganhou plano de parcelas',
            $a->pagamentos->contains(fn ($p) => $p->importado_de === null) => 'tem pagamento lançado no sistema',
            $a->pagamentos->contains(fn ($p) => $p->updated_at?->gt($corte)) => 'teve pagamento estornado ou alterado',
            (bool) $a->updated_at?->gt($corte)                      => 'foi editado em ' . $a->updated_at->format('d/m/Y H:i'),
            default                                                 => null,
        };
    }

    /** O momento da virada: --corte, ou quando ela escondeu os repetidos. */
    private function corte(): ?Carbon
    {
        if ($corte = $this->option('corte')) {
            return Carbon::parse($corte);
        }
        $quando = CampanhaAcordo::whereNotNull('atendimento_id')
            ->where('observacoes', 'like', '%' . RepetidosDaVirada::MOTIVO . '%')->min('excluido_em');

        return $quando ? Carbon::parse($quando) : null;
    }

    private function semMotivo(?string $observacoes): ?string
    {
        $linhas = array_filter(explode("\n", (string) $observacoes), fn ($l) => ! str_starts_with($l, self::MOTIVO));
        $texto = trim(implode("\n", $linhas));

        return $texto === '' ? null : $texto;
    }

    private function planilha(string $csv, Collection $linhas, bool $simular): void
    {
        File::ensureDirectoryExists(dirname($csv));
        $saida = fopen($csv, 'w');
        fwrite($saida, "\xEF\xBB\xBF"); // BOM: o Excel abre com acento certo
        fputcsv($saida, ['Acordo (id)', 'Fornecedor', 'Comprador', 'Valor (meta da lista)', 'Recebido', 'Faturamento', 'Situação'], ';');
        foreach ($linhas as $l) {
            /** @var CampanhaAcordo $a */
            $a = $l['acordo'];
            fputcsv($saida, [
                $a->id, $a->fornecedor, $a->comprador_nome,
                $this->reais(PosicaoDoAcordo::centavos($a->valor)),
                $this->reais(PosicaoDoAcordo::recebido($a)),
                $a->faturamento === null ? '' : $this->reais(PosicaoDoAcordo::centavos($a->faturamento)),
                $l['fica'] ? "Fica: {$l['fica']}" : ($simular ? 'Seria excluído' : 'Excluído'),
            ], ';');
        }
        fclose($saida);
        $this->info("✓ Planilha com {$linhas->count()} acordo(s) em {$csv}.");
    }

    private function totalVisivel(): int
    {
        return $this->soma(CampanhaAcordo::visiveis()->get(['valor']));
    }

    private function soma(Collection $acordos): int
    {
        return $acordos->sum(fn (CampanhaAcordo $a) => PosicaoDoAcordo::centavos($a->valor));
    }

    private function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }
}
