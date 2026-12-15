<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * As lojas que quem pediu escolheu para um pedido: uma, várias ou todas. Uma
 * linha por pedido (ver a migration). Cada loja fica como estava na hora do
 * pedido (id, código e nome).
 */
class SolicitacaoLojas extends Model
{
    protected $table = 'solicitacao_lojas';

    protected $fillable = ['solicitacao_id', 'todas', 'escolhidas'];

    protected function casts(): array
    {
        return ['todas' => 'boolean', 'escolhidas' => 'array'];
    }

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class, 'solicitacao_id');
    }

    /** Os ids das lojas escolhidas, em ordem crescente. @return list<int> */
    public function ids(): array
    {
        return self::idsEmOrdem($this->escolhidas ?? []);
    }

    /** @param list<array{id: int|string}> $escolhidas @return list<int> */
    public static function idsEmOrdem(array $escolhidas): array
    {
        $ids = array_map(fn ($l) => (int) $l['id'], $escolhidas);
        sort($ids);

        return $ids;
    }

    /** Para as telas: "todas" e as lojas, cada uma com id, código e nome. */
    public function paraTela(): array
    {
        return [
            'todas'  => $this->todas,
            'lojas'  => array_values(array_map(fn ($l) => ['id' => (int) $l['id'], 'codigo' => $l['codigo'] === null ? null : (int) $l['codigo'], 'nome' => (string) $l['nome']], $this->escolhidas ?? [])),
        ];
    }

    /** "Todas as lojas" ou os nomes, separados por vírgula (para o log e para o aviso). */
    public function texto(): string
    {
        return $this->todas ? 'Todas as lojas' : implode(', ', array_map(fn ($l) => (string) $l['nome'], $this->escolhidas ?? []));
    }
}
