<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma rodada de cotação CEASA: do estoque baixo das lojas até o pedido.
 *
 * As planilhas em si moram nas folhas (CotacaoFolha). A cotação é só o
 * envelope — o título que aparece na lista e quem abriu.
 */
class Cotacao extends Model
{
    protected $table = 'cotacoes';

    protected $fillable = ['titulo', 'criada_por', 'chegada_prevista'];

    protected $casts = ['chegada_prevista' => 'date'];

    /** As duas lojas que fazem cotação na CEASA. */
    public const LOJAS = [
        'gb' => ['nome' => 'Gentil Bicalho', 'sigla' => 'GB'],
        'wa' => ['nome' => 'Wilson Alvarenga', 'sigla' => 'WA'],
    ];

    /** Os setores, na ordem em que aparecem na lista que vai ao fornecedor. */
    public const SETORES = [
        'merc'  => 'Mercearia',
        'beb'   => 'Bebidas',
        'frios' => 'Frios',
    ];

    public function folhas(): HasMany
    {
        return $this->hasMany(CotacaoFolha::class)->orderBy('ordem')->orderBy('id');
    }

    /**
     * As lojas das notas que contam para cada loja da cotação: a loja e o
     * restaurante dela (Hiperlanches) — o item do restaurante pode vir na nota
     * lançada em qualquer uma das duas.
     */
    public const LOJAS_DAS_NOTAS = [
        'gb' => [2, 3],
        'wa' => [12, 11],
    ];

    public function destinos(): HasMany
    {
        return $this->hasMany(CotacaoDestino::class);
    }

    /**
     * Quando a mercadoria deveria chegar, se ninguém mudou: dois dias depois
     * de a cotação ser aberta. A lista é feita na segunda, a compra é na terça
     * e a entrega na quarta (a de quinta compra na sexta e entrega no sábado).
     */
    public const DIAS_ATE_A_CHEGADA = 2;

    public function chegadaPrevista(): \Carbon\CarbonImmutable
    {
        return $this->chegada_prevista
            ? \Carbon\CarbonImmutable::parse($this->chegada_prevista->toDateString())
            : \Carbon\CarbonImmutable::parse($this->created_at)->startOfDay()->addDays(self::DIAS_ATE_A_CHEGADA);
    }

    public function criadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criada_por');
    }
}
