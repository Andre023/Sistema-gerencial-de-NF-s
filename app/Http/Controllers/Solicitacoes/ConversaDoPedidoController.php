<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\ConversaDoPedido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Os comentários do pedido, por quatro portas (ver ConversaDoPedido):
 *
 *   • /acompanhar/{codigo}/conversa — quem pediu (o código é a chave, como na
 *     página do pedido);
 *   • /setor/solicitacoes/{id}/conversa — a fila do setor (só pedido do setor);
 *   • /solicitacoes/conversa/{id} — a conta de quem está no setor que atende;
 *   • /solicitacoes/todas/{id}/conversa — o administrador.
 *
 * Cada porta responde a conversa como quem está nela vê, e a "voz": quem vai
 * escrever e o que a tela precisa perguntar (a pessoa do setor, o nome).
 */
class ConversaDoPedidoController extends Controller
{
    // ─── Quem pediu ──────────────────────────────────────────────────────────

    public function doPublico(Request $request, string $codigo): JsonResponse
    {
        $s = $this->peloCodigo($codigo);

        return $this->resposta($s, 'publica', ConversaDoPedido::vozDeQuemPediu($request, $s));
    }

    public function comentarDoPublico(Request $request, string $codigo): JsonResponse
    {
        $s = $this->peloCodigo($codigo);

        return $this->comentar($request, $s, 'publica', ConversaDoPedido::vozDeQuemPediu($request, $s));
    }

    // ─── A fila do setor ─────────────────────────────────────────────────────

    public function doSetor(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetorLogado($request, $solicitacao);

        return $this->resposta($solicitacao, 'setor', ConversaDoPedido::vozNoSetor($setor, $request->user()));
    }

    public function comentarDoSetor(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetorLogado($request, $solicitacao);

        return $this->comentar($request, $solicitacao, 'setor', ConversaDoPedido::vozNoSetor($setor, $request->user()));
    }

    // ─── A conta de quem está no setor ───────────────────────────────────────

    public function daConta(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->daContaNoSetor($request, $solicitacao);

        return $this->resposta($solicitacao, 'setor', ConversaDoPedido::vozDaContaNoSetor($request->user()));
    }

    public function comentarDaConta(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->daContaNoSetor($request, $solicitacao);

        return $this->comentar($request, $solicitacao, 'setor', ConversaDoPedido::vozDaContaNoSetor($request->user()));
    }

    // ─── O administrador ─────────────────────────────────────────────────────

    public function doAdmin(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        return $this->resposta($solicitacao, 'setor', ConversaDoPedido::vozDoAdmin($request->user()));
    }

    public function comentarDoAdmin(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        return $this->comentar($request, $solicitacao, 'setor', ConversaDoPedido::vozDoAdmin($request->user()));
    }

    // ─── Comum ───────────────────────────────────────────────────────────────

    private function comentar(Request $request, Solicitacao $s, string $visao, array $voz): JsonResponse
    {
        $autor = ConversaDoPedido::autor($request, $voz);
        $texto = ConversaDoPedido::texto($request);
        ConversaDoPedido::comentar($s, $autor, $texto);

        return $this->resposta($s, $visao, $voz);
    }

    private function resposta(Solicitacao $s, string $visao, array $voz): JsonResponse
    {
        $s->loadMissing('setor:id,nome');

        return response()->json([
            'comentarios' => ConversaDoPedido::lista($s, $visao),
            'voz'         => $voz,
        ]);
    }

    private function peloCodigo(string $codigo): Solicitacao
    {
        return Solicitacao::where('codigo', Solicitacao::normalizarCodigo($codigo))->firstOrFail();
    }

    /** Pedido de outro setor: 404, como se não existisse. */
    private function doSetorLogado(Request $request, Solicitacao $solicitacao): SolicitacaoSetor
    {
        /** @var SolicitacaoSetor $setor */
        $setor = $request->attributes->get('setor');
        abort_unless($solicitacao->setor_id === $setor->id, 404);

        return $setor;
    }

    /** Só quem está na lista do setor que atende o pedido. */
    private function daContaNoSetor(Request $request, Solicitacao $solicitacao): void
    {
        $resumo = AvisosDaConta::resumo($request->user());
        abort_unless($resumo && (int) $resumo['setorId'] === (int) $solicitacao->setor_id, 404);
    }
}
