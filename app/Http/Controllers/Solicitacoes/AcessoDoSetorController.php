<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Entrar e sair com o perfil do setor (a senha que o setor divide). */
class AcessoDoSetorController extends Controller
{
    public function mostrar(Request $request): Response
    {
        if (SessaoDoSetor::atual($request)) {
            return redirect()->route('solicitacoes.setor.painel');
        }

        return Inertia::render('Solicitacoes/Setor/Entrar', [
            'setores'   => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'slug'])
                ->map(fn ($s) => ['id' => $s->id, 'nome' => $s->nome, 'slug' => $s->slug]),
            'escolhido' => $request->query('setor'),
        ])->toResponse($request);
    }

    public function entrar(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'setor'   => ['required', 'integer'],
            'senha'   => ['required', 'string', 'max:200'],
            'lembrar' => ['boolean'],
        ], [
            'setor.required' => 'Escolha o setor.',
            'senha.required' => 'Digite a senha do setor.',
        ]);

        // Por IP e setor: a empresa inteira costuma sair pelo mesmo IP, e um
        // setor errando a senha não pode travar o login dos outros.
        $chave = 'solicitacoes-setor:' . $request->ip() . ':' . $dados['setor'];
        if (RateLimiter::tooManyAttempts($chave, 8)) {
            throw ValidationException::withMessages([
                'senha' => 'Muitas tentativas. Tente de novo em ' . RateLimiter::availableIn($chave) . ' segundos.',
            ]);
        }

        $setor = SolicitacaoSetor::where('ativo', true)->find($dados['setor']);
        if (! $setor || ! Hash::check($dados['senha'], $setor->password)) {
            RateLimiter::hit($chave, 60);
            throw ValidationException::withMessages(['senha' => 'A senha não confere com a do setor.']);
        }

        RateLimiter::clear($chave);
        SessaoDoSetor::entrar($request, $setor, (bool) ($dados['lembrar'] ?? false));

        return redirect()->route('solicitacoes.setor.painel');
    }

    public function sair(Request $request): RedirectResponse
    {
        SessaoDoSetor::sair($request);
        $request->session()->regenerateToken();

        return redirect()->route('solicitacoes.setor.entrar');
    }
}
