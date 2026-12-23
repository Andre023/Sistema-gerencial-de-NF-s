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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

    /** Por quanto tempo, no máximo, a conta dos dias anteriores fica guardada (ver montarIntervaloGuardado). */
    public const GUARDA_ANTERIORES_SEGUNDOS = 600;

    /** A conta dos dias anteriores só é guardada se a última mudança neles tem mais que isto (ver montarIntervaloGuardado). */
    public const FOLGA_SEGUNDOS = 2;

    /** Quantas ocorrências para trás a conferência dos dias anteriores olha a mais (ver impressao). */
    public const FOLGA_OCORRENCIAS = 500;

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
        $anteriores = $deAntes->lt($inicio) ? self::montarIntervaloGuardado($deAntes, $inicio) : [];
        foreach ($anteriores as $g) {
            $g['notas'] = array_values(array_filter($g['notas'], fn($x) => ! isset($deHoje[$x['nota']->id])));
            if ($g['notas'] === [] && ! ($g['manual'] ?? null)) {
                continue;
            }

            $estado = self::estado($g);
            // Recebido hoje, ou marcado hoje com o fim num dia anterior (pedido
            // de 23/12/2026: "Marcar como recebida" com dia e hora): fica na
            // lista de hoje até o fim do dia, para quem marcou ver. O
            // recebimento só muda no Receber e no Reabrir, então o updated_at
            // dele é a hora em que o fim foi marcado.
            $recebidoHoje = $estado === self::RECEBIDA
                && ($g['recebimento']?->recebido_em?->gte($inicio) || $g['recebimento']?->updated_at?->gte($inicio));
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
     * As notas que podem entrar num período [início, fim): as que o recebimento
     * lançou nele, as lançadas de novo nele e as presas aos recebimentos dele.
     * A mesma condição na conta (montarIntervalo) e na impressão (impressao).
     *
     * @param  list<int>  $ligadas  as notas presas aos recebimentos do período
     */
    private static function notasDoIntervalo(CarbonImmutable $inicio, CarbonImmutable $fim, array $ligadas): \Closure
    {
        return function ($q) use ($inicio, $fim, $ligadas) {
            $q->where(function ($q) use ($inicio, $fim) {
                $q->where('origem', 'recebimento')->where(function ($q) use ($inicio, $fim) {
                    $q->where(fn($q) => $q->where('origem_alterada_em', '>=', $inicio)->where('origem_alterada_em', '<', $fim))
                        ->orWhere(fn($q) => $q->whereNull('origem_alterada_em')->where('created_at', '>=', $inicio)->where('created_at', '<', $fim));
                });
            })
                ->orWhere(fn($q) => $q->where('recebida_em', '>=', $inicio)->where('recebida_em', '<', $fim))
                ->orWhereIn('id', $ligadas);
        };
    }

    /**
     * Os grupos dos dias anteriores da lista de hoje, guardados (pedido de
     * 23/12/2026: os avisos de desempenho eram todos da aba Caminhões).
     *
     * O que se viu no servidor em 23/12: a lista de hoje tinha 238 caminhões, e
     * 163 eram de dias anteriores ainda aguardando. Para achá-los, a conta
     * montava 348 caminhões dos 7 dias de volta (~1,1 s dos ~1,5 s da conta), e
     * refazia isso a cada mudança em QUALQUER nota, embora quase tudo que muda
     * seja de hoje.
     *
     * Agora a conta desses dias fica guardada em arquivo junto com uma
     * "impressão" deles: poucas contagens que mudam sempre que muda algo que a
     * conta lê (as notas daqueles dias, os cards, as ocorrências, os
     * recebimentos, os lançados à mão, as marcas de recusa, os fornecedores, os
     * nomes e as opções de Configurações › Caminhões). Se a impressão é a
     * mesma, vale a guardada; senão, conta de novo. Não depende de aviso de
     * mudança: o que muda por fora (importação, outra tela) também troca a
     * impressão.
     *
     * Cuidado com o segundo: as datas do banco não têm fração de segundo. Uma
     * mudança no MESMO segundo da última que a impressão viu não trocaria a
     * impressão; por isso a conta só é guardada quando a mudança mais recente
     * daqueles dias tem mais de FOLGA_SEGUNDOS.
     *
     * Conferir a impressão sem ler a tabela de notas inteira: o servidor é uma
     * máquina pequena, e ler as ~16 mil notas custava 150–300 ms com uso. A
     * conferência parte das notas que a conta guardada viu e acrescenta as que
     * podem ter ENTRADO naqueles dias depois: as presas a um recebimento deles
     * e as que ganharam ocorrência nova. Nota que entra num dia que já passou
     * sempre deixa ocorrência: as datas que a põem num dia (lançada, trocada
     * de fila, recebida) são gravadas com a hora do momento, então só a troca
     * de fila sem hora (Editar, Devolver) faz nota antiga entrar, e toda
     * mudança de nota pelo sistema grava ocorrência (NotaObserver). O que
     * mudar por fora do sistema aparece em até GUARDA_ANTERIORES_SEGUNDOS.
     */
    private static function montarIntervaloGuardado(CarbonImmutable $inicio, CarbonImmutable $fim): array
    {
        $cache = Cache::store(config('cache.default') === 'database' ? 'file' : config('cache.default'));
        $chave = 'caminhoes:anteriores:' . $inicio->toDateString() . ':' . $fim->toDateString();

        $guardada = rescue(fn() => $cache->get($chave), report: false);
        if (is_array($guardada) && isset($guardada['impressao'], $guardada['base'], $guardada['grupos'])
            && self::impressao($inicio, $fim, $guardada['base'])[0] === $guardada['impressao']) {
            $grupos = rescue(fn() => unserialize($guardada['grupos']), report: false);
            if (is_array($grupos)) {
                return $grupos;
            }
        }

        // A impressão (completa) é lida ANTES da conta: se algo mudar durante a
        // conta, a próxima conferência vê outra impressão e conta de novo.
        [$impressao, $ultimaMudanca, $base] = self::impressao($inicio, $fim);
        $grupos = self::montarIntervalo($inicio, $fim);

        if ($ultimaMudanca === null || $ultimaMudanca->diffInSeconds(CarbonImmutable::now(), false) > self::FOLGA_SEGUNDOS) {
            // Guardada já como texto: cada leitura recebe uma cópia nova dos
            // models (no cache de memória dos testes também).
            rescue(fn() => $cache->put($chave, ['impressao' => $impressao, 'base' => $base, 'grupos' => serialize($grupos)], self::GUARDA_ANTERIORES_SEGUNDOS), report: false);
        }

        return $grupos;
    }

    /**
     * A impressão do período: muda sempre que muda algo que montarIntervalo lê.
     * Devolve também a hora da mudança mais recente que ela viu e a base para
     * conferi-la depois sem ler a tabela de notas inteira: as notas que ela
     * viu e a última ocorrência que existia.
     *
     * Com $base, as notas do período são procuradas só entre as da base, as
     * presas aos recebimentos do período e as que ganharam ocorrência depois
     * (ver montarIntervaloGuardado). A ocorrência é olhada com uma folga para
     * trás (FOLGA_OCORRENCIAS): o número da ocorrência é dado quando ela é
     * gravada, mas outra gravação que começou antes pode terminar depois.
     *
     * @param  array{notas: list<int>, ocorrencia: int}|null  $base
     * @return array{0: string, 1: ?CarbonImmutable, 2: array{notas: list<int>, ocorrencia: int}}
     */
    private static function impressao(CarbonImmutable $inicio, CarbonImmutable $fim, ?array $base = null): array
    {
        // Lida antes das notas: o que ganhar ocorrência daqui em diante entra na conferência.
        $ultimaOcorrencia = (int) DB::table('ocorrencias')->max('id');

        $deAte = fn($q) => $q->whereDate('data', '>=', $inicio->toDateString())->whereDate('data', '<', $fim->toDateString());

        $recebimentos = $deAte(DB::table('chegada_recebimentos'))->orderBy('id')->get(['id', 'updated_at']);
        $ligadas = DB::table('chegada_recebimento_notas')->whereIn('recebimento_id', $recebimentos->pluck('id')->all())
            ->orderBy('id')->get(['id', 'nota_id', 'updated_at']);
        // Os excluídos também: excluir troca o updated_at.
        $manuais = $deAte(DB::table('caminhoes_manuais'))->orderBy('id')->get(['id', 'updated_at']);

        // As mesmas notas da conta (as excluídas saem pelo SoftDeletes também aqui).
        $idsLigados = $ligadas->pluck('nota_id')->map(fn($id) => (int) $id)->all();
        $consulta = Nota::query()->where(self::notasDoIntervalo($inicio, $fim, $idsLigados));
        if ($base !== null) {
            $comOcorrenciaNova = DB::table('ocorrencias')
                ->where('id', '>', max(0, (int) $base['ocorrencia'] - self::FOLGA_OCORRENCIAS))
                ->distinct()->pluck('nota_id')->map(fn($id) => (int) $id)->all();
            $consulta->whereIn('id', array_values(array_unique([...$base['notas'], ...$idsLigados, ...$comOcorrenciaNova])));
        }
        $notas = $consulta->toBase()->orderBy('id')->get(['id', 'updated_at', 'fornecedor_id']);
        $ids = $notas->pluck('id')->map(fn($id) => (int) $id)->all();

        $resumo = function ($q) {
            $r = $q->selectRaw('COUNT(*) AS n, COALESCE(SUM(id), 0) AS s, MAX(updated_at) AS u')->first();

            return [(int) $r->n, (string) $r->s, $r->u];
        };
        $nenhum = [0, '0', null];

        $cards = $ids === [] ? $nenhum : $resumo(DB::table('cards')->whereIn('nota_id', $ids));
        $ocorrencias = $ids === [] ? $nenhum : $resumo(DB::table('ocorrencias')->whereIn('nota_id', $ids)
            ->whereIn('acao', [Ocorrencia::NOTA_EDITADA, Ocorrencia::NOTA_DEVOLVIDA, Ocorrencia::NOTA_MOVIDA, Ocorrencia::NOTA_RECEBIDA]));
        // Nota presa a recebimento de outro dia sai do período.
        $presas = $ids === [] ? $nenhum : $resumo(DB::table('chegada_recebimento_notas')->whereIn('nota_id', $ids));
        $manuaisIds = $manuais->pluck('id')->all();
        $recusas = $ids === [] && $manuaisIds === [] ? $nenhum : $resumo(DB::table('caminhao_recusas')
            ->where(fn($q) => $q->whereIn('nota_id', $ids)->orWhereIn('caminhao_manual_id', $manuaisIds)));
        $fornecedores = $resumo(DB::table('fornecedores')->whereIn('id', $notas->pluck('fornecedor_id')->filter()->unique()->values()->all()));
        // Os nomes de quem liberou, cancelou, iniciou, recebeu, lançou (e o papel, nas ocorrências).
        $usuarios = $resumo(DB::table('users'));

        $partes = [
            $recebimentos->map(fn($r) => [$r->id, $r->updated_at])->all(),
            $ligadas->map(fn($l) => [$l->id, $l->nota_id, $l->updated_at])->all(),
            $manuais->map(fn($m) => [$m->id, $m->updated_at])->all(),
            $notas->map(fn($n) => [(int) $n->id, $n->updated_at])->all(),
            $cards, $ocorrencias, $presas, $recusas, $fornecedores, $usuarios,
            TagsDosCaminhoes::fora(),
            FornecedoresForaDosCaminhoes::idsFora(),
            OpcoesDosCaminhoes::comecaEm()?->toIso8601String(),
        ];

        $datas = collect([
            ...$recebimentos->pluck('updated_at'), ...$ligadas->pluck('updated_at'), ...$manuais->pluck('updated_at'),
            ...$notas->pluck('updated_at'), $cards[2], $ocorrencias[2], $presas[2], $recusas[2], $fornecedores[2], $usuarios[2],
        ])->filter()->max();

        return [sha1(json_encode($partes)), $datas ? CarbonImmutable::parse($datas) : null, ['notas' => $ids, 'ocorrencia' => $ultimaOcorrencia]];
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
            ->where(self::notasDoIntervalo($inicio, $fim, $ligacoesDoDia->keys()->all()))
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

    /**
     * A situação do caminhão de um recebimento, a mesma que estado() dá ao
     * grupo dele em montar() do dia do recebimento, sem montar o dia inteiro.
     * CANCELADA quando ele não aparece na lista do dia (de antes do "começar
     * do zero", ou sem nenhuma nota que ainda exista).
     *
     * Pedido de 23/12/2026: Receber, Desfazer e Reabrir montavam o dia inteiro
     * (com os 7 dias de volta) dentro da transação que trava o recebimento, e
     * depois de novo para a resposta: 8,8 s em média no "Receber" naquele dia.
     *
     * Por que basta olhar o próprio recebimento: num caminhão que começou a ser
     * recebido, estado() só lê o recebimento, o lançado à mão ligado a ele e se
     * as notas presas a ele estão canceladas ou liberadas (cards e a marca
     * "Recusado / recolhido" só contam antes de começar). Cada nota fica presa
     * a um recebimento só (nota_id único), então as notas dele são as presas a
     * ele que ainda existem.
     */
    public static function estadoDoRecebimento(ChegadaRecebimento $recebimento): string
    {
        $desde = OpcoesDosCaminhoes::comecaEm();
        if ($desde && $recebimento->iniciado_em->lt($desde)) {
            return self::CANCELADA;
        }

        $dia = CarbonImmutable::parse($recebimento->data->toDateString())->startOfDay();
        $manual = CaminhaoManual::where('recebimento_id', $recebimento->id)
            ->whereDate('data', '>=', $dia->toDateString())
            ->whereDate('data', '<', $dia->addDay()->toDateString())
            ->whereNull('excluido_em')
            ->first();

        $notas = $manual ? [] : Nota::query()
            ->whereIn('id', ChegadaRecebimentoNota::where('recebimento_id', $recebimento->id)->pluck('nota_id')->all())
            ->get()
            ->map(fn(Nota $n) => ['nota' => $n, 'chegou_em' => $n->created_at])
            ->all();

        if (! $manual && $notas === []) {
            return self::CANCELADA;
        }

        return self::estado(['chave' => 'r' . $recebimento->id, 'recebimento' => $recebimento, 'manual' => $manual, 'notas' => $notas, 'recusa' => null]);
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
