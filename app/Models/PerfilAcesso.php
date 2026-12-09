<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Um perfil de acesso: o nome de um setor (Compras, Recebimento, Padaria...) e
 * as telas que quem tem esse perfil vê. Mudar o perfil muda para todos que o
 * usam, na próxima tela que abrirem.
 *
 * O perfil não vale para o administrador, que vê tudo. Conta sem perfil segue
 * como antes dos perfis: as telas vêm do papel (ver User::pelaTela).
 */
class PerfilAcesso extends Model
{
    protected $table = 'perfis_acesso';

    protected $fillable = ['nome', 'telas'];

    protected $casts = [
        'telas' => 'array',
    ];

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'usuario_perfil_acesso', 'perfil_acesso_id', 'user_id')
            ->withTimestamps();
    }

    public function libera(string $tela): bool
    {
        return in_array($tela, $this->telas ?? [], true);
    }
}
