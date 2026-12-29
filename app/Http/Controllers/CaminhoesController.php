<?php

namespace App\Http\Controllers;

use App\Events\ChegadasAtualizadas;
use App\Models\CaminhaoAcesso;
use App\Models\User;
use App\Models\Fornecedor;
use App\Support\Chegadas\FornecedoresForaDosCaminhoes;
use App\Support\Chegadas\HistoricoDosCaminhoes as Historico;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use App\Support\Chegadas\TagsDosCaminhoes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Caminhões — só o admin (o Gate está no grupo de rotas).
 *
 * Quem usa a aba, pessoa por pessoa (17/12/2026): não vê, só vê ou pode
 * mexer (CaminhaoAcesso). E as opções da tela (ver OpcoesDosCaminhoes):
 * mostrar as notas no "Iniciar recebimento", não mostrar o número das notas e
 * "começar do zero". Cada mudança de opção avisa as telas abertas.
 */
class CaminhoesController extends Controller
{
    public function index(): Response
    {
        $niveis = CaminhaoAcesso::query()->pluck('nivel', 'user_id');

        return Inertia::render('Configuracoes/Caminhoes', [
            'opcoes'  => OpcoesDosCaminhoes::paraTela(),
            // Quais tags das notas entram na aba (17/12/2026).
            'tags'    => TagsDosCaminhoes::paraTela(),
            // Fornecedores cujas notas não viram caminhão (17/12/2026).
            'fornecedoresFora' => FornecedoresForaDosCaminhoes::paraTela(),
            // Todas as contas de gente, menos os admins (veem e mexem sempre).
            'pessoas' => User::query()
                ->whereNotIn('role', [User::ROLE_ADMIN, User::ROLE_SISTEMA])
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role'])
                ->map(fn(User $u) => [
                    'id'        => $u->id,
                    'nome'      => $u->name,
                    'email'     => $u->email,
                    'papel'     => $u->role,
                    'nivel'     => in_array($niveis[$u->id] ?? null, CaminhaoAcesso::NIVEIS, true) ? $niveis[$u->id] : 'nenhum',
                    // Visitante é só leitura: no máximo "só vê".
                    'podeMexer' => $u->role !== User::ROLE_VISITANTE,
                ])->values(),
            'admins'  => User::query()->where('role', User::ROLE_ADMIN)->orderBy('name')->pluck('name'),
        ]);
    }

    /** Libera (só vê / pode mexer) ou tira a aba Caminhões de uma pessoa. */
    public function acesso(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'nivel'   => ['required', Rule::in(['nenhum', ...CaminhaoAcesso::NIVEIS])],
        ]);

        $pessoa = User::findOrFail($dados['user_id']);

        if ($pessoa->isAdmin() || $pessoa->ehHipermon()) {
            throw ValidationException::withMessages(['nivel' => 'O administrador vê e mexe sempre: não precisa liberar.']);
        }
        if ($dados['nivel'] === CaminhaoAcesso::MEXER && $pessoa->ehVisitante()) {
            throw ValidationException::withMessages(['nivel' => 'Visitante só olha: no máximo "Só vê".']);
        }

        if ($dados['nivel'] === 'nenhum') {
            CaminhaoAcesso::where('user_id', $pessoa->id)->delete();
            $mensagem = "{$pessoa->name} não vê mais a aba Caminhões.";
        } else {
            CaminhaoAcesso::updateOrCreate(
                ['user_id' => $pessoa->id],
                ['nivel' => $dados['nivel'], 'liberado_por' => $request->user()->id],
            );
            $mensagem = $dados['nivel'] === CaminhaoAcesso::MEXER
                ? "{$pessoa->name} vê e pode mexer na aba Caminhões."
                : "{$pessoa->name} só vê a aba Caminhões.";
        }

        return back()->with('success', $mensagem . ' Vale na próxima tela que a pessoa abrir.');
    }

    public function update(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'notasNoInicio'   => ['required', 'boolean'],
            'esconderNumeros' => ['required', 'boolean'],
        ]);

        OpcoesDosCaminhoes::definir((bool) $dados['notasNoInicio'], (bool) $dados['esconderNumeros']);
        $this->avisarAsTelas();

        return back()->with('success', 'Opções dos caminhões salvas.');
    }

    /** Liga ou desliga uma tag: nota com tag desligada não vira caminhão. */
    public function tags(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'tag'   => ['required', Rule::in(array_keys(TagsDosCaminhoes::TAGS))],
            'entra' => ['required', 'boolean'],
        ]);

        TagsDosCaminhoes::definir($dados['tag'], (bool) $dados['entra']);
        $this->avisarAsTelas();

        $selo = TagsDosCaminhoes::TAGS[$dados['tag']][0];

        return back()->with('success', $dados['entra']
            ? "Notas com {$selo} voltam a entrar nos Caminhões."
            : "Notas com {$selo} não entram mais nos Caminhões (o que já começou a ser recebido continua).");
    }

    /** Tira um fornecedor (e as filiais dele) dos Caminhões, ou devolve. */
    public function fornecedores(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'fornecedor_id' => ['required', 'integer', Rule::exists('fornecedores', 'id')],
            'fora'          => ['required', 'boolean'],
        ]);

        FornecedoresForaDosCaminhoes::definir((int) $dados['fornecedor_id'], (bool) $dados['fora']);
        $this->avisarAsTelas();

        $nome = Fornecedor::whereKey($dados['fornecedor_id'])->value('nome');

        return back()->with('success', $dados['fora']
            ? "Notas de {$nome} não entram mais nos Caminhões (o que já começou a ser recebido continua)."
            : "Notas de {$nome} voltam a entrar nos Caminhões.");
    }

    /** "Começar do zero" (agora) ou "Mostrar tudo de novo". Nada é apagado. */
    public function comeco(Request $request): RedirectResponse
    {
        $dados = $request->validate(['acao' => ['required', 'in:agora,tudo']]);

        if ($dados['acao'] === 'agora') {
            $quando = OpcoesDosCaminhoes::comecarAgora();
            $mensagem = 'Pronto: a tela de Caminhões começa do zero, com o que chegar a partir de ' . $quando->timezone(config('app.timezone'))->format('d/m H:i') . '.';
            Historico::registrar(Historico::COMECOU_DO_ZERO, now()->toDateString(), [], 'z:' . $quando->toIso8601String(),
                'A tela passou a mostrar só o que chegou a partir de ' . Historico::quando($quando) . '.', $request->user());
        } else {
            OpcoesDosCaminhoes::mostrarTudo();
            $mensagem = 'A tela de Caminhões voltou a mostrar tudo.';
            Historico::registrar(Historico::MOSTROU_TUDO, now()->toDateString(), [], null, 'A tela voltou a mostrar tudo.', $request->user());
        }

        $this->avisarAsTelas();

        return back()->with('success', $mensagem);
    }

    private function avisarAsTelas(): void
    {
        rescue(fn() => event(new ChegadasAtualizadas(now()->toDateString())), report: true);
    }
}
