import { FormEvent, ReactNode, startTransition, useCallback, useEffect, useRef, useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AbasCadastro from '@/Components/cadastro/AbasCadastro';
import ComentariosFicha from '@/Components/cadastro/ComentariosFicha';
import Icone from '@/Components/painel/Icone';
import { Palette, usePaleta } from '@/lib/tema';
import { Permissoes, User } from '@/types';
import {
    CampoFicha, camposDaFicha, ComentarioFicha, dataHora, DICAS_CAMPO, Ficha, filtrarDigitacao, formatarMoeda,
    normalizarCnpj, Parecer, ROTULO_STATUS, somenteDigitos, StatusFicha, tecladoDoCampo, textoDaFicha,
    validarCampo, valorDoCampo,
} from '@/lib/fichaCadastro';

/**
 * Fichas recebidas — a tela do Cadastro de produtos. Veio do Hiper Compras
 * (Fichas.jsx). Quem cadastra confere o parecer do comprador, cadastra no ERP e
 * marca a ficha; o comprador vê só as fichas dele (nas pendentes e em espera)
 * e diz se o produto pode ser cadastrado.
 */

const I = {
    check: 'M5 13l4 4L19 7',
    x: 'M6 18L18 6M6 6l12 12',
    lapis: 'M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z',
    copiar: 'M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3',
    comentar: 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
    atualizar: 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',
    espera: 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
    voltar: 'M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6',
    lixeira: 'M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16',
    seta: 'M19 9l-7 7-7-7',
    link: 'M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1',
    abrir: 'M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14',
    baixar: 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4',
    buscar: 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
    sino: 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
};

const ABAS: [StatusFicha | '', string][] = [['pendente', 'Pendentes'], ['espera', 'Em espera'], ['cadastrado', 'Cadastradas'], ['rejeitado', 'Rejeitadas'], ['', 'Todas']];
const ABERTAS: StatusFicha[] = ['pendente', 'espera'];
const filtrosParecer = (comprador: boolean): [string, string][] => [['', 'Todas'], ['pode', 'Liberadas para cadastro'], ['sem', comprador ? 'Aguardando seu parecer' : 'Sem parecer'], ['nao', 'Não liberadas']];
const DESCRICAO_PARECER: Record<string, string> = { pode: 'liberada para cadastro', sem: 'sem parecer', nao: 'não liberada' };
const TAMANHOS = [20, 50, 100];
const CHAVE_TAMANHO = 'cadastro:fichasPorPagina';
const ATUALIZAR_A_CADA = 30000;
const AVISO_STATUS: Record<string, string> = {
    espera: 'Ficha posta em espera. Ela fica na aba Em espera.', pendente: 'Ficha de volta às pendentes.',
    cadastrado: 'Ficha marcada como cadastrada.', rejeitado: 'Ficha rejeitada.',
};

const avisar = (texto: string) => document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: { sucesso: texto } }));
/** O contador do menu (Cadastro) confere de novo quando algo muda aqui. */
const avisarMenu = () => window.dispatchEvent(new Event('cadastro:fichas-atualizadas'));
const tamanhoSalvo = () => { try { const v = Number(localStorage.getItem(CHAVE_TAMANHO)); return TAMANHOS.includes(v) ? v : 20; } catch { return 20; } };
const nomeDaFicha = (f: Ficha) => f.descricao || f.razao || 'ficha sem descrição';
const semAcento = (t: unknown) => String(t ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
const chaveFornecedor = (f: Ficha) => normalizarCnpj(f.cnpj) || semAcento(f.razao) || 'sem-fornecedor';
const chaveGrupo = (f: Ficha) => `${chaveFornecedor(f)}|${semAcento(f.compradorNome) || (f.responsavel ? `id-${f.responsavel}` : 'sem-comprador')}`;
const chegouDepois = (f: Ficha, desde: number | null, comprador: boolean) => desde !== null && Date.parse(f.createdAt) > desde && !(comprador && f.parecer);

function paginasVisiveis(pagina: number, total: number): (number | string)[] {
    const lista = [...new Set([1, pagina - 1, pagina, pagina + 1, total])].filter(n => n >= 1 && n <= total).sort((a, b) => a - b);
    return lista.flatMap((n, i) => (i && n - lista[i - 1] > 1 ? [`…${n}`, n] : [n]));
}

interface Grupo { chave: string; razao: string; cnpj: string; comprador: string; fichas: Ficha[] }

function agrupar(fichas: Ficha[]): Grupo[] {
    const porFornecedor = new Map<string, Map<string, Grupo>>();
    for (const f of fichas) {
        const forn = chaveFornecedor(f);
        if (!porFornecedor.has(forn)) porFornecedor.set(forn, new Map());
        const grupos = porFornecedor.get(forn)!;
        const chave = chaveGrupo(f);
        if (!grupos.has(chave)) grupos.set(chave, { chave, razao: f.razao || 'Fornecedor não informado', cnpj: f.cnpj || '', comprador: f.compradorNome, fichas: [] });
        const g = grupos.get(chave)!;
        if (!g.cnpj && f.cnpj) g.cnpj = f.cnpj;
        g.fichas.push(f);
    }
    return [...porFornecedor.values()].flatMap(g => [...g.values()]);
}

function parecerDoGrupo(fichas: Ficha[]) {
    const abertas = fichas.filter(f => ABERTAS.includes(f.status));
    const pode = abertas.filter(f => f.parecer === 'pode').length;
    const nao = abertas.filter(f => f.parecer === 'nao').length;
    const chama = fichas.some(f => (f.status === 'pendente' && f.parecer) || (f.status === 'espera' && f.parecer === 'pode'));
    return { pode, nao, chama, tom: pode ? 'pode' : nao ? 'nao' : '' };
}

const valorParaEditar = (f: Ficha, c: CampoFicha) => {
    const v = valorDoCampo(f, c);
    if (v === undefined || v === null) return '';
    return c.id === 'custo' ? String(v).replace('.', ',') : String(v);
};
const valoresParaEdicao = (f: Ficha): Record<string, any> => ({ ...f, custo: f.custo === null ? '' : String(f.custo).replace('.', ','), qtd: f.qtd === null ? '' : String(f.qtd), extras: { ...f.extras } });

/** Normaliza e valida a ficha inteira, com as mesmas regras do servidor. */
function prepararEdicao(ficha: Ficha, bruto: Record<string, any>, permitirVazio: boolean) {
    const campos = camposDaFicha(ficha);
    const valores: Record<string, any> = { ...bruto, extras: { ...(bruto.extras ?? {}) } };
    const legado = (id: string) => ['ean', 'dun'].includes(id) && Boolean(ficha[id]) && valores[id] === ficha[id];
    for (const id of ['ean', 'dun', 'ncm']) if (!legado(id) && id in valores) valores[id] = somenteDigitos(valores[id]);
    if (campos.some(c => c.id === 'cnpj')) valores.cnpj = normalizarCnpj(valores.cnpj);
    const errors: Record<string, string> = Object.fromEntries(campos.map(c => {
        const v = valorDoCampo(valores, c);
        return [c.id, legado(c.id) || (permitirVazio && !String(v ?? '').trim()) ? '' : validarCampo(c, v, valores)];
    }));
    return { valores, errors };
}

function CampoEntrada({ campo, valor, onChange, p, ...resto }: { campo: CampoFicha; valor: string; onChange: (v: string) => void; p: Palette; [k: string]: any }) {
    const classe = 'block w-full rounded-md px-2.5 py-1.5 text-sm outline-none';
    const estilo = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };
    if (campo.type === 'select') {
        return (
            <select value={valor} onChange={e => onChange(e.target.value)} className={classe} style={estilo} {...resto}>
                <option value="">Selecione…</option>
                {(campo.options ?? []).map(o => <option key={o}>{o}</option>)}
            </select>
        );
    }
    if (campo.type === 'textarea') return <textarea value={valor} onChange={e => onChange(e.target.value)} className={classe} style={estilo} rows={2} {...resto} />;
    return <input type={campo.type === 'date' ? 'date' : 'text'} inputMode={tecladoDoCampo(campo)} value={valor}
        onChange={e => onChange(filtrarDigitacao(campo, e.target.value))} className={classe} style={estilo} {...resto} />;
}

