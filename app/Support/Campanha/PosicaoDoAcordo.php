<?php

namespace App\Support\Campanha;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaAcordoParcela;
use App\Models\CampanhaPagamento;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Onde está cada acordo: quanto foi abatido em notas, quanto entrou fora da
 * nota, quanto falta e quanto passou. Veio do Hiper Compras
 * (receivableController.list, installmentAllocation, dueAlerts).
 *
 * Tudo em centavos, para a soma de muitos pagamentos não escorregar.
 */
final class PosicaoDoAcordo
{
    public const DIAS_DO_AVISO = 7;

    public static function centavos(mixed $valor): int
    {
        return (int) round(((float) $valor) * 100);
    }

    /** Quanto as notas ligadas já abateram. */
    public static function abatidoEmNotas(int $acordoId): int
    {
        return self::centavos(DB::table('campanha_notas')->where('acordo_id', $acordoId)->sum('valor_abatido'));
    }

    /** Parcelas marcadas como recebidas + pagamentos fora da nota não estornados. */
    public static function recebido(CampanhaAcordo $a): int
    {
        return self::parcelasRecebidas($a) + self::pagamentosAtivos($a);
    }

    public static function parcelasRecebidas(CampanhaAcordo $a): int
    {
        return $a->parcelas->filter(fn(CampanhaAcordoParcela $p) => $p->recebido_em)->sum(fn($p) => $p->centavos());
    }

    public static function pagamentosAtivos(CampanhaAcordo $a): int
    {
        return $a->pagamentos->filter(fn(CampanhaPagamento $p) => ! $p->estornado_em)->sum(fn($p) => $p->centavos());
    }

    public static function saldo(CampanhaAcordo $a, ?int $abatido = null): int
    {
        return max(0, $a->centavos() - ($abatido ?? self::abatidoEmNotas($a->id)) - self::recebido($a));
    }

    /**
     * Quanto dos pagamentos fora da nota caiu em cada parcela (centavos, na
     * ordem das parcelas). Pagamento ligado a uma parcela começa nela e o que
     * sobra quita as seguintes; sem parcela, começa na primeira.
     *
     * @return array<int,int> índice da parcela => centavos
     */
    public static function alocacao(CampanhaAcordo $a): array
    {
        $parcelas = $a->parcelas->values();
        $valores = array_fill(0, $parcelas->count(), 0);

        foreach ($a->pagamentos as $pg) {
            if ($pg->estornado_em) {
                continue;
            }
            $inicio = $pg->parcela_id ? $parcelas->search(fn($p) => $p->id === $pg->parcela_id) : 0;
            if ($inicio === false) {
                continue;
            }
            $resta = $pg->centavos();
            for ($i = $inicio; $i < $parcelas->count() && $resta > 0; $i++) {
                if ($parcelas[$i]->recebido_em) {
                    continue;
                }
                $usa = min(max(0, $parcelas[$i]->centavos() - $valores[$i]), $resta);
                $valores[$i] += $usa;
                $resta -= $usa;
            }
        }

        return $valores;
    }

    /**
     * A lista que a tela recebe (o mesmo desenho do Hiper Compras).
     *
     * @param  Collection<int,CampanhaAcordo>  $acordos  com parcelas e pagamentos carregados
     */
    public static function lista(Collection $acordos): array
    {
        $notas = DB::table('campanha_notas')->whereIn('acordo_id', $acordos->pluck('id'))
            ->get(['acordo_id', 'data_compra', 'valor_abatido'])->groupBy('acordo_id');

        return $acordos->map(fn(CampanhaAcordo $a) => self::paraTela($a, $notas[$a->id] ?? collect()))->values()->all();
    }

