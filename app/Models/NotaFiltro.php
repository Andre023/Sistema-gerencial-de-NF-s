<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * O filtro de lojas que cada usuário deixa salvo na tela de Notas (pedido de
 * 18/12/2026, como o CaminhaoFiltro da aba Caminhões). Uma linha por conta;
 * sem linha = todas as lojas.
 */
class NotaFiltro extends Model
{
    protected $table = 'nota_filtros';

    protected $fillable = ['user_id', 'lojas'];

    protected $casts = ['lojas' => 'array'];

    /** @return list<int> as lojas salvas pela conta (só as que existem), em ordem. */
    public static function lojasDe(User $user): array
    {
        $lojas = static::query()->where('user_id', $user->id)->value('lojas');
        $lojas = is_string($lojas) ? json_decode($lojas, true) : $lojas;

        return self::limpar(is_array($lojas) ? $lojas : []);
    }

    /** @param list<int> $lojas */
    public static function fixar(User $user, array $lojas): array
    {
        $lojas = self::limpar($lojas);
        static::updateOrCreate(['user_id' => $user->id], ['lojas' => $lojas]);

        return $lojas;
    }

    private static function limpar(array $lojas): array
    {
        $lojas = array_values(array_unique(array_intersect(array_map('intval', $lojas), Nota::LOJAS)));
        sort($lojas);

        return $lojas;
    }
}
