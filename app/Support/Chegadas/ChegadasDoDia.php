<?php

namespace App\Support\Chegadas;

use App\Models\CaminhaoComentario;
use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\Card;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\Ocorrencia;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * A planilha de chegada dos caminhões de um dia, montada a partir das notas.
 *
 * ── Uma linha por caminhão ─────────────────────────────────────────────────
 * O recebimento lança uma nota por NF; um caminhão traz uma ou várias. As
 * notas do mesmo fornecedor E DA MESMA LOJA lançadas com até JANELA_MINUTOS
 * de diferença uma da outra viram a mesma linha. Loja diferente é sempre outro
 * caminhão (pedido de 17/12/2026: um caminhão entregou na loja 2, a nota foi
 * liberada, e outro do mesmo fornecedor chegou minutos depois na loja 12; as
 * duas viravam uma linha só, "pendente", escondendo que a da loja 2 já podia
 * ser recebida). Quando o recebimento do caminhão começa, as notas daquela
 * linha ficam presas a ele (ChegadaRecebimentoNota): nota do mesmo fornecedor
 * que chegar depois vira outra linha.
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
 * ── Quais notas entram no dia: só o que o RECEBIMENTO lançou ───────────────
 * Pedido de 17/12/2026: pré-lote é a nota que chegou no sistema antes do
 * caminhão; recebimento é o caminhão que chegou e o motorista entregou a nota.
 * A aba é dos caminhões que chegaram, então um caminhão só aparece quando
 * alguém LANÇA a nota na fila "Caminhão na porta" (Recebimento):
 *   • nota nova lançada ali no dia;
 *   • nota que esperava no pré-lote e foi lançada ali no dia (a fila troca na
 *     hora, com a confirmação de sempre);
 *   • antecipada já liberada lançada de novo ali no dia (a tela de Notas marca
 *     "recebida hoje"; a fila escolhida fica na ocorrência).
 * O que o pré-lote faz não cria caminhão: lançar no Pré-lote (nem lançar de
 * novo lá uma nota já liberada), liberar, "Devolver ao recebimento" (que troca
 * a fila sozinho) e trocar a fila no Editar. Ver chegadasPeloRecebimento.
 * As notas que já estão num recebimento deste dia ficam sempre.
 *
 * ── Caminhão que passa de um dia para o outro (17/12/2026) ─────────────────
 * Na lista de HOJE entram também os caminhões dos últimos DIAS_QUE_PASSAM dias
 * que ainda não terminaram (nota pendente, aguardando recebimento, recebimento
 * iniciado ou card de Recusa ainda aberto) e os que começaram antes e foram
 * recebidos hoje. Eles
 * mostram a data em que chegaram e a espera continua contando de lá. Ao ver
 * um dia que já passou, a lista daquele dia fica como era.
 *
 * Tags (17/12/2026): nota com uma tag desligada em Configurações › Caminhões
 * (CEASA, CONSIG., FEIRA, USO/CONS.…) não vira caminhão. Ver TagsDosCaminhoes.
 * Fornecedores (17/12/2026): nota de um fornecedor tirado em Configurações ›
 * Caminhões (ou de uma filial dele) também não. Ver FornecedoresForaDosCaminhoes.
 *
 * ── Caminhão lançado à mão (pedido de 17/12/2026) ──────────────────────────
 * Quem pode mexer nos Caminhões lança um caminhão sem nota ("Lançar
 * caminhão", como "Lançar nota"): fornecedor, lojas, hora e observação
 * (CaminhaoManual). Não tem Fase 1 de nota: entra direto como aguardando
 * recebimento e segue a Fase 2 de sempre. Não se junta com as linhas das
 * notas.
 *
 * ── Comentários (pedido de 17/12/2026) ─────────────────────────────────────
 * Cada linha mostra os comentários do dia presos a uma das suas notas, ou ao
 * caminhão lançado à mão (CaminhaoComentario).
 *
 * ── As situações ───────────────────────────────────────────────────────────
 * Fase 1 (nota, sai sozinha da tela de Notas):
 *   pendente   — alguma nota do caminhão ainda não foi liberada pelo pré-lote;
 *   cancelada  — todas as notas foram canceladas (recusada ou recolhida), ou
 *                há um card de Recusa aberto numa nota de um caminhão que ainda
 *                não começou a ser recebido (pedido de 17/12/2026), ou quem
 *                pode mexer apertou "Recusado / recolhido" na linha (pedido
 *                de 18/12/2026: só o caminhão; a nota em Notas não muda);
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
    /** Até quantos dias para trás o caminhão que não terminou continua aparecendo na lista de hoje. */
    public const DIAS_QUE_PASSAM = 7;

    /** Notas do mesmo fornecedor e da mesma loja lançadas até esta distância uma da outra são o mesmo caminhão. */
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
        $grupos = self::montar($data);
        $comentarios = self::comentariosDoDia(self::inicioDaJanela($data), $data, $grupos);

        return array_map(fn(array $c) => self::paraTela($c, $esconderNumeros, $comentarios), $grupos);
    }

    /**
     * Os comentários do dia, separados por nota (n<id>) e por caminhão lançado
     * à mão (m<id>), em ordem de escrita.
     *
     * @return array<string, list<CaminhaoComentario>>
     */
    private static function comentariosDoDia(string $desde, string $data, array $grupos): array
    {
        $notas = collect($grupos)->flatMap(fn($g) => array_map(fn($x) => $x['nota']->id, $g['notas']))->all();
        $manuais = collect($grupos)->map(fn($g) => $g['manual']?->id)->filter()->values()->all();

        if ($notas === [] && $manuais === []) {
            return [];
        }

        return CaminhaoComentario::query()
            ->whereDate('data', '>=', $desde)
            ->whereDate('data', '<=', $data)
            ->whereNull('excluido_em')
            ->where(fn($q) => $q->whereIn('nota_id', $notas)->orWhereIn('caminhao_manual_id', $manuais))
            ->orderBy('id')
            ->get()
            ->groupBy(fn(CaminhaoComentario $c) => $c->caminhao_manual_id ? 'm' . $c->caminhao_manual_id : 'n' . $c->nota_id)
            ->map(fn($l) => $l->values()->all())
            ->all();
    }

    /**
     * Os grupos crus (com os models), para quem precisa conferir um caminhão
     * antes de agir nele.
     *
     * Grupo de caminhão lançado à mão: notas vazias e `manual` preenchido.
     *
     * @return list<array{chave: string, recebimento: ?ChegadaRecebimento, manual: ?CaminhaoManual, notas: list<array{nota: Nota, chegou_em: CarbonInterface}>}>
     */
    public static function montar(string $data): array
    {
        $inicio = CarbonImmutable::parse($data)->startOfDay();
        $grupos = self::montarIntervalo($inicio, $inicio->addDay());

        if (! $inicio->isSameDay(CarbonImmutable::now())) {
            return $grupos; // dia que já passou: como era
        }

        // Hoje: entram os caminhões dos dias anteriores que ainda não terminaram
        // e os que começaram antes e foram recebidos hoje. Nota que também
        // chegou hoje (lançada de novo) fica só na linha de hoje.
        $deHoje = collect($grupos)->flatMap(fn($g) => array_map(fn($x) => $x['nota']->id, $g['notas']))->flip();
        $deAntes = self::inicioDaVolta($inicio);
        $anteriores = $deAntes->lt($inicio) ? self::montarIntervalo($deAntes, $inicio) : [];
        foreach ($anteriores as $g) {
            $g['notas'] = array_values(array_filter($g['notas'], fn($x) => ! isset($deHoje[$x['nota']->id])));
            if ($g['notas'] === [] && ! ($g['manual'] ?? null)) {
                continue;
            }

            $estado = self::estado($g);
            $recebidoHoje = $estado === self::RECEBIDA && $g['recebimento']?->recebido_em?->gte($inicio);
            // Vermelho por Recusa ainda aberta (nota não cancelada) também é assunto pendente.
            $recusaAberta = $estado === self::CANCELADA && ! $g['recusa']
                && array_filter($g['notas'], fn($x) => $x['nota']->cancelada_em === null) !== [];
            // "Recusado / recolhido" é caminhão terminado: não passa de dia. Só
            // fica na lista do dia em que foi marcado (marcar o de ontem pela
            // tela de hoje não pode fazer ele sumir da tela na hora).
            $recusadoHoje = $estado === self::CANCELADA && $g['recusa'] && $g['recusa']->created_at->gte($inicio);
            if (in_array($estado, [self::PENDENTE, self::AGUARDANDO, self::INICIADO], true) || $recebidoHoje || $recusaAberta || $recusadoHoje) {
                $grupos[] = $g;
            }
        }

        usort($grupos, fn($a, $b) => [self::primeiraChegada($a)->getTimestamp(), $a['chave']]
            <=> [self::primeiraChegada($b)->getTimestamp(), $b['chave']]);

        return $grupos;
    }

    /**
     * De que dia a lista de hoje busca os caminhões que passam de um dia para o
     * outro: DIAS_QUE_PASSAM dias atrás, mas não antes do dia do "começar do
     * zero". O que chegou antes dele não aparece mesmo, e olhar esses dias à
     * toa era a maior parte da conta (17/12/2026: com o zero apertado hoje,
     * 0 caminhões e ~0,8 s por pedido).
     *
     * Exceção: se depois do "começar do zero" alguém lançou à mão ou iniciou um
     * recebimento num dia anterior a ele (pela tela daquele dia), olha os 7 dias.
     */
    private static function inicioDaVolta(CarbonImmutable $hoje): CarbonImmutable
    {
        $deAntes = $hoje->subDays(self::DIAS_QUE_PASSAM);
        $desde = OpcoesDosCaminhoes::comecaEm();

        if ($desde === null) {
            return $deAntes;
        }

        $corte = $desde->timezone($hoje->getTimezone())->startOfDay();
        if ($corte->lte($deAntes)) {
            return $deAntes;
        }
        $corte = $corte->min($hoje);

        $mexeramDepois = CaminhaoManual::whereDate('data', '>=', $deAntes->toDateString())
                ->whereDate('data', '<', $corte->toDateString())
                ->where('created_at', '>=', $desde)
                ->exists()
            || ChegadaRecebimento::whereDate('data', '>=', $deAntes->toDateString())
                ->whereDate('data', '<', $corte->toDateString())
                ->where('iniciado_em', '>=', $desde)
                ->exists();

        return $mexeramDepois ? $deAntes : $corte;
    }

    /** O primeiro dia cujos caminhões podem estar na lista deste dia (ver DIAS_QUE_PASSAM). */
    public static function inicioDaJanela(string $data): string
    {
        $dia = CarbonImmutable::parse($data)->startOfDay();

        return ($dia->isSameDay(CarbonImmutable::now()) ? $dia->subDays(self::DIAS_QUE_PASSAM) : $dia)->toDateString();
    }

    /**
     * Os grupos de um período [início, fim): o que chegou nele (e os
     * recebimentos e lançados à mão daqueles dias).
     */
    private static function montarIntervalo(CarbonImmutable $inicio, CarbonImmutable $fim): array
    {
        $desde = OpcoesDosCaminhoes::comecaEm(); // "começar do zero"

        $recebimentos = ChegadaRecebimento::with(['notas', 'iniciadoPor:id,name', 'recebidoPor:id,name'])
            ->whereDate('data', '>=', $inicio->toDateString())
            ->whereDate('data', '<', $fim->toDateString())
            ->orderBy('id')
            ->get();

        $ligacoesDoDia = $recebimentos->flatMap->notas->keyBy('nota_id');

        // Os lançados à mão no dia (os excluídos não aparecem).
        $manuais = CaminhaoManual::with('lancadoPor:id,name')
            ->whereDate('data', '>=', $inicio->toDateString())
            ->whereDate('data', '<', $fim->toDateString())
            ->whereNull('excluido_em')
            ->orderBy('id')
            ->get();
        $manualDoRecebimento = $manuais->filter(fn(CaminhaoManual $m) => $m->recebimento_id !== null)->keyBy('recebimento_id');

        $notas = Nota::query()
            ->with([
                // As colunas das marcas: as tags CONSIG., FEIRA e USO/CONS. (TagsDosCaminhoes).
                'fornecedor:id,nome,' . Fornecedor::colunasDasMarcas(),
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

        // Das que ainda não estão num recebimento, só as que o recebimento lançou,
        // sem tag desligada e de fornecedor que não foi tirado em Configurações › Caminhões.
        $tagsFora = TagsDosCaminhoes::fora();
        $fornecedoresFora = FornecedoresForaDosCaminhoes::idsFora();
        $chegadas = self::chegadasPeloRecebimento(
            $notas->reject(fn(Nota $n) => $ligacoesDoDia->has($n->id))
                ->filter(fn(Nota $n) => TagsDosCaminhoes::entra($n, $tagsFora))
                ->reject(fn(Nota $n) => isset($fornecedoresFora[(int) $n->fornecedor_id])),
            $inicio,
            $fim,
        );

        $grupos = [];

        // Caminhões que já começaram a ser recebidos: as notas presas a eles.
        foreach ($recebimentos as $recebimento) {
            if ($desde && $recebimento->iniciado_em->lt($desde)) {
                continue; // de antes do "começar do zero": some da tela (nada é apagado)
            }

            if ($manual = $manualDoRecebimento->get($recebimento->id)) {
                $grupos[] = ['chave' => 'r' . $recebimento->id, 'recebimento' => $recebimento, 'manual' => $manual, 'notas' => []];
                continue;
            }

            $doCaminhao = $recebimento->notas
                ->filter(fn(ChegadaRecebimentoNota $l) => $notas->has($l->nota_id))
                ->map(fn(ChegadaRecebimentoNota $l) => ['nota' => $notas[$l->nota_id], 'chegou_em' => $l->chegou_em])
                ->values()
                ->all();

            if ($doCaminhao !== []) {
                $grupos[] = ['chave' => 'r' . $recebimento->id, 'recebimento' => $recebimento, 'manual' => null, 'notas' => $doCaminhao];
            }
        }

        // Os lançados à mão que ainda esperam a doca. Para o "começar do zero"
        // vale a hora em que foram LANÇADOS, não a hora de chegada informada:
        // em 17/12/2026 lançaram às 13:10 um caminhão que "chegou às 07:00",
        // depois do "começar do zero" das 09:36, e ele sumia da tela.
        foreach ($manuais as $manual) {
            $lancadoEm = $manual->created_at ?? $manual->chegou_em;
            if ($manual->recebimento_id === null && ! ($desde && $lancadoEm->lt($desde))) {
                $grupos[] = ['chave' => 'm' . $manual->id, 'recebimento' => null, 'manual' => $manual, 'notas' => []];
            }
        }

        // As outras: agrupadas por fornecedor e pela janela de tempo.
        $soltas = $notas
            ->filter(fn(Nota $n) => isset($chegadas[$n->id]))
            ->map(fn(Nota $n) => ['nota' => $n, 'chegou_em' => $chegadas[$n->id]])
            ->reject(fn(array $x) => $desde && $x['chegou_em']->lt($desde))
            ->sortBy(fn(array $x) => sprintf('%012d-%012d', $x['chegou_em']->getTimestamp(), $x['nota']->id))
            ->values();

        $abertos = []; // fornecedor + loja => índice do último grupo deles em $grupos
        foreach ($soltas as $item) {
            $chaveFornecedor = 'f' . ($item['nota']->fornecedor_id ?? 0) . '-l' . (int) $item['nota']->loja;
            $i = $abertos[$chaveFornecedor] ?? null;

            if ($i !== null) {
                $ultima = end($grupos[$i]['notas'])['chegou_em'];
                if ($ultima->diffInMinutes($item['chegou_em'], true) <= self::JANELA_MINUTOS) {
                    $grupos[$i]['notas'][] = $item;
                    continue;
                }
            }

            $grupos[] = ['chave' => 'n' . $item['nota']->id, 'recebimento' => null, 'manual' => null, 'notas' => [$item]];
            $abertos[$chaveFornecedor] = array_key_last($grupos);
        }

        usort($grupos, fn($a, $b) => [self::primeiraChegada($a)->getTimestamp(), $a['chave']]
            <=> [self::primeiraChegada($b)->getTimestamp(), $b['chave']]);

        return self::comRecusas($grupos);
    }

    /**
     * Põe em cada grupo a marca "Recusado / recolhido" que vale para ele
     * (`recusa`, a mais recente, ou null): a de uma das suas notas, ou a do
     * lançado à mão, ainda não desfeita e marcada DEPOIS que o caminhão chegou
     * (a nota lançada de novo outro dia é outro caminhão).
     */
    private static function comRecusas(array $grupos): array
    {
        $notas = collect($grupos)->flatMap(fn($g) => array_map(fn($x) => $x['nota']->id, $g['notas']))->all();
        $manuais = collect($grupos)->map(fn($g) => $g['manual']?->id)->filter()->values()->all();

        $marcas = $notas === [] && $manuais === [] ? collect() : CaminhaoRecusa::query()
            ->whereNull('desfeita_em')
            ->where(fn($q) => $q->whereIn('nota_id', $notas)->orWhereIn('caminhao_manual_id', $manuais))
            ->orderBy('id')
            ->get();
        $porNota = $marcas->whereNotNull('nota_id')->groupBy('nota_id');
        $porManual = $marcas->whereNotNull('caminhao_manual_id')->groupBy('caminhao_manual_id');

        foreach ($grupos as $i => $g) {
            $dele = $g['manual']
                ? $porManual->get($g['manual']->id, collect())
                : collect($g['notas'])->flatMap(fn($x) => $porNota->get($x['nota']->id, collect()));
            $chegou = self::primeiraChegada($g);
            $grupos[$i]['recusa'] = $dele->filter(fn(CaminhaoRecusa $r) => $r->created_at->gte($chegou))->sortBy('id')->last();
        }

        return $grupos;
    }

    /**
     * As marcas "Recusado / recolhido" que valem para um caminhão (para
     * desfazer): as mesmas regras de comRecusas.
     *
     * @return Collection<int, CaminhaoRecusa>
     */
    public static function recusasDe(array $grupo): Collection
    {
        $q = CaminhaoRecusa::query()->whereNull('desfeita_em')
            ->where('created_at', '>=', self::primeiraChegada($grupo));

        return ($grupo['manual'] ?? null)
            ? $q->where('caminhao_manual_id', $grupo['manual']->id)->get()
            : $q->whereIn('nota_id', array_map(fn($x) => $x['nota']->id, $grupo['notas']))->get();
    }

    /** A situação de um caminhão (ver o comentário da classe). */
    public static function estado(array $grupo): string
    {
        // Lançado à mão: não tem nota para esperar; vai direto para a doca.
        // "Recusado / recolhido" marcado na linha (antes de começar a receber).
        if ($grupo['recebimento'] === null && ($grupo['recusa'] ?? null)) {
            return self::CANCELADA;
        }

        if ($grupo['manual'] ?? null) {
            $recebimento = $grupo['recebimento'];

            return $recebimento === null ? self::AGUARDANDO : ($recebimento->recebido_em ? self::RECEBIDA : self::INICIADO);
        }

        $ativas = array_filter($grupo['notas'], fn($x) => $x['nota']->cancelada_em === null);

        if ($ativas === []) {
            return self::CANCELADA;
        }

        // Card de Recusa aberto (a mercadoria não entra): vermelho também,
        // enquanto o card estiver aberto e o recebimento não tiver começado.
        // Resolvido o card, o caminhão volta à cor de sempre. Recusa no meio
        // do recebimento é parcial (decisão de 16/12/2026): não muda a Fase 2.
        if ($grupo['recebimento'] === null && self::temRecusaAberta($ativas)) {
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
     * As notas que o recebimento lançou no dia, com a hora em que o caminhão
     * chegou com cada uma (ver "Quais notas entram no dia"). Nota que não está
     * aqui não vira caminhão.
     *
     * As notas não guardam quem as pôs na fila "Caminhão na porta": o Devolver
     * e o Editar trocam a fila sem marcar nada nelas. Quem conta é o livro de
     * ocorrências: a primeira troca de fila diz em que fila a nota nasceu, e o
     * "marcou como recebida hoje" diz em que fila foi lançada de novo.
     *
     * @param  Collection<int, Nota>  $notas  pelo id
     * @return array<int, CarbonInterface>  nota_id => hora da chegada
     */
    private static function chegadasPeloRecebimento(Collection $notas, CarbonInterface $inicio, CarbonInterface $fim): array
    {
        if ($notas->isEmpty()) {
            return [];
        }

        $noDia = fn(?CarbonInterface $t) => $t !== null && $t->gte($inicio) && $t->lt($fim);

        $ocorrencias = Ocorrencia::query()
            ->with('user:id,role')
            ->whereIn('nota_id', $notas->keys()->all())
            ->whereIn('acao', [Ocorrencia::NOTA_EDITADA, Ocorrencia::NOTA_DEVOLVIDA, Ocorrencia::NOTA_MOVIDA, Ocorrencia::NOTA_RECEBIDA])
            ->orderBy('id')
            ->get(['id', 'nota_id', 'user_id', 'acao', 'dados', 'created_at'])
            ->groupBy('nota_id');

        $chegadas = [];

        foreach ($notas as $id => $n) {
            $dela = $ocorrencias->get($id, collect());
            $horas = [];

            // Lançada na fila "Caminhão na porta".
            if ($n->origem === 'recebimento') {
                if ($n->origem_alterada_em !== null) {
                    // Só lançar de novo troca a fila com hora marcada; vale se
                    // a troca foi do pré-lote PARA o caminhão na porta.
                    if ($n->origem_anterior === 'pre_lote' && $noDia($n->origem_alterada_em)) {
                        $horas[] = $n->origem_alterada_em;
                    }
                } elseif ($noDia($n->created_at) && self::filaEmQueNasceu($n, $dela) === 'recebimento') {
                    $horas[] = $n->created_at;
                }
            }

            // Antecipada já liberada que o recebimento lançou de novo.
            $relancada = $dela->first(fn(Ocorrencia $o) => $o->acao === Ocorrencia::NOTA_RECEBIDA
                && $noDia($o->created_at)
                && self::filaEmQueFoiRelancada($o) === 'recebimento');
            if ($relancada) {
                $horas[] = $relancada->created_at;
            }

            if ($horas !== []) {
                $chegadas[$id] = collect($horas)->sortBy(fn(CarbonInterface $t) => $t->getTimestamp())->first();
            }
        }

        return $chegadas;
    }

    /** A fila em que a nota foi lançada: o "de" da primeira troca de fila, ou a de agora. */
    private static function filaEmQueNasceu(Nota $n, Collection $ocorrencias): string
    {
        foreach ($ocorrencias as $o) {
            $de = $o->dados['campos']['origem']['de'] ?? null;
            if ($de !== null) {
                return $de;
            }
        }

        return $n->origem;
    }

    /**
     * A fila escolhida ao lançar de novo a nota já liberada. Desde 17/12/2026
     * ela fica na ocorrência; nas de antes, a fila que o formulário traz
     * marcada para a pessoa (pré-lote abre no Pré-lote; os outros, no
     * Caminhão na porta).
     */
    private static function filaEmQueFoiRelancada(Ocorrencia $o): string
    {
        return $o->dados['contexto']['fila']
            ?? ($o->user?->role === User::ROLE_PRE_LOTE ? 'pre_lote' : 'recebimento');
    }

    /** Alguma das notas tem card de Recusa aberto? (os cards carregados são só os não resolvidos) */
    private static function temRecusaAberta(array $notas): bool
    {
        foreach ($notas as $x) {
            if ($x['nota']->relationLoaded('cards') && $x['nota']->cards->contains(fn(Card $c) => $c->tipo === 'recusa' && $c->status !== Card::STATUS_RESOLVIDO)) {
                return true;
            }
        }

        return false;
    }

    private static function primeiraChegada(array $grupo): CarbonInterface
    {
        if ($grupo['manual'] ?? null) {
            return $grupo['manual']->chegou_em;
        }

        return collect($grupo['notas'])->min(fn($x) => $x['chegou_em']);
    }

    /** @param array<string, list<CaminhaoComentario>> $comentarios ver comentariosDoDia */
    private static function paraTela(array $grupo, bool $esconderNumeros = false, array $comentarios = []): array
    {
        $estado = self::estado($grupo);
        $recebimento = $grupo['recebimento'];
        $manual = $grupo['manual'] ?? null;

        // Um caminhão pode trazer vários fornecedores (juntados no "Iniciar
        // recebimento"): os nomes na ordem em que as notas chegaram, como na
        // planilha ("CRISTAL / YOGUE / ZIZO").
        $porChegada = collect($grupo['notas'])->sortBy(fn($x) => $x['chegou_em']->getTimestamp())->values();
        $fornecedores = $manual
            ? [$manual->fornecedor]
            : $porChegada->map(fn($x) => $x['nota']->fornecedor?->nome ?? '—')->unique()->values()->all();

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
        // que conta a espera da Fase 1 azul. O lançado à mão: desde a chegada.
        $prontaEm = $manual ? $chegouEm : ($liberadaEm ? ($liberadaEm->gt($chegouEm) ? $liberadaEm : $chegouEm) : null);

        $dele = $manual
            ? ($comentarios['m' . $manual->id] ?? [])
            : collect($grupo['notas'])->flatMap(fn($x) => $comentarios['n' . $x['nota']->id] ?? [])->sortBy('id')->values()->all();

        return [
            'chave'          => $grupo['chave'],
            'recebimento_id' => $recebimento?->id,
            'fornecedor'     => implode(' / ', $fornecedores),
            'chegou_em'      => $chegouEm->toIso8601String(),
            'estado'         => $estado,
            'fase'           => self::FASE[$estado],
            'notas'          => $notas,
            'lojas'          => $manual ? $manual->lojasEmOrdem() : collect($notas)->pluck('loja')->unique()->sort()->values()->all(),
            'liberada_em'    => $liberadaEm?->toIso8601String(),
            'pronta_em'      => $prontaEm?->toIso8601String(),
            'conferente'     => $recebimento?->conferente,
            'iniciado_em'    => $recebimento?->iniciado_em?->toIso8601String(),
            'iniciado_por'   => self::primeiroNome($recebimento?->iniciadoPor?->name),
            'recebido_em'    => $recebimento?->recebido_em?->toIso8601String(),
            'recebido_por'   => self::primeiroNome($recebimento?->recebidoPor?->name),
            'manual'         => $manual ? [
                'id'          => $manual->id,
                'observacao'  => $manual->observacao,
                'lancado_por' => self::primeiroNome($manual->lancadoPor?->name),
                'lancado_em'  => $manual->created_at?->toIso8601String(),
            ] : null,
            // "Recusado / recolhido" marcado na linha (só antes de começar a receber).
            'recusa'         => ($r = $grupo['recusa'] ?? null) && $recebimento === null ? [
                'motivo' => $r->motivo,
                'por'    => self::primeiroNome($r->autor),
                'em'     => $r->created_at?->toIso8601String(),
            ] : null,
            'comentarios'    => array_map(fn(CaminhaoComentario $c) => [
                'id'       => $c->id,
                'texto'    => $c->texto,
                'autor'    => $c->autor,
                'autor_id' => $c->user_id,
                'em'       => $c->created_at?->toIso8601String(),
            ], $dele),
        ];
    }

    private static function primeiroNome(?string $nome): ?string
    {
        return $nome ? explode(' ', trim($nome))[0] : null;
    }
}