    public static function paraTela(CampanhaAcordo $a, Collection $notas): array
    {
        $abatido = $notas->sum(fn($n) => self::centavos($n->valor_abatido));
        $parcelas = self::parcelasRecebidas($a);
        $fora = self::pagamentosAtivos($a);
        $total = $a->centavos();

        return [
            'id'                      => $a->id,
            'fornecedor'              => $a->fornecedor,
            'cnpjFornecedor'          => $a->cnpj,
            'fornecedorId'            => $a->fornecedor_id,
            'descricaoAcordo'         => $a->descricao,
            'observacoes'             => (string) $a->observacoes,
            'compradorId'             => $a->comprador_id,
            'compradorNome'           => $a->comprador_nome,
            'lancadoPorId'            => $a->lancado_por_id,
            'lancadoPorNome'          => $a->lancado_por_nome,
            'valorInicial'            => $total / 100,
            'faturamento'             => $a->faturamento,
            'vencimentoNota'          => $a->vencimento?->toDateString() ?? '',
            'ativo'                   => $a->ativo,
            'excluido'                => $a->excluido_em !== null,
            'createdAt'               => $a->created_at?->toIso8601String(),
            'origem'                  => $a->atendimento_id ? 'atendidos' : ($a->importado_de ? 'hiper' : null),
            'parcelasPagamento'       => $a->parcelas->map(fn(CampanhaAcordoParcela $p) => [
                'id' => $p->id, 'valorCentavos' => $p->centavos(), 'vencimento' => $p->vencimento?->toDateString() ?? '',
                'forma' => $p->forma, 'recebidoEm' => $p->recebido_em?->toIso8601String(),
            ])->values()->all(),
            'pagamentosExternos'      => $a->pagamentos->map(fn(CampanhaPagamento $p) => [
                'id' => $p->uuid, 'valorCentavos' => $p->centavos(), 'dataPagamento' => $p->data?->toDateString(),
                'parcelaId' => $p->parcela_id, 'forma' => $p->forma, 'numeroNota' => $p->numero_nota,
                'observacao' => $p->observacao, 'loteId' => $p->lote, 'registradoEm' => $p->created_at?->toIso8601String(),
                'registradoPorId' => $p->registrado_por_id, 'registradoPorNome' => $p->registrado_por_nome,
                'estornadoEm' => $p->estornado_em?->toIso8601String(), 'estornadoPorNome' => $p->estornado_por_nome,
            ])->values()->all(),
            'valorAbatido'            => $abatido / 100,
            'valorRecebido'           => ($parcelas + $fora) / 100,
            'valorParcelasRecebido'   => $parcelas / 100,
            'valorPagamentosExternos' => $fora / 100,
            'saldo'                   => max(0, $total - $abatido - $parcelas - $fora) / 100,
            'excedente'               => max(0, $abatido + $parcelas + $fora - $total) / 100,
            'notas'                   => $notas->count(),
            'abatimentos'             => $notas->map(fn($n) => ['data' => substr((string) $n->data_compra, 0, 10), 'valor' => (float) $n->valor_abatido])
                ->sortBy('data')->values()->all(),
        ];
    }

    /**
     * Pagamentos que vencem nos próximos 7 dias (ou já venceram) nos acordos
     * do comprador. Veio do Hiper Compras (utils/dueAlerts.js).
     *
     * @param  Collection<int,CampanhaAcordo>  $acordos
     */
    public static function avisos(Collection $acordos, ?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $limite = $hoje->addDays(self::DIAS_DO_AVISO)->toDateString();
        $abatidos = DB::table('campanha_notas')->whereIn('acordo_id', $acordos->pluck('id'))
            ->groupBy('acordo_id')->selectRaw('acordo_id, SUM(valor_abatido) as total')->pluck('total', 'acordo_id');
        $avisos = [];

        foreach ($acordos as $a) {
            $saldo = self::saldo($a, self::centavos($abatidos[$a->id] ?? 0));
            if (! $saldo) {
                continue;
            }
            $add = function (?string $data, int $valor, string $tipo, ?int $parcelaId) use ($a, $hoje, $limite, $saldo, &$avisos) {
                if (! $data || $data > $limite) {
                    return;
                }
                $avisos[] = [
                    'id' => "{$a->id}:" . ($parcelaId ?? 'integral'), 'acordoId' => $a->id, 'fornecedor' => $a->fornecedor,
                    'tipo' => $tipo, 'vencimento' => $data,
                    'diasRestantes' => (int) $hoje->diffInDays(CarbonImmutable::parse($data), false),
                    'valor' => min($valor, $saldo) / 100,
                ];
            };

            if ($a->parcelas->isNotEmpty()) {
                $alocado = self::alocacao($a);
                foreach ($a->parcelas->values() as $i => $p) {
                    if (! $p->recebido_em && $p->centavos() > $alocado[$i]) {
                        $add($p->vencimento?->toDateString(), $p->centavos() - $alocado[$i], 'parcela', $p->id);
                    }
                }
            } else {
                $add($a->vencimento?->toDateString(), $saldo, 'integral', null);
            }
        }

        usort($avisos, fn($x, $y) => [$x['vencimento'], $x['fornecedor']] <=> [$y['vencimento'], $y['fornecedor']]);

        return array_slice($avisos, 0, 100);
    }
}
