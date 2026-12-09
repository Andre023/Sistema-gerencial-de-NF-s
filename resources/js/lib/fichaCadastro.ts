/**
 * Regras da ficha de cadastro do lado da tela. Vieram do Hiper Compras
 * (utils/fichaCadastro.js e utils/imagem.js). O servidor repete as mesmas
 * conferências (App\Support\Cadastro\ValidacaoFicha); aqui elas servem para
 * avisar na hora.
 */

export interface CampoFicha {
    id: string;
    label: string;
    type?: 'text' | 'textarea' | 'number' | 'date' | 'select' | 'money';
    required?: boolean;
    important?: boolean;
    fullRow?: boolean;
    options?: string[];
    empresa?: boolean;
}

export interface ConfigFicha {
    revision: number;
    schemaVersion: number;
    titulo: string;
    introducao: string;
    aviso: string;
    fotosAtivas: boolean;
    /** Na ficha pública: o produto só vai com pelo menos uma foto (desde 09/12/2026). */
    fotosObrigatorias?: boolean;
    fotoHint: string;
    observacaoAtiva: boolean;
    observacaoTitulo: string;
    observacaoHint: string;
    campos: CampoFicha[];
}

export type StatusFicha = 'pendente' | 'espera' | 'cadastrado' | 'rejeitado';
export type Parecer = '' | 'pode' | 'nao';

export interface ComentarioFicha {
    id: number;
    texto: string;
    autor: string;
    autorId: number | null;
    criadoEm: string;
}

export interface Ficha {
    id: number;
    razao: string; cnpj: string; descricao: string; marca: string; peso: string;
    ean: string; dun: string; compra: string; qtd: number | null; ncm: string;
    codforn: string; custo: number | null; gestor: string; observacao: string;
    extras: Record<string, string>;
    camposSnapshot: CampoFicha[] | null;
    qtdFotos: number;
    fotosSemEspaco: number | null;
    fotos: number[];
    status: StatusFicha;
    parecer: Parecer;
    parecerPor: string | null;
    parecerEm: string | null;
    responsavel: number | null;
    compradorNome: string;
    tratadoPor: string | null;
    tratadoEm: string | null;
    createdAt: string;
    comentarios: ComentarioFicha[];
    [chave: string]: unknown;
}

/** Campos das fichas antigas, sem cópia do formulário (o padrão, sem CNPJ). */
export const FICHA_CAMPOS_PADRAO: CampoFicha[] = [
    { id: 'razao', label: 'Razão Social', required: true, important: true },
    { id: 'descricao', label: 'Descrição do Produto', required: true, fullRow: true },
    { id: 'marca', label: 'Marca do Produto', required: true },
    { id: 'peso', label: 'Peso / Volume (Gramatura)', required: true },
    { id: 'ean', label: 'Código de Barras (EAN)', required: true, important: true },
    { id: 'dun', label: 'Código de Barras (DUN)' },
    { id: 'compra', label: 'Tipo de Faturamento', required: true, type: 'select', options: ['Caixa', 'Unidade', 'Quilo'] },
    { id: 'qtd', label: 'Quantidade da Caixa ou Quilo', type: 'number' },
    { id: 'ncm', label: 'Código NCM', required: true, important: true },
    { id: 'codforn', label: 'Código do Fornecedor', required: true, important: true },
    { id: 'custo', label: 'Preço de Custo', required: true, type: 'money' },
];

// "Dado da empresa": continua preenchido quando o fornecedor passa para o
// próximo produto. Sem marcação, valem Razão Social, CNPJ e Gestor.
export const CAMPOS_EMPRESA_PADRAO = ['razao', 'cnpj', 'gestor'];
export const ehDadoDaEmpresa = (campo: CampoFicha) =>
    typeof campo.empresa === 'boolean' ? campo.empresa : CAMPOS_EMPRESA_PADRAO.includes(campo.id);

export const somenteDigitos = (valor: unknown) => String(valor ?? '').replace(/[\s.-]/g, '');
export const normalizarCnpj = (valor: unknown) => String(valor ?? '').toUpperCase().replace(/[./\s-]/g, '');

/** EAN e DUN: o campo só aceita dígitos enquanto a pessoa digita ou cola. */
export const CAMPOS_SO_DIGITOS = ['ean', 'dun'];
export const DICAS_CAMPO: Record<string, string> = {
    ean: 'Só números, sem espaço nem vírgula. Informe um código só.',
    dun: 'Só números, sem espaço nem vírgula. Informe um código só.',
};
export const filtrarDigitacao = (campo: CampoFicha, valor: string) =>
    CAMPOS_SO_DIGITOS.includes(campo.id) ? valor.replace(/\D/g, '') : valor;
export const tecladoDoCampo = (campo: CampoFicha): 'numeric' | 'decimal' | undefined =>
    ['ean', 'dun', 'ncm'].includes(campo.id) ? 'numeric'
        : ['qtd', 'custo'].includes(campo.id) || campo.type === 'number' || campo.type === 'money' ? 'decimal' : undefined;

export function erroCnpj(bruto: unknown): string {
    const cnpj = normalizarCnpj(bruto);
    if (!/^[A-Z0-9]{12}\d{2}$/.test(cnpj) || /^([0-9])\1{13}$/.test(cnpj)) return 'Informe um CNPJ válido de 14 caracteres.';
    const digito = (base: string) => {
        const pesos = base.length === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        const resto = base.split('').reduce((soma, c, i) => soma + (c.charCodeAt(0) - 48) * pesos[i], 0) % 11;
        return resto < 2 ? 0 : 11 - resto;
    };
    return Number(cnpj[12]) === digito(cnpj.slice(0, 12)) && Number(cnpj[13]) === digito(cnpj.slice(0, 13))
        ? '' : 'CNPJ inválido: confira os dígitos verificadores.';
}