/** O valor com um lápis; no clique vira um campo para corrigir só aquela linha. */
function ValorEditavel({ ficha, campo, onSalvar, somenteLeitura, children, p }: {
    ficha: Ficha; campo: CampoFicha; onSalvar: (f: Ficha, c: CampoFicha, v: string) => Promise<string>;
    somenteLeitura: boolean; children: ReactNode; p: Palette;
}) {
    const [editando, setEditando] = useState(false);
    const [valor, setValor] = useState('');
    const [erro, setErro] = useState('');
    const [salvando, setSalvando] = useState(false);

    if (somenteLeitura) return <span className="break-words">{children}</span>;
    if (!editando) {
        return (
            <span className="group inline-flex max-w-full items-start gap-1.5 break-words">
                <span className="min-w-0">{children}</span>
                <button type="button" aria-label={`Editar ${campo.label} de ${nomeDaFicha(ficha)}`}
                    onClick={() => { setValor(valorParaEditar(ficha, campo)); setErro(''); setEditando(true); }}
                    className="mt-0.5 shrink-0 rounded p-0.5 opacity-40 transition group-hover:opacity-100 focus-visible:opacity-100" style={{ color: p.MUTED }}>
                    <Icone path={I.lapis} className="h-3.5 w-3.5" />
                </button>
            </span>
        );
    }

    async function salvar(e: FormEvent) {
        e.preventDefault();
        setSalvando(true);
        const falha = await onSalvar(ficha, campo, valor);
        setSalvando(false);
        if (falha) setErro(falha); else setEditando(false);
    }

    return (
        <form onSubmit={salvar} className="flex flex-wrap items-center gap-1.5">
            <div className="min-w-[10rem] flex-1">
                <CampoEntrada campo={campo} valor={valor} onChange={setValor} p={p} aria-label={campo.label} autoFocus
                    onKeyDown={(e: React.KeyboardEvent) => { if (e.key === 'Escape') setEditando(false); }} />
            </div>
            <button type="submit" disabled={salvando} className="rounded-md px-2.5 py-1.5 text-xs font-semibold text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                {salvando ? 'Salvando…' : 'Salvar'}
            </button>
            <button type="button" onClick={() => setEditando(false)} className="rounded-md px-2.5 py-1.5 text-xs" style={{ color: p.MUTED }}>Cancelar</button>
            {erro && <span className="w-full text-xs" role="alert" style={{ color: p.RED }}>{erro}</span>}
        </form>
    );
}

function Botao({ onClick, icone, children, primario, p, ...resto }: { onClick: () => void; icone?: string; children: ReactNode; primario?: boolean; p: Palette; [k: string]: any }) {
    return (
        <button type="button" onClick={onClick}
            className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={primario
                ? { background: p.ACCENT, color: '#fff', outlineColor: p.ACCENT }
                : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}
            {...resto}>
            {icone && <Icone path={icone} className="h-4 w-4" />}
            {children}
        </button>
    );
}

interface Props {
    compradores: { id: number; nome: string }[];
    linkPublico: string;
    abaInicial: StatusFicha;
}

