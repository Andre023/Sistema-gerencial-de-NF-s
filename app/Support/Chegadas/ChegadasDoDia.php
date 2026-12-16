<?php

namespace App\Support\Chegadas;

use App\Models\Card;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Nota;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * A planilha de chegada dos caminhões de um dia, montada a partir das notas.
 *
 * ── Uma linha por caminhão ─────────────────────────────────────────────────
 * O recebimento lança uma nota por NF; um caminhão traz uma ou várias. As
 * notas do mesmo fornecedor lançadas com até JANELA_MINUTOS de diferença uma
 * da outra viram a mesma linha. Quando o recebimento do caminhão começa, as
 * notas daquela linha ficam presas a ele (ChegadaRecebimentoNota): nota do
 * mesmo fornecedor que chegar depois vira outra linha.
 *
 * O agrupamento é uma DEDUÇÃO (ninguém informa o caminhão ao lançar a nota).
 * Com a opção "mostrar as notas no Iniciar recebimento" (Configurações ›
 * Caminhões), quem está na doca confirma as notas do caminhão: tira as que não
 * vieram (voltam a ser outra linha) e junta notas de outras linhas azuis
 * (vários fornecedores no mesmo caminhão).
 *
 * "Começar do zero" (OpcoesDosCaminhoes::comecaEm): só entra o que chegou a
 * partir daquele momento e os recebimentos iniciados depois dele.
 *
 * ── Quais notas entram no dia ──────────────────────────────────────────────
 *   • lançada como "Caminhão na porta" no dia (ou movida do pré-lote para lá);
 *   • antecipada (pré-lote) cujo caminhão chegou no dia: o recebimento relança
 *     o número e a nota ganha recebida_em, como já é hoje;
 *   • as que já estão num recebimento deste dia.
 *
 * ── As situações ───────────────────────────────────────────────────────────
 * Fase 1 (nota, sai sozinha da tela de Notas):
 *   pendente   — alguma nota do caminhão ainda não foi liberada pelo pré-lote;
 *   cancelada  — todas as notas foram canceladas (recusada ou recolhida);
 *   aguardando — todas liberadas, esperando a doca.
 * Fase 2 (recebimento, marcado à mão):
 *   iniciado   — alguém começou a receber;
 *   recebida   — terminou.
 * A Fase 1 manda: se uma nota de um caminhão já iniciado volta para a fila
 * (Devolver ao recebimento), a linha volta a ser pendente até ser liberada.
 *
 * ── Sem ligação com a Cotação ──────────────────────────────────────────────
 * Decisão de 16/12/2026: a fila dos caminhões NÃO se liga à Cotação
 * em hipótese alguma. Nada daqui lê ou escreve dados da cotação, e a cotação
 * não lê as tabelas chegada_*. Não juntar as duas.
 *
 * ── O "PRÓXIMO" da tela ────────────────────────────────────────────────────
 * É o primeiro caminhão azul (aguardando recebimento) na ordem de chegada,
 * dentro das lojas do filtro. É só uma indicação: qualquer linha azul pode
 * ser iniciada.
 */
final class ChegadasDoDia
{
    /** Notas do mesmo fornecedor lançadas até esta distância uma da outra são o mesmo caminhão. */
    public const JANELA_MINUTOS = 60;

    public const PENDENTE   = 'pendente';
    public const CANCELADA  = 'cancelada';
    public const AGUARDANDO = 'aguardando';
    public const INICIADO   = 'iniciado';
    public const RECEBIDA   = 'recebida';

    public const FASE = [
        self::PENDENTE   => 1,
        self::CANCELADA  => 1,
        self::AGUARDANDO => 1,
        self::INICIADO   => 2,
        self::RECEBIDA   => 2,
    ];

    public const ROTULO = [
        self::PENDENTE   => 'Nota pendente',
        self::CANCELADA  => 'Recusada ou recolhida',
        self::AGUARDANDO => 'Aguardando recebimento',
        self::INICIADO   => 'Recebimento iniciado',
        self::RECEBIDA   => 'Nota recebida',
    ];

    /**
     * Os caminhões do dia, em ordem de chegada.
     *
     * @return list<array<string, mixed>>
     */
    public static function caminhoes(string $data): array
    {
        $esconderNumeros = OpcoesDosCaminhoes::esconderNumeros();

        return array_map(fn(array $c) => self::paraTela($c, $esconderNumeros), self::montar($data));
    }

