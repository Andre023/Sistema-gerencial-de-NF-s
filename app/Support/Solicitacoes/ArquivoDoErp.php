<?php

namespace App\Support\Solicitacoes;

use App\Models\Solicitacao;
use App\Models\SolicitacaoTipo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * O .txt para o ERP: quando o filtro da lista é um tipo com o formato do ERP
 * (ex.: "Acerto de estoque"), os itens de todos os pedidos que estão na lista
 * (a situação e a busca escolhidas, todas as páginas) saem um abaixo do outro,
 * no formato 00000000000000;0000000.000, para o setor mandar direto ao ERP.
 *
 * Baixar o arquivo não muda nada nos pedidos. Pedido antigo, de antes do tipo
 * ter o formato, entra se o texto dele estiver no formato; senão fica de fora,
 * e a tela diz quais (para corrigir em Todas as solicitações).
 *
 * As linhas terminam em CRLF (\r\n), o fim de linha do Windows.
 */
class ArquivoDoErp
{
    /** Pedidos lidos para o arquivo, no máximo: bem mais que uma fila de verdade. */
    private const MAX_PEDIDOS = 2000;

    /**
     * Para a tela, ao lado do botão: quantos pedidos e itens vão no arquivo, e
     * quais pedidos ficaram de fora. Null quando o tipo do filtro não é do ERP.
     *
     * @param  Builder  $filtrada  a lista com todos os filtros, sem a paginação
     */
    public static function resumo(Builder $filtrada, ?SolicitacaoTipo $tipo): ?array
    {
        if (! $tipo?->temFormatoDoErp()) {
            return null;
        }
        $r = self::juntar($filtrada);

        return [
            'tipo'               => $tipo->nome,
            'pedidos'            => $r['pedidos'],
            'linhas'             => count($r['linhas']),
            'foraDoFormato'      => array_slice($r['fora'], 0, 10),
            'totalForaDoFormato' => count($r['fora']),
        ];
    }

    public static function baixar(Builder $filtrada, ?SolicitacaoTipo $tipo): Response
    {
        abort_unless((bool) $tipo?->temFormatoDoErp(), 404);
        $r = self::juntar($filtrada);
        abort_if($r['linhas'] === [], 404, 'Nenhum item para o ERP com esses filtros.');

        $arquivo = (Str::slug($tipo->nome) ?: 'pedidos') . '-' . now()->format('Y-m-d-His') . '.txt';

        return response(implode("\r\n", $r['linhas']) . "\r\n", 200, [
            'Content-Type'        => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $arquivo . '"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /** @return array{linhas: list<string>, fora: list<string>, pedidos: int} */
    private static function juntar(Builder $filtrada): array
    {
        $linhas = [];
        $fora = [];
        $pedidos = 0;

        $lista = (clone $filtrada)->setEagerLoads([])->limit(self::MAX_PEDIDOS)->get(['solicitacoes.id', 'solicitacoes.codigo', 'solicitacoes.descricao']);
        foreach ($lista as $s) {
            $r = FormatoDoErp::normalizar((string) $s->descricao);
            if ($r['erros'] !== []) {
                $fora[] = Solicitacao::codigoLegivel($s->codigo);
                continue;
            }
            $pedidos++;
            array_push($linhas, ...$r['linhas']);
        }

        return ['linhas' => $linhas, 'fora' => $fora, 'pedidos' => $pedidos];
    }
}
