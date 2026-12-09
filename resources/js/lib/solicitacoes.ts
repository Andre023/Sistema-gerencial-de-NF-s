import { formatDistanceToNowStrict } from 'date-fns';
import { ptBR } from 'date-fns/locale';
import type { Palette } from '@/lib/tema';

/**
 * Solicitações: o balcão de pedidos entre setores. Tipos e textos comuns às
 * telas de quem pede, do painel do setor e da barra do sistema.
 */

export type StatusSolicitacao = 'aberta' | 'em_andamento' | 'resolvida' | 'recusada';

/** O que quem pediu vê (nunca quem está fazendo). */
export interface SolicitacaoPublica {
    codigo: string;
    codigoLegivel: string;
    setor: string | null;
    setorSlug: string | null;
    tipo: string | null;
    descricao: string;
    solicitante: string;
    status: StatusSolicitacao;
    resposta: string | null;
    criadaEm: string | null;
    assumidaEm: string | null;
    concluidaEm: string | null;
}

export interface EventoSolicitacao { tipo: string; pessoa: string | null; texto: string | null; em: string | null }

/** O que o setor vê: com quem está fazendo e a linha do tempo. */
export interface SolicitacaoDoSetor extends SolicitacaoPublica {
    id: number;
    daConta: boolean;
    pessoa: { id: number; nome: string } | null;
    eventos: EventoSolicitacao[];
}

export interface Pessoa { id: number; nome: string }

/** Os nomes de cada situação: para quem pediu, e para o setor. */
export const STATUS_PUBLICO: Record<StatusSolicitacao, string> = {
    aberta: 'Recebido, esperando o setor',
    em_andamento: 'Em andamento',
    resolvida: 'Resolvido',
    recusada: 'Não será feito',
};

export const STATUS_SETOR: Record<StatusSolicitacao, string> = {
    aberta: 'Na fila',
    em_andamento: 'Fazendo',
    resolvida: 'Resolvida',
    recusada: 'Recusada',
};

export function corDoStatus(status: StatusSolicitacao, p: Palette): string {
    return { aberta: p.AMBER, em_andamento: p.ACCENT, resolvida: p.GREEN, recusada: p.MUTED }[status];
}

/**
 * A cor das solicitações. É o que diferencia um aviso de pedido dos avisos de
 * nota (que usam a cor de cada tipo de card) e do chat.
 */
export const corDaSolicitacao = (p: Palette) => p.TEAL;

/** "há 5 minutos", "há 2 dias". */
export function haQuanto(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Date.now() - d.getTime() < 60_000) return 'agora há pouco';
    return `há ${formatDistanceToNowStrict(d, { locale: ptBR })}`;
}

export function dataHora(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '';
}

// ─── Os pedidos feitos neste aparelho ─────────────────────────────────────────
// Quem pede sem conta não tem "meus pedidos" no servidor; o navegador guarda os
// códigos para a página de acompanhar listar a situação de cada um.

const CHAVE_CODIGOS = 'solicitacoes:codigos';
const CHAVE_NOME = 'solicitacoes:nome';

export function codigosGuardados(): string[] {
    try {
        const lista = JSON.parse(localStorage.getItem(CHAVE_CODIGOS) ?? '[]');
        return Array.isArray(lista) ? lista.filter((c): c is string => typeof c === 'string').slice(0, 30) : [];
    } catch {
        return [];
    }
}

export function guardarCodigo(codigo: string): void {
    try {
        const lista = [codigo, ...codigosGuardados().filter(c => c !== codigo)].slice(0, 30);
        localStorage.setItem(CHAVE_CODIGOS, JSON.stringify(lista));
    } catch { /* navegador sem armazenamento: só não lembra */ }
}

export function esquecerCodigo(codigo: string): void {
    try {
        localStorage.setItem(CHAVE_CODIGOS, JSON.stringify(codigosGuardados().filter(c => c !== codigo)));
    } catch { /* idem */ }
}

/** O nome de quem pede fica lembrado para o próximo pedido. */
export const nomeLembrado = (): string => { try { return localStorage.getItem(CHAVE_NOME) ?? ''; } catch { return ''; } };
export const lembrarNome = (nome: string) => { try { localStorage.setItem(CHAVE_NOME, nome.trim()); } catch { /* idem */ } };

export async function copiar(texto: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(texto);
        return true;
    } catch {
        return false;
    }
}
