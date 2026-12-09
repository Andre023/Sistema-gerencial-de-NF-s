<?php

namespace App\Support\Campanha;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaAcordoParcela;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * O plano de pagamento de um acordo: até 60 parcelas, cada uma com valor,
 * vencimento (opcional) e forma. Veio do Hiper Compras (utils/paymentPlan.js).
 *
 * Parcela já recebida não muda nem sai; a soma não passa do valor do acordo.
 */
final class PlanoDePagamento
{
    public const MAXIMO = 60;

    /**
     * Confere o plano que a tela mandou.
     *
     * @param  Collection<int,CampanhaAcordoParcela>  $existentes
     * @return array<int,array{id:?int,valor_centavos:int,vencimento:?string,forma:string}>
     */
    public static function validar(mixed $entrada, int $totalCentavos, Collection $existentes): array
    {
        if (! is_array($entrada) || count($entrada) > self::MAXIMO) {
            self::falha('Informe no máximo ' . self::MAXIMO . ' parcelas.');
        }

        $porId = $existentes->keyBy('id');
        $usados = [];
        $soma = 0;
        $plano = [];

        foreach (array_values($entrada) as $item) {
            $centavos = self::centavosExatos($item['valor'] ?? null);
            $vencimento = (string) ($item['vencimento'] ?? '');
            $forma = (string) ($item['forma'] ?? '');
            if (! $centavos || ($vencimento !== '' && ! self::dataValida($vencimento)) || ! in_array($forma, CampanhaAcordoParcela::FORMAS, true)) {
                self::falha('Confira o valor, a data e a forma de cada parcela.');
            }

            $id = $item['id'] ?? null;
            if ($id !== null && ($id === '' || ! $porId->has((int) $id) || isset($usados[(int) $id]))) {
                self::falha('A lista de parcelas foi alterada. Atualize a página e tente novamente.');
            }
            $antiga = $id !== null ? $porId[(int) $id] : null;
            if ($antiga?->recebido_em && ($antiga->centavos() !== $centavos
                || ($antiga->vencimento?->toDateString() ?? '') !== $vencimento || $antiga->forma !== $forma)) {
                self::falha('Uma parcela recebida não pode ser alterada. Estorne o recebimento primeiro.');
            }
            if ($id !== null) {
                $usados[(int) $id] = true;
            }

            $soma += $centavos;
            $plano[] = ['id' => $id !== null ? (int) $id : null, 'valor_centavos' => $centavos, 'vencimento' => $vencimento ?: null, 'forma' => $forma];
        }

        if ($existentes->contains(fn($p) => $p->recebido_em && ! isset($usados[$p->id]))) {
            self::falha('Uma parcela recebida não pode ser excluída. Estorne o recebimento primeiro.');
        }
        if ($soma > $totalCentavos) {
            self::falha('A soma das parcelas não pode ultrapassar o valor do acordo.');
        }

        return $plano;
    }

    /** Grava o plano: atualiza as que ficaram, cria as novas, tira as que saíram. */
    public static function gravar(CampanhaAcordo $acordo, array $plano): void
    {
        $manter = array_filter(array_column($plano, 'id'));
        $acordo->parcelas()->whereNotIn('id', $manter ?: [0])->delete();

        foreach ($plano as $ordem => $p) {
            $dados = ['ordem' => $ordem, 'valor' => $p['valor_centavos'] / 100, 'vencimento' => $p['vencimento'], 'forma' => $p['forma']];
            $p['id'] ? $acordo->parcelas()->whereKey($p['id'])->update($dados) : $acordo->parcelas()->create($dados);
        }
    }

    /** Valor positivo com até duas casas, em centavos; null se não for. */
    public static function centavosExatos(mixed $valor): ?int
    {
        if (! is_numeric($valor)) {
            return null;
        }
        $numero = (float) $valor;
        $centavos = (int) round($numero * 100);

        return $numero > 0 && $numero <= 1e10 && abs($numero * 100 - $centavos) <= 1e-6 ? $centavos : null;
    }

    public static function dataValida(string $data): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $data, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function falha(string $mensagem): never
    {
        throw ValidationException::withMessages(['parcelasPagamento' => $mensagem]);
    }
}
