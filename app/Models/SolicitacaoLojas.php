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

    /**
     * O número da loja: é ele que identifica a loja (pedido de 15/12/2026).
     * Pedido feito antes disso guarda o id do cadastro da Padaria em `id` e o
     * número em `codigo`.
     */
    public static function numero(array $loja): int
    {
        return (int) ($loja['codigo'] ?? $loja['id']);
    }

    /** Os números das lojas escolhidas, em ordem crescente. @return list<int> */
    public function ids(): array
    {
        return self::idsEmOrdem($this->escolhidas ?? []);
    }

    /** @param list<array{id?: int|string, codigo?: int|string|null}> $escolhidas @return list<int> */
    public static function idsEmOrdem(array $escolhidas): array
    {
        $ids = array_map(fn ($l) => self::numero($l), $escolhidas);
        sort($ids);

        return $ids;
    }

    /** Para as telas: "todas" e as lojas, cada uma com o número em `id` e `codigo`. */
    public function paraTela(): array
    {
        return [
            'todas'  => $this->todas,
            'lojas'  => array_values(array_map(fn ($l) => ['id' => self::numero($l), 'codigo' => self::numero($l), 'nome' => (string) ($l['nome'] ?? '')], $this->escolhidas ?? [])),
        ];
    }

    /**
     * "Todas as lojas", "Loja 2" ou "Lojas 2, 12": as telas mostram só o número
     * da loja (pedido de 15/12/2026). Para o aviso e o log.
     */
    public function texto(): string
    {
        if ($this->todas) {
            return 'Todas as lojas';
        }
        $numeros = array_map(fn ($l) => isset($l['codigo']) ? (string) $l['codigo'] : (string) $l['nome'], $this->escolhidas ?? []);

        return (count($numeros) === 1 ? 'Loja ' : 'Lojas ') . implode(', ', $numeros);
    }
}
