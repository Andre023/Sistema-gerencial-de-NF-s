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
    /** As lojas que quem pediu escolheu. Pedido sem loja (feito antes da escolha de lojas): nulo. */
    lojas: LojasDoPedido | null;
    resposta: string | null;
    criadaEm: string | null;
    assumidaEm: string | null;
    concluidaEm: string | null;
    /** Só nas listas: quantos comentários o pedido tem e de que lado é o último. */
    conversa?: ResumoDaConversa | null;
}

// ─── A conversa no pedido ────────────────────────────────────────────────────

export type LadoDoComentario = 'quem_pediu' | 'setor' | 'admin';

export interface ResumoDaConversa { total: number; ultimoLado: LadoDoComentario | null }

/**
 * Um comentário, como quem está vendo enxerga: para quem pediu, o do setor
 * vem com o nome do setor (nunca o de quem escreveu). `detalhe`: "quem pediu",
 * o nome do setor ou "administrador" (nulo quando o nome já diz).
 */
export interface Comentario { id: number; lado: LadoDoComentario; nome: string; detalhe: string | null; texto: string; em: string | null }

/** Quem vai escrever nesta tela e o que perguntar antes (a pessoa do setor, ou o nome de quem não tem conta). */
export interface VozDaConversa {
    pode: boolean;
    lado: LadoDoComentario;
    /** Quando não pode: por quê, e onde responder. */
    motivo?: string;
    link?: string;
    pergunta?: 'pessoa' | 'nome' | null;
    /** Sem pergunta: o nome com que vai escrever. Com a pergunta do nome: o nome sugerido. */
    nome?: string;
    pessoas?: Pessoa[];
    setorId?: number;
    /** O setor de quem escreve (no setor que atende ou no que pediu). */
    setor?: string | null;
    /** A pessoa do setor ligada à conta aberta junto: já vem marcada. */
    eu?: number | null;
}

export const MAX_COMENTARIO = 1000;

/** O balão de conversa: o botão dos comentários e o aviso de comentário novo. */
export const BALAO = 'M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z';

export interface EventoSolicitacao { tipo: string; pessoa: string | null; texto: string | null; em: string | null }

/** O que o setor vê: com quem está fazendo e a linha do tempo. */
export interface SolicitacaoDoSetor extends SolicitacaoPublica {
    id: number;
    tipoId: number | null;
    daConta: boolean;
    pessoa: { id: number; nome: string } | null;
    paraPessoaId: number | null;
    eventos: EventoSolicitacao[];
}

export interface Pessoa { id: number; nome: string }

/** Uma pessoa no filtro do painel do setor, com quantos pedidos tem. `ativo`: ainda está na lista do setor. */
export interface PessoaDoFiltro extends Pessoa { ativo: boolean; n: number }

/** Um pedido da lista "Feitos pelo setor": o que quem pediu vê, e quem do setor pediu. */
export interface PedidoFeitoPeloSetor extends SolicitacaoPublica { quemPediu: string | null }

/** Uma loja do cadastro (Compras › Padaria › Lojas). `rotulo`: o que o botão mostra, se não for só o número. */
export interface Loja { id: number; codigo: number | null; nome: string; rotulo?: string }

/** As lojas de um pedido: uma, várias ou todas (`todas`: marcou todas as que existiam). */
export interface LojasDoPedido { todas: boolean; lojas: Loja[] }

/** As telas mostram só o número da loja (pedido de 15/12/2026). */
export const numeroDaLoja = (l: Loja): string => (l.codigo != null ? String(l.codigo) : l.nome);

/** "Todas as lojas", "Loja 2" ou "Lojas 2, 12". Pedido sem loja: nulo. */
export function textoDasLojas(l: LojasDoPedido | null | undefined): string | null {
    if (!l) return null;
    if (l.todas) return 'Todas as lojas';
    if (!l.lojas.length) return null;
    return `${l.lojas.length === 1 ? 'Loja' : 'Lojas'} ${l.lojas.map(numeroDaLoja).join(', ')}`;
}

/** O nome de cada passo do histórico de um pedido. */
export const ROTULO_DO_EVENTO: Record<string, string> = {
    criada: 'Pedido feito', assumida: 'Começou a fazer', trocou: 'Passou a fazer', devolvida: 'Voltou para a fila',
    resolvida: 'Resolvido', recusada: 'Recusado', reaberta: 'Reaberto', editada: 'Corrigido pelo administrador',
    comentario: 'Comentou',
};

