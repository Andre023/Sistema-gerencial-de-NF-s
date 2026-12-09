<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comentário da equipe numa ficha de cadastro. O fornecedor nunca vê.
 * Só quem escreveu (ou um administrador) apaga.
 */
class FichaComentario extends Model
{
    protected $table = 'ficha_comentarios';

    public const TAMANHO = 1000;
    public const LIMITE_POR_FICHA = 200;

    protected $fillable = ['ficha_id', 'user_id', 'autor', 'texto'];

    public function ficha(): BelongsTo
    {
        return $this->belongsTo(FichaCadastro::class, 'ficha_id');
    }

    public function paraTela(): array
    {
        return [
            'id'       => $this->id,
            'texto'    => $this->texto,
            'autor'    => $this->autor,
            'autorId'  => $this->user_id,
            'criadoEm' => $this->created_at?->toIso8601String(),
        ];
    }
}
