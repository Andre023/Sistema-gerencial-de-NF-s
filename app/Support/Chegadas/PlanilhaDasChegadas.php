<?php

namespace App\Support\Chegadas;

use App\Models\TipoCard;
use App\Services\PlanilhaComEstilo;
use Carbon\CarbonImmutable;

/**
 * O "Baixar Excel" da tela de Chegadas: a planilha do dia como a doca
 * conhecia, só que montada pelo sistema.
 *
 * Uma aba, com a Fase 1 em cima e a Fase 2 embaixo, cada linha pintada com a
 * cor da situação (as mesmas da tela) e a legenda no fim. Respeita as lojas
 * marcadas na tela.
 */
final class PlanilhaDasChegadas
{
    // COMENTÁRIOS (17/12/2026): o texto livre da planilha de papel ("TEM TROCA"...).
    private const COLUNAS = ['DATA', 'HORA CHEGADA', 'FORNECEDOR', 'NOTAS', 'LOJAS', 'SITUAÇÃO', 'DETALHE', 'QUEM RECEBE', 'INÍCIO', 'FIM', 'TEMPO', 'COMENTÁRIOS'];

    private const LARGURAS = [11, 9, 32, 26, 12, 24, 40, 16, 8, 8, 30, 50];

    private const INDICE_NOTAS = 3;

    /** As cores da tela (tema claro), para o Excel sair igual. */
    public const FUNDO = [
        ChegadasDoDia::PENDENTE   => '#FFF4BF',
        ChegadasDoDia::CANCELADA  => '#FFDCD9',
        ChegadasDoDia::AGUARDANDO => '#DBEEFF',
        ChegadasDoDia::INICIADO   => '#FFF5EF',
        ChegadasDoDia::RECEBIDA   => '#D8F5DE',
    ];

    /** @param list<int> $lojas vazio = todas */
    public static function bytes(string $data, array $lojas = []): string
    {
        $dia = CarbonImmutable::parse($data);
        $caminhoes = array_values(array_filter(
            ChegadasDoDia::caminhoes($data),
            fn(array $c) => $lojas === [] || array_intersect($c['lojas'], $lojas) !== [],
        ));

        $nomesDosCards = collect(TipoCard::paraTelaTodos())->mapWithKeys(fn($t) => [$t['slug'] ?? $t['tipo'] ?? '' => $t['nome'] ?? ''])->all();

        // Sem o número das notas (Configurações › Caminhões), a coluna NOTAS sai.
        $semNotas = OpcoesDosCaminhoes::esconderNumeros();
        $colunas = $semNotas ? self::semNotas(self::COLUNAS) : self::COLUNAS;
        $larguras = $semNotas ? self::semNotas(self::LARGURAS) : self::LARGURAS;
        $ultima = count($colunas) - 1;
        $ate = self::letra($ultima);

        $linhas = [];
        $mesclas = [];

        $titulo = 'Chegadas do dia ' . $dia->format('d/m/Y') . ' · '
            . ($lojas === [] ? 'todas as lojas' : 'lojas ' . implode(', ', array_map(fn($l) => str_pad((string) $l, 2, '0', STR_PAD_LEFT), $lojas)))
            . ' · baixada às ' . now()->format('H:i');
        $linhas[] = [['v' => $titulo, 'b' => true]];
        $mesclas[] = 'A1:' . $ate . '1';
        $linhas[] = [];

        foreach ([1 => 'FASE 1 · NOTA (atualiza sozinha pela tela de Notas)', 2 => 'FASE 2 · RECEBIMENTO (marcado na doca)'] as $fase => $rotulo) {
            $linhas[] = [['v' => $rotulo, 'b' => true, 'cor' => '#FFFFFF', 'bg' => '#1F2328']];
            $mesclas[] = 'A' . count($linhas) . ':' . $ate . count($linhas);
            $linhas[] = array_map(fn($c) => ['v' => $c, 'b' => true, 'bg' => '#F6F8FA'], $colunas);

            $daFase = array_values(array_filter($caminhoes, fn($c) => $c['fase'] === $fase));

            if ($fase === 2) {
                // Em recebimento primeiro; depois os recebidos, do mais recente.
                usort($daFase, fn($a, $b) => [$a['estado'] === ChegadasDoDia::INICIADO ? 0 : 1, $a['estado'] === ChegadasDoDia::INICIADO ? $a['iniciado_em'] : '~' . $b['recebido_em']]
                    <=> [$b['estado'] === ChegadasDoDia::INICIADO ? 0 : 1, $b['estado'] === ChegadasDoDia::INICIADO ? $b['iniciado_em'] : '~' . $a['recebido_em']]);
            }

            if ($daFase === []) {
                $linhas[] = [['v' => 'Nenhuma linha nesta fase.', 'i' => true]];
            }

            foreach ($daFase as $c) {
                $fundo = self::FUNDO[$c['estado']];
                $linha = self::linha($c, $dia, $nomesDosCards);
                $linhas[] = array_map(fn($v) => ['v' => $v, 'bg' => $fundo], $semNotas ? self::semNotas($linha) : $linha);
            }

            $linhas[] = [];
        }

        $linhas[] = [['v' => 'LEGENDA', 'b' => true]];
        foreach (ChegadasDoDia::ROTULO as $estado => $rotulo) {
            $linhas[] = [['v' => '', 'bg' => self::FUNDO[$estado]], 'Fase ' . ChegadasDoDia::FASE[$estado] . ' · ' . $rotulo];
        }

        return (new PlanilhaComEstilo())
            ->aba('Chegadas ' . $dia->format('d-m'), $larguras, $linhas, $mesclas, 0)
            ->bytes();
    }

