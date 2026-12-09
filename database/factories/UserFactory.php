<?php

namespace Database\Factories;

use App\Models\PerfilAcesso;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'role' => User::ROLE_RECEBIMENTO,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * A conta nasce com o perfil de acesso padrão do papel (o mesmo que as
     * contas que já existiam ganharam no deploy dos perfis): sem perfil, ela
     * só veria as Solicitações. Para testar a conta sem perfil, use semPerfil().
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            if ($perfil = PerfilAcesso::padraoDoPapel($user->role)) {
                $user->perfisDeAcesso()->syncWithoutDetaching([$perfil->id]);
                $user->unsetRelation('perfisDeAcesso');
            }
        });
    }

    /** Estado: conta sem perfil de acesso (só vê as Solicitações). */
    public function semPerfil(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->perfisDeAcesso()->detach();
            $user->unsetRelation('perfisDeAcesso');
        });
    }

    /**
     * Estado: usuário administrador.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_ADMIN,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
