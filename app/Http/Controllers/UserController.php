<?php

namespace App\Http\Controllers;

use App\Models\PerfilAcesso;
use App\Models\User;
use App\Models\UsuarioAcesso;
use App\Support\Telas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /** Perfil de acesso (quais telas vê) e a função no Cadastro. */
    private const REGRAS_ACESSO = [
        // Vazio: a conta só vê as Solicitações.
        'perfil_acesso_id' => ['sometimes', 'nullable', 'integer', 'exists:perfis_acesso,id'],
        'perfil_cadastro'  => ['sometimes', 'nullable', 'in:comprador,auxiliar'],
    ];

    /**
     * Grava o perfil de acesso em `usuario_perfil_acesso` (tabela nova).
     * Admin (vê tudo) e Solicitante (só Solicitações) não usam perfil: virar
     * um deles apaga o que houver.
     */
    private function salvarPerfil(User $user, array $dados): void
    {
        if (! array_key_exists('perfil_acesso_id', $dados) && $user->usaPerfilDeAcesso()) {
            return;
        }

        $id = $user->usaPerfilDeAcesso() ? ($dados['perfil_acesso_id'] ?? null) : null;

        $user->perfisDeAcesso()->sync($id ? [$id] : []);
        $user->unsetRelation('perfisDeAcesso');
    }

    /**
     * Guarda a função no Cadastro (comprador ou auxiliar) em `usuario_acessos`.
     * Quem abre o Cadastro é o perfil de acesso; a função é de cada pessoa. Sem
     * o Cadastro, a função some junto (senão voltaria sozinha ao religar).
     *
     * As colunas padaria/cadastro dessa tabela são de antes dos perfis e não
     * abrem mais nada: ficam como estão.
     */
    private function salvarFuncaoNoCadastro(User $user, array $dados): void
    {
        if (! array_intersect(['perfil_cadastro', 'perfil_acesso_id', 'role'], array_keys($dados))) {
            return;
        }

        $atual = $user->acesso;
        $funcao = ! $user->isAdmin() && $user->podeUsarCadastro()
            ? ($dados['perfil_cadastro'] ?? $atual?->perfil_cadastro ?? UsuarioAcesso::PERFIL_AUXILIAR)
            : null;

        if (! $atual && $funcao === null) {
            return;
        }

        UsuarioAcesso::updateOrCreate(['user_id' => $user->id], ['perfil_cadastro' => $funcao]);
    }

    // ─── INDEX ────────────────────────────────────────────────────────────────

    public function index(): Response
    {
        // O Hipermon (perfil de novidades) não é conta de gente: fica fora
        $usuarios = User::select('id', 'name', 'email', 'role', 'acumula_recebimento', 'created_at')
            ->with(['acesso', 'perfisDeAcesso'])
            ->where('role', '!=', User::ROLE_SISTEMA)
            ->orderBy('name')
            ->get()
            ->map(fn($u) => [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'role'       => $u->role,
                'acumula_recebimento' => (bool) $u->acumula_recebimento,
                'created_at' => $u->created_at,
                // Função no Cadastro (tabela usuario_acessos) e perfil de acesso
                'perfil_cadastro' => $u->acesso?->perfil_cadastro,
                'perfil_acesso_id' => $u->perfilDeAcesso()?->id,
            ]);

        return Inertia::render('Usuarios/Index', [
            'usuarios' => $usuarios,
            'papeis'   => User::ROLES,
            // Os perfis para escolher, com as telas (a tela mostra o que cada um abre)
            'perfis'   => PerfilAcesso::orderBy('nome')->get(['id', 'nome', 'telas'])
                ->map(fn (PerfilAcesso $p) => ['id' => $p->id, 'nome' => $p->nome, 'telas' => Telas::normalizar($p->telas ?? [])]),
            'telas'    => Telas::paraTela(),
        ]);
    }

    // ─── STORE ────────────────────────────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|lowercase|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', Password::defaults()],
            'role'     => ['required', Rule::in(User::ROLES)],
            'acumula_recebimento' => ['sometimes', 'boolean'],
            ...self::REGRAS_ACESSO,
        ]);

        $user = User::create([
            'name'              => $dados['name'],
            'email'             => $dados['email'],
            'password'          => Hash::make($dados['password']),
            'role'              => $dados['role'],
            'acumula_recebimento' => (bool) ($dados['acumula_recebimento'] ?? false),
            'email_verified_at' => now(), // criado por um admin — já confiável
        ]);

        // O perfil antes da função: é ele que diz se o Cadastro abre
        $this->salvarPerfil($user, $dados);
        $this->salvarFuncaoNoCadastro($user, $dados);

        return back()->with('sucesso', 'Usuário criado com sucesso.');
    }

    // ─── UPDATE ───────────────────────────────────────────────────────────────

    public function update(Request $request, User $user): RedirectResponse
    {
        // Ele não aparece na lista, mas a URL é previsível: editar o Hipermon
        // (papel, e-mail, senha) o transformaria numa conta de verdade.
        abort_if($user->ehHipermon(), 404);

        $dados = $request->validate([
            'name'     => 'sometimes|string|max:255',
            'email'    => ['sometimes', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'role'     => ['sometimes', Rule::in(User::ROLES)],
            'acumula_recebimento' => ['sometimes', 'boolean'],
            ...self::REGRAS_ACESSO,
        ]);

        // Impede que o último admin perca o papel de admin (evita lockout)
        if (
            isset($dados['role']) &&
            $dados['role'] !== User::ROLE_ADMIN &&
            $user->isAdmin() &&
            User::where('role', User::ROLE_ADMIN)->count() <= 1
        ) {
            return back()->withErrors(['role' => 'Este é o único administrador — promova outro antes de rebaixá-lo.']);
        }

        $user->fill([
            'name'  => $dados['name']  ?? $user->name,
            'email' => $dados['email'] ?? $user->email,
            'role'  => $dados['role']  ?? $user->role,
            'acumula_recebimento' => array_key_exists('acumula_recebimento', $dados)
                ? (bool) $dados['acumula_recebimento']
                : $user->acumula_recebimento,
        ]);

        if (!empty($dados['password'])) {
            $user->password = Hash::make($dados['password']);
        }

        $user->save();
        $this->salvarPerfil($user, $dados);
        $this->salvarFuncaoNoCadastro($user, $dados);

        return back()->with('sucesso', 'Usuário atualizado.');
    }

    // ─── DESTROY ──────────────────────────────────────────────────────────────

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->ehHipermon(), 404);

        if ($user->id === $request->user()->id) {
            return back()->withErrors(['usuario' => 'Você não pode excluir a própria conta.']);
        }

        // Último admin e histórico de notas: a regra mora no model porque o
        // Perfil (a pessoa apagando a si mesma) precisa exatamente da mesma.
        if ($impedimento = $user->impedimentoParaExclusao()) {
            return back()->withErrors(['usuario' => $impedimento]);
        }

        $user->delete();

        return back()->with('sucesso', 'Usuário removido.');
    }
}
