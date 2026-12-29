<?php

namespace App\Support\Chegadas;

use App\Models\CaminhaoHistorico;
use App\Models\CaminhaoManual;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Nota;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Caminhões › Histórico (pedido de 23/12/2026, só o administrador vê): cada
 * ação feita na aba Caminhões, com quem fez e quando.
 *
 * Cada linha guarda o caminhão como estava na hora (fornecedor, lojas e
 * notas): o recebimento desfeito é apagado da tabela dele, e a linha do
 * histórico continua contando que ele existiu.
 *
 * Gravar o histórico nunca impede a ação: se a gravação falhar, a ação vale
 * do mesmo jeito e o erro vai para o log.
 *
 * O que aconteceu antes do histórico existir é montado uma vez pelo comando
 * caminhoes:historico-de-antes, com o que já estava gravado (início, fim,
 * lançado à mão, recusado, comentários). "Desfez o início" e "Reabriu" de
 * antes não deixaram marca e não aparecem.
 */
final class HistoricoDosCaminhoes
{
    public const INICIADO           = 'iniciado';
    public const RECEBIDO           = 'recebido';
    public const INICIO_DESFEITO    = 'inicio_desfeito';
    public const REABERTO           = 'reaberto';
    public const LANCADO            = 'lancado';
    public const EXCLUIDO           = 'excluido';
    public const RECUSADO           = 'recusado';
    public const RECUSA_DESFEITA    = 'recusa_desfeita';
    public const COMENTOU           = 'comentou';
    public const COMENTARIO_APAGADO = 'comentario_apagado';
    public const COMECOU_DO_ZERO    = 'comecou_do_zero';
    public const MOSTROU_TUDO       = 'mostrou_tudo';

    public const ROTULO = [
        self::INICIADO           => 'Iniciou o recebimento',
        self::RECEBIDO           => 'Marcou como recebido',
        self::INICIO_DESFEITO    => 'Desfez o início',
        self::REABERTO           => 'Reabriu o recebimento',
        self::LANCADO            => 'Lançou caminhão à mão',
        self::EXCLUIDO           => 'Excluiu caminhão lançado à mão',
        self::RECUSADO           => 'Marcou recusado / recolhido',
        self::RECUSA_DESFEITA    => 'Desfez o recusado / recolhido',
        self::COMENTOU           => 'Comentou',
        self::COMENTARIO_APAGADO => 'Apagou um comentário',
        self::COMECOU_DO_ZERO    => 'Começar do zero',
        self::MOSTROU_TUDO       => 'Mostrar tudo de novo',
    ];

    /**
     * Grava uma ação.
     *
     * @param array{fornecedor?: ?string, lojas?: list<int>, notas?: list<int>} $caminhao
     */
    public static function registrar(string $acao, string $data, array $caminhao, ?string $ref, ?string $detalhe, ?User $quem): void
    {
        rescue(fn() => CaminhaoHistorico::create([
            'acao'       => $acao,
            'data'       => $data,
            'ref'        => $ref,
            'fornecedor' => isset($caminhao['fornecedor']) ? mb_substr($caminhao['fornecedor'], 0, 255) : null,
            'lojas'      => $caminhao['lojas'] ?? null,
            'notas'      => $caminhao['notas'] ?? null,
            'detalhe'    => $detalhe,
            'user_id'    => $quem?->id,
            'autor'      => $quem ? mb_substr(trim((string) $quem->name), 0, 100) : null,
        ]), report: true);
    }

    /** O caminhão de um recebimento: o lançado à mão ligado a ele, ou as notas presas a ele. */
    public static function doRecebimento(ChegadaRecebimento $r): array
    {
        $manual = CaminhaoManual::where('recebimento_id', $r->id)->first();
        if ($manual) {
            return self::doManual($manual);
        }

        return self::deNotas(ChegadaRecebimentoNota::where('recebimento_id', $r->id)
            ->orderBy('chegou_em')->orderBy('id')->pluck('nota_id')->all());
    }

    /** O caminhão de um grupo da lista do dia (ChegadasDoDia::montar). */
    public static function doGrupo(array $g): array
    {
        if ($g['manual'] ?? null) {
            return self::doManual($g['manual']);
        }

        $porChegada = collect($g['notas'])->sortBy(fn($x) => $x['chegou_em']->getTimestamp())->values();

        return [
            'fornecedor' => $porChegada->map(fn($x) => $x['nota']->fornecedor?->nome ?? '—')->unique()->implode(' / ') ?: null,
            'lojas'      => $porChegada->map(fn($x) => (int) $x['nota']->loja)->unique()->sort()->values()->all(),
            'notas'      => $porChegada->map(fn($x) => $x['nota']->id)->all(),
        ];
    }

    public static function doManual(CaminhaoManual $m): array
    {
        return ['fornecedor' => $m->fornecedor, 'lojas' => $m->lojasEmOrdem(), 'notas' => []];
    }

    /** @param list<int> $ids na ordem em que chegaram */
    public static function deNotas(array $ids): array
    {
        if ($ids === []) {
            return ['fornecedor' => null, 'lojas' => [], 'notas' => []];
        }

        $notas = Nota::withTrashed()->with('fornecedor:id,nome')->whereIn('id', $ids)
            ->get(['id', 'fornecedor_id', 'loja'])->keyBy('id');
        $emOrdem = collect($ids)->map(fn($id) => $notas[$id] ?? null)->filter()->values();

        return [
            'fornecedor' => $emOrdem->map(fn(Nota $n) => $n->fornecedor?->nome ?? '—')->unique()->implode(' / ') ?: null,
            'lojas'      => $emOrdem->map(fn(Nota $n) => (int) $n->loja)->unique()->sort()->values()->all(),
            'notas'      => array_values(array_map('intval', $ids)),
        ];
    }

    public static function quando(CarbonInterface $t): string
    {
        $t = $t->copy()->timezone(config('app.timezone'));

        return $t->format('d/m') . ' às ' . $t->format('H:i');
    }
}
