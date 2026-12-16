<?php

namespace App\Support\Solicitacoes;

use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * O filtro por pessoa do setor no painel do setor (pedido do Samuell,
 * 16/12/2026), nas duas listas:
 *
 *   • Fila (o que o setor recebeu): os pedidos que a pessoa está fazendo ou
 *     fez, e os que quem pediu escolheu para ela (como "Para mim");
 *   • Feitos pelo setor: os pedidos que a pessoa fez (ver FeitosPeloSetor).
 *
 * As opções são as pessoas do setor, cada uma com quantos pedidos tem, de quem
 * tem mais para quem tem menos. Quem saiu da lista só aparece se tiver pedido.
 */
class FiltroDePessoa
{
    /** A pessoa do filtro (`?pessoa=`), se for deste setor (mesmo que tenha saído da lista); senão, nenhuma. */
    public static function escolhida(Request $request, SolicitacaoSetor $setor): ?int
    {
        $id = $request->query('pessoa');
        if (! is_string($id) || ! ctype_digit($id) || $id === '0') {
            return null;
        }

        return $setor->pessoas()->whereKey((int) $id)->exists() ? (int) $id : null;
    }

    /** Na fila: os pedidos que a pessoa está fazendo ou fez, e os que pediram para ela. */
    public static function naFila(Builder $consulta, int $pessoaId): Builder
    {
        return $consulta->where(fn (Builder $q) => $q
            ->where('solicitacoes.pessoa_id', $pessoaId)
            ->orWhereHas('detalhe', fn (Builder $d) => $d->where('pessoa_id', $pessoaId)));
    }

    /** As opções do filtro da fila, com a mesma conta de naFila. */
    public static function opcoesDaFila(SolicitacaoSetor $setor): array
    {
        $base = Solicitacao::query()->where('solicitacoes.setor_id', $setor->id)->toBase();

        $fazendo = (clone $base)->whereNotNull('solicitacoes.pessoa_id')
            ->selectRaw('solicitacoes.pessoa_id as pessoa, count(*) as n')->groupBy('solicitacoes.pessoa_id')
            ->pluck('n', 'pessoa');
        // Os que pediram para ela e que outra pessoa (ou ninguém) está fazendo: não conta duas vezes.
        $paraEla = (clone $base)->join('solicitacao_detalhes as d', 'd.solicitacao_id', '=', 'solicitacoes.id')
            ->whereNotNull('d.pessoa_id')
            ->where(fn ($q) => $q->whereNull('solicitacoes.pessoa_id')->orWhereColumn('solicitacoes.pessoa_id', '!=', 'd.pessoa_id'))
            ->selectRaw('d.pessoa_id as pessoa, count(*) as n')->groupBy('d.pessoa_id')
            ->pluck('n', 'pessoa');

        return self::opcoes($setor, fn (int $id) => (int) ($fazendo[$id] ?? 0) + (int) ($paraEla[$id] ?? 0));
    }

    /**
     * As pessoas do setor com quantos pedidos cada uma tem: [{id, nome, ativo, n}].
     *
     * @param  callable(int): int  $quantos
     */
    public static function opcoes(SolicitacaoSetor $setor, callable $quantos): array
    {
        /** @var Collection $pessoas */
        $pessoas = $setor->pessoas()->orderBy('nome')->get(['id', 'nome', 'ativo']);

        return $pessoas
            ->map(fn ($p) => ['id' => $p->id, 'nome' => $p->nome, 'ativo' => (bool) $p->ativo, 'n' => $quantos($p->id)])
            ->filter(fn (array $x) => $x['ativo'] || $x['n'] > 0)
            ->sortBy([['n', 'desc'], ['nome', 'asc']])
            ->values()->all();
    }
}