/**
 * O aviso para quem pediu, a cada mudança no pedido (o cartão na tela da
 * conta e o aviso do Windows; ver NovidadesDoPedido). Nunca diz quem fez.
 */
export type MudancaDoPedido = 'assumida' | 'trocou' | 'devolvida' | 'resolvida' | 'recusada' | 'reaberta' | 'editada' | 'comentario';

export const AVISO_DA_MUDANCA: Record<MudancaDoPedido, { titulo: string; frase: string }> = {
    assumida:  { titulo: 'Pedido em andamento', frase: 'O setor começou a fazer seu pedido' },
    trocou:    { titulo: 'Pedido em andamento', frase: 'Outra pessoa do setor passou a fazer seu pedido' },
    devolvida: { titulo: 'Pedido de volta na fila', frase: 'Seu pedido voltou para a fila do setor' },
    resolvida: { titulo: 'Pedido pronto', frase: 'Seu pedido foi resolvido' },
    recusada:  { titulo: 'Pedido recusado', frase: 'O setor não vai fazer seu pedido' },
    reaberta:  { titulo: 'Pedido reaberto', frase: 'Seu pedido foi reaberto e voltou para a fila do setor' },
    editada:   { titulo: 'Pedido corrigido', frase: 'O administrador corrigiu seu pedido' },
    comentario: { titulo: 'Comentário novo', frase: 'O setor escreveu no seu pedido' },
};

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

/**
 * A demora de um pedido em aberto (na fila ou sendo feito), contada desde o
 * pedido: amarelo no primeiro dia, laranja a partir de 1 dia, vermelho a
 * partir de 3 dias (pedido de 14/12/2026). As mesmas horas estão no servidor
 * (Solicitacao::DEMORA_*), para as Estatísticas contarem igual. Pedido
 * resolvido ou recusado não tem demora.
 */
export const DEMORA = { laranja: 24, vermelho: 72 } as const;
export type NivelDaDemora = 'amarelo' | 'laranja' | 'vermelho';

export function nivelDaDemora(criadaEm: string | null, status: StatusSolicitacao, agora = Date.now()): NivelDaDemora | null {
    if (!criadaEm || status === 'resolvida' || status === 'recusada') return null;
    const horas = (agora - new Date(criadaEm).getTime()) / 3_600_000;
    return horas >= DEMORA.vermelho ? 'vermelho' : horas >= DEMORA.laranja ? 'laranja' : 'amarelo';
}

export function corDaDemora(nivel: NivelDaDemora, p: Palette): string {
    return { amarelo: p.AMBER, laranja: p.ORANGE, vermelho: p.RED }[nivel];
}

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

// ─── Filtro por tipo e o formato do ERP ──────────────────────────────────────

/** Um tipo no filtro das listas: os mais pedidos primeiro. `id` "outro" = pedidos sem tipo. */
export interface TipoDoFiltro { id: number | 'outro'; nome: string; setor: string | null; n: number; erp: boolean }

/**
 * O .txt para o ERP da lista filtrada: quantos pedidos e itens vão, e quais
 * ficaram de fora. O arquivo sai de uma loja só (`exigeLoja`, quando há lojas
 * no cadastro): `loja` é a escolhida no filtro, ou nula (ainda não escolheu).
 */
export interface ResumoDoErp {
    tipo: string; pedidos: number; linhas: number; foraDoFormato: string[]; totalForaDoFormato: number;
    loja?: number | null; exigeLoja?: boolean;
}

/** Uma loja no filtro do Acerto de estoque: o número e quantos pedidos da lista são dela (o "todas as lojas" conta em cada uma). */
export interface LojaDoFiltro { numero: number; n: number }

export const FORMATO_ERP = '00000000000000;0000000.000';

/**
 * Os itens de uma descrição já no formato do ERP, para mostrar em tabela.
 * Null se alguma linha não estiver no formato (pedido antigo, texto livre).
 */
export function itensDoErp(descricao: string): { codigo: string; quantidade: string }[] | null {
    const linhas = descricao.split(/\r\n|\r|\n/).filter(l => l.trim() !== '');
    if (linhas.length === 0 || !linhas.every(l => /^\d{14};\d{7}\.\d{3}$/.test(l.trim()))) return null;
    return linhas.map(l => { const [codigo, quantidade] = l.trim().split(';'); return { codigo, quantidade }; });
}

