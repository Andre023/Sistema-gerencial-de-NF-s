/**
 * Acordos da campanha de aniversário: tipos e contas que as telas usam.
 * Veio do Hiper Compras (utils/agreements.js, installmentAllocation.js,
 * components/PaymentPlan.jsx e ExternalPaymentDialog.jsx).
 */

export interface Parcela { id: number; valorCentavos: number; vencimento: string; forma: string; recebidoEm: string | null }
export interface Pagamento {
    id: string; valorCentavos: number; dataPagamento: string; parcelaId: number | null; forma: string; numeroNota: string;
    observacao: string; loteId: string | null; registradoEm: string | null; registradoPorId: number | null;
    registradoPorNome: string; estornadoEm: string | null; estornadoPorNome: string;
}
export interface Acordo {
    id: number; fornecedor: string; cnpjFornecedor: string; fornecedorId: number | null; descricaoAcordo: string; observacoes: string;
    compradorId: number | null; compradorNome: string; lancadoPorId: number | null; lancadoPorNome: string;
    valorInicial: number; faturamento: number | null; vencimentoNota: string; ativo: boolean; excluido: boolean; createdAt: string | null;
    origem: 'hiper' | 'atendidos' | null; parcelasPagamento: Parcela[]; pagamentosExternos: Pagamento[];
    valorAbatido: number; valorRecebido: number; valorParcelasRecebido: number; valorPagamentosExternos: number;
    saldo: number; excedente: number; notas: number; abatimentos: { data: string; valor: number }[];
}
/** O que a nota recebe para escolher o acordo. */
export interface OpcaoDeAcordo { id: number; fornecedor: string; cnpjFornecedor: string; descricaoAcordo: string; observacoes: string; compradorNome: string; createdAt: string | null; valorInicial: number; saldo: number }
export interface Comprador { id: number; nome: string; email: string }

export const FORMAS_DA_PARCELA: Record<string, string> = {
    pix: 'Pix', transferencia: 'Transferência', boleto: 'Boleto', dinheiro: 'Dinheiro', bonificacao: 'Bonificação', outro: 'Outro',
};
export const FORMAS_DE_PAGAMENTO: Record<string, string> = {
    desconto_boleto: 'Desconto em boleto', bonificacao: 'Bonificação (nota sem cobrança)', transferencia: 'Transferência bancária',
    pix: 'Pix', boleto: 'Boleto', dinheiro: 'Dinheiro', outro: 'Outro',
};

export const dinheiro = (v: number) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
export const dataBR = (d?: string | null) => (d ? d.slice(0, 10).split('-').reverse().join('/') : '—');
export const refAcordo = (a: { id: number }) => `#${a.id}`;

/** "1.234,56" ou "1234.56" → número. */
export function lerDinheiro(valor: string | number): number {
    const texto = String(valor ?? '').trim();
    return Number(texto.includes(',') ? texto.replace(/\./g, '').replace(',', '.') : texto);
}
export const paraCampo = (v: number) => (Number(v) || 0).toFixed(2).replace('.', ',');

/** Positivo e com até duas casas, em centavos; null se não for. */
export function centavosExatos(texto: string | number): number | null {
    const v = lerDinheiro(texto);
    const c = Math.round(v * 100);
    return Number.isFinite(v) && v > 0 && Math.abs(v * 100 - c) <= 1e-6 ? c : null;
}

export function hojeBrasil(): string {
    const partes = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit' })
        .formatToParts(new Date()).map(p => [p.type, p.value]));
    return `${partes.year}-${partes.month}-${partes.day}`;
}

