<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um comentário no pedido: quem pediu, o setor ou o administrador escreveu.
 *
 * Quem pediu nunca vê QUEM do setor escreveu (a mesma regra de "quem está
 * fazendo"): para ele, o comentário do setor aparece com o nome do setor, e o
 * do administrador como "Administrador do sistema". O setor e o administrador
 * veem o nome de quem escreveu.
 */
class SolicitacaoComentario extends Model
{
    public const UPDATED_AT = null;

    public const QUEM_PEDIU = 'quem_pediu';
    public const SETOR = 'setor';
    public const ADMIN = 'admin';

    protected $table = 'solicitacao_comentarios';

    protected $fillable = ['solicitacao_id', 'lado', 'nome', 'pessoa_id', 'user_id', 'texto'];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class, 'solicitacao_id');
    }

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }

    /** Como aparece na tela: `publica` (quem pediu) ou `setor` (o setor e o administrador). */
    public function paraTela(string $visao, ?string $setorNome): array
    {
        $publica = $visao === 'publica';

        [$nome, $detalhe] = match ($this->lado) {
            self::SETOR => $publica ? [$setorNome ?? 'Setor', null] : [$this->nome, $setorNome],
            self::ADMIN => $publica ? ['Administrador do sistema', null] : [$this->nome, 'administrador'],
            default     => [$this->nome, 'quem pediu'],
        };

        return [
            'id'      => $this->id,
            'lado'    => $this->lado,
            'nome'    => $nome,
            'detalhe' => $detalhe,
            'texto'   => $this->texto,
            'em'      => $this->created_at?->toIso8601String(),
        ];
    }
}
