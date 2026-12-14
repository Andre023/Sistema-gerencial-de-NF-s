<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Support\Solicitacoes\ListaDoSetor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Os ajustes de um setor: a lista de quem trabalha nele (para escolher quem
 * está fazendo, e para quem pede escolher quem precisa atender) e os tipos de
 * pedido do formulário.
 *
 * Só o administrador do sistema vê e mexe (pedido de 14/12/2026): quem entra
 * com a senha do setor fica só com a fila. As rotas ficam em
 * Solicitações › Setores e senhas, atrás de `can:gerenciar-solicitacoes`; a
 * lista de pessoas usa as mesmas rotas de Configurações › Pessoas dos setores
 * (PessoasDosSetoresController), com as mesmas regras (ver ListaDoSetor e
 * ContasDasPessoas): nada se apaga, quem sai da lista fica guardado e solta a
 * conta, e uma conta fica em um setor só.
 *
 * Um tipo de pedido pode ter o formato do ERP (ver FormatoDoErp): a descrição
 * vira a lista código;quantidade no tamanho do ERP, e a fila filtrada por ele
 * baixa o .txt. Ligar ou desligar não mexe nos pedidos que já existem.
 */
class AjustesDoSetorController extends Controller
{
    public function index(SolicitacaoSetor $setor): Response
    {
        $this->ativo($setor);

        return Inertia::render('Solicitacoes/AjustesDoSetor', [
            'setor'   => PainelDoSetorController::dadosDoSetor($setor),
            'pessoas' => ListaDoSetor::pessoasComConta($setor),
            'tipos'   => $setor->tipos()->with('formato')->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo'])
                ->map(fn (SolicitacaoTipo $x) => ['id' => $x->id, 'nome' => $x->nome, 'ativo' => (bool) $x->ativo, 'erp' => $x->temFormatoDoErp()])->all(),
        ]);
    }

    public function criarTipo(Request $request, SolicitacaoSetor $setor): RedirectResponse
    {
        $this->ativo($setor);
        ListaDoSetor::criar($request, $setor->tipos(), 'tipo', 'Esse tipo já existe.');

        return back();
    }

    /** Renomear, tirar do formulário, voltar, e ligar ou desligar o formato do ERP (`erp`). */
    public function atualizarTipo(Request $request, SolicitacaoSetor $setor, SolicitacaoTipo $tipo): RedirectResponse
    {
        $this->ativo($setor);
        // Tipo de outro setor: 404, como se não existisse.
        abort_unless((int) $tipo->setor_id === $setor->id, 404);
        $request->validate(['erp' => ['sometimes', 'boolean']]);

        DB::transaction(function () use ($request, $setor, $tipo) {
            ListaDoSetor::atualizar($request, $tipo, $setor->tipos(), 'Já existe um tipo com esse nome.');
            if ($request->has('erp')) {
                $tipo->usarFormatoDoErp($request->boolean('erp'));
            }
        });

        return back();
    }

    /**
     * O endereço antigo, /setor/ajustes (favorito, tela aberta de antes): o
     * administrador vai para os ajustes deste setor; quem entrou só com a
     * senha do setor volta para a fila, sem ver nada dos ajustes.
     */
    public function doPainel(Request $request): RedirectResponse
    {
        /** @var SolicitacaoSetor $setor */
        $setor = $request->attributes->get('setor');

        return $request->user()?->can('gerenciar-solicitacoes')
            ? redirect()->route('solicitacoes.setores.ajustes', $setor)
            : redirect()->route('solicitacoes.setor.painel');
    }

    /** Setor desativado não tem ajustes: não recebe pedidos e ninguém entra nele. */
    private function ativo(SolicitacaoSetor $setor): void
    {
        abort_unless($setor->ativo, 404);
    }
}
