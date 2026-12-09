<?php

namespace App\Support\Cadastro;

use App\Models\FichaCadastro;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem vê qual ficha. Veio do Hiper Compras (fichaVisivel / filtroDoComprador).
 *
 * O comprador, nas fichas em aberto (pendentes e em espera), vê só as que o
 * fornecedor o escolheu como comprador — exatamente as que o avisam. As
 * cadastradas e rejeitadas continuam visíveis para todos do Cadastro. A regra
 * vale no servidor, não só na tela: a lista, as fotos, o parecer e os
 * comentários de uma ficha de outro comprador respondem 404.
 *
 * Quem cadastra (auxiliar) e o administrador veem todas.
 */
final class VisibilidadeFicha
{
    public static function soAsProprias(User $user): bool
    {
        return $user->ehCompradorDoCadastro();
    }

    public static function visivel(User $user, FichaCadastro $ficha): bool
    {
        if (! self::soAsProprias($user) || ! $ficha->estaAberta()) {
            return true;
        }

        if ($ficha->responsavel_id) {
            return $ficha->responsavel_id === $user->id;
        }

        return CompradoresDaFicha::fichaIndica($ficha, $user->name);
    }

    /** Restringe a consulta ao que o comprador pode ver. */
    public static function filtrar(Builder $q, User $user): Builder
    {
        if (! self::soAsProprias($user)) {
            return $q;
        }

        // Fichas antigas (sem responsavel_id): reconhecidas pelo nome digitado.
        $antigas = FichaCadastro::query()
            ->whereIn('status', FichaCadastro::ABERTAS)
            ->whereNull('responsavel_id')
            ->limit(2000)
            ->get(['id', 'gestor', 'extras', 'campos_snapshot'])
            ->filter(fn(FichaCadastro $f) => CompradoresDaFicha::fichaIndica($f, $user->name))
            ->pluck('id');

        return $q->where(function (Builder $w) use ($user, $antigas) {
            $w->whereNotIn('status', FichaCadastro::ABERTAS)
                ->orWhere('responsavel_id', $user->id);

            if ($antigas->isNotEmpty()) {
                $w->orWhereIn('id', $antigas);
            }
        });
    }
}