/** Identificador do pagamento, gerado na tela: repetir o formulário não lança duas vezes. */
export function novoId(): string {
    const b = globalThis.crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

/** Número da nota de bonificação: só dígitos, até 9, sem zeros à esquerda ('' se inválido). */
export function numeroDaBonificacao(valor: string): string {
    const d = String(valor || '').trim().replace(/[\s./-]/g, '');
    if (!/^\d{1,15}$/.test(d)) return '';
    const n = d.replace(/^0+(?=\d)/, '');
    return n.length <= 9 ? n : '';
}

/** Vencimento do mês seguinte, sem passar do último dia do mês. */
export function vencimentoMensal(primeiro: string, mais: number): string {
    if (!primeiro) return '';
    const [a, m, d] = primeiro.split('-').map(Number);
    const inicio = new Date(Date.UTC(a, m - 1 + mais, 1));
    const ultimo = new Date(Date.UTC(a, m + mais, 0)).getUTCDate();
    inicio.setUTCDate(Math.min(d, ultimo));
    return inicio.toISOString().slice(0, 10);
}

/** Quanto dos pagamentos fora da nota caiu em cada parcela (centavos). */
export function alocacao(a: Pick<Acordo, 'parcelasPagamento' | 'pagamentosExternos'>): number[] {
    const parcelas = a.parcelasPagamento || [];
    const valores = parcelas.map(() => 0);
    for (const pg of a.pagamentosExternos || []) {
        if (pg.estornadoEm) continue;
        const inicio = pg.parcelaId ? parcelas.findIndex(p => p.id === pg.parcelaId) : 0;
        if (inicio < 0) continue;
        let resta = pg.valorCentavos;
        for (let i = inicio; i < parcelas.length && resta > 0; i++) {
            if (parcelas[i].recebidoEm) continue;
            const usa = Math.min(Math.max(0, parcelas[i].valorCentavos - valores[i]), resta);
            valores[i] += usa;
            resta -= usa;
        }
    }
    return valores;
}

const comparavel = (v: unknown) => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const PALAVRAS_DE_NOTA = new Set(['nf', 'nfe', 'nf-e', 'nota']);

/** Busca por empresa, CNPJ/CPF, número do acordo (#12) ou número da nota de bonificação. */
export function acordoCombina(a: Pick<Acordo, 'id' | 'fornecedor' | 'cnpjFornecedor'> & { pagamentosExternos?: Pagamento[] }, busca: string): boolean {
    const termos = comparavel(busca).trim().split(/\s+/).filter(t => t && !PALAVRAS_DE_NOTA.has(t));
    if (!termos.length) return true;
    const nome = comparavel(a.fornecedor);
    const doc = String(a.cnpjFornecedor || '').replace(/\D/g, '');
    const bonus = (a.pagamentosExternos || []).filter(p => p.forma === 'bonificacao' && !p.estornadoEm).map(p => p.numeroNota);
    return termos.every(t => {
        const num = t.replace(/^#/, '');
        const dig = t.replace(/\D/g, '');
        const numerico = /^[#\d./-]+$/.test(t);
        return nome.includes(t)
            || (t.startsWith('#') && num !== '' && String(a.id) === num)
            || (dig.length >= 3 && numerico && doc.includes(dig))
            || (dig.length > 0 && numerico && bonus.some(n => n && n.startsWith(dig.replace(/^0+(?=\d)/, ''))))
            || (numerico && String(a.id) === num);
    });
}

/** Uma linha legível por acordo, nas listas de escolha. */
export function rotuloDoAcordo(a: OpcaoDeAcordo, comDocumento = false): string {
    const obs = a.observacoes ? String(a.observacoes).replace(/\s+/g, ' ') : '';
    return [refAcordo(a), a.fornecedor, `falta ${dinheiro(a.saldo)} de ${dinheiro(a.valorInicial)}`, a.compradorNome,
        comDocumento && (a.cnpjFornecedor || 'sem CNPJ'), obs && (obs.length > 40 ? `${obs.slice(0, 39)}…` : obs)].filter(Boolean).join(' · ');
}

/** O acordo está aberto e com algo a receber (pode entrar num pagamento de vários). */
export const pagavel = (a: Acordo) => a.ativo && a.saldo > 0;

/** Tem nota ou pagamento ativo: não pode ser excluído. */
export const naoExclui = (a: Acordo) => a.notas > 0 || a.parcelasPagamento.some(p => p.recebidoEm) || a.pagamentosExternos.some(p => !p.estornadoEm);

/** Mensagem de erro de uma resposta da API (error, message ou o primeiro erro de validação). */
export function mensagemDeErro(falha: any, padrao: string): string {
    const d = falha?.response?.data;
    const primeiro = d?.errors ? (Object.values(d.errors)[0] as string[] | undefined)?.[0] : undefined;
    return primeiro || d?.error || d?.message || padrao;
}

/** Avisa a tela (e o aviso de vencimentos) que um acordo mudou. */
export const avisarMudanca = () => window.dispatchEvent(new CustomEvent('campanha:acordo-mudou'));
