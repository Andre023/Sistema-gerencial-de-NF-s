<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoLojas;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\ArquivoDoErp;
use App\Support\Solicitacoes\AvisoDoSetor;
use App\Support\Solicitacoes\EscolhasDoPedido;
use App\Support\Solicitacoes\FiltroDaLista;
use App\Support\Solicitacoes\FormatoDoErp;
use App\Support\Solicitacoes\NovidadesDoPedido;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Solicitações › Todas as solicitações (só o administrador): os pedidos de
 * todos os setores, para corrigir ou excluir.
 *
 *   • Editar: tipo, descrição, nome de quem pediu, prioridade, para quem é e
 *     as lojas.
 *     A situação (na fila, fazendo, resolvida…) continua sendo do setor. A
 *     correção fica no histórico do pedido: quem mudou e o quê.
 *   • Excluir: some o pedido e o histórico dele, para quem pediu e para o
 *     setor. Não tem volta; o log do sistema guarda o que foi excluído e por
 *     quem.
 *
 * A fila do setor aberta recarrega sozinha nos dois casos (aviso ao vivo).
 *
 * Filtros: setor, situação, tipo (os mais pedidos primeiro) e busca. Com um
 * tipo do ERP no filtro, os itens da lista saem num .txt (ver ArquivoDoErp).
 */
