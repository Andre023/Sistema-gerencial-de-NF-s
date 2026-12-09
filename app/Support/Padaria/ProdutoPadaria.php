<?php

namespace App\Support\Padaria;

use Illuminate\Support\Str;

/**
 * Identidade de produto da Padaria. Veio do Hiper Compras (productIdentity.js).
 *
 * O mesmo produto aparece escrito de jeitos diferentes em notas diferentes.
 * A chave é a descrição limpa (sem o código de barras grudado no fim, sem
 * acento, maiúscula, só letras e números). Quando a MESMA descrição aparece
 * com códigos de barras diferentes, a chave ganha o código — são produtos
 * diferentes com o mesmo nome (ver chaveCompleta).
 */
final class ProdutoPadaria
{
    public static function texto(mixed $valor): string
    {
        $ascii = strtoupper(Str::ascii((string) ($valor ?? '')));

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Z0-9]+/', ' ', $ascii)));
    }

    public static function gtin(mixed $valor): string
    {
        return ltrim((string) preg_replace('/\D/', '', (string) ($valor ?? '')), '0');
    }

    public static function codigoDeBarrasValido(string $valor): bool
    {
        if (! preg_match('/^(?:\d{8}|\d{12,14})$/', $valor) || preg_match('/^0+$/', $valor)) {
            return false;
        }
        $soma = 0;
        for ($i = strlen($valor) - 2, $peso = 3; $i >= 0; $i--, $peso = 4 - $peso) {
            $soma += (int) $valor[$i] * $peso;
        }

        return (10 - $soma % 10) % 10 === (int) substr($valor, -1);
    }

    /** Tira o código de barras que alguns fornecedores grudam no fim da descrição. */
    public static function limparDescricao(mixed $valor): string
    {
        $descricao = trim((string) preg_replace('/\s+/', ' ', (string) ($valor ?? '')));

        if (preg_match('/\s+(?:(?:GTIN|EAN(?:-?13)?|COD\.?\s*BARRAS)\s*[:=-]?\s*)?(\d{8}|\d{12,14})$/i', $descricao, $m, PREG_OFFSET_CAPTURE)
            && self::codigoDeBarrasValido($m[1][0])) {
            $descricao = trim(substr($descricao, 0, $m[0][1]));
        }

        return $descricao;
    }

    public static function chave(mixed $descricao): string
    {
        return self::texto(self::limparDescricao($descricao));
    }

    /** A chave que vai para a tela (a mesma do Hiper Compras: "DESC:…" e, se ambígua, "|GTIN:…"). */
    public static function chaveCompleta(string $produtoChave, string $gtin, bool $ambigua): string
    {
        return 'DESC:' . $produtoChave . ($ambigua ? '|GTIN:' . ($gtin !== '' ? $gtin : 'UNKNOWN') : '');
    }
}
