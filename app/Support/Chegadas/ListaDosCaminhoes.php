<?php

namespace App\Support\Chegadas;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A lista de caminhões do dia, calculada UMA vez e dividida entre as telas
 * abertas (pedido de 17/12/2026: "o sistema está engasgando um pouco").
 *
 * O que acontecia: cada mudança numa nota (NotaAtualizada) ou num caminhão
 * (ChegadasAtualizadas) faz TODAS as telas de Caminhões abertas pedirem a
 * lista de novo, quase no mesmo segundo. Cada uma refazia a conta inteira
 * (~1 s; com o "passa para o dia seguinte", olhando 7 dias), e juntas ocupavam
 * os 6 processos do PHP do servidor (2 processadores): o resto do sistema
 * esperava na fila. Em 17/12, das 15h às 16h, o /chegadas/dados levou 3,5 s em
 * média (era 0,3 s de manhã) e as outras telas ficaram lentas junto.
 *
 * Agora:
 *   • toda mudança troca a "versão" (ver mudou(), ligado aos dois eventos no
 *     AppServiceProvider);
 *   • a primeira tela que pede depois da mudança faz a conta; as que chegam
 *     junto ESPERAM por ela (trava) e levam a mesma lista pronta;
 *   • a lista guardada vale enquanto a versão for a mesma, por no máximo
 *     VALIDADE segundos (o que muda sem aviso aparece no máximo com esse atraso;
 *     a tela também se atualiza sozinha a cada 2 minutos).
 *
 * As respostas das ações (iniciar, receber, comentar…) também usam esta lista
 * (desde 23/12/2026): a ação troca a versão e pede a lista, e as telas que o
 * aviso acorda esperam a mesma conta. Quem agiu vê o resultado já, porque a
 * versão mudou depois de gravar. As respostas de recusa (409) contam na hora
 * (ChegadasDoDia::caminhoes).
 *
 * Guardada em ARQUIVO (storage/framework/cache), não no banco: o cache do banco
 * já deu travamento (deadlock) com acessos juntos, e aqui eles são o caso comum.
 * Nos testes vale o cache dos testes (memória).
 */
final class ListaDosCaminhoes
{
    /** Segundos que a lista guardada vale, no máximo. */
    public const VALIDADE = 20;

    private const VERSAO = 'caminhoes:versao';

    /** A lista do dia: a guardada, se ainda vale; senão uma conta só para todas as telas. */
    public static function do(string $data): array
    {
        $cache = self::cache();
        $chave = 'caminhoes:lista:' . $data;

        if (($pronta = self::valendo($cache, $chave)) !== null) {
            return $pronta;
        }

        try {
            return $cache->lock('caminhoes:calculando:' . $data, 30)->block(15, function () use ($cache, $chave, $data) {
                // Quem esperava a trava acha a conta de quem chegou antes.
                if (($pronta = self::valendo($cache, $chave)) !== null) {
                    return $pronta;
                }

                // A versão lida ANTES da conta: se algo mudar durante a conta,
                // a próxima tela vê a versão nova e conta de novo.
                $versao = self::versao($cache);
                $lista = ChegadasDoDia::caminhoes($data);
                $cache->put($chave, ['versao' => $versao, 'lista' => $lista], self::VALIDADE);

                return $lista;
            });
        } catch (LockTimeoutException) {
            return ChegadasDoDia::caminhoes($data); // a trava demorou demais: conta sozinha
        }
    }

    /** Algo mudou nas notas ou nos caminhões: a lista guardada deixa de valer. */
    public static function mudou(): void
    {
        rescue(fn() => self::cache()->forever(self::VERSAO, (string) Str::uuid()), report: false);
    }

    private static function valendo(Repository $cache, string $chave): ?array
    {
        $guardada = $cache->get($chave);

        return is_array($guardada) && ($guardada['versao'] ?? null) === self::versao($cache) ? $guardada['lista'] : null;
    }

    private static function versao(Repository $cache): string
    {
        return (string) $cache->get(self::VERSAO, '0');
    }

    private static function cache(): Repository
    {
        $padrao = config('cache.default');

        return Cache::store($padrao === 'database' ? 'file' : $padrao);
    }
}