export const MAX_TEXTO_ERP = 20000;

const limparPontas = (t: string) => t.replace(/^[\s\u00a0\ufeff]+|[\s\u00a0\ufeff]+$/g, '');
/** Como o Str::limit do servidor: até 20 letras e "...". */
const curto = (t: string) => (t.length > 20 ? `${t.slice(0, 20)}...` : t);

/**
 * A mesma regra do servidor (app/Support/Solicitacoes/FormatoDoErp.php), para
 * a prévia no formulário: cada linha "código;quantidade" vira
 * 00000000000000;0000000.000, completando com zeros; o que passa do tamanho é
 * erro. Quem vale é o servidor.
 */
export function formatarParaErp(texto: string): { linhas: string[]; erros: string[] } {
    const linhas: string[] = [];
    const erros: string[] = [];
    texto.split(/\r\n|\r|\n/).forEach((bruta, i) => {
        if (limparPontas(bruta) === '') return;
        const r = linhaDoErp(bruta);
        if ('erro' in r) erros.push(`Linha ${i + 1}: ${r.erro}`);
        else linhas.push(r.linha);
    });
    return { linhas, erros };
}

function linhaDoErp(bruta: string): { linha: string } | { erro: string } {
    const texto = limparPontas(bruta);
    let partes: string[];
    if (texto.includes(';')) {
        partes = texto.split(';').map(limparPontas);
        while (partes.length > 2 && partes[partes.length - 1] === '') partes.pop();
    } else {
        partes = texto.split(texto.includes('\t') ? /\t+/ : /\s+/);
    }
    if (partes.length === 1) return { erro: 'falta a quantidade (escreva código;quantidade).' };
    if (partes.length > 2) return { erro: 'escreva no formato código;quantidade, um item por linha.' };

    const codigo = partes[0].replace(/\s+/g, '');
    if (codigo === '') return { erro: 'falta o código.' };
    if (!/^\d+$/.test(codigo)) return { erro: `o código só pode ter números (veio “${curto(partes[0])}”).` };
    if (codigo.length > 14) return { erro: `o código tem ${codigo.length} números; o máximo é 14.` };

    let q = partes[1].replace(/\s+/g, '');
    if (q === '') return { erro: 'falta a quantidade.' };
    if (q.startsWith('-')) return { erro: 'a quantidade não pode ser negativa.' };
    q = q.replace(/^\++/, '');
    if (!/^[\d.,]+$/.test(q) || !/\d/.test(q)) return { erro: `a quantidade só pode ter números e a vírgula das casas (veio “${curto(partes[1])}”).` };

    const naoEntendi = { erro: `não deu para entender a quantidade “${curto(partes[1])}”. Use a vírgula só nas casas decimais.` };
    const ultimo = Math.max(q.lastIndexOf(','), q.lastIndexOf('.'));
    const separadores = (q.match(/[.,]/g) ?? []).length;
    let inteiro: string;
    let casas: string;
    if (separadores === 0) {
        [inteiro, casas] = [q, ''];
    } else if (separadores === 1) {
        [inteiro, casas] = [q.slice(0, ultimo), q.slice(ultimo + 1)];
    } else {
        const marca = q[ultimo];
        const milhar = marca === ',' ? '.' : ',';
        const antes = q.slice(0, ultimo);
        const esc = (c: string) => (c === '.' ? '\\.' : c);
        if (antes.includes(marca)) {
            if (!new RegExp(`^\\d{1,3}(${esc(marca)}\\d{3})+$`).test(q)) return naoEntendi;
            [inteiro, casas] = [q.split(marca).join(''), ''];
        } else {
            if (!new RegExp(`^\\d{1,3}(${esc(milhar)}\\d{3})+$`).test(antes)) return naoEntendi;
            [inteiro, casas] = [antes.split(milhar).join(''), q.slice(ultimo + 1)];
        }
    }
    inteiro = inteiro.replace(/^0+/, '');
    casas = casas.replace(/0+$/, '');
    if (inteiro.length > 7) return { erro: 'a quantidade passa de 9.999.999 (o máximo do ERP).' };
    if (casas.length > 3) return { erro: 'a quantidade pode ter até 3 casas depois da vírgula.' };

    return { linha: `${codigo.padStart(14, '0')};${inteiro.padStart(7, '0')}.${casas.padEnd(3, '0')}` };
}
