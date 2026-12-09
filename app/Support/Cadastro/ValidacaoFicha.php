<?php

namespace App\Support\Cadastro;

use App\Models\FichaCadastro;

/**
 * Validação dos dados da ficha. Veio do Hiper Compras (fichaCadastro.js), e a
 * tela repete as mesmas regras para avisar na hora (lib/fichaCadastro.ts).
 *
 * Só os campos presentes no formulário são lidos, e a obrigatoriedade segue a
 * configuração. `permitirVazio` é a correção do administrador, que pode
 * esvaziar qualquer campo (o que for preenchido continua validado).
 * `anterior` é a ficha gravada: EAN/DUN antigos com vários códigos passam
 * enquanto não forem alterados.
 */
final class ValidacaoFicha
{
    public const LIMITES = [
        'razao' => 160, 'descricao' => 200, 'marca' => 100, 'peso' => 60,
        'codforn' => 60, 'gestor' => 100, 'observacao' => 2000,
    ];

    public const MAX_DIGITOS_CODIGO = 30;

    /**
     * @return array{0: array<string,mixed>, 1: array<string,string>} [dados, erros]
     */
    public static function validar(
        array $body,
        array $campos,
        array $compraOpcoes = FormularioFicha::OPCOES_COMPRA,
        bool $permitirVazio = false,
        ?FichaCadastro $anterior = null,
    ): array {
        $erros = [];
        $dados = [];
        $porId = collect($campos)->keyBy('id');
        $ativo = fn(string $id) => $porId->has($id);
        $obrigatorio = fn(string $id) => ! $permitirVazio && (bool) ($porId->get($id)['required'] ?? false);

        foreach (['razao', 'descricao', 'marca', 'peso', 'codforn'] as $campo) {
            if (! $ativo($campo)) {
                continue;
            }
            $dados[$campo] = Texto::limpo($body[$campo] ?? null);
            if ($dados[$campo] === '') {
                if ($obrigatorio($campo)) {
                    $erros[$campo] = 'Campo obrigatório.';
                }
            } elseif (mb_strlen($dados[$campo]) > self::LIMITES[$campo]) {
                $erros[$campo] = 'Use até ' . self::LIMITES[$campo] . ' caracteres.';
            }
        }

        if ($ativo('cnpj')) {
            $dados['cnpj'] = CnpjFicha::normalizar($body['cnpj'] ?? '');
            if ($dados['cnpj'] === '' && $obrigatorio('cnpj')) {
                $erros['cnpj'] = 'Campo obrigatório.';
            } elseif ($dados['cnpj'] !== '' && ($erro = CnpjFicha::erro($dados['cnpj']))) {
                $erros['cnpj'] = $erro;
            }
        }

        if ($ativo('gestor')) {
            $dados['gestor'] = Texto::limpo($body['gestor'] ?? null);
            if ($dados['gestor'] === '' && $obrigatorio('gestor')) {
                $erros['gestor'] = 'Campo obrigatório.';
            } elseif (mb_strlen($dados['gestor']) > self::LIMITES['gestor']) {
                $erros['gestor'] = 'Use até ' . self::LIMITES['gestor'] . ' caracteres.';
            }
        }

        $obs = is_string($body['observacao'] ?? null) ? trim(str_replace("\r", '', $body['observacao'])) : '';
        $dados['observacao'] = $obs;
        if (mb_strlen($obs) > self::LIMITES['observacao']) {
            $erros['observacao'] = 'Use até ' . self::LIMITES['observacao'] . ' caracteres.';
        }

        foreach (['ean', 'dun'] as $id) {
            if (! $ativo($id)) {
                continue;
            }
            $legado = $anterior && $anterior->{$id} !== '' && Texto::limpo($body[$id] ?? null) === $anterior->{$id};
            $dados[$id] = $legado ? $anterior->{$id} : self::somenteDigitos($body[$id] ?? null);

            if ($dados[$id] === '') {
                if ($obrigatorio($id)) {
                    $erros[$id] = 'Campo obrigatório.';
                }
            } elseif (! $legado && ($erro = self::erroCodigoBarras($dados[$id]))) {
                $erros[$id] = $erro;
            }
        }

        if ($ativo('ncm')) {
            $dados['ncm'] = self::somenteDigitos($body['ncm'] ?? null);
            if ($dados['ncm'] === '') {
                if ($obrigatorio('ncm')) {
                    $erros['ncm'] = 'Campo obrigatório.';
                }
            } elseif (! preg_match('/^\d{8}$/', $dados['ncm'])) {
                $erros['ncm'] = 'O NCM deve ter exatamente 8 dígitos.';
            }
        }

        if ($ativo('compra')) {
            $dados['compra'] = Texto::limpo($body['compra'] ?? null);
            if ($dados['compra'] === '') {
                if ($obrigatorio('compra')) {
                    $erros['compra'] = 'Selecione uma opção de faturamento válida.';
                }
            } elseif (! in_array($dados['compra'], $compraOpcoes, true)) {
                $erros['compra'] = 'Selecione uma opção de faturamento válida.';
            }
        }

        if ($ativo('qtd')) {
            $qtd = Texto::limpo($body['qtd'] ?? null);
            if ($qtd !== '') {
                $numero = (float) str_replace(',', '.', $qtd);
                if (! preg_match('/^\d+([.,]\d+)?$/', $qtd) || ! ($numero > 0) || $numero > 100000) {
                    $erros['qtd'] = 'Informe um número válido.';
                } else {
                    $dados['qtd'] = $numero;
                }
            } elseif (! $permitirVazio && ($obrigatorio('qtd') || in_array($dados['compra'] ?? '', ['Caixa', 'Quilo'], true))) {
                $erros['qtd'] = 'Informe a quantidade da caixa ou em quilos.';
            }
        }

        if ($ativo('custo')) {
            $custo = (string) preg_replace('/^R\$\s?/', '', Texto::limpo($body['custo'] ?? null));
            if ($custo === '') {
                if ($obrigatorio('custo')) {
                    $erros['custo'] = 'Campo obrigatório.';
                }
            } elseif (! preg_match('/^\d+([.,]\d{1,4})?$/', $custo)) {
                $erros['custo'] = 'Informe um valor, ex.: 12,50';
            } else {
                $dados['custo'] = (float) str_replace(',', '.', $custo);
            }
        }

        return [$dados, $erros];
    }

    public static function somenteDigitos(mixed $valor): string
    {
        return (string) preg_replace('/[\s.\-]/', '', Texto::limpo($valor));
    }

    /** Código de barras: um código só, apenas números, até 30 dígitos. */
    public static function erroCodigoBarras(string $codigo): string
    {
        if (! preg_match('/^\d+$/', $codigo)) {
            return 'Use apenas números (um código só).';
        }

        return strlen($codigo) > self::MAX_DIGITOS_CODIGO
            ? 'O código pode ter até ' . self::MAX_DIGITOS_CODIGO . ' dígitos.'
            : '';
    }
}
