<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use App\Support\Solicitacoes\ArquivoDoErp;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\ConversaDoPedido;
use App\Support\Solicitacoes\FiltroDaLista;
use App\Support\Solicitacoes\NovidadesDoPedido;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * "Solicitações" na barra do sistema: pedir a um setor e acompanhar os pedidos.
 * Três listas (pedido do Samuell, 14/12/2026):
 *
 *   • Feitos por mim: os pedidos que a conta fez, com quem está fazendo e o
 *     histórico (decisão de 18/12/2026: "com os nomes"; a página pública do
 *     pedido, sem conta, continua sem nomes);
 *   • Para mim: os pedidos em que quem pediu escolheu esta pessoa, e os que
 *     ela está fazendo;
 *   • Fila do setor: todos os pedidos do setor dela, só para ver (assumir e
 *     resolver continua na fila do setor, com a senha do setor).
 *
 * "Para mim" e a fila só existem para quem está na lista de um setor, com a
 * conta ligada (ver AvisosDaConta::resumo). Cada lista tem os mesmos filtros
 * da fila do setor (situação, tipo e busca) e, com um tipo do ERP no filtro,
 * o .txt para o ERP (ver ArquivoDoErp).
 */
class MinhasSolicitacoesController extends Controller
{
    public const MEUS = 'meus';
    public const PARA_MIM = 'para-mim';
    public const FILA = 'fila';

