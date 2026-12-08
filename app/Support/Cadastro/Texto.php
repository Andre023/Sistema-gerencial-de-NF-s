<?php

namespace App\Support\Cadastro;

use Illuminate\Support\Str;

/** Pequenas normalizações de texto usadas pelas regras da ficha. */
final class Texto
{
    /** Texto de campo: espaços repetidos viram um, sem espaço nas pontas. Não-texto vira ''. */
    public static function limpo(mixed $valor): string
    {
        if (is_int($valor) || is_float($valor)) {
            $valor = (string) $valor;
        }

        return is_string($valor) ? trim((string) preg_replace('/\s+/u', ' ', $valor)) : '';
    }

    /** Nome para comparar: sem acento, maiúsculo, só letras e números ("Zé  Lima" → "ZE LIMA"). */
    public static function nome(mixed $valor): string
    {
        $ascii = strtoupper(Str::ascii((string) ($valor ?? '')));

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Z0-9]+/', ' ', $ascii)));
    }

    /** Chave de busca/agrupamento: sem acento, minúsculo, espaços simples. */
    public static function chave(mixed $valor): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strtolower(Str::ascii((string) ($valor ?? '')))));
    }
}
