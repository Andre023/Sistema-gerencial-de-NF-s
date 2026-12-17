<?php

namespace App\Support\Chegadas;

use App\Models\Configuracao;
use App\Models\Nota;

/**
 * Quais tags das notas entram na aba Caminhões (pedido de 17/12/2026: "quero
 * uma configuração em que eu escolha, entre todas as tags, as que vão para o
 * sistema de caminhões ou não").
 *
 * As tags são os selos que a tela de Notas mostra junto do número:
 *   • da nota: CEASA, CEASA 1, CEASA 2 (nota.ceasa 3, 1, 2);
 *   • do fornecedor: CONSIG., FEIRA, USO/CONS. (Fornecedor::MARCAS).
 *
 * Nota com QUALQUER tag desligada não vira caminhão. O que já começou a ser
 * recebido continua na tela (é história da doca). De fábrica todas entram:
 * nada muda até o admin desligar alguma em Configurações › Caminhões.
 *
 * Fica na tabela `configuracoes` (chave/valor), como OpcoesDosCaminhoes: a
 * lista das tags que ficam FORA, em JSON.
 */
final class TagsDosCaminhoes
{
    public const CHAVE = 'caminhoes_tags_fora';

    /** chave => [selo como aparece na nota, explicação] — na ordem dos selos da tela de Notas. */
    public const TAGS = [
        'ceasa'       => ['CEASA', 'Nota de CEASA, sem saber se é 1 ou 2'],
        'ceasa1'      => ['CEASA 1', 'Nota de CEASA 1'],
        'ceasa2'      => ['CEASA 2', 'Nota de CEASA 2'],
        'consignado'  => ['CONSIG.', 'Fornecedor consignado'],
        'feira'       => ['FEIRA', 'Fornecedor de feira'],
        'uso_consumo' => ['USO/CONS.', 'Fornecedor de uso e consumo (não é mercadoria para venda)'],
    ];

    /** @return list<string> as tags desligadas (que não entram nos Caminhões). */
    public static function fora(): array
    {
        $lista = json_decode((string) Configuracao::obter(self::CHAVE, '[]'), true);

        return array_values(array_intersect(array_keys(self::TAGS), is_array($lista) ? $lista : []));
    }

    public static function definir(string $tag, bool $entra): void
    {
        $fora = self::fora();
        $fora = $entra ? array_diff($fora, [$tag]) : array_unique([...$fora, $tag]);

        Configuracao::definir(self::CHAVE, json_encode(array_values(array_intersect(array_keys(self::TAGS), $fora))));
    }

    /**
     * As tags que esta nota tem. Precisa do fornecedor carregado com as
     * colunas das marcas (Fornecedor::colunasDasMarcas()).
     *
     * @return list<string>
     */
    public static function daNota(Nota $nota): array
    {
        $tags = match ((int) $nota->ceasa) {
            3       => ['ceasa'],
            1       => ['ceasa1'],
            2       => ['ceasa2'],
            default => [],
        };

        foreach (['consignado', 'feira', 'uso_consumo'] as $marca) {
            if ($nota->fornecedor?->{$marca}) {
                $tags[] = $marca;
            }
        }

        return $tags;
    }

    /** A nota entra nos Caminhões? (nenhuma tag dela está desligada) */
    public static function entra(Nota $nota, array $fora): bool
    {
        return $fora === [] || array_intersect(self::daNota($nota), $fora) === [];
    }

    /** @return list<array{chave: string, selo: string, descricao: string, entra: bool}> */
    public static function paraTela(): array
    {
        $fora = self::fora();

        return array_map(fn(string $chave) => [
            'chave'     => $chave,
            'selo'      => self::TAGS[$chave][0],
            'descricao' => self::TAGS[$chave][1],
            'entra'     => ! in_array($chave, $fora, true),
        ], array_keys(self::TAGS));
    }
}
