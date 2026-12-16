<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\ArquivoDoErp;
use App\Support\Solicitacoes\AvisoDoSetor;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\ConversaDoPedido;
use App\Support\Solicitacoes\FiltroDaLista;
use App\Support\Solicitacoes\FiltroDePessoa;
use App\Support\Solicitacoes\NovidadesDoPedido;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * O painel do setor: a fila dele e o que fazer com cada pedido.
 *
 * Cada setor só enxerga os próprios pedidos (pedido de outro setor responde 404,
 * como se não existisse). As mudanças de situação são condicionais no banco
 * ("só assume se ainda estiver aberta"): duas pessoas clicando ao mesmo tempo,
 * a segunda fica sabendo quem já assumiu, em vez de passar por cima.
 *
 * Filtros da fila: situação, tipo (os mais pedidos primeiro), pessoa do setor
 * (o que ela está fazendo ou fez e o que pediram para ela; ver FiltroDePessoa)
 * e busca. Com um tipo do ERP no filtro (ex.: "Acerto de estoque"), os itens
 * dos pedidos da lista saem num .txt para mandar ao ERP (ver ArquivoDoErp),
 * de uma loja só: com o tipo do ERP, aparece o filtro por loja.
 *
 * Os pedidos que o setor FEZ a outros setores ficam em outra lista do painel
 * (FeitosPeloSetorController).
 */
