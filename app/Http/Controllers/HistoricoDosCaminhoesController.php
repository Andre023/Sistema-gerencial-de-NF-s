<?php

namespace App\Http\Controllers;

use App\Models\CaminhaoHistorico;
use App\Models\Nota;
use App\Support\Chegadas\HistoricoDosCaminhoes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Caminhões › Histórico (pedido de 23/12/2026), só o administrador: cada ação
 * feita na aba Caminhões, com quem fez e quando, da mais nova para a mais
 * antiga. Só lê. Ver HistoricoDosCaminhoes.
 */
class HistoricoDosCaminhoesController extends Controller
{
    private const POR_PAGINA = 50;

    public function index(Request $request): Response
    {
        $tz = config('app.timezone');
        $hoje = CarbonImmutable::now($tz)->startOfDay();

        $f = $request->validate([
            'de'     => ['nullable', 'date_format:Y-m-d'],
            'ate'    => ['nullable', 'date_format:Y-m-d'],
            'acao'   => ['nullable', Rule::in(array_keys(HistoricoDosCaminhoes::ROTULO))],
            'pessoa' => ['nullable', 'integer'],
            'loja'   => ['nullable', 'integer', Rule::in(Nota::LOJAS)],
            'busca'  => ['nullable', 'string', 'max:100'],
        ]);

        // Padrão: os últimos 7 dias. "De" depois de "Até" troca os dois.
        $de = isset($f['de']) ? CarbonImmutable::parse($f['de'], $tz) : $hoje->subDays(6);
        $ate = isset($f['ate']) ? CarbonImmutable::parse($f['ate'], $tz) : $hoje;
        if ($de->gt($ate)) {
            [$de, $ate] = [$ate, $de];
        }
        $busca = trim((string) ($f['busca'] ?? ''));

        $linhas = CaminhaoHistorico::query()
            ->where('created_at', '>=', $de->startOfDay())
            ->where('created_at', '<', $ate->addDay()->startOfDay())
            ->when($f['acao'] ?? null, fn($q, $acao) => $q->where('acao', $acao))
            ->when($f['pessoa'] ?? null, fn($q, $id) => $q->where('user_id', $id))
            ->when($f['loja'] ?? null, fn($q, $loja) => $q->whereJsonContains('lojas', (int) $loja))
            ->when($busca !== '', function ($q) use ($busca) {
                $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';
                $q->where(fn($q) => $q->where('fornecedor', 'like', $termo)->orWhere('detalhe', 'like', $termo)->orWhere('autor', 'like', $termo));
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::POR_PAGINA)
            ->withQueryString();

        $numeros = Nota::withTrashed()
            ->whereIn('id', collect($linhas->items())->flatMap(fn(CaminhaoHistorico $h) => $h->notas ?? [])->unique()->values())
            ->pluck('numero_nota', 'id');

        return Inertia::render('Chegadas/Historico', [
            'filtros' => [
                'de'     => $de->toDateString(),
                'ate'    => $ate->toDateString(),
                'acao'   => $f['acao'] ?? null,
                'pessoa' => isset($f['pessoa']) ? (int) $f['pessoa'] : null,
                'loja'   => isset($f['loja']) ? (int) $f['loja'] : null,
                'busca'  => $busca,
            ],
            'hoje'    => $hoje->toDateString(),
            'acoes'   => collect(HistoricoDosCaminhoes::ROTULO)->map(fn($rotulo, $acao) => ['acao' => $acao, 'rotulo' => $rotulo])->values(),
            'lojas'   => Nota::LOJAS,
            'pessoas' => CaminhaoHistorico::query()->whereNotNull('user_id')
                ->selectRaw('user_id, MAX(autor) as autor')->groupBy('user_id')->get()
                ->map(fn($p) => ['id' => (int) $p->user_id, 'nome' => $p->autor ?? '—'])
                ->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'linhas'  => collect($linhas->items())->map(fn(CaminhaoHistorico $h) => [
                'id'            => $h->id,
                'em'            => $h->created_at?->toIso8601String(),
                'acao'          => $h->acao,
                'rotulo'        => HistoricoDosCaminhoes::ROTULO[$h->acao] ?? $h->acao,
                'dia'           => $h->data?->toDateString(),
                'fornecedor'    => $h->fornecedor,
                'lojas'         => $h->lojas ?? [],
                'notas'         => collect($h->notas ?? [])->map(fn($id) => $numeros[$id] ?? null)->filter()->values(),
                'detalhe'       => $h->detalhe,
                'autor'         => $h->autor,
                'reconstituido' => $h->reconstituido,
            ])->values(),
            'paginacao' => [
                'pagina'  => $linhas->currentPage(),
                'paginas' => $linhas->lastPage(),
                'total'   => $linhas->total(),
                'anterior' => $linhas->previousPageUrl(),
                'proxima'  => $linhas->nextPageUrl(),
            ],
        ]);
    }
}
