<?php

namespace App\Http\Controllers;

use App\Models\CaminhaoAcesso;
use App\Models\Mensagem;
use App\Models\User;
use App\Services\Novidades;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Novidades: o admin escreve, o Hipermon conta no chat
 * (App\Services\Novidades) para todo mundo ou para as pessoas escolhidas
 * (17/12/2026). Só admin — o Gate está na rota.
 */
class NovidadeController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Configuracoes/Novidades', [
            'hipermon'   => User::hipermon()?->only(['id', 'name', 'avatar']),
            'pessoas'    => User::where('role', '!=', User::ROLE_SISTEMA)->count(),
            // Para "Escolher pessoas": cada conta, e se tem a aba Caminhões
            // (admin, ou liberada em Configurações › Caminhões) para o atalho.
            'contas'     => (function () {
                $comCaminhoes = CaminhaoAcesso::query()->whereIn('nivel', CaminhaoAcesso::NIVEIS)->pluck('user_id')->flip();

                return User::where('role', '!=', User::ROLE_SISTEMA)->orderBy('name')->get(['id', 'name', 'role'])
                    ->map(fn(User $u) => [
                        'id'        => $u->id,
                        'nome'      => $u->name,
                        'papel'     => $u->role,
                        'caminhoes' => $u->isAdmin() || isset($comCaminhoes[$u->id]),
                    ])->values();
            })(),
            'historico'  => Novidades::historico(),
            'textoMax'   => Mensagem::TEXTO_MAX,
            'diasDeVida' => Mensagem::DIAS_DE_VIDA,
        ]);
    }

    public function publicar(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'texto'     => ['required', 'string', 'max:' . Mensagem::TEXTO_MAX],
            'para'      => ['nullable', Rule::in(['todos', 'escolher'])],
            'pessoas'   => ['nullable', 'array', 'required_if:para,escolher'],
            'pessoas.*' => ['integer'],
        ], [
            'texto.required'      => 'Escreva a novidade antes de enviar.',
            'pessoas.required_if' => 'Escolha pelo menos uma pessoa.',
        ]);

        $escolhidas = ($dados['para'] ?? 'todos') === 'escolher'
            ? array_values(array_unique(array_map('intval', $dados['pessoas'] ?? [])))
            : null;

        if ($escolhidas !== null && Novidades::destinatarios($escolhidas)->isEmpty()) {
            throw ValidationException::withMessages(['pessoas' => 'Escolha pelo menos uma pessoa.']);
        }

        $texto = trim($dados['texto']);

        abort_unless(User::hipermon(), 409, 'A conta do Hipermon ainda não existe.');

        $total = Novidades::publicar($texto, $escolhidas);

        return back()->with('sucesso', "Novidade enviada para {$total} pessoa" . ($total === 1 ? '' : 's')
            . ($escolhidas !== null ? ($total === 1 ? ' escolhida.' : ' escolhidas.') : '.'));
    }
}