class PainelDoSetorController extends Controller
{
    public function index(Request $request): Response
    {
        $setor = $this->setor($request);
        $filtro = FiltroDaLista::doPedido($request)->lojaSoNoErp([$setor->id]);
        $pessoa = FiltroDePessoa::escolhida($request, $setor);
        $base = Solicitacao::where('setor_id', $setor->id);
        $filtrada = $this->daPessoa($filtro->aplicar((clone $base)->with(['pessoa:id,nome', 'eventos.pessoa:id,nome', 'detalhe.pessoa:id,nome', 'lojas'])), $pessoa);
        $tipoEscolhido = $filtro->tipoEscolhido([$setor->id]);

        $pagina = (clone $filtrada)->comResumoDaConversa()->paginate(25)->withQueryString();

        return Inertia::render('Solicitacoes/Setor/Painel', [
            'setor'     => $this->dadosDoSetor($setor),
            'pessoas'   => $setor->pessoasAtivas(),
            'aba'       => $filtro->aba,
            'busca'     => $filtro->busca,
            'tipo'      => $filtro->tipo,
            'pessoa'    => $pessoa,
            // As pessoas do setor, com quantos pedidos cada uma tem (fazendo, feitos ou pedidos para ela).
            'pessoasDoFiltro' => FiltroDePessoa::opcoesDaFila($setor),
            // Os tipos mais pedidos ao setor primeiro, com quantos pedidos cada um tem.
            'tipos'     => FiltroDaLista::tiposFrequentes($base, [$setor->id]),
            // Tipo do ERP no filtro: o resumo do .txt (quantos pedidos e itens).
            'erp'       => ArquivoDoErp::resumo($filtrada, $tipoEscolhido, $filtro->loja),
            // Tipo do ERP no filtro: o filtro por loja (o .txt sai de uma loja só).
            'loja'      => $filtro->loja,
            'lojasDoFiltro' => $tipoEscolhido?->temFormatoDoErp()
                ? FiltroDaLista::lojasDoFiltro($this->daPessoa($filtro->semLoja()->aplicar(clone $base), $pessoa))
                : null,
            'contagens' => FiltroDaLista::contagens($base),
            'solicitacoes' => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => $s->setRelation('setor', $setor)->paraSetor())->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
            'ultimaId'  => (int) Solicitacao::where('setor_id', $setor->id)->max('id'),
        ]);
    }

    /** O .txt para o ERP com os pedidos da fila (os mesmos filtros da tela). */
    public function erp(Request $request): HttpResponse
    {
        $setor = $this->setor($request);
        $filtro = FiltroDaLista::doPedido($request)->lojaSoNoErp([$setor->id]);
        $consulta = $this->daPessoa($filtro->aplicar(Solicitacao::where('setor_id', $setor->id)), FiltroDePessoa::escolhida($request, $setor));

        return ArquivoDoErp::baixar($consulta, $filtro->tipoEscolhido([$setor->id]), $filtro->loja);
    }

    /** Com uma pessoa no filtro, só os pedidos dela. */
    private function daPessoa(Builder $consulta, ?int $pessoa): Builder
    {
        return $pessoa === null ? $consulta : FiltroDePessoa::naFila($consulta, $pessoa);
    }

    /**
     * Para os avisos: quantos estão na fila e quais pedidos chegaram depois do
     * último que esta tela já conhecia. A tela chama ao receber o evento ao
     * vivo e, por garantia, de tempos em tempos.
     */
    /**
     * Os avisos de pedido novo deste navegador (o cartão, o som e o aviso do
     * Windows). A fila mostra tudo, mas o AVISO de um pedido em que quem pediu
     * escolheu uma pessoa vai só para ela: neste navegador, só se a conta aberta
     * junto com o setor for a dessa pessoa. Com a senha do setor sem conta
     * (computador dividido), não se sabe quem está na frente: avisa só os
     * pedidos para qualquer pessoa do setor. A pessoa escolhida recebe o dela
     * na própria conta (ver AvisosDaConta).
     */
    public function avisos(Request $request): JsonResponse
    {
        $setor = $this->setor($request);
        // Sem "depois": a tela acabou de abrir e só quer saber de onde partir.
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;

        $conta = AvisosDaConta::resumo($request->user());
        $euNesteSetor = $conta && (int) $conta['setorId'] === (int) $setor->id ? (int) $conta['pessoaId'] : null;

        $novas = $depois === null ? collect() : Solicitacao::with(['detalhe.pessoa:id,nome', 'lojas'])
            ->where('setor_id', $setor->id)->where('id', '>', $depois)->orderBy('id')->limit(10)
            ->get(['id', 'codigo', 'tipo', 'descricao', 'solicitante_nome', 'status'])
            ->filter(fn (Solicitacao $s) => $s->detalhe?->pessoa_id === null || (int) $s->detalhe->pessoa_id === $euNesteSetor)
            ->map(fn (Solicitacao $s) => $s->paraAviso() + ['paraVoce' => $euNesteSetor !== null && (int) $s->detalhe?->pessoa_id === $euNesteSetor])
            ->values();

        // Os comentários de quem pediu (e do administrador) nos pedidos do setor, com a marca própria.
        $comentarioDepois = $request->filled('comentarioDepois') ? max(0, (int) $request->query('comentarioDepois')) : null;

        return response()->json([
            'setor'    => $setor->nome,
            'abertas'  => Solicitacao::where('setor_id', $setor->id)->where('status', Solicitacao::ABERTA)->count(),
            'ultimaId' => (int) Solicitacao::where('setor_id', $setor->id)->max('id'),
            'novas'    => $novas,
            ...ConversaDoPedido::avisosDoSetor($setor, $comentarioDepois, $request->user()?->id),
        ]);
    }

    /** "Estou fazendo": sai da fila, com quem está fazendo. */
    public function assumir(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetor($request, $solicitacao);
        $pessoaId = $this->pessoaDoSetor($setor, $request->input('pessoa_id'));

        return $this->mudar($solicitacao, [Solicitacao::ABERTA], [
            'status' => Solicitacao::EM_ANDAMENTO, 'pessoa_id' => $pessoaId, 'assumida_em' => now(),
        ], 'assumida', $pessoaId);
    }

    /** Outra pessoa do setor passou a fazer. */
    public function trocarPessoa(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetor($request, $solicitacao);
        $pessoaId = $this->pessoaDoSetor($setor, $request->input('pessoa_id'));

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], ['pessoa_id' => $pessoaId], 'trocou', $pessoaId);
    }

    /** Ninguém está fazendo mais: volta para a fila. */
    public function devolver(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::ABERTA, 'pessoa_id' => null, 'assumida_em' => null,
        ], 'devolvida', $solicitacao->pessoa_id);
    }

    public function resolver(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);
        $resposta = $this->resposta($request, false);

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::RESOLVIDA, 'resposta' => $resposta, 'concluida_em' => now(),
        ], 'resolvida', $solicitacao->pessoa_id, $resposta);
    }

    /** O setor não vai fazer: quem pediu vê o motivo. */
    public function recusar(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);
        $resposta = $this->resposta($request, true);

        return $this->mudar($solicitacao, [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::RECUSADA, 'resposta' => $resposta, 'concluida_em' => now(),
        ], 'recusada', $solicitacao->pessoa_id, $resposta);
    }

    /** Resolveu cedo demais, ou recusou por engano: volta para a fila. */
    public function reabrir(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);

        return $this->mudar($solicitacao, [Solicitacao::RESOLVIDA, Solicitacao::RECUSADA], [
            'status' => Solicitacao::ABERTA, 'pessoa_id' => null, 'resposta' => null,
            'assumida_em' => null, 'concluida_em' => null,
        ], 'reaberta');
    }

    /**
     * Muda a situação só se ela ainda for uma das esperadas, na mesma consulta.
     * Se outra pessoa mudou antes, responde 409 contando o que aconteceu.
     */
    private function mudar(Solicitacao $solicitacao, array $de, array $campos, string $evento, ?int $pessoaId = null, ?string $texto = null): JsonResponse
    {
        $mudou = DB::transaction(function () use ($solicitacao, $de, $campos, $evento, $pessoaId, $texto) {
            $n = Solicitacao::whereKey($solicitacao->id)->whereIn('status', $de)
                ->update([...$campos, 'updated_at' => now()]);
            if ($n) {
                $solicitacao->registrar($evento, $pessoaId, $texto);
            }

            return $n > 0;
        });

        $atual = $solicitacao->fresh(['setor', 'pessoa:id,nome', 'eventos.pessoa:id,nome', 'detalhe.pessoa:id,nome', 'lojas']);

        // Quem pediu desfez o pedido no mesmo instante (ver PublicoController::desfazer).
        if (! $atual) {
            return response()->json(['message' => 'Este pedido não existe mais: quem pediu desfez o pedido.'], 404);
        }

        if (! $mudou) {
            return response()->json(['message' => $this->oQueAconteceu($atual), 'solicitacao' => $atual->paraSetor()], 409);
        }

        AvisoDoSetor::emitir($atual, $evento);
        // Toda mudança avisa quem pediu, se pediu com a conta do sistema.
        NovidadesDoPedido::emitir($atual, auth()->id());

        return response()->json(['solicitacao' => $atual->paraSetor()]);
    }

    private function oQueAconteceu(Solicitacao $s): string
    {
        return match ($s->status) {
            Solicitacao::EM_ANDAMENTO => ($s->pessoa ? "{$s->pessoa->nome} já está fazendo este pedido." : 'Alguém do setor já está fazendo este pedido.'),
            Solicitacao::RESOLVIDA    => 'Este pedido já foi resolvido.',
            Solicitacao::RECUSADA     => 'Este pedido já foi recusado.',
            default                   => 'Este pedido voltou para a fila.',
        } . ' A lista foi atualizada.';
    }

    private function setor(Request $request): SolicitacaoSetor
    {
        return $request->attributes->get('setor');
    }

    /** Pedido de outro setor: 404, como se não existisse. */
    private function doSetor(Request $request, Solicitacao $solicitacao): SolicitacaoSetor
    {
        $setor = $this->setor($request);
        abort_unless($solicitacao->setor_id === $setor->id, 404);

        return $setor;
    }

    /**
     * Quem vai fazer. Obrigatório quando o setor tem a lista de pessoas; sem
     * lista (setor que ainda não cadastrou ninguém), o pedido anda sem nome.
     */
    private function pessoaDoSetor(SolicitacaoSetor $setor, mixed $pessoaId): ?int
    {
        if ($pessoaId === null || $pessoaId === '') {
            if ($setor->pessoas()->where('ativo', true)->exists()) {
                throw ValidationException::withMessages(['pessoa_id' => 'Escolha quem vai fazer.']);
            }

            return null;
        }

        $pessoa = $setor->pessoas()->where('ativo', true)->find((int) $pessoaId);
        if (! $pessoa) {
            throw ValidationException::withMessages(['pessoa_id' => 'Essa pessoa não está na lista do setor.']);
        }

        return $pessoa->id;
    }

    private function resposta(Request $request, bool $obrigatoria): ?string
    {
        $dados = $request->validate(
            ['resposta' => [$obrigatoria ? 'required' : 'nullable', 'string', 'max:1000']],
            ['resposta.required' => 'Diga a quem pediu por que não vai ser feito.', 'resposta.max' => 'A resposta pode ter até 1.000 caracteres.'],
        );
        $texto = trim((string) ($dados['resposta'] ?? ''));
        if ($obrigatoria && $texto === '') {
            throw ValidationException::withMessages(['resposta' => 'Diga a quem pediu por que não vai ser feito.']);
        }

        return $texto === '' ? null : $texto;
    }

    public static function dadosDoSetor(SolicitacaoSetor $setor): array
    {
        return ['id' => $setor->id, 'nome' => $setor->nome, 'slug' => $setor->slug, 'link' => $setor->linkPublico()];
    }
}
