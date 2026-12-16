<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\FeitosPeloSetor;
use App\Support\Solicitacoes\FiltroDaLista;
use App\Support\Solicitacoes\FiltroDePessoa;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Feitos pelo setor", no painel do setor (pedido do Samuell, 16/12/2026):
 * os pedidos que as pessoas do setor fizeram a outros setores, só para ver,
 * com o filtro por quem do setor pediu (ver FeitosPeloSetor).
 *
 * O setor vê o que quem pediu vê (a situação, a resposta e o link do pedido),
 * nunca quem está fazendo no outro setor.
 */
class FeitosPeloSetorController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var SolicitacaoSetor $setor */
        $setor = $request->attributes->get('setor');
        // Aqui o setor quer ver tudo o que pediu: começa em "Todas".
        $filtro = FiltroDaLista::doPedido($request, 'todas');
        $pessoa = FiltroDePessoa::escolhida($request, $setor);

        $base = FeitosPeloSetor::consulta($setor);
        $lista = $pessoa === null ? clone $base : FeitosPeloSetor::consulta($setor, $pessoa);
        $pagina = $filtro->aplicar($lista->with(['setor:id,nome,slug', 'detalhe.pessoa:id,nome', 'lojas', 'origem.pessoa:id,nome']))
            ->comResumoDaConversa()->paginate(25)->withQueryString();
        $pessoaDaConta = FeitosPeloSetor::pessoaDaConta($setor);

        return Inertia::render('Solicitacoes/Setor/Feitos', [
            'setor'           => PainelDoSetorController::dadosDoSetor($setor),
            'aba'             => $filtro->aba,
            'busca'           => $filtro->busca,
            'pessoa'          => $pessoa,
            'pessoasDoFiltro' => FeitosPeloSetor::opcoes($setor),
            'contagens'       => FiltroDaLista::contagens($base),
            'pedidos'         => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => [
                    ...$s->paraPublico(),
                    'quemPediu' => FeitosPeloSetor::quemPediu($s, $pessoaDaConta),
                ])->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
            // Os avisos de pedido novo ao setor continuam chegando nesta tela.
            'ultimaId'        => (int) Solicitacao::where('setor_id', $setor->id)->max('id'),
        ]);
    }
}