    /**
     * Os grupos crus (com os models), para quem precisa conferir um caminhão
     * antes de agir nele.
     *
     * @return list<array{chave: string, recebimento: ?ChegadaRecebimento, notas: list<array{nota: Nota, chegou_em: CarbonInterface}>}>
     */
    public static function montar(string $data): array
    {
        $inicio = CarbonImmutable::parse($data)->startOfDay();
        $fim = $inicio->addDay();
        $desde = OpcoesDosCaminhoes::comecaEm(); // "começar do zero"

        $recebimentos = ChegadaRecebimento::with(['notas', 'iniciadoPor:id,name', 'recebidoPor:id,name'])
            ->whereDate('data', $inicio->toDateString())
            ->orderBy('id')
            ->get();

        $ligacoesDoDia = $recebimentos->flatMap->notas->keyBy('nota_id');

        $notas = Nota::query()
            ->with([
                'fornecedor:id,nome',
                'liberadaPor:id,name',
                'canceladaPor:id,name',
                'cards' => fn($q) => $q->where('status', '!=', Card::STATUS_RESOLVIDO),
            ])
            ->where(function ($q) use ($inicio, $fim, $ligacoesDoDia) {
                $q->where(function ($q) use ($inicio, $fim) {
                    $q->where('origem', 'recebimento')->where(function ($q) use ($inicio, $fim) {
                        $q->where(fn($q) => $q->where('origem_alterada_em', '>=', $inicio)->where('origem_alterada_em', '<', $fim))
                            ->orWhere(fn($q) => $q->whereNull('origem_alterada_em')->where('created_at', '>=', $inicio)->where('created_at', '<', $fim));
                    });
                })
                    ->orWhere(fn($q) => $q->where('recebida_em', '>=', $inicio)->where('recebida_em', '<', $fim))
                    ->orWhereIn('id', $ligacoesDoDia->keys()->all());
            })
            ->get();

        // Nota presa ao recebimento de OUTRO dia fica naquele dia.
        $presasEmOutroDia = ChegadaRecebimentoNota::whereIn('nota_id', $notas->pluck('id'))
            ->whereNotIn('recebimento_id', $recebimentos->pluck('id'))
            ->pluck('nota_id')
            ->flip();

        $notas = $notas->reject(fn(Nota $n) => isset($presasEmOutroDia[$n->id]))->keyBy('id');

        $grupos = [];

        // Caminhões que já começaram a ser recebidos: as notas presas a eles.
        foreach ($recebimentos as $recebimento) {
            if ($desde && $recebimento->iniciado_em->lt($desde)) {
                continue; // de antes do "começar do zero": some da tela (nada é apagado)
            }

            $doCaminhao = $recebimento->notas
                ->filter(fn(ChegadaRecebimentoNota $l) => $notas->has($l->nota_id))
                ->map(fn(ChegadaRecebimentoNota $l) => ['nota' => $notas[$l->nota_id], 'chegou_em' => $l->chegou_em])
                ->values()
                ->all();

            if ($doCaminhao !== []) {
                $grupos[] = ['chave' => 'r' . $recebimento->id, 'recebimento' => $recebimento, 'notas' => $doCaminhao];
            }
        }

        // As outras: agrupadas por fornecedor e pela janela de tempo.
        $soltas = $notas
            ->reject(fn(Nota $n) => $ligacoesDoDia->has($n->id))
            ->map(fn(Nota $n) => ['nota' => $n, 'chegou_em' => self::chegada($n, $inicio, $fim)])
            ->reject(fn(array $x) => $desde && $x['chegou_em']->lt($desde))
            ->sortBy(fn(array $x) => sprintf('%012d-%012d', $x['chegou_em']->getTimestamp(), $x['nota']->id))
            ->values();

        $abertos = []; // fornecedor => índice do último grupo dele em $grupos
        foreach ($soltas as $item) {
            $chaveFornecedor = 'f' . ($item['nota']->fornecedor_id ?? 0);
            $i = $abertos[$chaveFornecedor] ?? null;

            if ($i !== null) {
                $ultima = end($grupos[$i]['notas'])['chegou_em'];
                if ($ultima->diffInMinutes($item['chegou_em'], true) <= self::JANELA_MINUTOS) {
                    $grupos[$i]['notas'][] = $item;
                    continue;
                }
            }

            $grupos[] = ['chave' => 'n' . $item['nota']->id, 'recebimento' => null, 'notas' => [$item]];
            $abertos[$chaveFornecedor] = array_key_last($grupos);
        }

        usort($grupos, fn($a, $b) => [self::primeiraChegada($a)->getTimestamp(), $a['chave']]
            <=> [self::primeiraChegada($b)->getTimestamp(), $b['chave']]);

        return $grupos;
    }

