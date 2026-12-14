<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Support\Solicitacoes\ContasDasPessoas;
use App\Support\Solicitacoes\ListaDoSetor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O que o próprio setor arruma: a lista de quem trabalha nele (para escolher
 * quem está fazendo, e para quem pede escolher quem precisa atender) e os tipos
 * de pedido do formulário. A senha não: é o administrador do sistema quem troca
 * (ver SetoresController).
 *
 * As regras das listas são as mesmas da tela do administrador (ver
 * ListaDoSetor): nada se apaga, e quem sai da lista fica guardado.
 *
 * Cada pessoa da lista pode ser ligada à conta dela no sistema: ao digitar o
 * nome aparecem as contas com nome parecido (ver ContasDasPessoas). Uma conta
 * fica em um setor só, e quem sai da lista solta a conta.
 *
 * Um tipo de pedido pode ter o formato do ERP (ver FormatoDoErp): a descrição
 * vira a lista código;quantidade no tamanho do ERP, e a fila filtrada por ele
 * baixa o .txt. Ligar ou desligar não mexe nos pedidos que já existem.
 */
class AjustesDoSetorController extends Controller
{
    public function index(Request $request): Response
    {
        $setor = $this->setor($request);

        return Inertia::render('Solicitacoes/Setor/Ajustes', [
            'setor'   => PainelDoSetorController::dadosDoSetor($setor),
            'pessoas' => ListaDoSetor::pessoasComConta($setor),
            'tipos'   => $setor->tipos()->with('formato')->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo'])
                ->map(fn (SolicitacaoTipo $x) => ['id' => $x->id, 'nome' => $x->nome, 'ativo' => (bool) $x->ativo, 'erp' => $x->temFormatoDoErp()])->all(),
        ]);
    }

    public function criarPessoa(Request $request): RedirectResponse
    {
        ListaDoSetor::criarPessoa($request, $this->setor($request));

        return back();
    }

    public function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $this->doSetor($request, $pessoa);
        ListaDoSetor::atualizarPessoa($request, $pessoa);

        return back();
    }

    /** As contas com nome parecido com o que está sendo digitado (só as que não estão em setor nenhum). */
    public function contas(Request $request): JsonResponse
    {
        return response()->json(['contas' => ContasDasPessoas::parecidas(mb_substr((string) $request->query('nome', ''), 0, 80))]);
    }

    /** Ligar alguém que já está na lista à conta dele. */
    public function vincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $this->doSetor($request, $pessoa);
        $request->validate(['user_id' => ['required', 'integer']], ['user_id.required' => 'Escolha a conta.']);
        ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id'));

        return back();
    }

    public function desvincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $this->doSetor($request, $pessoa);
        ContasDasPessoas::desvincular($pessoa);

        return back();
    }

    public function criarTipo(Request $request): RedirectResponse
    {
        ListaDoSetor::criar($request, $this->setor($request)->tipos(), 'tipo', 'Esse tipo já existe.');

        return back();
    }

    /** Renomear, tirar do formulário, voltar, e ligar ou desligar o formato do ERP (`erp`). */
    public function atualizarTipo(Request $request, SolicitacaoTipo $tipo): RedirectResponse
    {
        $this->doSetor($request, $tipo);
        $request->validate(['erp' => ['sometimes', 'boolean']]);

        DB::transaction(function () use ($request, $tipo) {
            ListaDoSetor::atualizar($request, $tipo, $this->setor($request)->tipos(), 'Já existe um tipo com esse nome.');
            if ($request->has('erp')) {
                $tipo->usarFormatoDoErp($request->boolean('erp'));
            }
        });

        return back();
    }

    private function setor(Request $request): SolicitacaoSetor
    {
        return $request->attributes->get('setor');
    }

    /** Pessoa ou tipo de outro setor: 404, como se não existisse. */
    private function doSetor(Request $request, Model $item): void
    {
        abort_unless((int) $item->setor_id === $this->setor($request)->id, 404);
    }
}
