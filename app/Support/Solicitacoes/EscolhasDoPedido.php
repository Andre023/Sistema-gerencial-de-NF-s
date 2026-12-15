<?php

namespace App\Support\Solicitacoes;

use App\Models\Loja;
use App\Models\SolicitacaoLojas;
use App\Models\SolicitacaoSetor;
use Illuminate\Validation\ValidationException;

/**
 * O tipo, a pessoa e as lojas escolhidos para um pedido, conferidos contra as
 * listas do setor e o cadastro de lojas. Os mesmos para quem pede (formulário)
 * e para o administrador que corrige um pedido (Todas as solicitações).
 *
 * `$atual`: na correção, o que o pedido já tinha continua valendo mesmo que
 * tenha saído da lista do setor depois (para corrigir só a descrição de um
 * pedido antigo sem ser obrigado a trocar o tipo).
 */
class EscolhasDoPedido
{
    /**
     * Um dos tipos do setor, ou "outro" (sem tipo). Setor sem tipos: sem tipo.
     *
     * @return array{0: ?int, 1: ?string} o id e o nome do tipo
     */
    public static function tipo(SolicitacaoSetor $setor, mixed $valor, ?int $atual = null): array
    {
        $valor = is_scalar($valor) ? (string) $valor : null;
        $tipos = $setor->tipos()->where(fn ($q) => $q->where('ativo', true)->when($atual, fn ($a) => $a->orWhere('id', $atual)))->pluck('nome', 'id');
        if ($valor === 'outro' || $tipos->isEmpty()) {
            return [null, null];
        }
        if ($valor === null || $valor === '' || ! $tipos->has((int) $valor)) {
            throw ValidationException::withMessages(['tipo' => 'Escolha o tipo do pedido.']);
        }

        return [(int) $valor, $tipos[(int) $valor]];
    }

    /**
     * O tipo escolhido tem o formato do ERP? Só olha: quem confere se o tipo
     * vale é tipo(). Na correção (`$atual`), vale também o tipo que o pedido
     * já tinha, mesmo fora do formulário.
     */
    public static function tipoDoErp(SolicitacaoSetor $setor, mixed $valor, ?int $atual = null): bool
    {
        if (! is_scalar($valor) || ! ctype_digit((string) $valor)) {
            return false;
        }

        return $setor->tipos()->whereKey((int) $valor)
            ->where(fn ($q) => $q->where('ativo', true)->when($atual, fn ($a) => $a->orWhere('id', $atual)))
            ->whereHas('formato', fn ($f) => $f->where('formato', FormatoDoErp::FORMATO))
            ->exists();
    }

    /**
     * As lojas ativas do cadastro (Compras › Padaria › Lojas), na ordem do
     * código: as que o formulário oferece.
     *
     * @return list<array{id: int, codigo: int, nome: string}>
     */
    public static function lojasAtivas(): array
    {
        return Loja::where('ativa', true)->orderBy('codigo')->orderBy('nome')->get(['id', 'codigo', 'nome'])
            ->map(fn (Loja $l) => ['id' => $l->id, 'codigo' => $l->codigo, 'nome' => $l->nome])->all();
    }

    /**
     * As lojas escolhidas para o pedido: uma ou mais lojas ativas. Marcar todas
     * as lojas ativas é "Todas as lojas". Sem nenhuma loja no cadastro, o
     * pedido vai sem loja (o formulário nem pergunta).
     *
     * `$atual`: na correção do administrador, a loja que o pedido já tinha
     * continua valendo mesmo que tenha sido desativada depois; e pedido antigo,
     * feito antes de haver a escolha de lojas, pode continuar sem loja.
     *
     * @return array{todas: bool, escolhidas: list<array{id: int, codigo: ?int, nome: string}>}|null
     *         nulo = sem loja
     */
    public static function lojas(mixed $valor, ?SolicitacaoLojas $atual = null, bool $corrigindo = false): ?array
    {
        $ids = collect(is_array($valor) ? $valor : [])
            ->filter(fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v)))
            ->map(fn ($v) => (int) $v)->unique()->values();
        $ativas = collect(self::lojasAtivas())->keyBy('id');

        if ($ids->isEmpty()) {
            // Sem loja só o pedido que já não tinha (correção) ou sem nenhuma loja no cadastro.
            if ($atual === null && ($corrigindo || $ativas->isEmpty())) {
                return null;
            }
            throw ValidationException::withMessages(['lojas' => 'Escolha a loja do pedido (pode ser mais de uma, ou todas).']);
        }

        // A loja ativa vem como está no cadastro; a que só o pedido tinha, como estava nele.
        $validas = $ativas->union(collect($atual?->escolhidas ?? [])->keyBy(fn ($l) => (int) $l['id']));
        if ($ids->contains(fn ($id) => ! $validas->has($id))) {
            throw ValidationException::withMessages(['lojas' => 'Uma das lojas escolhidas não está mais no cadastro. Escolha de novo.']);
        }

        $escolhidas = $ids->map(fn ($id) => [
            'id'     => $id,
            'codigo' => isset($validas[$id]['codigo']) ? (int) $validas[$id]['codigo'] : null,
            'nome'   => (string) $validas[$id]['nome'],
        ])->sortBy([['codigo', 'asc'], ['nome', 'asc']])->values()->all();

        return [
            'todas'      => $ativas->isNotEmpty() && $ativas->keys()->diff($ids)->isEmpty(),
            'escolhidas' => $escolhidas,
        ];
    }

    /** Alguém da lista do setor, ou ninguém ("qualquer pessoa do setor"). */
    public static function pessoa(SolicitacaoSetor $setor, mixed $valor, ?int $atual = null): ?int
    {
        if ($valor === null || $valor === '' || $valor === 'qualquer') {
            return null;
        }
        if (is_scalar($valor) && $atual !== null && (int) $valor === $atual) {
            return $atual;
        }

        $pessoa = is_scalar($valor) ? $setor->pessoas()->where('ativo', true)->find((int) $valor) : null;
        if (! $pessoa) {
            throw ValidationException::withMessages(['pessoa_id' => 'Essa pessoa não está mais na lista do setor. Escolha de novo.']);
        }

        return $pessoa->id;
    }
}