    /** @return list<string> */
    private static function linha(array $c, CarbonImmutable $dia, array $nomesDosCards): array
    {
        $hora = fn(?string $iso) => $iso ? CarbonImmutable::parse($iso)->timezone(config('app.timezone'))->format('H:i') : '';
        $minutos = fn(?string $de, ?string $ate) => ($de && $ate) ? self::duracao(CarbonImmutable::parse($de)->diffInMinutes(CarbonImmutable::parse($ate), true)) : '';

        // Com "não mostrar o número das notas" (Configurações › Caminhões), o
        // número vem vazio: a planilha diz só quantas notas.
        $manual = $c['manual'] ?? null;
        $canceladas = count(array_filter($c['notas'], fn($n) => $n['cancelada_em']));
        $notas = $manual ? 'lançado à mão' : ($c['notas'] && $c['notas'][0]['numero'] === null
            ? count($c['notas']) . (count($c['notas']) === 1 ? ' nota' : ' notas') . ($canceladas ? " ({$canceladas} cancelada" . ($canceladas === 1 ? ')' : 's)') : '')
            : implode(', ', array_map(fn($n) => $n['numero'] . ($n['cancelada_em'] ? ' (cancelada)' : ''), $c['notas'])));
        $lojas = implode(', ', array_map(fn($l) => str_pad((string) $l, 2, '0', STR_PAD_LEFT), $c['lojas']));

        $detalhe = '';
        $tempo = '';

        switch ($c['estado']) {
            case ChegadasDoDia::PENDENTE:
                $cards = collect($c['notas'])->filter(fn($n) => ! $n['liberada_em'] && ! $n['cancelada_em'])
                    ->flatMap(fn($n) => array_map(fn($k) => $nomesDosCards[$k['tipo']] ?? $k['tipo'], $n['cards']))
                    ->unique()->values()->all();
                $detalhe = $cards ? 'divergência: ' . implode(', ', $cards) : 'aguardando análise do pré-lote';
                $tempo = 'na porta desde ' . $hora($c['chegou_em']);
                break;
            case ChegadasDoDia::CANCELADA:
                if ($c['recusa'] ?? null) { // "Recusado / recolhido" marcado na aba Caminhões
                    $detalhe = 'recusado / recolhido: ' . $c['recusa']['motivo'] . ($c['recusa']['por'] ? ' · por ' . $c['recusa']['por'] : '');
                    $tempo = 'marcado às ' . $hora($c['recusa']['em']);
                    break;
                }
                $n = collect($c['notas'])->first(fn($x) => $x['cancelada_em']);
                if (! $n) { // card de Recusa aberto (a nota não foi cancelada)
                    $recusas = collect($c['notas'])->flatMap(fn($x) => $x['cards'])->where('tipo', 'recusa')->pluck('detalhe')->filter()->values()->all();
                    $detalhe = 'recusa' . ($recusas ? ': ' . implode(' · ', $recusas) : ' aberta na tela de Notas');
                    $tempo = 'na porta desde ' . $hora($c['chegou_em']);
                    break;
                }
                $detalhe = trim(($n['motivo'] ?: 'cancelada') . ($n['cancelada_por'] ? ' · por ' . $n['cancelada_por'] : ''));
                $tempo = 'cancelada às ' . $hora($n['cancelada_em']);
                break;
            case ChegadasDoDia::AGUARDANDO:
                if ($manual) {
                    $detalhe = 'lançado à mão' . ($manual['lancado_por'] ? ' por ' . $manual['lancado_por'] : '')
                        . ($manual['observacao'] ? ' · ' . $manual['observacao'] : '');
                    $tempo = 'esperando a doca desde ' . $hora($c['pronta_em']);
                    break;
                }
                $por = collect($c['notas'])->pluck('liberada_por')->filter()->first();
                $liberada = CarbonImmutable::parse($c['liberada_em'])->timezone(config('app.timezone'));
                $detalhe = ($liberada->isSameDay($dia) ? 'liberada às ' . $liberada->format('H:i')
                        : ($liberada->isSameDay($dia->subDay()) ? 'liberada ontem às ' . $liberada->format('H:i') : 'liberada no pré-lote em ' . $liberada->format('d/m')))
                    . ($por ? ' por ' . $por : '');
                $tempo = 'esperando a doca desde ' . $hora($c['pronta_em']);
                break;
            case ChegadasDoDia::INICIADO:
                $tempo = 'recebendo desde ' . $hora($c['iniciado_em']);
                break;
            case ChegadasDoDia::RECEBIDA:
                $tempo = 'esperou ' . $minutos($c['pronta_em'], $c['iniciado_em']) . ' · recebimento ' . $minutos($c['iniciado_em'], $c['recebido_em']);
                break;
        }

        return [
            // A data em que o caminhão chegou (o que passou de outro dia mostra o dia dele).
            CarbonImmutable::parse($c['chegou_em'])->timezone(config('app.timezone'))->format('d/m/Y'),
            $hora($c['chegou_em']),
            $c['fornecedor'],
            $notas,
            $lojas,
            ChegadasDoDia::ROTULO[$c['estado']],
            $detalhe,
            $c['fase'] === 2 ? ($c['conferente'] ?: ($c['iniciado_por'] ?? '')) : '',
            $c['fase'] === 2 ? $hora($c['iniciado_em']) : '',
            $c['fase'] === 2 ? $hora($c['recebido_em']) : '',
            $tempo,
            implode(' | ', array_map(
                fn($k) => trim($hora($k['em']) . ' ' . ($k['autor'] ? explode(' ', trim($k['autor']))[0] . ': ' : '') . $k['texto']),
                $c['comentarios'] ?? [],
            )),
        ];
    }

    /** Tira a coluna NOTAS (a 4ª) de uma lista de colunas, larguras ou valores. */
    private static function semNotas(array $lista): array
    {
        return array_values(array_filter($lista, fn($i) => $i !== self::INDICE_NOTAS, ARRAY_FILTER_USE_KEY));
    }

    private static function duracao(float|int $minutos): string
    {
        $m = (int) round($minutos);

        if ($m < 60) {
            return $m . ' min';
        }

        return intdiv($m, 60) . 'h' . ($m % 60 ? str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) : '');
    }

    private static function letra(int $indice): string
    {
        return chr(ord('A') + $indice);
    }
}
