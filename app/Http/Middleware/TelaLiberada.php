<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tela fechada pelo perfil de acesso (uso: TelaLiberada::class . ':ver-fila').
 *
 * Igual ao `can:` de sempre, com uma diferença para quem ABRE a tela pelo
 * navegador (link antigo, favorito, o "voltar para onde ia" do login): em vez
 * da página de erro, vai para a tela inicial da conta, com o recado. Ações e
 * pedidos da tela (POST, JSON) continuam recebendo 403.
 */
class TelaLiberada
{
    public function handle(Request $request, Closure $next, string $habilidade): Response
    {
        $user = $request->user();

        if ($user && Gate::forUser($user)->allows($habilidade)) {
            return $next($request);
        }

        if ($user && $request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->route($user->rotaInicial())
                ->with('erro', 'Seu perfil de acesso não abre essa tela.');
        }

        abort(403);
    }
}
