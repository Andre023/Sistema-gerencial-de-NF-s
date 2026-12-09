<?php

namespace App\Support\Padaria;

use App\Models\CompraPadaria;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Os filtros das telas da Padaria (período, loja, tipo, fornecedor e busca).
 * Veio do Hiper Compras (purchaseQuery.js).
 *
 * A busca acha a nota pelo fornecedor, pelo número da NF-e, pelo CNPJ ou por
 * um produto dela (todas as palavras na descrição ou na referência, ou os
 * dígitos no código de barras).
 */
final class FiltroCompras
{
    /** @throws InvalidArgumentException com a mensagem para a tela */
    public static function aplicar(Builder $q, array $p): Builder
    {
        $inicio = self::data($p['inicio'] ?? null);
        $fim = self::data($p['fim'] ?? null);
        if ($inicio && $fim && $inicio > $fim) {
            throw new InvalidArgumentException('A data final deve ser igual ou posterior à inicial.');
        }
        if ($inicio) {
            $q->where('padaria_compras.data_compra', '>=', $inicio);
        }
        if ($fim) {
            $q->where('padaria_compras.data_compra', '<=', $fim);
        }

        if (($p['loja'] ?? '') !== '' && $p['loja'] !== null) {
            if (! ctype_digit((string) $p['loja'])) {
                throw new InvalidArgumentException('Loja inválida.');
            }
            $q->where('padaria_compras.loja_id', (int) $p['loja']);
        }

        if (($p['tipo'] ?? '') !== '' && $p['tipo'] !== null) {
            if (! in_array($p['tipo'], CompraPadaria::TIPOS, true)) {
                throw new InvalidArgumentException('Tipo de compra inválido.');
            }
            $q->where('padaria_compras.tipo_compra', $p['tipo']);
        }

        if (trim((string) ($p['fornecedor'] ?? '')) !== '') {
            $q->where('padaria_compras.fornecedor_nome', 'like', self::contem(mb_substr(trim($p['fornecedor']), 0, 160)));
        }

        $busca = trim((string) ($p['q'] ?? ''));
        if ($busca !== '') {
            $busca = mb_substr($busca, 0, 160);
            $numero = ctype_digit($busca) ? ltrim($busca, '0') : null;

            $q->where(function (Builder $w) use ($busca, $numero) {
                $w->where('padaria_compras.fornecedor_nome', 'like', self::contem($busca))
                    ->orWhere('padaria_compras.fornecedor_cnpj', 'like', self::contem(preg_replace('/\D/', '', $busca) ?: $busca))
                    ->orWhere('padaria_compras.numero_nfe', 'like', self::contem($numero ?? $busca))
                    ->orWhereExists(fn($s) => self::itensQueBatem($s->from('padaria_compra_itens')
                        ->whereColumn('padaria_compra_itens.compra_id', 'padaria_compras.id'), $busca));
            });
        }

        return $q;
    }

    /** Itens cuja descrição/referência tem todas as palavras, ou cujo GTIN tem os dígitos. */
    public static function itensQueBatem($q, string $busca)
    {
        $palavras = array_values(array_filter(explode(' ', ProdutoPadaria::texto($busca))));
        $digitos = ltrim((string) preg_replace('/\D/', '', $busca), '0');

        return $q->where(function ($w) use ($palavras, $digitos) {
            if ($palavras) {
                $w->where(function ($todas) use ($palavras) {
                    foreach ($palavras as $p) {
                        $todas->where(fn($uma) => $uma->where('padaria_compra_itens.produto_chave', 'like', self::contem($p))
                            ->orWhere('padaria_compra_itens.referencia_fornecedor', 'like', self::contem($p)));
                    }
                });
            }
            if ($digitos !== '') {
                $w->orWhere('padaria_compra_itens.produto_gtin', 'like', self::contem($digitos));
            }
            if (! $palavras && $digitos === '') {
                $w->whereRaw('1 = 0');
            }
        });
    }

    public static function contem(string $termo): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $termo) . '%';
    }

    private static function data(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! is_string($valor) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Informe uma data válida.');
        }

        return $valor;
    }
}
