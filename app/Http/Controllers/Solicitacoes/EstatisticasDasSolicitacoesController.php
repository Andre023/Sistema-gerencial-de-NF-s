<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoEvento;
use App\Models\SolicitacaoSetor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Estatísticas › Solicitações (só o administrador): quanto os pedidos demoram,
 * a média de atendimento e quem tem feito (pedido de 14/12/2026).
 *
 * Os três tempos de um pedido:
 *   • espera: do pedido até alguém do setor marcar "Estou fazendo" (a primeira
 *     vez, pelo histórico: devolver para a fila não zera a espera);
 *   • fazendo: de "Estou fazendo" (a última vez) até resolver;
 *   • total: do pedido até resolvido.
 *
 * Os números do período contam os pedidos FEITOS no período (os resolvidos
 * por dia contam pelo dia em que foram resolvidos). "Agora" conta todo pedido
 * que está em aberto, de qualquer data, com as mesmas cores dos cartões
 * (amarelo, laranja e vermelho conforme os dias passam).
 *
 * Pedido desfeito por quem pediu ou excluído pelo administrador não existe
 * mais e não entra na conta. Só lê: nada aqui grava.
 */
class EstatisticasDasSolicitacoesController extends Controller
{
    private const PERIODOS = [7, 30, 90, 365];

    private const PRIORIDADES = ['urgente', 'alta', 'normal', 'baixa'];

