<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\ContasDasPessoas;
use App\Support\Solicitacoes\ListaDoSetor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Pessoas dos setores (só o administrador): a lista de quem
 * trabalha em cada setor das Solicitações e a conta do sistema de cada pessoa,
 * todos os setores numa tela só.
 *
 * É a mesma lista dos Ajustes de cada setor (AjustesDoSetorController, também
 * só do administrador), que usa estas mesmas rotas, com as mesmas regras
 * (ver ListaDoSetor e ContasDasPessoas): uma conta fica em um setor só, quem
 * sai da lista solta a conta e nada se apaga.
 */
class PessoasDosSetoresController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Configuracoes/PessoasDosSetores', [
            'setores' => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['id', 'nome'])
                ->map(fn (SolicitacaoSetor $s) => ['id' => $s->id, 'nome' => $s->nome, 'pessoas' => ListaDoSetor::pessoasComConta($s)])
                ->all(),
            'desativados' => SolicitacaoSetor::where('ativo', false)->count(),
        ]);
    }

    public function criarPessoa(Request $request, SolicitacaoSetor $setor): RedirectResponse
    {
        abort_unless($setor->ativo, 404);
        ListaDoSetor::criarPessoa($request, $setor);

        return back();
    }

    public function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        ListaDoSetor::atualizarPessoa($request, $pessoa);

        return back();
    }

    /** As contas livres com nome parecido (conta que já está em algum setor não aparece). */
    public function contas(Request $request): JsonResponse
    {
        return response()->json(['contas' => ContasDasPessoas::parecidas(mb_substr((string) $request->query('nome', ''), 0, 80))]);
    }

    public function vincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $request->validate(['user_id' => ['required', 'integer']], ['user_id.required' => 'Escolha a conta.']);
        ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id'));

        return back();
    }

    public function desvincularConta(SolicitacaoPessoa $pessoa): RedirectResponse
    {
        ContasDasPessoas::desvincular($pessoa);

        return back();
    }
}
