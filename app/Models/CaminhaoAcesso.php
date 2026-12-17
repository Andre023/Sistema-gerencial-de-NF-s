<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Quem usa a aba Caminhões, pessoa por pessoa (Configurações › Caminhões),
 * desde 17/12/2026. Sem linha = não vê; o admin vê e mexe sempre.
 */
class CaminhaoAcesso extends Model
{
    public const VER   = 'ver';
    public const MEXER = 'mexer';

    public const NIVEIS = [self::VER, self::MEXER];

    protected $table = 'caminhao_acessos';

    protected $fillable = ['user_id', 'nivel', 'liberado_por'];
}