export function erroCodigoBarras(codigo: string): string {
    if (!/^\d+$/.test(codigo)) return 'Use apenas números (um código só).';
    if (codigo.length > 30) return 'O código pode ter até 30 dígitos.';
    return '';
}

const MOEDA = /^\d+([.,]\d{1,4})?$/;

/** Mensagem de erro do campo ('' quando válido). `valores` serve à quantidade da caixa. */
export function validarCampo(campo: CampoFicha, bruto: unknown, valores: Record<string, unknown> = {}): string {
    const valor = String(bruto ?? '').trim();
    const obrigatorio = campo.required || (campo.id === 'qtd' && ['Caixa', 'Quilo'].includes(String(valores.compra ?? '')));
    if (!valor) return obrigatorio ? 'Campo obrigatório.' : '';
    if (campo.id.startsWith('extra_')) {
        if (valor.length > 500) return 'Use até 500 caracteres.';
        if (campo.type === 'select' && !(campo.options ?? []).includes(valor)) return 'Selecione uma opção válida.';
        if (campo.type === 'date' && !/^\d{4}-\d{2}-\d{2}$/.test(valor)) return 'Informe uma data válida.';
        if (campo.type === 'number' && !/^\d+([.,]\d+)?$/.test(valor)) return 'Informe um número válido.';
        return '';
    }
    if (campo.id === 'cnpj') return erroCnpj(valor);
    if (campo.id === 'compra' && !(campo.options ?? ['Caixa', 'Unidade', 'Quilo']).includes(valor)) return 'Selecione uma opção de faturamento válida.';
    if (campo.id === 'ean' || campo.id === 'dun') return erroCodigoBarras(valor);
    if (campo.id === 'ncm') return /^\d{8}$/.test(valor) ? '' : 'O NCM deve ter exatamente 8 dígitos.';
    if (campo.id === 'custo') return MOEDA.test(valor.replace(/^R\$\s?/, '')) ? '' : 'Informe um valor, ex.: 12,50';
    if (campo.id === 'qtd' && !/^\d+([.,]\d+)?$/.test(valor)) return 'Informe um número.';
    return '';
}

const fmtMoeda = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: 2, maximumFractionDigits: 4 });
export const formatarMoeda = (valor: unknown) => fmtMoeda.format(Number(valor));

export const camposDaFicha = (ficha: Ficha): CampoFicha[] =>
    ficha.camposSnapshot?.length ? ficha.camposSnapshot : FICHA_CAMPOS_PADRAO;

export const valorDoCampo = (ficha: Record<string, unknown>, campo: CampoFicha): unknown =>
    campo.id.startsWith('extra_') ? (ficha.extras as Record<string, string> | undefined)?.[campo.id] : ficha[campo.id];

/** Texto com os dados da ficha, pronto para colar no ERP. */
export function textoDaFicha(ficha: Ficha): string {
    const linhas = camposDaFicha(ficha).map(campo => {
        const valor = valorDoCampo(ficha, campo);
        if (valor === undefined || valor === null || valor === '') return null;
        return `${campo.label}: ${campo.id === 'custo' ? formatarMoeda(valor) : valor}`;
    }).filter(Boolean) as string[];
    if (ficha.observacao) linhas.push('', `Observações: ${ficha.observacao}`);
    return linhas.join('\n');
}

// ─── Fotos ────────────────────────────────────────────────────────────────────

const LADO_MAXIMO = 1280;
const BYTES_MAXIMOS = 360 * 1024;

/**
 * Reduz a foto para WebP no próprio aparelho (lado maior de 1280 px, até
 * ~360 KB): o envio fica rápido no celular e cabe no limite do servidor.
 */
export async function reduzirImagem(arquivo: File): Promise<Blob> {
    if (!arquivo.type.startsWith('image/')) throw new Error('Escolha um arquivo de imagem.');
    let bitmap: ImageBitmap;
    try {
        bitmap = await createImageBitmap(arquivo);
    } catch {
        throw new Error('Não foi possível ler essa imagem. Use uma foto em JPEG ou PNG.');
    }
    try {
        let lado = Math.min(1, LADO_MAXIMO / Math.max(bitmap.width, bitmap.height));
        for (let tentativa = 0; tentativa < 6; tentativa++) {
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * lado));
            canvas.height = Math.max(1, Math.round(bitmap.height * lado));
            const ctx = canvas.getContext('2d');
            if (!ctx) throw new Error('Não foi possível preparar a imagem neste navegador.');
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise<Blob | null>(ok => canvas.toBlob(ok, 'image/webp', Math.max(0.5, 0.82 - tentativa * 0.06)));
            if (!blob || blob.type !== 'image/webp') throw new Error('Este navegador não consegue converter fotos para WebP. Atualize-o e tente novamente.');
            if (blob.size <= BYTES_MAXIMOS) return blob;
            lado *= 0.8;
        }
    } finally {
        bitmap.close?.();
    }
    throw new Error('A imagem ficou grande demais. Tente outra foto.');
}

// ─── Datas ────────────────────────────────────────────────────────────────────

const fmtDataHora = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
export const dataHora = (valor: string | null | undefined) => (valor ? fmtDataHora.format(new Date(valor)) : '');

export const ROTULO_STATUS: Record<StatusFicha, string> = {
    pendente: 'Pendente', espera: 'Em espera', cadastrado: 'Cadastrada', rejeitado: 'Rejeitada',
};
