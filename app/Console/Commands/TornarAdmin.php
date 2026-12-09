<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Torna uma conta administradora, pelo e-mail:
 *
 *   php artisan usuarios:tornar-admin pessoa@empresa.com
 *
 * Existe para o dia do merge: quem publica precisa entrar como admin logo
 * depois do deploy, e mudar o papel de uma conta que já existe é mudar dado —
 * por isso não é uma migration (a conferência do deploy acusaria e pararia o
 * deploy, como deve). É um passo à vista, rodado à mão, que diz o que mudou.
 *
 * O e-mail vem no comando, e não no código: o repositório é público.
 * Admin vê tudo e não usa perfil de acesso, então o perfil da conta sai junto
 * (como na tela de Usuários).
 */
class TornarAdmin extends Command
{
    protected $signature = 'usuarios:tornar-admin {email : O e-mail da conta}';

    protected $description = 'Torna administradora a conta deste e-mail (o perfil de acesso sai junto)';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $conta = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $conta || $conta->ehHipermon()) {
            $this->error("Não há conta com o e-mail {$email}.");

            return self::FAILURE;
        }

        if ($conta->isAdmin()) {
            $this->info("{$conta->name} ({$conta->email}) já é admin. Nada mudou.");

            return self::SUCCESS;
        }

        $antes = $conta->role;
        $conta->update(['role' => User::ROLE_ADMIN]);
        $conta->perfisDeAcesso()->detach();

        $this->info("✓ {$conta->name} ({$conta->email}): papel {$antes} → admin. Vê todas as telas.");

        return self::SUCCESS;
    }
}
