<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Solicitações" na barra do sistema: pedir a um setor e ver os pedidos que a
 * pessoa fez logada. Sem quem está fazendo (isso é só do setor).
 *
 * Quem está na lista de um setor, com a conta ligada, também vê aqui os pedidos
 * em aberto para ela (ou para o setor, sem ninguém escolhido) e recebe os
 * avisos na tela (ver AvisosDaConta).
 */
class MinhasSolicitacoesController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Solicitacoes/Index', [
            'setores' => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['nome', 'slug'])
                ->map(fn ($s) => ['nome' => $s->nome, 'slug' => $s->slug]),
            'meus' => Solicitacao::with(['setor:id,nome,slug', 'detalhe.pessoa:id,nome'])->where('solicitante_user_id', $user->id)
                ->orderByDesc('id')->limit(50)->get()->map->paraPublico(),
            'paraVoce' => AvisosDaConta::emAberto($user),
            'setorLogado' => SessaoDoSetor::resumo($request),
        ]);
    }

    /** Para os avisos na tela da conta: os pedidos novos depois do último que a tela conhecia. */
    public function avisos(Request $request): JsonResponse
    {
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;

        return response()->json(AvisosDaConta::avisos($request->user(), $depois));
    }
}
