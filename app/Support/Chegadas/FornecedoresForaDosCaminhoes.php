<?php

namespace App\Support\Chegadas;

use App\Models\Configuracao;
use App\Models\Fornecedor;

/**
 * Fornecedores cujas notas não viram caminhão (pedido de 17/12/2026: "preciso
 * configurar alguns fornecedores específicos para não serem lançados no
 * sistema de caminhões").
 *
 * O admin escolhe em Configurações › Caminhões. Vale para o fornecedor e as
 * filiais dele (Matriz/Filial): a nota pode estar lançada em qualquer um dos
 * nomes. O que já começou a ser recebido continua na tela, e o caminhão
 * lançado à mão continua possível (alguém escolheu lançar).
 *
 * Fica na tabela `configuracoes` (chave/valor), como as outras opções dos
 * Caminhões: a lista dos ids escolhidos, em JSON. Sem tabela nova.
 */
final class FornecedoresForaDosCaminhoes
{
    public const CHAVE = 'caminhoes_fornecedores_fora';

    /** @return list<int> os fornecedores escolhidos (os que existem). */
    public static function escolhidos(): array
    {
        $lista = json_decode((string) Configuracao::obter(self::CHAVE, '[]'), true);
        $ids = array_values(array_unique(array_map('intval', is_array($lista) ? $lista : [])));

        return $ids === [] ? [] : Fornecedor::whereIn('id', $ids)->pluck('id')->map(fn($id) => (int) $id)->values()->all();
    }

    /**
     * Os ids que ficam fora: os escolhidos e as filiais deles.
     *
     * @return array<int, true>
     */
    public static function idsFora(): array
    {
        $escolhidos = self::escolhidos();

        if ($escolhidos === []) {
            return [];
        }

        $filiais = Fornecedor::whereIn('matriz_id', $escolhidos)->pluck('id')->map(fn($id) => (int) $id)->all();

        return array_fill_keys([...$escolhidos, ...$filiais], true);
    }

    public static function definir(int $fornecedorId, bool $fora): void
    {
        $ids = self::escolhidos();
        $ids = $fora ? array_values(array_unique([...$ids, $fornecedorId])) : array_values(array_diff($ids, [$fornecedorId]));

        Configuracao::definir(self::CHAVE, json_encode($ids));
    }

    /** @return list<array{id: int, nome: string, filiais: list<string>}> em ordem de nome. */
    public static function paraTela(): array
    {
        $ids = self::escolhidos();

        if ($ids === []) {
            return [];
        }

        return Fornecedor::whereIn('id', $ids)->with('filiais:id,nome,matriz_id')->orderBy('nome')->get(['id', 'nome'])
            ->map(fn(Fornecedor $f) => ['id' => $f->id, 'nome' => $f->nome, 'filiais' => $f->filiais->pluck('nome')->values()->all()])
            ->values()->all();
    }
}