export default function Fichas({ linkPublico, abaInicial }: Props) {
    const { p } = usePaleta();
    const { auth } = usePage().props as unknown as { auth: { user: User; can: Permissoes } };
    const comprador = auth.can.compradorDoCadastro;
    const podeTratar = auth.can.tratarFicha;
    const admin = auth.can.gerenciarCadastro;

    const [status, setStatus] = useState<StatusFicha | ''>(abaInicial);
    const [busca, setBusca] = useState('');
    const [termo, setTermo] = useState('');
    const [pagina, setPagina] = useState(1);
    const [parecerFiltro, setParecerFiltro] = useState('');
    const [porPagina, setPorPagina] = useState(tamanhoSalvo);
    const [paginacao, setPaginacao] = useState({ total: 0, totalPages: 0 });
    const [resumo, setResumo] = useState<{ abas?: Record<string, number>; pareceres?: Record<string, number> } | null>(null);
    const [fichas, setFichas] = useState<Ficha[]>([]);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');
    const [abertos, setAbertos] = useState<Set<string>>(() => new Set());
    const [editando, setEditando] = useState<{ ficha: Ficha; valores: Record<string, any> } | null>(null);
    const [errosEdicao, setErrosEdicao] = useState<Record<string, string>>({});
    const [salvando, setSalvando] = useState(false);
    const [comentandoId, setComentandoId] = useState<number | null>(null);
    const [atualizando, setAtualizando] = useState(false);
    const [atualizadaEm, setAtualizadaEm] = useState<Date | null>(null);
    const [ampliada, setAmpliada] = useState<{ url: string; nome: string } | null>(null);
    const [vistasDesde, setVistasDesde] = useState<number | null>(null);
    const [novas, setNovas] = useState(0);
    const vistasAte = useRef<number | null>(null);
    const horaServidor = useRef<number | null>(null);
    const ultimaCarga = useRef(0);
    const irParaNovas = useRef(false);
    const listaRef = useRef<HTMLElement>(null);

    const abrirNovas = useCallback((lista: Ficha[], desde: number | null) => {
        const aqui = lista.filter(f => chegouDepois(f, desde, comprador));
        if (!aqui.length) return;
        setAbertos(a => new Set([...a, ...aqui.map(chaveGrupo)]));
        setTimeout(() => document.getElementById(`ficha-${aqui[0].id}`)?.scrollIntoView({ block: 'center' }), 200);
    }, [comprador]);

    const carregar = useCallback(async (sinal?: AbortSignal) => {
        try {
            const desde = vistasAte.current;
            const resposta = await axios.get(route('cadastro.fichas.lista'), {
                params: {
                    status, q: termo || undefined, page: pagina, limit: porPagina,
                    parecer: ABERTAS.includes(status as StatusFicha) && parecerFiltro ? parecerFiltro : undefined,
                    novasDesde: desde === null ? undefined : new Date(desde).toISOString(),
                },
                signal: sinal,
            });
            if (sinal?.aborted) return;
            const dados = resposta.data;
            // Hora do servidor: o relógio do computador pode estar adiantado ou atrasado.
            const data = Date.parse(resposta.headers?.date ?? '');
            horaServidor.current = Number.isFinite(data) ? data : Date.now();
            ultimaCarga.current = Date.now();
            if (vistasAte.current === null) { vistasAte.current = horaServidor.current; setVistasDesde(horaServidor.current); }
            if (desde === vistasAte.current) setNovas(Number(dados.novas) || 0);
            setAtualizadaEm(new Date());
            setFichas(dados.items ?? []);
            setPaginacao({ total: dados.total ?? 0, totalPages: dados.totalPages ?? 0 });
            setResumo(dados.resumo ?? null);
            if (pagina > Math.max(1, dados.totalPages ?? 1)) setPagina(Math.max(1, dados.totalPages ?? 1));
            setErro('');
            if (irParaNovas.current) { irParaNovas.current = false; abrirNovas(dados.items ?? [], vistasAte.current); }
        } catch (falha: any) {
            if (axios.isCancel(falha)) return;
            setErro('Não foi possível carregar as fichas. Tente atualizar a página.');
        } finally {
            if (!sinal?.aborted) setCarregando(false);
        }
    }, [status, termo, parecerFiltro, pagina, porPagina, abrirNovas]);

    useEffect(() => {
        const controller = new AbortController();
        setCarregando(true);
        carregar(controller.signal);
        const aoVoltar = () => { if (!document.hidden && Date.now() - ultimaCarga.current > 5000) carregar(controller.signal); };
        const timer = setInterval(() => { if (!document.hidden) carregar(controller.signal); }, ATUALIZAR_A_CADA);
        document.addEventListener('visibilitychange', aoVoltar);
        window.addEventListener('focus', aoVoltar);
        return () => {
            controller.abort();
            clearInterval(timer);
            document.removeEventListener('visibilitychange', aoVoltar);
            window.removeEventListener('focus', aoVoltar);
        };
    }, [carregar]);

    const trocarAba = (v: StatusFicha | '') => { setStatus(v); setParecerFiltro(''); setPagina(1); };
    const trocarTamanho = (v: number) => { setPorPagina(v); setPagina(1); try { localStorage.setItem(CHAVE_TAMANHO, String(v)); } catch { /* só nesta visita */ } };
    const irParaPagina = (n: number) => { setPagina(n); listaRef.current?.scrollIntoView({ block: 'start' }); };
    const alternarGrupo = (chave: string) => setAbertos(a => { const n = new Set(a); if (!n.delete(chave)) n.add(chave); return n; });

    async function atualizarAgora() { setAtualizando(true); await carregar(); setAtualizando(false); }

    function verNovas() {
        const destino = Math.min(Math.max(1, paginacao.totalPages), Math.floor(Math.max(0, paginacao.total - novas) / porPagina) + 1);
        if (destino === pagina) abrirNovas(fichas, vistasDesde);
        else { irParaNovas.current = true; setPagina(destino); }
    }

    function marcarVistas() { vistasAte.current = horaServidor.current; setVistasDesde(horaServidor.current); setNovas(0); }

    const comentariosAtualizados = (ficha: Ficha, comentarios: ComentarioFicha[]) =>
        setFichas(a => a.map(f => (f.id === ficha.id ? { ...f, comentarios } : f)));

    // A tela responde na hora; a lista é conferida em seguida (se o servidor
    // recusar, a recarga devolve a ficha ao estado real).
    async function alterarStatus(ficha: Ficha, novo: StatusFicha) {
        setErro('');
        setFichas(a => (status && novo !== status ? a.filter(f => f.id !== ficha.id) : a.map(f => (f.id === ficha.id ? { ...f, status: novo } : f))));
        try {
            await axios.patch(route('cadastro.fichas.status', ficha.id), { status: novo });
            avisarMenu();
            avisar(AVISO_STATUS[novo] ?? 'Ficha atualizada.');
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível atualizar a ficha.');
        }
        carregar();
    }

    async function darParecer(ficha: Ficha, parecer: Parecer) {
        setErro('');
        setFichas(a => a.map(f => (f.id === ficha.id ? { ...f, parecer, parecerPor: parecer ? auth.user.name : null, parecerEm: parecer ? new Date().toISOString() : null } : f)));
        try {
            await axios.patch(route('cadastro.fichas.parecer', ficha.id), { parecer });
            avisarMenu();
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível registrar o parecer.');
        }
        carregar();
    }

    async function excluir(ficha: Ficha) {
        if (!window.confirm(`Excluir definitivamente a ficha de "${nomeDaFicha(ficha)}"?`)) return;
        setErro('');
        try {
            await axios.delete(route('cadastro.fichas.excluir', ficha.id));
            avisarMenu();
            await carregar();
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível excluir a ficha.');
        }
    }

    async function copiarTexto(texto: string, ok: string) {
        try { await navigator.clipboard.writeText(texto); avisar(ok); }
        catch { avisar('Não foi possível copiar. Selecione o texto e copie manualmente.'); }
    }

    /** Corrige uma linha só. Devolve a mensagem de erro, ou '' quando salvou. */
    async function salvarCampo(ficha: Ficha, campo: CampoFicha, novo: string): Promise<string> {
        const bruto = valoresParaEdicao(ficha);
        if (campo.id.startsWith('extra_')) bruto.extras[campo.id] = novo; else bruto[campo.id] = novo;
        const { valores, errors } = prepararEdicao(ficha, bruto, admin);
        if (errors[campo.id]) return errors[campo.id];
        const outro = Object.entries(errors).find(([, m]) => m);
        if (outro) return `${camposDaFicha(ficha).find(c => c.id === outro[0])?.label ?? outro[0]}: ${outro[1]} Corrija em "Editar ficha".`;
        try {
            await axios.patch(route('cadastro.fichas.editar', ficha.id), valores);
            avisar('Ficha atualizada.');
            await carregar();
            return '';
        } catch (falha: any) {
            return falha?.response?.data?.errors?.[campo.id] || falha?.response?.data?.error || 'Não foi possível salvar.';
        }
    }

    async function salvarEdicao(e: FormEvent) {
        e.preventDefault();
        if (!editando) return;
        const { valores, errors } = prepararEdicao(editando.ficha, editando.valores, admin);
        setErrosEdicao(errors);
        if (Object.values(errors).some(Boolean)) return;
        setSalvando(true); setErro('');
        try {
            await axios.patch(route('cadastro.fichas.editar', editando.ficha.id), valores);
            setEditando(null);
            avisar('Ficha atualizada.');
            await carregar();
        } catch (falha: any) {
            setErrosEdicao(falha?.response?.data?.errors ?? {});
            setErro(falha?.response?.data?.error || 'Não foi possível editar a ficha.');
        } finally {
            setSalvando(false);
        }
    }

    const grupos = agrupar(fichas);
    const todosAbertos = grupos.length > 0 && grupos.every(g => abertos.has(g.chave));
    const alternarTodos = () => startTransition(() => setAbertos(todosAbertos ? new Set() : new Set(grupos.map(g => g.chave))));
    const abaAberta = ABERTAS.includes(status as StatusFicha);
    const inicio = (pagina - 1) * porPagina + 1;
    const fim = Math.min(pagina * porPagina, paginacao.total);
    const cartao = { background: p.SURFACE, border: `1px solid ${p.BORDER}` };
    const corParecer = (tom: string) => (tom === 'pode' ? p.GREEN : tom === 'nao' ? p.RED : p.BORDER);

    const Fotos = ({ ficha }: { ficha: Ficha }) => (
        (ficha.fotos.length > 0 || ficha.qtdFotos > 0 || (ficha.fotosSemEspaco ?? 0) > 0) ? (
            <div className="mt-3 flex flex-wrap items-center gap-2">
                {ficha.fotos.map((id, i) => {
                    const url = route('cadastro.fotos', id);
                    return (
                        <button key={id} type="button" onClick={() => setAmpliada({ url, nome: `${nomeDaFicha(ficha)} - foto ${i + 1}` })}
                            aria-label={`Ampliar foto ${i + 1} de ${nomeDaFicha(ficha)}`} className="overflow-hidden rounded-lg" style={{ border: `1px solid ${p.BORDER}` }}>
                            <img src={url} loading="lazy" alt={`Foto ${i + 1} de ${nomeDaFicha(ficha)}`} className="h-24 w-24 object-cover" />
                        </button>
                    );
                })}
                {ficha.qtdFotos > 0 && ficha.fotos.length === 0 && <span className="text-xs" style={{ color: p.MUTED }}>As fotos desta ficha já foram apagadas.</span>}
                {(ficha.fotosSemEspaco ?? 0) > 0 && (
                    <span className="text-xs" style={{ color: p.MUTED }}>
                        O fornecedor enviou {ficha.fotosSemEspaco === 1 ? '1 foto' : `${ficha.fotosSemEspaco} fotos`}, mas o espaço das fotos estava cheio e {ficha.fotosSemEspaco === 1 ? 'ela não foi guardada' : 'elas não foram guardadas'}. Se precisar, peça ao fornecedor.
                    </span>
                )}
            </div>
        ) : null
    );

    return (
        <AuthenticatedLayout>
            <Head title="Cadastro de produtos" />
            <div className="mx-auto w-full space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <header className="space-y-3">
                    <AbasCadastro atual="fichas" p={p} />
                    <div>
                        <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Fichas de cadastro</h1>
                        <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                            {comprador
                                ? 'Produtos enviados pelos fornecedores. Nas pendentes e em espera aparecem só as fichas em que você foi escolhido como comprador: veja os dados e as fotos e diga se o produto pode ser cadastrado.'
                                : 'Produtos enviados pelos fornecedores. Confira o parecer do comprador, cadastre no ERP e marque como cadastrada. Fichas que o comprador deixou para outra oportunidade vão para Em espera.'}
                        </p>
                    </div>
                </header>

                {erro && <div role="alert" className="rounded-lg px-4 py-3 text-sm" style={{ background: p.RED + '14', color: p.RED, border: `1px solid ${p.RED}40` }}>{erro}</div>}

                {novas > 0 && (
                    <div role="status" className="flex flex-wrap items-center gap-3 rounded-lg px-4 py-3 text-sm" style={{ background: p.ACCENT + '12', border: `1px solid ${p.ACCENT}40`, color: p.TEXT }}>
                        <Icone path={I.sino} className="h-5 w-5" />
                        <span className="flex-1">{novas === 1 ? 'Chegou 1 ficha nova' : `Chegaram ${novas} fichas novas`} desde que você abriu esta tela.</span>
                        <Botao primario p={p} onClick={verNovas}>Ver {novas === 1 ? 'ficha nova' : 'fichas novas'}</Botao>
                        <Botao p={p} onClick={marcarVistas}>Ok, já vi</Botao>
                    </div>
                )}

                {/* O link que vai para o fornecedor */}
                <section className="flex flex-col gap-3 rounded-xl p-4 sm:flex-row sm:items-center" style={cartao} aria-label="Link da ficha para fornecedores">
                    <span className="hidden h-10 w-10 shrink-0 items-center justify-center rounded-lg sm:flex" style={{ background: p.ACCENT + '14', color: p.ACCENT }}>
                        <Icone path={I.link} className="h-5 w-5" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-semibold" style={{ color: p.TEXT }}>Link da ficha para fornecedores</p>
                        <p className="text-xs" style={{ color: p.MUTED }}>Quem tem este link vê só o formulário e só consegue enviar uma ficha nova.</p>
                        <input type="text" readOnly value={linkPublico} aria-label="Link público da ficha" onFocus={e => e.target.select()}
                            className="mt-2 block w-full rounded-md px-2.5 py-1.5 text-sm" style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                    </div>
                    <div className="flex gap-2">
                        <Botao primario p={p} icone={I.copiar} onClick={() => copiarTexto(linkPublico, 'Link copiado. Envie ao fornecedor.')}>Copiar link</Botao>
                        <a href={linkPublico} target="_blank" rel="noopener noreferrer"
                            className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium" style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                            <Icone path={I.abrir} className="h-4 w-4" /> Abrir
                        </a>
                    </div>
                </section>

                <section ref={listaRef} className="rounded-xl" style={cartao}>
                    {/* Abas numa faixa que nunca quebra (rola para o lado no celular);
                        a busca divide a linha com elas só quando cabe (xl). */}
                    <div className="flex flex-col gap-3 p-4 xl:flex-row xl:items-center xl:justify-between" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                        <div className="-mx-1 flex gap-1 overflow-x-auto px-1 scrollbar-oculta" role="tablist" aria-label="Situação da ficha">
                            {ABAS.map(([valor, rotulo]) => {
                                const quantas = resumo?.abas?.[valor];
                                const ativa = status === valor;
                                return (
                                    <button key={rotulo} type="button" role="tab" aria-selected={ativa} onClick={() => trocarAba(valor)}
                                        className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition"
                                        style={ativa ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED }}>
                                        {rotulo}
                                        {!!quantas && <span className="rounded-full px-1.5 text-xs tabular-nums" style={ativa ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{quantas}</span>}
                                    </button>
                                );
                            })}
                        </div>
                        <div className="flex min-w-0 items-center gap-2">
                            <form className="flex min-w-0 flex-1 gap-2 xl:flex-none" onSubmit={e => { e.preventDefault(); setTermo(busca.trim()); setPagina(1); }}>
                                <label className="sr-only" htmlFor="fichas-busca">Buscar fichas</label>
                                <input id="fichas-busca" type="search" placeholder="Fornecedor, produto, comprador, EAN…" value={busca} onChange={e => setBusca(e.target.value)}
                                    className="min-w-0 flex-1 rounded-md px-2.5 py-1.5 text-sm outline-none xl:w-72 xl:flex-none" style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                                <button type="submit" aria-label="Buscar" className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm" style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                    <Icone path={I.buscar} className="h-4 w-4" /> <span className="hidden sm:inline">Buscar</span>
                                </button>
                            </form>
                            <button type="button" onClick={atualizarAgora} disabled={atualizando} aria-label="Atualizar"
                                title={`A lista também se atualiza sozinha a cada 30 segundos e quando você volta para esta aba.${atualizadaEm ? ` Atualizada às ${atualizadaEm.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}.` : ''}`}
                                className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm disabled:opacity-60" style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                <Icone path={I.atualizar} className={`h-4 w-4 ${atualizando ? 'motion-safe:animate-spin' : ''}`} /> <span className="hidden sm:inline">Atualizar</span>
                            </button>
                            {atualizadaEm && <span className="hidden shrink-0 whitespace-nowrap text-xs md:inline" style={{ color: p.MUTED }}>Atualizada às {atualizadaEm.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}</span>}
                        </div>
                    </div>

                    {abaAberta && (
                        <div className="flex items-center gap-2 overflow-x-auto px-4 py-3 scrollbar-oculta" role="group" aria-label="Filtrar pelo parecer do comprador" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                            <span className="shrink-0 whitespace-nowrap text-xs font-medium" style={{ color: p.MUTED }}>Parecer do comprador:</span>
                            {filtrosParecer(comprador).map(([valor, rotulo]) => {
                                const quantas = valor ? resumo?.pareceres?.[valor] : resumo?.pareceres?.todas;
                                const ativo = parecerFiltro === valor;
                                const cor = valor === 'pode' ? p.GREEN : valor === 'nao' ? p.RED : p.ACCENT;
                                return (
                                    <button key={valor || 'todas'} type="button" aria-pressed={ativo} onClick={() => { setParecerFiltro(valor); setPagina(1); }}
                                        className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium transition"
                                        style={ativo ? { background: cor + '1f', color: cor, border: `1px solid ${cor}66` } : { color: p.MUTED, border: `1px solid ${p.BORDER}` }}>
                                        {rotulo}{quantas !== undefined && <span className="tabular-nums">{quantas}</span>}
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    {fichas.length > 0 && (
                        <div className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm" style={{ color: p.MUTED }}>
                            <span>{paginacao.total === 1 ? '1 ficha' : `${paginacao.total} fichas`}{paginacao.totalPages > 1 ? ` · mostrando ${inicio}–${fim}` : ''}</span>
                            <label className="ml-auto flex items-center gap-2 text-xs">Por página
                                <select value={porPagina} onChange={e => trocarTamanho(Number(e.target.value))} className="rounded-md px-2 py-1 text-xs" style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }}>
                                    {TAMANHOS.map(t => <option key={t} value={t}>{t}</option>)}
                                </select>
                            </label>
                            <button type="button" onClick={alternarTodos} className="rounded-md px-2.5 py-1 text-xs" style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                {todosAbertos ? 'Fechar todos' : 'Abrir todos'}
                            </button>
                        </div>
                    )}

                    {carregando && fichas.length === 0 ? (
                        <p className="px-4 py-10 text-center text-sm" role="status" style={{ color: p.MUTED }}>Carregando fichas…</p>
                    ) : fichas.length === 0 ? (
                        <p className="px-4 py-10 text-center text-sm" style={{ color: p.MUTED }}>
                            Nenhuma ficha {status ? ROTULO_STATUS[status].toLowerCase() : 'encontrada'}
                            {abaAberta && parecerFiltro ? ` ${DESCRICAO_PARECER[parecerFiltro]}` : ''}{comprador && abaAberta ? ' para você' : ''}{termo ? ' para essa busca' : ''}.
                        </p>
                    ) : (
                        <div className={`space-y-2 px-4 pb-4 transition-opacity ${carregando ? 'opacity-60' : ''}`} aria-busy={carregando}>
                            {grupos.map(g => {
                                const aberto = abertos.has(g.chave);
                                const painelId = `grupo-${g.chave.replace(/[^a-z0-9]/gi, '-')}`;
                                const novasAqui = g.fichas.filter(f => chegouDepois(f, vistasDesde, comprador)).length;
                                const par = parecerDoGrupo(g.fichas);
                                const chamaAtencao = par.tom && par.chama && !comprador && !aberto;
                                return (
                                    <section key={g.chave} className="overflow-hidden rounded-lg"
                                        style={{ border: `1px solid ${par.tom ? corParecer(par.tom) + '80' : p.BORDER}`, background: par.tom ? corParecer(par.tom) + '0a' : p.SURFACE }}>
                                        <h3>
                                            <button type="button" aria-expanded={aberto} aria-controls={painelId} onClick={() => alternarGrupo(g.chave)}
                                                className={`flex w-full flex-wrap items-center gap-3 px-4 py-3 text-left ${chamaAtencao ? 'motion-safe:animate-pulse' : ''}`}>
                                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold" style={{ background: p.ACCENT + '1a', color: p.ACCENT }}>
                                                    {g.razao.trim().charAt(0).toUpperCase()}
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <strong className="block truncate text-sm" style={{ color: p.TEXT }}>{g.razao}</strong>
                                                    <span className="block text-xs" style={{ color: p.MUTED }}>
                                                        Comprador: {g.comprador ? <b style={{ color: p.TEXT }}>{g.comprador}</b> : 'não definido'}{g.cnpj ? ` · CNPJ ${g.cnpj}` : ''}
                                                    </span>
                                                </span>
                                                {par.pode > 0 && <Etiqueta cor={p.GREEN}>{par.pode} {par.pode === 1 ? 'liberada' : 'liberadas'}</Etiqueta>}
                                                {par.nao > 0 && <Etiqueta cor={p.RED}>{par.nao} não {par.nao === 1 ? 'liberada' : 'liberadas'}</Etiqueta>}
                                                {novasAqui > 0 && <Etiqueta cor={p.ACCENT}>{novasAqui} {novasAqui === 1 ? 'nova' : 'novas'}</Etiqueta>}
                                                <Etiqueta cor={p.MUTED}>{g.fichas.length} {g.fichas.length === 1 ? 'ficha' : 'fichas'}</Etiqueta>
                                                <span style={{ color: p.MUTED }} className={`transition-transform ${aberto ? 'rotate-180' : ''}`}><Icone path={I.seta} className="h-5 w-5" /></span>
                                            </button>
                                        </h3>
                                        {aberto && (
                                            <ul id={painelId} className="space-y-3 px-4 pb-4">
                                                {g.fichas.map(f => {
                                                    const tomFicha = ABERTAS.includes(f.status) && f.parecer ? f.parecer : '';
                                                    const descricao = camposDaFicha(f).find(c => c.id === 'descricao');
                                                    return (
                                                        <li key={f.id} id={`ficha-${f.id}`} className="rounded-lg p-4" style={{ ...cartao, borderColor: tomFicha ? corParecer(tomFicha) + '80' : p.BORDER }}>
                                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                                <div className="min-w-0 text-base font-semibold" style={{ color: p.TEXT }}>
                                                                    {descricao
                                                                        ? <ValorEditavel ficha={f} campo={descricao} onSalvar={salvarCampo} somenteLeitura={!podeTratar} p={p}>{nomeDaFicha(f)}</ValorEditavel>
                                                                        : nomeDaFicha(f)}
                                                                </div>
                                                                <div className="flex items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                                                                    {chegouDepois(f, vistasDesde, comprador) && <Etiqueta cor={p.ACCENT}>Nova</Etiqueta>}
                                                                    <Etiqueta cor={f.status === 'espera' ? p.AMBER : f.status === 'cadastrado' ? p.GREEN : f.status === 'rejeitado' ? p.RED : p.MUTED}>{ROTULO_STATUS[f.status]}</Etiqueta>
                                                                    <span>{dataHora(f.createdAt)}</span>
                                                                </div>
                                                            </div>

                                                            {f.parecer && (
                                                                <p className="mt-2 flex items-center gap-2 rounded-md px-3 py-2 text-sm"
                                                                    style={{ background: corParecer(f.parecer) + '14', color: corParecer(f.parecer) }}>
                                                                    <Icone path={f.parecer === 'pode' ? I.check : I.x} className="h-4 w-4 shrink-0" />
                                                                    <span>
                                                                        <strong>{f.parecer === 'pode' ? 'Liberada para cadastro pelo comprador' : 'Comprador pediu para não cadastrar'}</strong>
                                                                        {(f.parecerPor || f.parecerEm) && <span style={{ color: p.MUTED }}> · {[f.parecerPor, f.parecerEm && dataHora(f.parecerEm)].filter(Boolean).join(' em ')}</span>}
                                                                    </span>
                                                                </p>
                                                            )}

                                                            {comprador && <Fotos ficha={f} />}

                                                            <dl className="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                                                {camposDaFicha(f).filter(c => c.id !== 'descricao').map(c => {
                                                                    const v = valorDoCampo(f, c);
                                                                    const vazio = v === undefined || v === null || v === '';
                                                                    return (
                                                                        <div key={c.id} className="min-w-0">
                                                                            <dt className="text-xs" style={{ color: p.MUTED }}>{c.label}</dt>
                                                                            <dd style={{ color: p.TEXT }}>
                                                                                <ValorEditavel ficha={f} campo={c} onSalvar={salvarCampo} somenteLeitura={!podeTratar} p={p}>
                                                                                    {vazio ? <span style={{ color: p.MUTED }}>—</span> : c.id === 'custo' ? formatarMoeda(v) : String(v)}
                                                                                </ValorEditavel>
                                                                            </dd>
                                                                        </div>
                                                                    );
                                                                })}
                                                            </dl>

                                                            {!comprador && <Fotos ficha={f} />}
                                                            {f.observacao && <p className="mt-3 whitespace-pre-line text-sm" style={{ color: p.TEXT }}><strong>Observações:</strong> {f.observacao}</p>}
                                                            {f.tratadoPor && <p className="mt-2 text-xs" style={{ color: p.MUTED }}>{ROTULO_STATUS[f.status]} por {f.tratadoPor} em {dataHora(f.tratadoEm)}</p>}

                                                            <ComentariosFicha ficha={f} meuId={auth.user.id} admin={admin} aberto={comentandoId === f.id}
                                                                onFechar={() => setComentandoId(null)} onAtualizar={comentariosAtualizados} p={p} />

                                                            <div className="mt-4 flex flex-wrap gap-2">
                                                                {comprador ? (
                                                                    <>
                                                                        <Botao p={p} icone={I.check} primario={f.parecer === 'pode'} aria-pressed={f.parecer === 'pode'} onClick={() => darParecer(f, f.parecer === 'pode' ? '' : 'pode')}>Pode cadastrar</Botao>
                                                                        <Botao p={p} icone={I.x} primario={f.parecer === 'nao'} aria-pressed={f.parecer === 'nao'} onClick={() => darParecer(f, f.parecer === 'nao' ? '' : 'nao')}>Não cadastrar</Botao>
                                                                    </>
                                                                ) : null}
                                                                <Botao p={p} icone={I.copiar} onClick={() => copiarTexto(textoDaFicha(f), 'Dados da ficha copiados.')}>Copiar dados</Botao>
                                                                <Botao p={p} icone={I.comentar} aria-expanded={comentandoId === f.id} onClick={() => setComentandoId(a => (a === f.id ? null : f.id))}>Comentar</Botao>
                                                                {podeTratar && (
                                                                    <>
                                                                        <Botao p={p} icone={I.lapis} onClick={() => { setErrosEdicao({}); setEditando({ ficha: f, valores: valoresParaEdicao(f) }); }}>Editar ficha</Botao>
                                                                        {ABERTAS.includes(f.status) ? (
                                                                            <>
                                                                                <Botao primario p={p} icone={I.check} onClick={() => alterarStatus(f, 'cadastrado')}>Marcar como cadastrada</Botao>
                                                                                {f.status === 'pendente'
                                                                                    ? <Botao p={p} icone={I.espera} onClick={() => alterarStatus(f, 'espera')} title="Para quando o comprador deixou a ficha para outra oportunidade. Ela sai das pendentes e para de avisar.">Pôr em espera</Botao>
                                                                                    : <Botao p={p} icone={I.voltar} onClick={() => alterarStatus(f, 'pendente')}>Voltar para pendentes</Botao>}
                                                                                <Botao p={p} icone={I.x} onClick={() => alterarStatus(f, 'rejeitado')}>Rejeitar</Botao>
                                                                            </>
                                                                        ) : <Botao p={p} icone={I.voltar} onClick={() => alterarStatus(f, 'pendente')}>Reabrir</Botao>}
                                                                    </>
                                                                )}
                                                                {admin && (
                                                                    <button type="button" onClick={() => excluir(f)} aria-label={`Excluir ficha de ${nomeDaFicha(f)}`}
                                                                        className="ml-auto rounded-md p-2 transition hover:opacity-80" style={{ color: p.RED }}>
                                                                        <Icone path={I.lixeira} className="h-4 w-4" />
                                                                    </button>
                                                                )}
                                                            </div>
                                                        </li>
                                                    );
                                                })}
                                            </ul>
                                        )}
                                    </section>
                                );
                            })}
                        </div>
                    )}

                    {fichas.length > 0 && paginacao.totalPages > 1 && (
                        <nav className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm" aria-label="Páginas das fichas" style={{ borderTop: `1px solid ${p.BORDER}`, color: p.MUTED }}>
                            <span>Página {pagina} de {paginacao.totalPages}</span>
                            <div className="flex flex-wrap items-center gap-1">
                                <button type="button" disabled={pagina <= 1} onClick={() => irParaPagina(pagina - 1)} className="rounded-md px-2.5 py-1 disabled:opacity-40" style={{ border: `1px solid ${p.BORDER}`, color: p.TEXT }}>Anterior</button>
                                {paginasVisiveis(pagina, paginacao.totalPages).map(item => (typeof item === 'string'
                                    ? <span key={item} aria-hidden="true">…</span>
                                    : <button key={item} type="button" aria-label={`Página ${item}`} aria-current={item === pagina ? 'page' : undefined} onClick={() => irParaPagina(item)}
                                        className="min-w-[2rem] rounded-md px-2 py-1 tabular-nums" style={item === pagina ? { background: p.ACCENT, color: '#fff' } : { border: `1px solid ${p.BORDER}`, color: p.TEXT }}>{item}</button>))}
                                <button type="button" disabled={pagina >= paginacao.totalPages} onClick={() => irParaPagina(pagina + 1)} className="rounded-md px-2.5 py-1 disabled:opacity-40" style={{ border: `1px solid ${p.BORDER}`, color: p.TEXT }}>Próxima</button>
                            </div>
                        </nav>
                    )}
                </section>
            </div>

            {editando && (
                <div className="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label="Editar ficha de cadastro">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setEditando(null)} />
                    <form onSubmit={salvarEdicao} className="relative flex max-h-[92dvh] w-full flex-col rounded-t-2xl sm:max-w-3xl sm:rounded-2xl" style={cartao}>
                        <div className="px-5 pb-3 pt-5" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                            <h2 className="text-base font-semibold" style={{ color: p.TEXT }}>Editar ficha</h2>
                            <p className="mt-1 text-xs" style={{ color: p.MUTED }}>Os dados alterados ficam registrados na ficha recebida. Fotos e situação são tratados separadamente.</p>
                        </div>
                        <div className="grid gap-3 overflow-y-auto px-5 py-4 sm:grid-cols-2">
                            {camposDaFicha(editando.ficha).map(c => {
                                const extra = c.id.startsWith('extra_');
                                const valor = String(extra ? editando.valores.extras?.[c.id] ?? '' : editando.valores[c.id] ?? '');
                                const mudar = (novo: string) => setEditando(a => a && ({ ...a, valores: extra ? { ...a.valores, extras: { ...a.valores.extras, [c.id]: novo } } : { ...a.valores, [c.id]: novo } }));
                                return (
                                    <label key={c.id} className={`block text-sm ${c.fullRow || c.id === 'descricao' ? 'sm:col-span-2' : ''}`} style={{ color: p.MUTED }}>
                                        <span className="mb-1 block font-medium">{c.label}{c.required ? ' *' : ''}</span>
                                        <CampoEntrada campo={c} valor={valor} onChange={mudar} p={p} />
                                        {DICAS_CAMPO[c.id] && <span className="mt-1 block text-xs">{DICAS_CAMPO[c.id]}</span>}
                                        {errosEdicao[c.id] && <span className="mt-1 block text-xs" style={{ color: p.RED }}>{errosEdicao[c.id]}</span>}
                                    </label>
                                );
                            })}
                            <label className="block text-sm sm:col-span-2" style={{ color: p.MUTED }}>
                                <span className="mb-1 block font-medium">Observações</span>
                                <textarea maxLength={2000} rows={3} value={editando.valores.observacao ?? ''}
                                    onChange={e => setEditando(a => a && ({ ...a, valores: { ...a.valores, observacao: e.target.value } }))}
                                    className="block w-full rounded-md px-2.5 py-1.5 text-sm outline-none" style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                            </label>
                        </div>
                        <div className="flex justify-end gap-2 px-5 py-4" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                            <button type="button" onClick={() => setEditando(null)} className="rounded-md px-4 py-2 text-sm" style={{ color: p.MUTED }}>Cancelar</button>
                            <button type="submit" disabled={salvando} className="rounded-md px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                                {salvando ? 'Salvando…' : 'Salvar ficha'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {ampliada && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label="Foto ampliada">
                    <div className="absolute inset-0 bg-black/70" onClick={() => setAmpliada(null)} />
                    <div className="relative flex max-h-full flex-col items-center gap-3">
                        <img src={ampliada.url} alt="Foto ampliada do produto" className="max-h-[80dvh] max-w-full rounded-lg object-contain" />
                        <div className="flex gap-2">
                            <a href={ampliada.url} download={ampliada.nome} className="inline-flex items-center gap-1.5 rounded-md bg-white px-3 py-1.5 text-sm font-medium text-gray-900">
                                <Icone path={I.baixar} className="h-4 w-4" /> Baixar
                            </a>
                            <button type="button" autoFocus onClick={() => setAmpliada(null)} className="inline-flex items-center gap-1.5 rounded-md bg-white px-3 py-1.5 text-sm font-medium text-gray-900">
                                <Icone path={I.x} className="h-4 w-4" /> Fechar
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

function Etiqueta({ cor, children }: { cor: string; children: ReactNode }) {
    return (
        <span className="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-medium tabular-nums" style={{ background: cor + '1a', color: cor, border: `1px solid ${cor}40` }}>
            {children}
        </span>
    );
}
