<?php

namespace App\Support\Chegadas;

use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Nota;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Estatísticas › Caminhões (pedido de 23/12/2026): quanto o caminhão espera,
 * quanto demora o recebimento, por conferente, fornecedor, loja e hora.
 *
 * As contas saem das tabelas dos Caminhões (recebimentos, lançados à mão e
 * recusados), que são pequenas e têm o dia gravado, e das notas presas a cada
 * recebimento, buscadas pelo número delas. Não remonta a lista de cada dia
 * (ChegadasDoDia), que varre as notas e é a conta pesada da aba: abrir as
 * estatísticas não deixa o sistema mais lento. "Agora" usa a lista de hoje já
 * calculada para as telas (ListaDosCaminhoes).
 *
 * Os tempos de um caminhão (em minutos):
 *   • liberação: da chegada até a última nota liberada pelo pré-lote (nota que
 *     já vinha liberada conta zero; caminhão lançado à mão não tem);
 *   • espera na doca: de pronto (chegou e liberado) até iniciar o recebimento;
 *   • recebimento: de iniciar até marcar como recebido;
 *   • total: da chegada até recebido.
 *
 * Contam os caminhões do período pelo dia em que chegaram, a partir do
 * "começar do zero" (o que ficou antes dele também não aparece na aba). Só
 * entra caminhão que começou a ser recebido: o que nunca começou não tem
 * tempo a medir; ele aparece em "Agora", enquanto estiver na lista de hoje.
 * Só lê: nada aqui grava.
 */
final class EstatisticasDosCaminhoes
{
    public const PERIODOS = [7, 30, 90, 365];