class TodasAsSolicitacoesController extends Controller
{
    public function index(Request $request): Response
    {
        $setorId = $this->setorDoFiltro($request);
        $setores = $setorId ? [$setorId] : [];
        $filtro = FiltroDaLista::doPedido($request, 'todas')->lojaSoNoErp($setores);
        $base = Solicitacao::query()->when($setorId, fn ($q) => $q->where('setor_id', $setorId));
        $filtrada = $filtro->aplicar((clone $base)->with(['setor:id,nome,slug', 'pessoa:id,nome', 'eventos.pessoa:id,nome', 'detalhe.pessoa:id,nome', 'lojas']));
        $tipoEscolhido = $filtro->tipoEscolhido($setores);

        $pagina = (clone $filtrada)->comResumoDaConversa()->paginate(25)->withQueryString();

        return Inertia::render('Solicitacoes/Todas', [
            // Para os filtros e para o formulário de correção: as listas de cada setor.
            'setores' => SolicitacaoSetor::with([
                'pessoas' => fn ($q) => $q->where('ativo', true)->orderBy('nome'),
                'tipos'   => fn ($q) => $q->with('formato')->where('ativo', true)->orderBy('nome'),
            ])->orderByDesc('ativo')->orderBy('nome')->get()
                ->map(fn (SolicitacaoSetor $s) => [
                    'id'      => $s->id,
                    'nome'    => $s->nome,
                    'ativo'   => $s->ativo,
                    'pessoas' => $s->pessoas->map(fn ($x) => ['id' => $x->id, 'nome' => $x->nome])->values(),
                    'tipos'   => $s->tipos->map(fn ($x) => ['id' => $x->id, 'nome' => $x->nome, 'erp' => $x->temFormatoDoErp()])->values(),
                ]),
            // Para o formulário de correção: as lojas ativas do cadastro.
            'lojas'   => EscolhasDoPedido::lojasAtivas(),
            'filtros' => [...$filtro->paraTela(), 'setor' => $setorId],
            // Os tipos mais pedidos (do setor escolhido, ou de todos).
            'tipos'   => FiltroDaLista::tiposFrequentes($base, $setorId ? [$setorId] : []),
            'erp'     => ArquivoDoErp::resumo($filtrada, $tipoEscolhido, $filtro->loja),
            // Tipo do ERP no filtro: o filtro por loja (o .txt sai de uma loja só).
            'lojasDoFiltro' => $tipoEscolhido?->temFormatoDoErp() ? FiltroDaLista::lojasDoFiltro($filtro->semLoja()->aplicar(clone $base)) : null,
            'solicitacoes' => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => $s->paraSetor() + [
                    'setorId' => $s->setor_id,
                ])->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
        ]);
    }

    /** O .txt para o ERP com os pedidos da lista (os mesmos filtros da tela). */
    public function erp(Request $request): HttpResponse
    {
        $setorId = $this->setorDoFiltro($request);
        $setores = $setorId ? [$setorId] : [];
        $filtro = FiltroDaLista::doPedido($request, 'todas')->lojaSoNoErp($setores);
        $filtrada = $filtro->aplicar(Solicitacao::query()->when($setorId, fn ($q) => $q->where('setor_id', $setorId)));

        return ArquivoDoErp::baixar($filtrada, $filtro->tipoEscolhido($setores), $filtro->loja);
    }

    private function setorDoFiltro(Request $request): ?int
    {
        return $request->filled('setor') ? (int) $request->query('setor') : null;
    }

    public function update(Request $request, Solicitacao $solicitacao): RedirectResponse
    {
        $solicitacao->loadMissing(['setor', 'detalhe.pessoa:id,nome', 'lojas']);
        $setor = $solicitacao->setor;
        $tipoAtual = $solicitacao->tipo_id ? (int) $solicitacao->tipo_id : null;
        // Tipo com o formato do ERP: a descrição é a lista de itens (ver FormatoDoErp).
        $doErp = EscolhasDoPedido::tipoDoErp($setor, $request->input('tipo'), $tipoAtual);
        $maximo = $doErp ? FormatoDoErp::MAX_TEXTO : 2000;

        $dados = $request->validate([
            'solicitante' => ['required', 'string', 'max:80'],
            'descricao'   => ['required', 'string', 'max:' . $maximo],
            'prioridade'  => ['required', 'string', 'in:' . implode(',', Solicitacao::PRIORIDADES)],
        ], [
            'solicitante.required' => 'Diga o nome de quem pediu.',
            'solicitante.max'      => 'O nome pode ter até 80 caracteres.',
            'descricao.required'   => 'O pedido precisa da descrição.',
            'descricao.max'        => 'A descrição pode ter até ' . number_format($maximo, 0, ',', '.') . ' caracteres.',
            'prioridade.required'  => 'Escolha a prioridade.',
            'prioridade.in'        => 'Escolha a prioridade.',
        ]);

        $nome = trim(preg_replace('/\s+/u', ' ', $dados['solicitante']));
        $descricao = trim($dados['descricao']);
        if ($nome === '') {
            throw ValidationException::withMessages(['solicitante' => 'Diga o nome de quem pediu.']);
        }
        if ($descricao === '') {
            throw ValidationException::withMessages(['descricao' => 'O pedido precisa da descrição.']);
        }

        [$tipoId, $tipoNome] = EscolhasDoPedido::tipo($setor, $request->input('tipo'), $tipoAtual);
        if ($doErp) {
            $descricao = FormatoDoErp::descricaoOuErro($descricao);
        }
        $pessoaId = EscolhasDoPedido::pessoa($setor, $request->input('pessoa_id'), $solicitacao->detalhe?->pessoa_id ? (int) $solicitacao->detalhe->pessoa_id : null);
        // As lojas vêm pelo número. Tela aberta antes desta versão (sem `lojas_numeros`): ficam como estão.
        $lojas = $request->exists('lojas_numeros')
            ? EscolhasDoPedido::lojas($request->input('lojas_numeros'), $solicitacao->lojas, corrigindo: true)
            : $solicitacao->lojas?->only(['todas', 'escolhidas']);
        // As mesmas lojas, ou "Todas as lojas" antes e agora (mesmo que o cadastro tenha
        // ganhado ou perdido loja depois do pedido): fica como estava.
        $antes = $solicitacao->lojas;
        $mesmasLojas = $lojas === null || $antes === null
            ? $lojas === null && $antes === null
            : ($lojas['todas'] && $antes->todas) || SolicitacaoLojas::idsEmOrdem($lojas['escolhidas']) === $antes->ids();
        // Tipo do ERP (Acerto de estoque): sempre urgente, como no formulário.
        $prioridade = $doErp ? Solicitacao::PRIORIDADE_DO_ERP : $dados['prioridade'];

        $idOuNada = fn ($v) => $v === null ? null : (int) $v;
        $mudou = array_keys(array_filter([
            'tipo'        => $tipoId !== $idOuNada($solicitacao->tipo_id) || $tipoNome !== $solicitacao->tipo,
            'descrição'   => $descricao !== $solicitacao->descricao,
            'quem pediu'  => $nome !== $solicitacao->solicitante_nome,
            'prioridade'  => $prioridade !== $solicitacao->prioridade(),
            'para quem'   => $pessoaId !== $idOuNada($solicitacao->detalhe?->pessoa_id),
            'lojas'       => ! $mesmasLojas,
        ]));

        if ($mudou === []) {
            return back()->with('sucesso', 'Nada mudou no pedido.');
        }

        DB::transaction(function () use ($solicitacao, $tipoId, $tipoNome, $descricao, $nome, $prioridade, $pessoaId, $lojas, $mudou, $request) {
            $solicitacao->update(['tipo_id' => $tipoId, 'tipo' => $tipoNome, 'descricao' => $descricao, 'solicitante_nome' => $nome]);
            $solicitacao->detalhe()->updateOrCreate([], ['prioridade' => $prioridade, 'pessoa_id' => $pessoaId]);
            if (in_array('lojas', $mudou, true)) {
                // Pedido que tinha loja continua com pelo menos uma (lojas() não deixa ficar vazio).
                $solicitacao->lojas()->updateOrCreate([], $lojas);
            }
            $solicitacao->registrar('editada', null, $request->user()->name . ' mudou: ' . implode(', ', $mudou) . '.');
        });

        AvisoDoSetor::emitir($solicitacao, 'editada');
        NovidadesDoPedido::emitir($solicitacao, $request->user()->id);

        return back()->with('sucesso', 'Pedido ' . Solicitacao::codigoLegivel($solicitacao->codigo) . ' corrigido.');
    }

    public function destroy(Request $request, Solicitacao $solicitacao): RedirectResponse
    {
        $solicitacao->loadMissing(['setor:id,nome', 'lojas']);
        $codigo = Solicitacao::codigoLegivel($solicitacao->codigo);

        DB::transaction(fn () => $solicitacao->apagar());

        // O que foi excluído e por quem: não fica no banco, fica no log.
        Log::info('Solicitação excluída pelo administrador', [
            'por'         => $request->user()->id . ' ' . $request->user()->name,
            'codigo'      => $solicitacao->codigo,
            'setor'       => $solicitacao->setor?->nome,
            'status'      => $solicitacao->status,
            'tipo'        => $solicitacao->tipo,
            'lojas'       => $solicitacao->lojas?->texto(),
            'solicitante' => $solicitacao->solicitante_nome,
            'descricao'   => Str::limit($solicitacao->descricao, 300),
            'criada_em'   => $solicitacao->created_at?->toIso8601String(),
        ]);

        AvisoDoSetor::emitir($solicitacao, 'excluida');

        return back()->with('sucesso', "Pedido {$codigo} excluído.");
    }
}
