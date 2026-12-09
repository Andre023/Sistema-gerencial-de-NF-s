<?php

namespace Tests;

use App\Models\PerfilAcesso;
use App\Models\User;
use App\Support\Telas;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dá à conta um perfil de acesso com as telas do perfil-padrão do papel e
     * mais estas (ex.: ['padaria']), como o admin faria em Usuários. Devolve a
     * conta recarregada.
     *
     * @param  list<string>  $telas
     */
    protected function comTelas(User $user, array $telas): User
    {
        [$nome, $padrao] = PerfilAcesso::PADRAO_DOS_PAPEIS[$user->role] ?? [ucfirst($user->role), []];
        $todas = Telas::normalizar([...$padrao, ...$telas]);

        $perfil = PerfilAcesso::firstOrCreate(
            ['nome' => $nome . ' + ' . implode(' + ', $telas)],
            ['telas' => $todas],
        );

        $user->perfisDeAcesso()->sync([$perfil->id]);

        return $user->fresh();
    }
}
