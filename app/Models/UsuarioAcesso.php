<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * As áreas que vieram do Hiper Compras (Padaria e Cadastro de produtos), por
 * conta.
 *
 * Mora numa tabela própria, e não em colunas de `users`, porque nada do que já
 * existe no banco pode mudar. O papel da conta (recebimento, pré-lote,
 * compras…) continua valendo para a fila de notas; estas chaves só abrem as
 * áreas novas. Administrador sempre tem as duas, com ou sem linha aqui.
 */
class UsuarioAcesso extends Model
{
    protected $table = 'usuario_acessos';

    public const PERFIL_COMPRADOR = 'comprador';   // dá o parecer da ficha
    public const PERFIL_AUXILIAR  = 'auxiliar';    // cadastra no ERP

    public const PERFIS_CADASTRO = [self::PERFIL_COMPRADOR, self::PERFIL_AUXILIAR];

    protected $fillable = ['user_id', 'padaria', 'cadastro', 'perfil_cadastro'];

    protected $casts = [
        'padaria'  => 'boolean',
        'cadastro' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
