<?php

namespace App\Http\Middleware;

use App\Support\Solicitacoes\SessaoDoSetor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** As telas do painel do setor: só com o perfil do setor logado e válido. */
class SetorLogado
{
    public function handle(Request $request, Closure $next): Response
    {
        $setor = SessaoDoSetor::atual($request);

        if (! $setor) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Entre com o perfil do setor.'], 401);
            }

            // redirect() simples, e não guest(): o "voltar para onde ia" da
            // sessão é do login do sistema, e o setor não deve mexer nele.
            return redirect()->route('solicitacoes.setor.entrar');
        }

        $request->attributes->set('setor', $setor);

        return $next($request);
    }
}