    /** A situação de um caminhão (ver o comentário da classe). */
    public static function estado(array $grupo): string
    {
        $ativas = array_filter($grupo['notas'], fn($x) => $x['nota']->cancelada_em === null);

        if ($ativas === []) {
            return self::CANCELADA;
        }

        foreach ($ativas as $x) {
            if ($x['nota']->liberada_em === null) {
                return self::PENDENTE;
            }
        }

        $recebimento = $grupo['recebimento'];

        if ($recebimento === null) {
            return self::AGUARDANDO;
        }

        return $recebimento->recebido_em ? self::RECEBIDA : self::INICIADO;
    }

    /**
     * A hora em que o caminhão chegou com a nota, no dia: a antecipada que o
     * caminhão trouxe conta de recebida_em; a que veio do pré-lote para o
     * caminhão na porta, da troca de fila; as outras, do lançamento.
     */
    private static function chegada(Nota $n, CarbonInterface $inicio, CarbonInterface $fim): CarbonInterface
    {
        if ($n->recebida_em && $n->recebida_em->gte($inicio) && $n->recebida_em->lt($fim)) {
            return $n->recebida_em;
        }

        return $n->origem_alterada_em ?? $n->created_at;
    }

    private static function primeiraChegada(array $grupo): CarbonInterface
    {
        return collect($grupo['notas'])->min(fn($x) => $x['chegou_em']);
    }

    private static function paraTela(array $grupo, bool $esconderNumeros = false): array
    {
        $estado = self::estado($grupo);
        $recebimento = $grupo['recebimento'];

        // Um caminhão pode trazer vários fornecedores (juntados no "Iniciar
        // recebimento"): os nomes na ordem em que as notas chegaram, como na
        // planilha ("CRISTAL / YOGUE / ZIZO").
        $porChegada = collect($grupo['notas'])->sortBy(fn($x) => $x['chegou_em']->getTimestamp())->values();
        $fornecedores = $porChegada->map(fn($x) => $x['nota']->fornecedor?->nome ?? '—')->unique()->values()->all();

        $notas = array_map(fn($x) => [
            'id'            => $x['nota']->id,
            // Com a opção "não mostrar o número das notas", o número nem sai do servidor.
            'numero'        => $esconderNumeros ? null : $x['nota']->numero_nota,
            'fornecedor'    => $x['nota']->fornecedor?->nome ?? '—',
            'loja'          => (int) $x['nota']->loja,
            'chegou_em'     => $x['chegou_em']->toIso8601String(),
            'liberada_em'   => $x['nota']->liberada_em?->toIso8601String(),
            'liberada_por'  => self::primeiroNome($x['nota']->liberadaPor?->name),
            'cancelada_em'  => $x['nota']->cancelada_em?->toIso8601String(),
            'cancelada_por' => self::primeiroNome($x['nota']->canceladaPor?->name),
            'motivo'        => $x['nota']->motivo_cancelamento,
            'cards'         => $x['nota']->cards->map(fn(Card $c) => [
                'id' => $c->id, 'tipo' => $c->tipo, 'status' => $c->status,
                'detalhe' => $c->detalhe, 'reaberturas' => $c->reaberturas,
            ])->values()->all(),
        ], $grupo['notas']);

        $ativas = array_filter($grupo['notas'], fn($x) => $x['nota']->cancelada_em === null);
        $liberadaEm = collect($ativas)->map(fn($x) => $x['nota']->liberada_em)->filter()->max();
        $chegouEm = self::primeiraChegada($grupo);

        // Quando o caminhão ficou pronto para a doca: a última liberação — ou a
        // chegada, se a nota já vinha liberada do pré-lote (antecipada). É daqui
        // que conta a espera da Fase 1 azul.
        $prontaEm = $liberadaEm ? ($liberadaEm->gt($chegouEm) ? $liberadaEm : $chegouEm) : null;

        return [
            'chave'          => $grupo['chave'],
            'recebimento_id' => $recebimento?->id,
            'fornecedor'     => implode(' / ', $fornecedores),
            'chegou_em'      => $chegouEm->toIso8601String(),
            'estado'         => $estado,
            'fase'           => self::FASE[$estado],
            'notas'          => $notas,
            'lojas'          => collect($notas)->pluck('loja')->unique()->sort()->values()->all(),
            'liberada_em'    => $liberadaEm?->toIso8601String(),
            'pronta_em'      => $prontaEm?->toIso8601String(),
            'conferente'     => $recebimento?->conferente,
            'iniciado_em'    => $recebimento?->iniciado_em?->toIso8601String(),
            'iniciado_por'   => self::primeiroNome($recebimento?->iniciadoPor?->name),
            'recebido_em'    => $recebimento?->recebido_em?->toIso8601String(),
            'recebido_por'   => self::primeiroNome($recebimento?->recebidoPor?->name),
        ];
    }

    private static function primeiroNome(?string $nome): ?string
    {
        return $nome ? explode(' ', trim($nome))[0] : null;
    }
}
