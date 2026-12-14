<?php

namespace App\Support\Solicitacoes;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * O formato do ERP da empresa, para os tipos de pedido marcados com ele
 * (ex.: "Acerto de estoque", da Eficiência Operacional):
 *
 *     00000000000000;0000000.000
 *     └── código ──┘ └ quantidade ┘
 *
 * Um item por linha: o código com 14 números e a quantidade com 7 números,
 * ponto e 3 casas. Quem pede nem sempre digita nesse tamanho, então o que vier
 * mais curto é completado com zeros:
 *
 *     7891234567890;12,5   →   07891234567890;0000012.500
 *
 * Nada é cortado: o que passa do tamanho (código com 15 números, 4 casas…)
 * volta como erro, para a pessoa corrigir, em vez de ir errado para o ERP.
 *
 * A mesma regra está em resources/js/lib/solicitacoes.ts (formatarParaErp),
 * para a prévia no formulário; quem vale é esta.
 */
class FormatoDoErp
{
    public const FORMATO = 'erp';

    public const DIGITOS_DO_CODIGO = 14;
    public const DIGITOS_INTEIROS = 7;
    public const CASAS = 3;

    /** Um pedido com até 500 itens; o texto que a pessoa digita pode ser maior que o dos outros pedidos. */
    public const MAX_LINHAS = 500;
    public const MAX_TEXTO = 20000;

    /**
     * O texto que a pessoa digitou, linha a linha. Linha em branco é ignorada.
     *
     * @return array{linhas: list<string>, erros: list<string>}
     */
    public static function normalizar(string $texto): array
    {
        $linhas = [];
        $erros = [];

        foreach (preg_split('/\R/u', $texto) as $i => $bruta) {
            if (self::limpar($bruta) === '') {
                continue;
            }
            [$linha, $erro] = self::linha($bruta);
            if ($erro !== null) {
                $erros[] = 'Linha ' . ($i + 1) . ': ' . $erro;
            } else {
                $linhas[] = $linha;
            }
        }

        if ($linhas === [] && $erros === []) {
            $erros[] = 'Digite pelo menos um item, no formato código;quantidade.';
        }
        if (count($linhas) > self::MAX_LINHAS) {
            $erros[] = 'Um pedido pode ter até ' . self::MAX_LINHAS . ' itens. Divida em mais de um pedido.';
        }

        return ['linhas' => $linhas, 'erros' => $erros];
    }

    /**
     * Para o formulário: a descrição pronta (uma linha por item) ou o erro no
     * campo da descrição, com as primeiras linhas que precisam de correção.
     */
    public static function descricaoOuErro(string $texto, string $campo = 'descricao'): string
    {
        $r = self::normalizar($texto);
        if ($r['erros'] !== []) {
            $mais = count($r['erros']) - 3;
            throw ValidationException::withMessages([
                $campo => implode(' ', array_slice($r['erros'], 0, 3)) . ($mais > 0 ? " E mais {$mais} com problema." : ''),
            ]);
        }

        return implode("\n", $r['linhas']);
    }

