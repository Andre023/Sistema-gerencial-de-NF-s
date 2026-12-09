<?php

namespace App\Support\Cadastro;

/**
 * CNPJ da ficha: aceita o formato numérico e o alfanumérico (Receita, 2026),
 * com dígitos verificadores conferidos.
 */
final class CnpjFicha
{
    public static function normalizar(mixed $valor): string
    {
        return strtoupper((string) preg_replace('/[.\/\-\s]/', '', (string) ($valor ?? '')));
    }

    /** Mensagem de erro, ou '' quando o CNPJ é válido. */
    public static function erro(mixed $valor): string
    {
        $cnpj = self::normalizar($valor);

        if (! preg_match('/^[A-Z0-9]{12}\d{2}$/', $cnpj) || preg_match('/^([0-9])\1{13}$/', $cnpj)) {
            return 'Informe um CNPJ válido de 14 caracteres.';
        }

        $digito = static function (string $base): int {
            $pesos = strlen($base) === 12
                ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]
                : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $soma = 0;
            foreach (str_split($base) as $i => $caractere) {
                $soma += (ord($caractere) - 48) * $pesos[$i];
            }
            $resto = $soma % 11;

            return $resto < 2 ? 0 : 11 - $resto;
        };

        return (int) $cnpj[12] === $digito(substr($cnpj, 0, 12)) && (int) $cnpj[13] === $digito(substr($cnpj, 0, 13))
            ? ''
            : 'CNPJ inválido: confira os dígitos verificadores.';
    }
}
