import { differenceInCalendarDays, format, parseISO } from 'date-fns';
import { FiltrosAtivos, Nivel, Nota, TipoCard } from '@/types';

/*
 * Onde uma nota mora na tela de Notas — decidido NO NAVEGADOR.
 *
 * ── Por que isto existe ────────────────────────────────────────────────────
 * A tela só sabia aplicar a linha alterada na visão "hoje, sem filtro". Com
 * qualquer filtro (loja, tipo, reconferir, nível) ou em outro dia, cada evento
 * de QUALQUER pessoa fazia o navegador pedir a fila inteira de novo. E quase
 * todo mundo trabalha com filtro: em 17/11/2026 foram 3.348 recargas da fila,
 * 45 delas sem filtro. A cada clique de alguém, 6 a 7 telas pediam 77–270 KB ao
 * mesmo tempo e o PHP-FPM batia no teto de processos (371 vezes naquele dia).
 *
 * Tudo o que o servidor usa para decidir a lista está na própria nota que o
 * evento já traz: loja, datas, status e cards. Só a BUSCA por texto não dá para
 * repetir aqui (ela consulta nomes de filiais no banco) — com busca ativa a
 * tela continua recarregando.
 *
 * Estas funções espelham o NotaController::index. Mudou a regra lá, muda aqui.
 */

export type ListaDaNota = 'recebimento' | 'preLote' | 'liberadas' | 'canceladas';

interface Sla { atencao: number; alerta: number; critico: number }

/** O dia (no fuso de quem olha) de um carimbo que vem do servidor em UTC. */
export const diaLocal = (iso?: string | null): string =>
    iso ? format(parseISO(iso), 'yyyy-MM-dd') : '';

/**
 * Em qual lista a nota aparece para esta data e estas lojas — ou em nenhuma.
 *
 *  · fila (recebimento / pré-lote): ainda aberta e lançada até a data;
 *  · liberadas: liberada NA data, ou já liberada e trazida pelo caminhão nela;
 *  · canceladas: cancelada NA data.
 */
export function listaDaNota(nota: Nota, dataFiltro: string, lojas: number[] = []): ListaDaNota | null {
    if (lojas.length && !lojas.includes(nota.loja)) return null;

    if (nota.status === 'cancelada') {
        return diaLocal(nota.cancelada_em) === dataFiltro ? 'canceladas' : null;
    }

    if (nota.status === 'liberada') {
        return diaLocal(nota.liberada_em) === dataFiltro || diaLocal(nota.recebida_em) === dataFiltro
            ? 'liberadas'
            : null;
    }

    if (diaLocal(nota.created_at) > dataFiltro) return null;

    return nota.origem === 'recebimento' ? 'recebimento' : 'preLote';
}

/**
 * Idade da nota relativa à data consultada (TemIdade, no servidor).
 *
 * O evento de tempo real traz a idade de HOJE. Numa tela aberta em outro dia a
 * linha precisa da idade daquele dia — senão a cor e o chip de prazo mudariam
 * sozinhos a cada evento.
 */
export function idadeNaData(nota: Nota, dataFiltro: string, sla: Sla): Pick<Nota, 'dias_aberta' | 'nivel' | 'atrasada'> {
    // A nota que trocou de fila reinicia o relógio na troca (Nota::inicioContagem).
    const inicio = diaLocal(nota.origem_alterada_em ?? nota.created_at);
    const dias = Math.max(0, differenceInCalendarDays(parseISO(dataFiltro), parseISO(inicio)));

    const nivel: Nivel = dias >= sla.critico ? 'critico'
        : dias >= sla.alerta ? 'alerta'
        : dias >= sla.atencao ? 'atencao'
        : 'normal';

    return { dias_aberta: dias, nivel, atrasada: inicio < dataFiltro };
}

/** A nota tem divergência DESTE tipo ainda em aberto? Card resolvido é histórico. */
export const temCardAtivo = (nota: Nota, tipo: TipoCard): boolean =>
    nota.cards.some(c => c.tipo === tipo && c.status !== 'resolvido');

/**
 * Os chips (prazo, reconferir, tipo de divergência) cortam só a FILA, e cortam
 * aqui: o servidor manda a fila inteira para os contadores e as linhas poderem
 * ser mantidos pelo navegador sem pedir tudo de novo.
 */
export function passaNosChips(nota: Nota, filtros: FiltrosAtivos): boolean {
    if (filtros.nivel && nota.nivel !== filtros.nivel) return false;
    if (filtros.status === 'reconferir' && nota.status !== 'reconferir') return false;
    if (filtros.tipo && !temCardAtivo(nota, filtros.tipo)) return false;

    return true;
}