    public function index(Request $request): Response
    {
        $periodo = in_array((int) $request->query('periodo'), self::PERIODOS, true) ? (int) $request->query('periodo') : 30;
        $setores = SolicitacaoSetor::orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo']);
        $setorId = $setores->firstWhere('id', (int) $request->query('setor'))?->id;
        $inicio = now()->startOfDay()->subDays($periodo - 1);

        $base = fn (): Builder => Solicitacao::query()->when($setorId, fn (Builder $q) => $q->where('setor_id', $setorId));

        $pedidos = $base()->where('created_at', '>=', $inicio)
            ->with(['setor:id,nome', 'pessoa:id,nome', 'detalhe'])
            ->get(['id', 'setor_id', 'tipo', 'status', 'pessoa_id', 'created_at', 'assumida_em', 'concluida_em']);
        $primeiraVez = SolicitacaoEvento::query()->where('tipo', 'assumida')
            ->whereIn('solicitacao_id', $base()->where('created_at', '>=', $inicio)->select('id'))
            ->groupBy('solicitacao_id')->selectRaw('solicitacao_id, MIN(created_at) as em')
            ->pluck('em', 'solicitacao_id');

        $linhas = $pedidos->map(fn (Solicitacao $s) => $this->tempos($s, $primeiraVez[$s->id] ?? null));
        $resolvidos = $linhas->where('status', Solicitacao::RESOLVIDA);

        $pendentes = $base()->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])
            ->with(['setor:id,nome', 'pessoa:id,nome', 'detalhe.pessoa:id,nome'])
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'codigo', 'setor_id', 'tipo', 'status', 'pessoa_id', 'created_at']);

        return Inertia::render('Estatisticas/Solicitacoes', [
            'filtros' => ['periodo' => $periodo, 'setor' => $setorId],
            'periodos' => self::PERIODOS,
            'setores' => $setores->map(fn ($s) => ['id' => $s->id, 'nome' => $s->nome . ($s->ativo ? '' : ' (desativado)')])->values(),
            'desde' => $inicio->toDateString(),
            'limites' => ['laranja' => Solicitacao::DEMORA_LARANJA_HORAS, 'vermelho' => Solicitacao::DEMORA_VERMELHO_HORAS],
            'kpis' => [
                'feitos'         => $linhas->count(),
                'resolvidos'     => $resolvidos->count(),
                'recusados'      => $linhas->where('status', Solicitacao::RECUSADA)->count(),
                'emAberto'       => $linhas->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])->count(),
                'esperaMedia'    => $this->media($linhas->pluck('espera')),
                'fazendoMedia'   => $this->media($resolvidos->pluck('fazendo')),
                'totalMedio'     => $this->media($resolvidos->pluck('total')),
                'totalMediana'   => $this->mediana($resolvidos->pluck('total')),
                'resolvidosEm24h' => $resolvidos->count() ? (int) round(100 * $resolvidos->filter(fn ($l) => $l['total'] !== null && $l['total'] <= 24)->count() / $resolvidos->count()) : null,
            ],
            'agora' => $this->agora($pendentes),
            'porPessoa' => $this->porPessoa($linhas, $pendentes),
            'porSetor' => $setorId ? [] : $this->porSetor($linhas, $pendentes),
            'porTipo' => $this->porTipo($linhas),
            'porPrioridade' => $this->porPrioridade($linhas),
            'evolucao' => $this->evolucao($base, $pedidos, $inicio, $periodo),
        ]);
    }

    /** Os tempos de um pedido, em horas (null quando ainda não aconteceu). */
    private function tempos(Solicitacao $s, ?string $primeiraVez): array
    {
        $pegou = $primeiraVez ? Carbon::parse($primeiraVez) : $s->assumida_em;
        $resolvido = $s->status === Solicitacao::RESOLVIDA && $s->concluida_em;

        return [
            'status'     => $s->status,
            'setor'      => $s->setor?->nome ?? '—',
            'tipo'       => $s->tipo ?? 'Outro assunto',
            'prioridade' => $s->prioridade(),
            'pessoaId'   => $s->pessoa_id ? (int) $s->pessoa_id : null,
            'pessoa'     => $s->pessoa?->nome,
            'espera'     => $pegou ? $this->horas($s->created_at, $pegou) : null,
            'fazendo'    => $resolvido && $s->assumida_em ? $this->horas($s->assumida_em, $s->concluida_em) : null,
            'total'      => $resolvido ? $this->horas($s->created_at, $s->concluida_em) : null,
        ];
    }

    /** O que está em aberto agora: na fila, sendo feito, pelas cores da demora, e os mais antigos. */
    private function agora(Collection $pendentes): array
    {
        $idade = fn (Solicitacao $s) => $this->horas($s->created_at, now());
        $cor = fn (float $h) => $h >= Solicitacao::DEMORA_VERMELHO_HORAS ? 'vermelho' : ($h >= Solicitacao::DEMORA_LARANJA_HORAS ? 'laranja' : 'amarelo');
        $cores = $pendentes->countBy(fn (Solicitacao $s) => $cor($idade($s)));

        return [
            'naFila'   => $pendentes->where('status', Solicitacao::ABERTA)->count(),
            'fazendo'  => $pendentes->where('status', Solicitacao::EM_ANDAMENTO)->count(),
            'amarelo'  => (int) ($cores['amarelo'] ?? 0),
            'laranja'  => (int) ($cores['laranja'] ?? 0),
            'vermelho' => (int) ($cores['vermelho'] ?? 0),
            'maisAntigos' => $pendentes->take(10)->map(fn (Solicitacao $s) => [
                'codigo'        => $s->codigo,
                'codigoLegivel' => Solicitacao::codigoLegivel($s->codigo),
                'setor'         => $s->setor?->nome,
                'tipo'          => $s->tipo ?? 'Outro assunto',
                'status'        => $s->status,
                'prioridade'    => $s->prioridade(),
                'paraQuem'      => $s->detalhe?->pessoa?->nome,
                'fazendo'       => $s->pessoa?->nome,
                'criadaEm'      => $s->created_at?->toIso8601String(),
                'horas'         => $idade($s),
            ])->values()->all(),
        ];
    }

    /** Quem tem feito: os resolvidos de cada pessoa no período e o que ela está fazendo agora. */
    private function porPessoa(Collection $linhas, Collection $pendentes): array
    {
        $fazendoAgora = $pendentes->where('status', Solicitacao::EM_ANDAMENTO)->whereNotNull('pessoa_id')
            ->groupBy('pessoa_id')->map(fn ($g) => ['n' => $g->count(), 'nome' => $g->first()->pessoa?->nome, 'setor' => $g->first()->setor?->nome]);
        $resolvidos = $linhas->where('status', Solicitacao::RESOLVIDA)->whereNotNull('pessoaId')->groupBy('pessoaId');

        return $resolvidos->keys()->merge($fazendoAgora->keys())->unique()
            ->map(function ($id) use ($resolvidos, $fazendoAgora) {
                $dela = $resolvidos[$id] ?? collect();

                return [
                    'nome'         => $dela->first()['pessoa'] ?? $fazendoAgora[$id]['nome'] ?? '—',
                    'setor'        => $dela->first()['setor'] ?? $fazendoAgora[$id]['setor'] ?? '—',
                    'resolvidos'   => $dela->count(),
                    'fazendoAgora' => (int) ($fazendoAgora[$id]['n'] ?? 0),
                    'fazendoMedia' => $this->media($dela->pluck('fazendo')),
                    'totalMedio'   => $this->media($dela->pluck('total')),
                ];
            })
            ->sortBy([['resolvidos', 'desc'], ['fazendoAgora', 'desc'], ['nome', 'asc']])
            ->values()->all();
    }

    private function porSetor(Collection $linhas, Collection $pendentes): array
    {
        $abertosAgora = $pendentes->groupBy(fn (Solicitacao $s) => $s->setor?->nome ?? '—')->map->count();

        return $linhas->groupBy('setor')
            ->map(fn (Collection $g, string $setor) => [
                'nome'        => $setor,
                'feitos'      => $g->count(),
                'resolvidos'  => $g->where('status', Solicitacao::RESOLVIDA)->count(),
                'recusados'   => $g->where('status', Solicitacao::RECUSADA)->count(),
                'emAberto'    => (int) ($abertosAgora[$setor] ?? 0),
                'esperaMedia' => $this->media($g->pluck('espera')),
                'totalMedio'  => $this->media($g->where('status', Solicitacao::RESOLVIDA)->pluck('total')),
            ])
            ->sortByDesc('feitos')->values()->all();
    }

    private function porTipo(Collection $linhas): array
    {
        return $linhas->groupBy(fn ($l) => $l['setor'] . "\u{1F}" . $l['tipo'])
            ->map(fn (Collection $g) => [
                'tipo'        => $g->first()['tipo'],
                'setor'       => $g->first()['setor'],
                'feitos'      => $g->count(),
                'resolvidos'  => $g->where('status', Solicitacao::RESOLVIDA)->count(),
                'esperaMedia' => $this->media($g->pluck('espera')),
                'totalMedio'  => $this->media($g->where('status', Solicitacao::RESOLVIDA)->pluck('total')),
            ])
            ->sortBy([['feitos', 'desc'], ['tipo', 'asc']])->take(20)->values()->all();
    }

    private function porPrioridade(Collection $linhas): array
    {
        return collect(self::PRIORIDADES)
            ->map(function (string $prioridade) use ($linhas) {
                $g = $linhas->where('prioridade', $prioridade);

                return [
                    'prioridade'  => $prioridade,
                    'feitos'      => $g->count(),
                    'esperaMedia' => $this->media($g->pluck('espera')),
                    'totalMedio'  => $this->media($g->where('status', Solicitacao::RESOLVIDA)->pluck('total')),
                ];
            })
            ->filter(fn ($x) => $x['feitos'] > 0)->values()->all();
    }

    /** Por dia: os feitos (pelo dia do pedido) e os resolvidos (pelo dia em que foram resolvidos). */
    private function evolucao(callable $base, Collection $pedidos, Carbon $inicio, int $periodo): array
    {
        $feitos = $pedidos->countBy(fn (Solicitacao $s) => $s->created_at->toDateString());
        $resolvidos = $base()->where('status', Solicitacao::RESOLVIDA)->where('concluida_em', '>=', $inicio)
            ->get(['concluida_em'])->countBy(fn (Solicitacao $s) => $s->concluida_em->toDateString());

        return collect(range(0, $periodo - 1))
            ->map(function (int $i) use ($inicio, $feitos, $resolvidos) {
                $dia = $inicio->copy()->addDays($i)->toDateString();

                return ['dia' => $dia, 'feitos' => (int) ($feitos[$dia] ?? 0), 'resolvidos' => (int) ($resolvidos[$dia] ?? 0)];
            })->all();
    }

    private function horas(?Carbon $de, ?Carbon $ate): ?float
    {
        if (! $de || ! $ate) {
            return null;
        }

        return round(max(0, $de->diffInSeconds($ate, false)) / 3600, 1);
    }

    private function media(Collection $valores): ?float
    {
        $v = $valores->filter(fn ($x) => $x !== null);

        return $v->isEmpty() ? null : round($v->avg(), 1);
    }

    private function mediana(Collection $valores): ?float
    {
        $v = $valores->filter(fn ($x) => $x !== null)->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $meio = intdiv($v->count(), 2);

        return round($v->count() % 2 ? $v[$meio] : ($v[$meio - 1] + $v[$meio]) / 2, 1);
    }
}