    public const DIAS_DA_SEMANA = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    public static function montar(int $periodo, ?int $loja): array
    {
        $tz = config('app.timezone');
        $hoje = CarbonImmutable::now($tz)->startOfDay();
        $inicio = $hoje->subDays($periodo - 1);
        $zero = OpcoesDosCaminhoes::comecaEm();
        $desde = $zero && $zero->gt($inicio) ? $zero->timezone($tz) : $inicio;

        $caminhoes = self::caminhoes($inicio, $zero)
            ->filter(fn(array $c) => $loja === null || in_array($loja, $c['lojas'], true))
            ->values();
        $recebidos = $caminhoes->whereNotNull('recebido');
        $recusas = self::recusas($inicio, $zero)
            ->filter(fn(array $r) => $loja === null || in_array($loja, $r['lojas'], true))
            ->values();
        $manuais = CaminhaoManual::query()->whereDate('data', '>=', $inicio->toDateString())->whereNull('excluido_em')
            ->when($zero, fn($q) => $q->where('created_at', '>=', $zero))
            ->get(['id', 'lojas'])
            ->filter(fn(CaminhaoManual $m) => $loja === null || in_array($loja, $m->lojasEmOrdem(), true))
            ->count();

        return [
            'desde'  => $desde->toDateString(),
            'kpis'   => [
                'caminhoes'        => $caminhoes->count(),
                'recebidos'        => $recebidos->count(),
                'emRecebimento'    => $caminhoes->whereNull('recebido')->count(),
                'recusados'        => $recusas->count(),
                'lancadosAMao'     => $manuais,
                'liberacaoMedia'   => self::media($caminhoes->pluck('liberacao')),
                'esperaMedia'      => self::media($caminhoes->pluck('espera')),
                'recebimentoMedio' => self::media($recebidos->pluck('recebimento')),
                'recebimentoMediana' => self::mediana($recebidos->pluck('recebimento')),
                'totalMedio'       => self::media($recebidos->pluck('total')),
                'noMesmoDia'       => $recebidos->count()
                    ? (int) round(100 * $recebidos->filter(fn($c) => $c['mesmoDia'])->count() / $recebidos->count())
                    : null,
            ],
            'agora'         => self::agora($hoje, $loja),
            'evolucao'      => self::evolucao($caminhoes, $recusas, $inicio, $periodo),
            'porConferente' => self::porConferente($caminhoes),
            'porFornecedor' => self::porFornecedor($caminhoes, $recusas),
            'porLoja'       => $loja === null ? self::porLoja($caminhoes, $recusas) : [],
            'porHora'       => self::porHora($caminhoes),
            'porDiaDaSemana' => self::porDiaDaSemana($caminhoes),
            'recusas'       => $recusas->sortByDesc('em')->take(10)->map(fn(array $r) => [
                'data'       => $r['data'],
                'fornecedor' => $r['fornecedor'],
                'lojas'      => $r['lojas'],
                'motivo'     => $r['motivo'],
                'autor'      => $r['autor'],
                'em'         => $r['em']->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Os caminhões que começaram a ser recebidos no período, com os tempos.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function caminhoes(CarbonImmutable $inicio, ?CarbonImmutable $zero): Collection
    {
        $tz = config('app.timezone');
        $recebimentos = ChegadaRecebimento::query()
            ->whereDate('data', '>=', $inicio->toDateString())
            ->when($zero, fn($q) => $q->where('iniciado_em', '>=', $zero))
            ->orderBy('id')
            ->get(['id', 'data', 'iniciado_em', 'recebido_em', 'conferente']);

        if ($recebimentos->isEmpty()) {
            return collect();
        }

        $ids = $recebimentos->pluck('id')->all();
        $presas = collect();
        $manuais = collect();
        foreach (array_chunk($ids, 1000) as $parte) {
            $presas = $presas->merge(ChegadaRecebimentoNota::whereIn('recebimento_id', $parte)->get(['recebimento_id', 'nota_id', 'chegou_em']));
            $manuais = $manuais->merge(CaminhaoManual::whereIn('recebimento_id', $parte)->get(['id', 'recebimento_id', 'chegou_em', 'fornecedor', 'lojas']));
        }
        $presas = $presas->groupBy('recebimento_id');
        $manuais = $manuais->keyBy('recebimento_id');

        $notas = collect();
        foreach (array_chunk($presas->flatten(1)->pluck('nota_id')->unique()->values()->all(), 1000) as $parte) {
            $notas = $notas->merge(Nota::query()->with('fornecedor:id,nome')->whereIn('id', $parte)
                ->get(['id', 'fornecedor_id', 'loja', 'liberada_em', 'cancelada_em']));
        }
        $notas = $notas->keyBy('id');

        return $recebimentos->map(function (ChegadaRecebimento $r) use ($presas, $manuais, $notas, $tz) {
            $manual = $manuais[$r->id] ?? null;

            if ($manual) {
                $chegada = $manual->chegou_em;
                $pronto = $chegada;
                $fornecedores = [$manual->fornecedor];
                $lojas = $manual->lojasEmOrdem();
                $liberacao = null;
            } else {
                // Nota excluída depois sai da conta; sem nenhuma, o caminhão some da aba também.
                $dele = ($presas[$r->id] ?? collect())->filter(fn($p) => isset($notas[$p->nota_id]))->sortBy(fn($p) => $p->chegou_em->getTimestamp())->values();
                if ($dele->isEmpty()) {
                    return null;
                }

                $chegada = $dele->first()->chegou_em;
                $ativas = $dele->map(fn($p) => $notas[$p->nota_id])->filter(fn(Nota $n) => $n->cancelada_em === null);
                $liberada = $ativas->map(fn(Nota $n) => $n->liberada_em)->filter()->max();
                $pronto = $liberada && $liberada->gt($chegada) ? $liberada : $chegada;
                $fornecedores = $dele->map(fn($p) => $notas[$p->nota_id]->fornecedor?->nome ?? '—')->unique()->values()->all();
                $lojas = $dele->map(fn($p) => (int) $notas[$p->nota_id]->loja)->unique()->sort()->values()->all();
                $liberacao = self::minutos($chegada, $pronto);
            }

            // Iniciado antes de liberar (nota que voltou para a fila e foi liberada de novo): a espera conta zero.
            $pronto = $pronto->gt($r->iniciado_em) ? $r->iniciado_em : $pronto;
            $chegadaLocal = CarbonImmutable::instance($chegada)->timezone($tz);

            return [
                'dia'          => $r->data->toDateString(),
                'chegada'      => $chegadaLocal,
                'recebido'     => $r->recebido_em,
                'conferente'   => $r->conferente,
                'fornecedores' => $fornecedores,
                'lojas'        => $lojas,
                'liberacao'    => $liberacao,
                'espera'       => self::minutos($pronto, $r->iniciado_em),
                'recebimento'  => $r->recebido_em ? self::minutos($r->iniciado_em, $r->recebido_em) : null,
                'total'        => $r->recebido_em ? self::minutos($chegada, $r->recebido_em) : null,
                'mesmoDia'     => $r->recebido_em && CarbonImmutable::instance($r->recebido_em)->timezone($tz)->isSameDay($chegadaLocal),
            ];
        })->filter()->values();
    }

    /**
     * As marcações "Recusado / recolhido" que valem (não desfeitas), uma por caminhão.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function recusas(CarbonImmutable $inicio, ?CarbonImmutable $zero): Collection
    {
        $linhas = CaminhaoRecusa::query()->whereDate('data', '>=', $inicio->toDateString())->whereNull('desfeita_em')
            ->when($zero, fn($q) => $q->where('created_at', '>=', $zero))
            ->orderBy('id')->get(['id', 'marcacao', 'data', 'nota_id', 'caminhao_manual_id', 'motivo', 'autor', 'created_at']);

        if ($linhas->isEmpty()) {
            return collect();
        }

        $notas = Nota::withTrashed()->with('fornecedor:id,nome')->whereIn('id', $linhas->pluck('nota_id')->filter()->unique()->values())
            ->get(['id', 'fornecedor_id', 'loja'])->keyBy('id');
        $manuais = CaminhaoManual::whereIn('id', $linhas->pluck('caminhao_manual_id')->filter()->unique()->values())
            ->get(['id', 'fornecedor', 'lojas'])->keyBy('id');

        return $linhas->groupBy('marcacao')->map(function (Collection $g) use ($notas, $manuais) {
            $r = $g->first();
            $manual = $r->caminhao_manual_id ? ($manuais[$r->caminhao_manual_id] ?? null) : null;
            $dele = $g->pluck('nota_id')->filter()->map(fn($id) => $notas[$id] ?? null)->filter();

            return [
                'data'         => $r->data->toDateString(),
                'fornecedores' => $manual ? [$manual->fornecedor] : $dele->map(fn(Nota $n) => $n->fornecedor?->nome ?? '—')->unique()->values()->all(),
                'fornecedor'   => $manual ? $manual->fornecedor : ($dele->map(fn(Nota $n) => $n->fornecedor?->nome ?? '—')->unique()->implode(' / ') ?: '—'),
                'lojas'        => $manual ? $manual->lojasEmOrdem() : $dele->map(fn(Nota $n) => (int) $n->loja)->unique()->sort()->values()->all(),
                'motivo'       => $r->motivo,
                'autor'        => $r->autor ? explode(' ', trim($r->autor))[0] : null,
                'em'           => $r->created_at,
            ];
        })->values();
    }

    /** Hoje, na lista das telas: quantos em cada situação e os que estão esperando há mais tempo. */
    private static function agora(CarbonImmutable $hoje, ?int $loja): array
    {
        $lista = collect(ListaDosCaminhoes::do($hoje->toDateString()))
            ->filter(fn(array $c) => $loja === null || in_array($loja, $c['lojas'], true))
            ->values();
        $abertos = [ChegadasDoDia::PENDENTE, ChegadasDoDia::AGUARDANDO, ChegadasDoDia::INICIADO];
        $deAntes = fn(array $c) => CarbonImmutable::parse($c['chegou_em'])->lt($hoje);

        return [
            'porEstado' => collect(array_keys(ChegadasDoDia::FASE))->mapWithKeys(fn(string $e) => [$e => $lista->where('estado', $e)->count()])->all(),
            'deAntes'   => $lista->filter(fn($c) => in_array($c['estado'], $abertos, true) && $deAntes($c))->count(),
            'maisAntigos' => $lista->filter(fn($c) => in_array($c['estado'], $abertos, true))
                ->sortBy(fn($c) => $c['chegou_em'])->take(10)
                ->map(fn(array $c) => [
                    'chave'      => $c['chave'],
                    'fornecedor' => $c['fornecedor'],
                    'lojas'      => $c['lojas'],
                    'estado'     => $c['estado'],
                    'chegouEm'   => $c['chegou_em'],
                    'conferente' => $c['conferente'],
                ])->values()->all(),
        ];
    }

    private static function evolucao(Collection $caminhoes, Collection $recusas, CarbonImmutable $inicio, int $periodo): array
    {
        $porDia = $caminhoes->groupBy('dia');
        $recusadosPorDia = $recusas->countBy('data');

        return collect(range(0, $periodo - 1))->map(function (int $i) use ($inicio, $porDia, $recusadosPorDia) {
            $dia = $inicio->addDays($i)->toDateString();
            $doDia = $porDia[$dia] ?? collect();

            return [
                'dia'         => $dia,
                'caminhoes'   => $doDia->count(),
                'recusados'   => (int) ($recusadosPorDia[$dia] ?? 0),
                'recebimento' => self::media($doDia->pluck('recebimento')),
                'espera'      => self::media($doDia->pluck('espera')),
            ];
        })->all();
    }

    private static function porConferente(Collection $caminhoes): array
    {
        return $caminhoes->groupBy(fn($c) => $c['conferente'] ?: '')
            ->map(fn(Collection $g, $nome) => [
                'nome'          => (string) $nome !== '' ? (string) $nome : 'Sem conferente escolhido',
                'semNome'       => (string) $nome === '',
                'caminhoes'     => $g->count(),
                'recebidos'     => $g->whereNotNull('recebido')->count(),
                'emRecebimento' => $g->whereNull('recebido')->count(),
                'recebimento'   => self::media($g->pluck('recebimento')),
                'mediana'       => self::mediana($g->pluck('recebimento')),
            ])
            ->sortBy([['semNome', 'asc'], ['caminhoes', 'desc'], ['nome', 'asc']])
            ->values()->all();
    }

    private static function porFornecedor(Collection $caminhoes, Collection $recusas): array
    {
        $recusasPorFornecedor = $recusas->flatMap(fn($r) => $r['fornecedores'])->countBy();
        $porFornecedor = $caminhoes->flatMap(fn($c) => array_map(fn($f) => ['f' => $f] + $c, $c['fornecedores']))->groupBy('f');

        return $porFornecedor->keys()->merge($recusasPorFornecedor->keys())->unique()
            ->map(function ($nome) use ($porFornecedor, $recusasPorFornecedor) {
                $g = $porFornecedor[$nome] ?? collect();

                return [
                    'nome'        => (string) $nome,
                    'caminhoes'   => $g->count(),
                    'recebidos'   => $g->whereNotNull('recebido')->count(),
                    'espera'      => self::media($g->pluck('espera')),
                    'recebimento' => self::media($g->pluck('recebimento')),
                    'recusados'   => (int) ($recusasPorFornecedor[$nome] ?? 0),
                ];
            })
            ->sortBy([['caminhoes', 'desc'], ['recusados', 'desc'], ['nome', 'asc']])
            ->take(20)->values()->all();
    }

    private static function porLoja(Collection $caminhoes, Collection $recusas): array
    {
        return collect(Nota::LOJAS)->map(function (int $loja) use ($caminhoes, $recusas) {
            $g = $caminhoes->filter(fn($c) => in_array($loja, $c['lojas'], true));

            return [
                'loja'        => $loja,
                'caminhoes'   => $g->count(),
                'espera'      => self::media($g->pluck('espera')),
                'recebimento' => self::media($g->pluck('recebimento')),
                'recusados'   => $recusas->filter(fn($r) => in_array($loja, $r['lojas'], true))->count(),
            ];
        })->filter(fn($x) => $x['caminhoes'] > 0 || $x['recusados'] > 0)->values()->all();
    }

    /** Quantos caminhões chegaram em cada hora do dia (só as horas em que chegou algum, do primeiro ao último). */
    private static function porHora(Collection $caminhoes): array
    {
        $contagem = $caminhoes->countBy(fn($c) => (int) $c['chegada']->format('G'));
        if ($contagem->isEmpty()) {
            return [];
        }

        return collect(range($contagem->keys()->min(), $contagem->keys()->max()))
            ->map(fn(int $h) => ['hora' => $h, 'caminhoes' => (int) ($contagem[$h] ?? 0)])->all();
    }

    private static function porDiaDaSemana(Collection $caminhoes): array
    {
        $contagem = $caminhoes->countBy(fn($c) => (int) $c['chegada']->format('w'));

        // Começa na segunda, como a semana da loja.
        return collect([1, 2, 3, 4, 5, 6, 0])
            ->map(fn(int $d) => ['dia' => self::DIAS_DA_SEMANA[$d], 'caminhoes' => (int) ($contagem[$d] ?? 0)])->all();
    }

    private static function minutos(?CarbonInterface $de, ?CarbonInterface $ate): ?int
    {
        if (! $de || ! $ate) {
            return null;
        }

        return (int) round(max(0, $ate->getTimestamp() - $de->getTimestamp()) / 60);
    }

    private static function media(Collection $valores): ?int
    {
        $v = $valores->filter(fn($x) => $x !== null);

        return $v->isEmpty() ? null : (int) round($v->avg());
    }

    private static function mediana(Collection $valores): ?int
    {
        $v = $valores->filter(fn($x) => $x !== null)->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $meio = intdiv($v->count(), 2);

        return (int) round($v->count() % 2 ? $v[$meio] : ($v[$meio - 1] + $v[$meio]) / 2);
    }
}
