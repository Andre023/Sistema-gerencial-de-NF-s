<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\LojaDasSolicitacoes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Solicitações › Lojas (só o administrador): as lojas que o formulário
 * oferece, pelo número. Cadastro só das Solicitações, independente da Padaria
 * (pedido de 15/12/2026).
 *
 * Desativar tira a loja do formulário e deixa voltar depois; apagar tira de
 * vez. Nenhum dos dois mexe nos pedidos: cada pedido guarda o número das lojas
 * que escolheu.
 */
class LojasDasSolicitacoesController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Solicitacoes/Lojas', [
            'lojas' => LojaDasSolicitacoes::orderBy('numero')->get()
                ->map(fn (LojaDasSolicitacoes $l) => ['id' => $l->id, 'numero' => $l->numero, 'ativa' => $l->ativa]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'numero' => ['required', 'integer', 'min:1', 'max:9999', Rule::unique('solicitacao_lojas_cadastro', 'numero')],
        ], [
            'numero.required' => 'Digite o número da loja.',
            'numero.integer'  => 'Só números.',
            'numero.min'      => 'O número começa em 1.',
            'numero.max'      => 'Número grande demais.',
            'numero.unique'   => 'Essa loja já está na lista.',
        ]);

        LojaDasSolicitacoes::create(['numero' => (int) $dados['numero'], 'ativa' => true]);

        return back()->with('sucesso', 'Loja ' . (int) $dados['numero'] . ' cadastrada: já aparece no formulário.');
    }

    /** Ativa ou desativa (sai do formulário, mas pode voltar). */
    public function update(Request $request, LojaDasSolicitacoes $loja): RedirectResponse
    {
        $dados = $request->validate(['ativa' => ['required', 'boolean']]);
        $loja->update(['ativa' => (bool) $dados['ativa']]);

        return back()->with('sucesso', "Loja {$loja->numero} " . ($loja->ativa ? 'voltou para o formulário.' : 'saiu do formulário.'));
    }

    public function destroy(Request $request, LojaDasSolicitacoes $loja): RedirectResponse
    {
        $loja->delete();
        Log::info('Loja das Solicitações apagada', ['numero' => $loja->numero, 'por' => $request->user()->id . ' ' . $request->user()->name]);

        return back()->with('sucesso', "Loja {$loja->numero} apagada. Os pedidos que já tinham essa loja continuam com ela.");
    }
}
