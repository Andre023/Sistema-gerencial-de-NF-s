<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Solicitações" na barra do sistema: pedir a um setor e ver os pedidos que a
 * pessoa fez logada. Sem quem está fazendo (isso é só do setor).
 */
class MinhasSolicitacoesController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Solicitacoes/Index', [
            'setores' => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['nome', 'slug'])
                ->map(fn ($s) => ['nome' => $s->nome, 'slug' => $s->slug]),
            'meus' => Solicitacao::with('setor:id,nome,slug')->where('solicitante_user_id', $user->id)
                ->orderByDesc('id')->limit(50)->get()->map->paraPublico(),
            'setorLogado' => SessaoDoSetor::resumo($request),
        ]);
    }
}
