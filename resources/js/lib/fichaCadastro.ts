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
 * O navegador grava WebP? O Safari (Mac, iPhone e iPad) não grava, e no
 * iPhone todo navegador usa o motor do Safari: lá o canvas devolve PNG quando
 * se pede WebP. Descoberto na primeira foto e lembrado para as próximas.
 */
let gravaWebp: boolean | null = null;

/**
 * Reduz a foto no próprio aparelho (lado maior de 1280 px, até ~360 KB): o
 * envio fica rápido no celular e cabe no limite do servidor.
 *
 * Sai em WebP; onde o navegador não sabe gravar WebP (Safari), sai em JPEG,
 * que o servidor também aceita (FotosDaFicha::tipoReal). Até 14/12/2026 a
 * ficha recusava a foto no Safari com "não consegue converter para WebP".
 * O fundo é branco: foto com transparência (PNG) não fica preta no JPEG.
 */
export async function reduzirImagem(arquivo: File): Promise<Blob> {
    // Sem tipo (alguns aparelhos não dizem): quem decide é a leitura da imagem.
    if (arquivo.type && !arquivo.type.startsWith('image/')) throw new Error('Escolha um arquivo de imagem.');
    const imagem = await abrirImagem(arquivo);
    try {
        let lado = Math.min(1, LADO_MAXIMO / Math.max(imagem.largura, imagem.altura));
        for (let tentativa = 0; tentativa < 6; tentativa++) {
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(imagem.largura * lado));
            canvas.height = Math.max(1, Math.round(imagem.altura * lado));
            const ctx = canvas.getContext('2d');
            if (!ctx) throw new Error('Não foi possível preparar a imagem neste navegador.');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(imagem.fonte, 0, 0, canvas.width, canvas.height);
            const blob = await gravar(canvas, Math.max(0.5, 0.82 - tentativa * 0.06));
            // Solta a memória do canvas já (o iPhone tem um teto baixo para canvas).
            canvas.width = canvas.height = 0;
            if (blob.size <= BYTES_MAXIMOS) return blob;
            lado *= 0.8;
        }
    } finally {
        imagem.fechar();
    }
    throw new Error('A imagem ficou grande demais. Tente outra foto.');
}

/** WebP onde o navegador grava; senão, JPEG. */
async function gravar(canvas: HTMLCanvasElement, qualidade: number): Promise<Blob> {
    const comoBlob = (tipo: string) => new Promise<Blob | null>(ok => canvas.toBlob(ok, tipo, qualidade));
    if (gravaWebp !== false) {
        const webp = await comoBlob('image/webp');
        gravaWebp = webp?.type === 'image/webp';
        if (webp && gravaWebp) return webp;
    }
    const jpeg = await comoBlob('image/jpeg');
    if (!jpeg || jpeg.type !== 'image/jpeg') throw new Error('Não foi possível preparar a foto neste navegador. Atualize-o e tente novamente.');
    return jpeg;
}

/**
 * Abre a foto para desenhar. createImageBitmap é o caminho rápido; o <img> é
 * a reserva (Safari antigo não abre arquivo por ele, e algum formato que um
 * não abre o outro pode abrir).
 */
async function abrirImagem(arquivo: File): Promise<{ fonte: CanvasImageSource; largura: number; altura: number; fechar: () => void }> {
    if (typeof createImageBitmap === 'function') {
        try {
            const bitmap = await createImageBitmap(arquivo);
            return { fonte: bitmap, largura: bitmap.width, altura: bitmap.height, fechar: () => bitmap.close?.() };
        } catch {
            // tenta pelo <img>
        }
    }
    const url = URL.createObjectURL(arquivo);
    try {
        const img = await new Promise<HTMLImageElement>((ok, falhou) => {
            const i = new Image();
            i.onload = () => ok(i);
            i.onerror = () => falhou(new Error('imagem'));
            i.src = url;
        });
        if (!img.naturalWidth || !img.naturalHeight) throw new Error('imagem');
        return { fonte: img, largura: img.naturalWidth, altura: img.naturalHeight, fechar: () => URL.revokeObjectURL(url) };
    } catch {
        URL.revokeObjectURL(url);
        throw new Error('Não foi possível ler essa imagem. Use uma foto em JPEG ou PNG.');
    }
}

/** O nome do arquivo no envio, com a extensão do formato que saiu. */
export const nomeDaFoto = (blob: Blob, n: number) => `foto-${n}.${blob.type === 'image/jpeg' ? 'jpg' : 'webp'}`;

// ─── Datas ────────────────────────────────────────────────────────────────────

const fmtDataHora = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
export const dataHora = (valor: string | null | undefined) => (valor ? fmtDataHora.format(new Date(valor)) : '');

export const ROTULO_STATUS: Record<StatusFicha, string> = {
    pendente: 'Pendente', espera: 'Em espera', cadastrado: 'Cadastrada', rejeitado: 'Rejeitada',
};
