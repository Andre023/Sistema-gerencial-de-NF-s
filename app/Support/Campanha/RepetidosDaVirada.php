<?php

namespace App\Support\Campanha;

use App\Models\CampanhaAcordo;
use Illuminate\Support\Collection;

/**
 * Fornecedor que estava nas duas listas da campanha: nos acordos do Hiper
 * Compras e na lista de atendidos do sistema (copiada por
 * campanha:trazer-atendidos).
 *
 * Decisão do Samuell (09/12/2026): vale o acordo do Hiper. O acordo copiado da
 * lista de atendidos fica ESCONDIDO (excluido_em), nunca apagado, com o motivo
 * nas observações; a lista de atendidos original não muda. Sem isso, o mesmo
 * fornecedor ficaria com dois acordos e os totais da campanha somariam em dobro.
 *
 * Vale nos dois sentidos, para a ordem dos comandos não importar: a importação
 * do Hiper esconde a cópia que já existia, e o trazer-atendidos já cria a cópia
 * escondida quando o acordo do Hiper chegou antes. O comando campanha:repetidos
 * lista os casos (planilha) e troca qual vale, se alguém discordar.
 */
final class RepetidosDaVirada
{
    public const MOTIVO = 'Escondido na virada: o mesmo fornecedor veio do Hiper Compras, e vale o acordo de lá';

    /** O acordo do Hiper que vale para este fornecedor (visível), se houver. */
    public static function acordoDoHiper(string $chave): ?CampanhaAcordo
    {
        return CampanhaAcordo::visiveis()->where('chave', $chave)->whereNotNull('importado_de')->orderBy('id')->first();
    }

    /** Esconde as cópias da lista de atendidos deste fornecedor. Devolve quantas. */
    public static function esconderCopiaDosAtendidos(string $chave, int $acordoHiperId): int
    {
        return CampanhaAcordo::visiveis()->where('chave', $chave)->whereNotNull('atendimento_id')->get()
            ->each(fn (CampanhaAcordo $a) => $a->update([
                'excluido_em' => now(),
                'observacoes' => self::comMotivo($a->observacoes, $acordoHiperId),
            ]))
            ->count();
    }

    public static function comMotivo(?string $observacoes, int $acordoHiperId): string
    {
        return trim(($observacoes ? "{$observacoes}\n" : '') . self::MOTIVO . " (acordo #{$acordoHiperId}).");
    }

    /**
     * Os casos: cada fornecedor com cópia dos atendidos escondida pela virada,
     * ao lado do acordo do Hiper que ficou valendo.
     *
     * @return Collection<int, array{chave:string, dos_atendidos:CampanhaAcordo, do_hiper:?CampanhaAcordo}>
     */
    public static function casos(): Collection
    {
        return CampanhaAcordo::whereNotNull('atendimento_id')
            ->whereNotNull('excluido_em')
            ->where('observacoes', 'like', '%' . self::MOTIVO . '%')
            ->orderBy('fornecedor')
            ->get()
            ->map(fn (CampanhaAcordo $a) => [
                'chave'         => $a->chave,
                'dos_atendidos' => $a,
                'do_hiper'      => self::acordoDoHiper($a->chave),
            ]);
    }
}