    /**
     * Uma linha: "7891234567890;12,5" → "07891234567890;0000012.500".
     *
     * @return array{0: ?string, 1: ?string} a linha pronta, ou o erro
     */
    public static function linha(string $bruta): array
    {
        $texto = self::limpar($bruta);

        // Ponto e vírgula é o separador do formato. Sem ele, aceita o que vem
        // colado de uma planilha (tabulação) ou um espaço entre os dois.
        if (str_contains($texto, ';')) {
            $partes = array_map(fn ($x) => self::limpar($x), explode(';', $texto));
            while (count($partes) > 2 && end($partes) === '') {
                array_pop($partes); // "789;5;" → o último ; não conta
            }
        } else {
            $partes = preg_split(str_contains($texto, "\t") ? '/\t+/u' : '/\s+/u', $texto);
        }

        if (count($partes) === 1) {
            return [null, 'falta a quantidade (escreva código;quantidade).'];
        }
        if (count($partes) > 2) {
            return [null, 'escreva no formato código;quantidade, um item por linha.'];
        }

        [$codigo, $erro] = self::codigo($partes[0]);
        if ($erro !== null) {
            return [null, $erro];
        }
        [$quantidade, $erro] = self::quantidade($partes[1]);
        if ($erro !== null) {
            return [null, $erro];
        }

        return ["{$codigo};{$quantidade}", null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function codigo(string $bruto): array
    {
        $codigo = preg_replace('/\s+/u', '', $bruto);
        if ($codigo === '') {
            return [null, 'falta o código.'];
        }
        if (! preg_match('/^\d+$/', $codigo)) {
            return [null, 'o código só pode ter números (veio “' . Str::limit($bruto, 20) . '”).'];
        }
        if (strlen($codigo) > self::DIGITOS_DO_CODIGO) {
            return [null, 'o código tem ' . strlen($codigo) . ' números; o máximo é ' . self::DIGITOS_DO_CODIGO . '.'];
        }

        return [str_pad($codigo, self::DIGITOS_DO_CODIGO, '0', STR_PAD_LEFT), null];
    }

    /**
     * "12,5" ou "12.5" → "0000012.500". Com ponto e vírgula juntos ("1.234,5"),
     * o último é o das casas e o outro, o de milhar.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function quantidade(string $bruta): array
    {
        $q = preg_replace('/\s+/u', '', $bruta);
        if ($q === '') {
            return [null, 'falta a quantidade.'];
        }
        if (str_starts_with($q, '-')) {
            return [null, 'a quantidade não pode ser negativa.'];
        }
        $q = ltrim($q, '+');
        if (! preg_match('/^[\d.,]+$/', $q) || ! preg_match('/\d/', $q)) {
            return [null, 'a quantidade só pode ter números e a vírgula das casas (veio “' . Str::limit($bruta, 20) . '”).'];
        }

        $ultimo = max((int) strrpos($q, ','), (int) strrpos($q, '.'));
        $temSeparador = str_contains($q, ',') || str_contains($q, '.');
        $separadores = preg_match_all('/[.,]/', $q);

        if (! $temSeparador) {
            [$inteiro, $casas] = [$q, ''];
        } elseif ($separadores === 1) {
            [$inteiro, $casas] = [substr($q, 0, $ultimo), substr($q, $ultimo + 1)];
        } else {
            // Mais de um separador: só vale o milhar certinho ("1.234.567" ou "1.234,5").
            $marca = $q[$ultimo];
            $milhar = $marca === ',' ? '.' : ',';
            $antes = substr($q, 0, $ultimo);
            $depois = substr($q, $ultimo + 1);
            if (str_contains($antes, $marca)) {
                // "1.234.567": todos iguais, todos de milhar.
                if (! preg_match('/^\d{1,3}(' . preg_quote($marca, '/') . '\d{3})+$/', $q)) {
                    return [null, 'não deu para entender a quantidade “' . Str::limit($bruta, 20) . '”. Use a vírgula só nas casas decimais.'];
                }
                [$inteiro, $casas] = [str_replace($marca, '', $q), ''];
            } else {
                if (! preg_match('/^\d{1,3}(' . preg_quote($milhar, '/') . '\d{3})+$/', $antes)) {
                    return [null, 'não deu para entender a quantidade “' . Str::limit($bruta, 20) . '”. Use a vírgula só nas casas decimais.'];
                }
                [$inteiro, $casas] = [str_replace($milhar, '', $antes), $depois];
            }
        }

        $inteiro = ltrim($inteiro, '0');
        $casas = rtrim($casas, '0');
        if (strlen($inteiro) > self::DIGITOS_INTEIROS) {
            return [null, 'a quantidade passa de 9.999.999 (o máximo do ERP).'];
        }
        if (strlen($casas) > self::CASAS) {
            return [null, 'a quantidade pode ter até ' . self::CASAS . ' casas depois da vírgula.'];
        }

        return [str_pad($inteiro, self::DIGITOS_INTEIROS, '0', STR_PAD_LEFT) . '.' . str_pad($casas, self::CASAS, '0', STR_PAD_RIGHT), null];
    }

    /** Tira os espaços das pontas, inclusive o espaço "duro" que vem de planilha e de página da web. */
    private static function limpar(string $texto): string
    {
        return preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $texto) ?? trim($texto);
    }
}