    public function index(Request $request): Response
    {
        $user = $request->user();
        $noSetor = AvisosDaConta::resumo($user);
        $ver = $this->visao($request, $noSetor);
        $doSetor = $ver !== self::MEUS;
        // Os próprios pedidos: todos, do mais novo. As listas do setor: o que está em aberto.
        $setores = $doSetor ? [$noSetor['setorId']] : [];
        // A loja é filtro do .txt para o ERP, que só existe nas listas do setor.
        $filtro = FiltroDaLista::doPedido($request, $doSetor ? 'abertas' : 'todas');
        $filtro = $doSetor ? $filtro->lojaSoNoErp($setores) : $filtro->semLoja();

        $base = $this->base($ver, $user, $noSetor);
        // O histórico vem em todas as listas, para a janela do pedido.
        $filtrada = $filtro->aplicar((clone $base)->with([
            'setor:id,nome,slug', 'pessoa:id,nome', 'detalhe.pessoa:id,nome', 'lojas', 'eventos.pessoa:id,nome',
        ]));
        $pagina = (clone $filtrada)->comResumoDaConversa()->paginate(20)->withQueryString();
        $tipoDoErp = $doSetor && $filtro->tipoEscolhido($setores)?->temFormatoDoErp();

        return Inertia::render('Solicitacoes/Index', [
            'setores'     => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['nome', 'slug'])
                ->map(fn ($s) => ['nome' => $s->nome, 'slug' => $s->slug]),
            'setorLogado' => SessaoDoSetor::resumo($request),
            'noSetor'     => $noSetor ? ['setor' => $noSetor['setorNome']] : null,
            'ver'         => $ver,
            // As listas que a conta tem, com quantos pedidos em aberto cada uma.
            'visoes'      => collect($noSetor ? [self::MEUS, self::PARA_MIM, self::FILA] : [self::MEUS])
                ->map(fn (string $v) => [
                    'id'      => $v,
                    'abertas' => $this->base($v, $user, $noSetor)->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])->count(),
                ])->all(),
            'filtros'     => $filtro->paraTela(),
            'contagens'   => FiltroDaLista::contagens($base),
            'tipos'       => FiltroDaLista::tiposFrequentes($base, $setores),
            'erp'         => $doSetor ? ArquivoDoErp::resumo($filtrada, $filtro->tipoEscolhido($setores), $filtro->loja) : null,
            // Tipo do ERP no filtro (listas do setor): o filtro por loja (o .txt sai de uma loja só).
            'lojasDoFiltro' => $tipoDoErp ? FiltroDaLista::lojasDoFiltro($filtro->semLoja()->aplicar(clone $base)) : null,
            'pedidos'     => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => $this->paraLista($s, $doSetor, $noSetor))->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
        ]);
    }

    /**
     * Para o "Novo pedido" dentro da tela de Solicitações: o que o formulário
     * do setor precisa (o mesmo da página pública do pedido).
     */
    public function formulario(Request $request, string $slug): JsonResponse
    {
        $setor = SolicitacaoSetor::where('slug', $slug)->where('ativo', true)->firstOrFail();

        return response()->json(PublicoController::dadosDoFormulario($request, $setor));
    }

    /** O .txt para o ERP, das listas do setor ("Para mim" e a fila), com os filtros da tela. */
    public function erp(Request $request): HttpResponse
    {
        $noSetor = AvisosDaConta::resumo($request->user());
        $ver = $this->visao($request, $noSetor);
        abort_if($ver === self::MEUS, 404);

        $filtro = FiltroDaLista::doPedido($request)->lojaSoNoErp([$noSetor['setorId']]);

        return ArquivoDoErp::baixar(
            $filtro->aplicar($this->base($ver, $request->user(), $noSetor)),
            $filtro->tipoEscolhido([$noSetor['setorId']]),
            $filtro->loja,
        );
    }

    /**
     * Para os avisos na tela da conta: os pedidos novos depois do último que a
     * tela conhecia e, com a marca própria, os comentários de quem pediu nos
     * pedidos desta pessoa (ver ConversaDoPedido::avisosDaConta).
     */
    public function avisos(Request $request): JsonResponse
    {
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;
        $comentarioDepois = $request->filled('comentarioDepois') ? max(0, (int) $request->query('comentarioDepois')) : null;
        $resumo = AvisosDaConta::resumo($request->user());

        return response()->json([
            ...AvisosDaConta::avisos($request->user(), $depois),
            ...($resumo
                ? ConversaDoPedido::avisosDaConta($resumo, $request->user(), $comentarioDepois)
                : ['ultimoComentario' => 0, 'comentarios' => []]),
        ]);
    }

    /** Para o aviso na tela de quem pediu: os pedidos que mudaram depois da última mudança que a tela conhecia. */
    public function novidades(Request $request): JsonResponse
    {
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;

        return response()->json(NovidadesDoPedido::novidades($request->user(), $depois));
    }

    /** O endereço de antes (só o "pedido pronto"), para as telas abertas antes desta versão. */
    public function prontas(Request $request): JsonResponse
    {
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;

        return response()->json(NovidadesDoPedido::prontas($request->user(), $depois));
    }

    /** A lista pedida; fora de um setor, só "Feitos por mim". */
    private function visao(Request $request, ?array $noSetor): string
    {
        $ver = $request->query('ver');

        return $noSetor && in_array($ver, [self::PARA_MIM, self::FILA], true) ? $ver : self::MEUS;
    }

    /** Os pedidos de cada lista, antes dos filtros. */
    private function base(string $ver, User $user, ?array $noSetor): Builder
    {
        return match ($ver) {
            self::FILA     => Solicitacao::query()->where('setor_id', $noSetor['setorId']),
            self::PARA_MIM => Solicitacao::query()->where('setor_id', $noSetor['setorId'])
                ->where(fn (Builder $q) => $q
                    ->where('pessoa_id', $noSetor['pessoaId'])
                    ->orWhereHas('detalhe', fn (Builder $d) => $d->where('pessoa_id', $noSetor['pessoaId']))),
            default        => Solicitacao::query()->where('solicitante_user_id', $user->id),
        };
    }

    /**
     * Um pedido da lista. Nos próprios pedidos, o que quem pediu vê: o pedido,
     * quem está fazendo e o histórico (com os nomes, 18/12/2026); nas listas do
     * setor, o que o setor vê e se o pedido é para esta pessoa.
     */
    private function paraLista(Solicitacao $s, bool $doSetor, ?array $noSetor): array
    {
        if (! $doSetor) {
            return [
                ...$s->paraPublico(),
                'tipoId'   => $s->tipo_id,
                'paraVoce' => false,
                'fazendo'  => $s->pessoa?->nome,
                'eventos'  => $s->eventosParaTela(),
            ];
        }

        return [
            ...$s->paraSetor(),
            'paraVoce' => $s->detalhe?->pessoa_id === $noSetor['pessoaId'],
            'fazendo'  => $s->pessoa?->nome,
        ];
    }
}
