import { formatDistanceToNowStrict } from 'date-fns';
import { ptBR } from 'date-fns/locale';
import type { Palette } from '@/lib/tema';

/**
 * Solicitações: o balcão de pedidos entre setores. Tipos e textos comuns às
 * telas de quem pede, do painel do setor e da barra do sistema.
 */

export type StatusSolicitacao = 'aberta' | 'em_andamento' | 'resolvida' | 'recusada';

/** A caixa de entrada: o ícone das solicitações (na barra, nos avisos, nas telas). */
export const INBOX = 'M9 3.75H6.912a2.25 2.25 0 00-2.15 1.588L2.35 13.177a2.25 2.25 0 00-.1.661V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18v-4.162c0-.224-.034-.447-.1-.661L19.24 5.338a2.25 2.25 0 00-2.15-1.588H15M2.25 13.5h3.86a2.25 2.25 0 012.012 1.244l.256.512a2.25 2.25 0 002.013 1.244h3.218a2.25 2.25 0 002.013-1.244l.256-.512a2.25 2.25 0 012.013-1.244h3.859M12 3v8.25m0 0l-3-3m3 3l3-3';

/** Da mais leve para a mais urgente. Pedido antigo, sem prioridade escolhida, é normal. */
export type Prioridade = 'baixa' | 'normal' | 'alta' | 'urgente';

export const PRIORIDADES: { id: Prioridade; rotulo: string; dica: string }[] = [
    { id: 'baixa', rotulo: 'Baixa', dica: 'Quando der' },
    { id: 'normal', rotulo: 'Normal', dica: 'No dia a dia' },
    { id: 'alta', rotulo: 'Alta', dica: 'Precisa hoje' },
    { id: 'urgente', rotulo: 'Urgente', dica: 'Parou algo, é agora' },
];

export const ROTULO_PRIORIDADE: Record<Prioridade, string> = { baixa: 'Baixa', normal: 'Normal', alta: 'Alta', urgente: 'Urgente' };

/** Verde, azul, laranja e vermelho: a mesma cor no formulário, na fila e no aviso. */
export function corDaPrioridade(prioridade: Prioridade, p: Palette): string {
    return { baixa: p.GREEN, normal: p.ACCENT, alta: p.ORANGE, urgente: p.RED }[prioridade] ?? p.ACCENT;
}

/**
 * A cor do texto sobre um fundo cheio: branco no fundo escuro, quase preto no
 * claro. As cores do tema escuro são vivas, e branco sobre o verde ou o laranja
 * delas quase não se lê.
 */
export function textoSobre(fundo: string): string {
    const h = fundo.replace('#', '');
    if (h.length !== 6) return '#ffffff';
    const [r, g, b] = [0, 2, 4]
        .map(i => parseInt(h.slice(i, i + 2), 16) / 255)
        .map(c => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.18 ? '#0d1117' : '#ffffff';
}

/** Alta e urgente: o aviso fica na tela até alguém fechar. */
export const prioridadeQueFica = (prioridade: Prioridade): boolean => prioridade === 'alta' || prioridade === 'urgente';

const PESO: Record<Prioridade, number> = { urgente: 0, alta: 1, normal: 2, baixa: 3 };
export const maisUrgentePrimeiro = (a: { prioridade: Prioridade }, b: { prioridade: Prioridade }) => (PESO[a.prioridade] ?? 2) - (PESO[b.prioridade] ?? 2);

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
    prioridade: Prioridade;
    /** A pessoa do setor que quem pediu escolheu (não é quem está fazendo). */
    paraQuem: string | null;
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
    paraPessoaId: number | null;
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
