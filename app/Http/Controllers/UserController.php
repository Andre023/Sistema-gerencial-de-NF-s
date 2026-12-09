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
    /** Áreas vindas do Hiper Compras: Padaria e Cadastro de produtos (e a função nele). */
    private const REGRAS_ACESSO = [
        'acesso_padaria'  => ['sometimes', 'boolean'],
        'acesso_cadastro' => ['sometimes', 'boolean'],
        'perfil_cadastro' => ['sometimes', 'nullable', 'in:comprador,auxiliar'],
        // Perfil de acesso (quais telas vê). Vazio: as telas seguem o papel.
        'perfil_acesso_id' => ['sometimes', 'nullable', 'integer', 'exists:perfis_acesso,id'],
    ];

    /**
     * Grava o perfil de acesso em `usuario_perfil_acesso` (tabela nova).
     * Admin vê tudo e não tem perfil: virar admin apaga o que houver.
     */
    private function salvarPerfil(User $user, array $dados): void
    {
        if (! array_key_exists('perfil_acesso_id', $dados) && ! $user->isAdmin()) {
            return;
        }

        $id = $user->isAdmin() ? null : ($dados['perfil_acesso_id'] ?? null);

        $user->perfisDeAcesso()->sync($id ? [$id] : []);
        $user->unsetRelation('perfisDeAcesso');
    }

    /**
     * Grava as áreas em `usuario_acessos` (tabela nova; `users` não muda).
     * Só mexe quando o formulário mandou as chaves; sem Cadastro, a função
     * nele some junto — senão voltaria sozinha ao religar a área.
     */
    private function salvarAcesso(User $user, array $dados): void
    {
        if (! array_key_exists('acesso_padaria', $dados) && ! array_key_exists('acesso_cadastro', $dados)) {
            return;
        }

        $atual = $user->acesso;
        $cadastro = (bool) ($dados['acesso_cadastro'] ?? $atual?->cadastro ?? false);

        // Com perfil de acesso, quem abre o Cadastro é o perfil; a função
        // (comprador ou auxiliar) continua sendo de cada pessoa.
        $perfilAbreCadastro = (bool) $user->perfilDeAcesso()?->libera(Telas::CADASTRO);

        UsuarioAcesso::updateOrCreate(['user_id' => $user->id], [
            'padaria'         => (bool) ($dados['acesso_padaria'] ?? $atual?->padaria ?? false),
            'cadastro'        => $cadastro,
            'perfil_cadastro' => ($cadastro || $perfilAbreCadastro)
                ? ($dados['perfil_cadastro'] ?? $atual?->perfil_cadastro ?? UsuarioAcesso::PERFIL_AUXILIAR)
                : null,
        ]);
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
                // Áreas vindas do Hiper Compras (tabela usuario_acessos)
                'acesso_padaria'  => (bool) $u->acesso?->padaria,
                'acesso_cadastro' => (bool) $u->acesso?->cadastro,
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

        // O perfil antes das áreas: é ele que diz se a função no Cadastro fica
        $this->salvarPerfil($user, $dados);
        $this->salvarAcesso($user, $dados);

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
        $this->salvarAcesso($user, $dados);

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
