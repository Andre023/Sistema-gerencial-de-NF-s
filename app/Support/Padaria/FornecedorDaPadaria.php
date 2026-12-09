<?php

namespace App\Support\Padaria;

use App\Models\Fornecedor;
use Illuminate\Database\Eloquent\Builder;

/**
 * A ponte entre as notas da Padaria e o cadastro de fornecedores do sistema.
 *
 * Segue a mesma regra do lançamento de notas (NotaController::
 * resolverFornecedorId): acha pelo nome sem diferenciar maiúsculas, cria em
 * maiúsculas quando não existe e a nota sempre aponta para a matriz
 * (Fornecedor::efetivo). O CNPJ é comparado só pelos dígitos, porque o
 * cadastro guarda com pontuação ("00.000.000/0001-00") e a DANFE traz de
 * qualquer jeito. Um fornecedor que já existe nunca é alterado aqui.
 */
final class FornecedorDaPadaria
{
    /** O CNPJ da coluna sem pontuação, para comparar com os dígitos da nota. */
    private const CNPJ_SO_DIGITOS = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(cnpj, ''), '.', ''), '/', ''), '-', ''), ' ', '')";

    public static function resolver(string $nome, string $cnpj): Fornecedor
    {
        $cnpj = (string) preg_replace('/\D/', '', $cnpj);

        if (strlen($cnpj) === 14 && ($porCnpj = self::comCnpj(Fornecedor::query(), $cnpj)->orderBy('id')->first())) {
            return $porCnpj->efetivo();
        }

        $nome = mb_strtoupper(trim($nome));
        if ($porNome = Fornecedor::where('nome', $nome)->first()) {
            return $porNome->efetivo();
        }

        return Fornecedor::create(['nome' => $nome, 'cnpj' => strlen($cnpj) === 14 ? self::formatarCnpj($cnpj) : null]);
    }

    /** Fornecedores cujo CNPJ, sem pontuação, é igual (ou contém, com $parcial) estes dígitos. */
    public static function comCnpj(Builder $q, string $digitos, bool $parcial = false): Builder
    {
        return $parcial
            ? $q->whereRaw(self::CNPJ_SO_DIGITOS . ' like ?', ['%' . $digitos . '%'])
            : $q->whereRaw(self::CNPJ_SO_DIGITOS . ' = ?', [$digitos]);
    }

    /** "11222333000181" → "11.222.333/0001-81", o formato do cadastro. */
    public static function formatarCnpj(string $digitos): string
    {
        return (string) preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $digitos);
    }
}
