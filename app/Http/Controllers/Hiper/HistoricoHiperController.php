<?php

namespace App\Http\Controllers\Hiper;

use App\Http\Controllers\Controller;
use App\Models\HiperHistorico;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Consulta do histórico de ações do Hiper Compras (admin). Só leitura: o
 * histórico veio pelo hiper:importar e não muda.
 */
class HistoricoHiperController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Hiper/Historico', [
            'total' => HiperHistorico::count(),
            'acoes' => HiperHistorico::query()->distinct()->orderBy('acao')->pluck('acao'),
        ]);
    }

    public function lista(Request $request): JsonResponse
    {
        $q = HiperHistorico::query();

        if ($acao = $request->query('acao')) {
            $q->where('acao', $acao);
        }
        if ($inicio = $request->query('inicio')) {
            $q->where('criado_em', '>=', $inicio . ' 00:00:00');
        }
        if ($fim = $request->query('fim')) {
            $q->where('criado_em', '<=', $fim . ' 23:59:59');
        }
        if (($busca = trim((string) $request->query('q', ''))) !== '') {
            $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $busca) . '%';
            $q->where(fn($w) => $w->where('usuario_nome', 'like', $termo)->orWhere('usuario_email', 'like', $termo)
                ->orWhere('entidade', 'like', $termo)->orWhere('entidade_id', 'like', $termo)->orWhere('detalhes', 'like', $termo));
        }

        $porPagina = 50;
        $pagina = max(1, (int) $request->query('page', 1));
        $total = (clone $q)->count();

        return response()->json([
            'total' => $total,
            'paginas' => max(1, (int) ceil($total / $porPagina)),
            'linhas' => $q->orderByDesc('criado_em')->orderByDesc('id')->forPage($pagina, $porPagina)->get()
                ->map(fn(HiperHistorico $h) => [
                    'id' => $h->id, 'acao' => $h->acao, 'entidade' => $h->entidade, 'entidadeId' => $h->entidade_id,
                    'detalhes' => $h->detalhes, 'usuario' => $h->usuario_nome ?: $h->usuario_email, 'email' => $h->usuario_email,
                    'quando' => $h->criado_em?->toIso8601String(),
                ]),
        ]);
    }
}
