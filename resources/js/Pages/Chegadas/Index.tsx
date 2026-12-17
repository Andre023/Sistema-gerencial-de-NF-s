import { ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { addDays, format, parseISO, subDays } from 'date-fns';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import Modal from '@/Components/painel/Modal';
import CardBadge from '@/Components/painel/CardBadge';
import { Card } from '@/types';

/*
 * Chegadas — a planilha de chegada dos caminhões dentro do sistema.
 *
 * Fase 1 (nota): sai sozinha da tela de Notas. Lançar nota como "Caminhão na
 * porta" → nota pendente (amarelo); o pré-lote liberar → aguardando
 * recebimento (azul); cancelar → recusada ou recolhida (vermelho).
 * Fase 2 (recebimento): quem tem "Caminhões: pode mexer" no perfil de acesso
 * marca o início (salmão) e o fim (verde); quem só tem "Caminhões" só vê.
 * Só entra caminhão que o recebimento lançou (ver ChegadasDoDia).
 *
 * Uma linha por caminhão: notas do mesmo fornecedor lançadas com até
 * `janela` minutos uma da outra (ver App\Support\Chegadas\ChegadasDoDia).
 */

type Estado = 'pendente' | 'cancelada' | 'aguardando' | 'iniciado' | 'recebida';

interface NotaDaChegada {
    id: number;
    /** null com a opção "não mostrar o número das notas" (Configurações › Caminhões). */
    numero: string | null;
    fornecedor: string;
    loja: number;
    chegou_em: string;
    liberada_em: string | null;
    liberada_por: string | null;
    cancelada_em: string | null;
    cancelada_por: string | null;
    motivo: string | null;
    cards: Card[];
}

interface Caminhao {
    chave: string;
    recebimento_id: number | null;
    fornecedor: string;
    chegou_em: string;
    estado: Estado;
    fase: 1 | 2;
    notas: NotaDaChegada[];
    lojas: number[];
    liberada_em: string | null;
    /** Quando ficou pronto para a doca: a última liberação, ou a chegada se já vinha liberada (antecipada). */
    pronta_em: string | null;
    conferente: string | null;
    iniciado_em: string | null;
    iniciado_por: string | null;
    recebido_em: string | null;
    recebido_por: string | null;
}

interface Props {
    data: string;
    hoje: string;
    lojas: number[];
    chegadas: Caminhao[];
    /** Os conferentes ativos (Configurações › Conferentes), para os botões do "Iniciar recebimento". */
    conferentes: { id: number; nome: string }[];
    janela: number;
    opcoes: Opcoes;
    /** O filtro de lojas fixado na conta de quem está usando (vazio = todas). */
    lojasFixas: number[];
}

/** Configurações › Caminhões. */
interface Opcoes {
    /** O "Iniciar recebimento" mostra as notas com caixinhas (confirmar, tirar, juntar). */
    notasNoInicio: boolean;
    esconderNumeros: boolean;
    /** "Começar do zero": só entra o que chegou a partir daqui. */
    comecaEm: string | null;
}

interface Cor { fundo: string; texto: string; borda: string; ponto: string }

/** As cores combinadas: amarelo, vermelho e azul na Fase 1; salmão (bem claro) e verde na Fase 2. */
const CORES: Record<Estado, { claro: Cor; escuro: Cor }> = {
    pendente: {
        claro:  { fundo: '#fff4bf', texto: '#7d4e00', borda: '#d4a72c', ponto: '#bf8700' },
        escuro: { fundo: 'rgba(210,153,34,0.14)', texto: '#e3b341', borda: 'rgba(210,153,34,0.45)', ponto: '#d29922' },
    },
    cancelada: {
        claro:  { fundo: '#ffdcd9', texto: '#a40e26', borda: '#ff8182', ponto: '#cf222e' },
        escuro: { fundo: 'rgba(248,81,73,0.14)', texto: '#ff7b72', borda: 'rgba(248,81,73,0.45)', ponto: '#f85149' },
    },
    aguardando: {
        claro:  { fundo: '#dbeeff', texto: '#0550ae', borda: '#54aeff', ponto: '#0969da' },
        escuro: { fundo: 'rgba(47,129,247,0.14)', texto: '#79c0ff', borda: 'rgba(47,129,247,0.45)', ponto: '#2f81f7' },
    },
    iniciado: {
        claro:  { fundo: '#fff5ef', texto: '#8a3a12', borda: '#f6c1a6', ponto: '#f4a07a' },
        escuro: { fundo: 'rgba(227,149,74,0.12)', texto: '#f0b27a', borda: 'rgba(227,149,74,0.4)', ponto: '#e3954a' },
    },
    recebida: {
        claro:  { fundo: '#d8f5de', texto: '#116329', borda: '#4ac26b', ponto: '#1a7f37' },
        escuro: { fundo: 'rgba(63,185,80,0.14)', texto: '#56d364', borda: 'rgba(63,185,80,0.45)', ponto: '#3fb950' },
    },
};

const ROTULO: Record<Estado, string> = {
    pendente: 'Nota pendente',
    cancelada: 'Recusada ou recolhida',
    aguardando: 'Aguardando recebimento',
    iniciado: 'Recebimento iniciado',
    recebida: 'Nota recebida',
};

const DESCRICAO: Record<Estado, string> = {
    pendente: 'lançada como caminhão na porta, esperando o pré-lote liberar',
    cancelada: 'cancelada na tela de Notas, com o motivo',
    aguardando: 'liberada pelo pré-lote, esperando a doca',
    iniciado: 'alguém começou a conferir e descarregar',
    recebida: 'recebimento terminado, com a hora do fim',
};

const FASE_1: Estado[] = ['pendente', 'cancelada', 'aguardando'];
const FASE_2: Estado[] = ['iniciado', 'recebida'];


const hora = (iso: string | null) => (iso ? format(parseISO(iso), 'HH:mm') : '—');
const minutos = (de: string | null, ate: string | number | null) =>
    de && ate !== null ? Math.max(0, Math.round(((typeof ate === 'number' ? ate : parseISO(ate).getTime()) - parseISO(de).getTime()) / 60000)) : 0;
const duracao = (m: number) => (m < 60 ? `${m} min` : `${Math.floor(m / 60)}h${m % 60 ? String(m % 60).padStart(2, '0') : ''}`);
const ha = (m: number) => (m < 1 ? 'agora mesmo' : `há ${duracao(m)}`);
const loja2 = (l: number) => String(l).padStart(2, '0');
const media = (xs: number[]) => (xs.length ? duracao(Math.round(xs.reduce((a, b) => a + b, 0) / xs.length)) : '—');

const avisar = (msg: { sucesso?: string; erro?: string }) =>
    document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: msg }));


export default function Chegadas({ data, hoje, lojas, chegadas, conferentes, janela, opcoes: opcoesIniciais, lojasFixas }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { can } = usePage().props.auth;
    const cor = (e: Estado) => (isDark ? CORES[e].escuro : CORES[e].claro);

    const [lista, setLista] = useState<Caminhao[]>(chegadas);
    useEffect(() => setLista(chegadas), [chegadas]);

    // As opções vêm junto com cada lista nova: mudou em Configurações, vale aqui na hora.
    const [opcoes, setOpcoes] = useState<Opcoes>(opcoesIniciais);
    useEffect(() => setOpcoes(opcoesIniciais), [opcoesIniciais]);

    // O filtro de lojas fica fixado na CONTA (não no navegador): toda vez que a
    // pessoa entra, em qualquer computador, vê só as lojas dela. Cada mudança
    // é guardada logo em seguida.
    const [lojasSel, setLojasSel] = useState<number[]>(() => lojasFixas.filter(l => lojas.includes(l)));
    const [filtroSalvo, setFiltroSalvo] = useState<'ok' | 'salvando' | 'erro'>('ok');
    const primeiraVez = useRef(true);
    useEffect(() => {
        if (primeiraVez.current) { primeiraVez.current = false; return; }
        setFiltroSalvo('salvando');
        const t = setTimeout(() => {
            window.axios.post(route('chegadas.filtro'), { lojas: lojasSel })
                .then(() => setFiltroSalvo('ok'))
                .catch(() => setFiltroSalvo('erro'));
        }, 400);
        return () => clearTimeout(t);
    }, [lojasSel]);

    const [filtro1, setFiltro1] = useState<Estado | null>(null);
    const [filtro2, setFiltro2] = useState<Estado | null>(null);
    const [ocupado, setOcupado] = useState<string | null>(null);
    const [iniciando, setIniciando] = useState<Caminhao | null>(null);
    const [conferenteId, setConferenteId] = useState<number | null>(null);
    /** As notas marcadas no "Iniciar recebimento" (com a opção de mostrar as notas). */
    const [marcadas, setMarcadas] = useState<number[]>([]);

    const ehHoje = data === hoje;

    // O relógio dos "há X min": anda sozinho com a tela aberta.
    const [agora, setAgora] = useState(() => Date.now());
    useEffect(() => {
        const t = setInterval(() => setAgora(Date.now()), 30000);
        return () => clearInterval(t);
    }, []);

    // ── Ao vivo ──────────────────────────────────────────────────────────────
    // A Fase 1 muda quando uma nota muda (canal `notas`); a Fase 2, pelo canal
    // `chegadas`. Nos dois casos a tela busca a lista do dia de novo pelo
    // endereço leve, com uma espera curta e aleatória para várias telas
    // abertas não baterem no servidor no mesmo instante. A cada 2 minutos
    // (com a aba visível) busca de novo, para o caso de o tempo real cair.
    const dataRef = useRef(data);
    dataRef.current = data;

    const recarregar = useCallback(async () => {
        try {
            const { data: r } = await window.axios.get(route('chegadas.dados', { data: dataRef.current }));
            setLista(r.chegadas ?? []);
            if (r.opcoes) setOpcoes(r.opcoes);
        } catch { /* fica o que está na tela */ }
    }, []);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const buscar = () => {
            clearTimeout(timer);
            timer = setTimeout(recarregar, 300 + Math.random() * 1500);
        };

        const canal = window.Echo.private('chegadas');
        canal.listen('.ChegadasAtualizadas', buscar);
        const notas = can.verFila ? window.Echo.private('notas') : null;
        notas?.listen('.NotaAtualizada', buscar);

        const intervalo = setInterval(() => { if (document.visibilityState === 'visible') recarregar(); }, 120000);
        const voltou = () => { if (document.visibilityState === 'visible') buscar(); };
        document.addEventListener('visibilitychange', voltou);

        return () => {
            canal.stopListening('.ChegadasAtualizadas', buscar);
            notas?.stopListening('.NotaAtualizada', buscar);
            clearTimeout(timer);
            clearInterval(intervalo);
            document.removeEventListener('visibilitychange', voltou);
        };
    }, [recarregar, can.verFila]);

    // ── Filtro de lojas ──────────────────────────────────────────────────────
    const daLoja = useMemo(
        () => (lojasSel.length ? lista.filter(c => c.lojas.some(l => lojasSel.includes(l))) : lista),
        [lista, lojasSel],
    );
    const f1 = daLoja.filter(c => c.fase === 1);
    const f2 = daLoja.filter(c => c.fase === 2);
    const aguardando = f1.filter(c => c.estado === 'aguardando');
    const proximo = aguardando[0] ?? null;

    const fase1 = filtro1 ? f1.filter(c => c.estado === filtro1) : f1;
    const fase2 = (filtro2 ? f2.filter(c => c.estado === filtro2) : f2).slice().sort((a, b) => {
        const ia = a.estado === 'iniciado' ? 0 : 1, ib = b.estado === 'iniciado' ? 0 : 1;
        if (ia !== ib) return ia - ib;
        return a.estado === 'iniciado'
            ? (a.iniciado_em ?? '').localeCompare(b.iniciado_em ?? '')
            : (b.recebido_em ?? '').localeCompare(a.recebido_em ?? '');
    });

    const esperas = daLoja.filter(c => c.iniciado_em && c.pronta_em).map(c => minutos(c.pronta_em, c.iniciado_em));
    const recebimentos = daLoja.filter(c => c.estado === 'recebida').map(c => minutos(c.iniciado_em, c.recebido_em));

    // ── Ações ────────────────────────────────────────────────────────────────
    const agir = async (chave: string, url: string, corpo: Record<string, unknown> = {}) => {
        setOcupado(chave);
        try {
            const { data: r } = await window.axios.post(url, corpo);
            setLista(r.chegadas ?? []);
            if (r.opcoes) setOpcoes(r.opcoes);
            avisar({ sucesso: r.mensagem });
            return true;
        } catch (e: any) {
            const r = e?.response?.data;
            if (r?.chegadas) setLista(r.chegadas);
            if (r?.opcoes) setOpcoes(r.opcoes);
            avisar({ erro: r?.erro ?? r?.message ?? 'Não foi possível salvar. Tente de novo.' });
            return false;
        } finally {
            setOcupado(null);
        }
    };

    const confirmarInicio = async () => {
        if (!iniciando) return;
        const notas = opcoes.notasNoInicio ? marcadas : iniciando.notas.map(n => n.id);
        const ok = await agir(iniciando.chave, route('chegadas.iniciar'), { data, notas, conferente_id: conferenteId });
        if (ok) setIniciando(null);
        // Recusado: a lista de conferentes pode ter mudado (alguém desativou
        // ou apagou em Configurações). Busca a lista nova sem recarregar a tela.
        else router.reload({ only: ['conferentes'] });
    };

    // O escolhido saiu da lista nova: desmarca, para a pessoa escolher de novo.
    useEffect(() => {
        if (conferenteId !== null && !conferentes.some(c => c.id === conferenteId)) setConferenteId(null);
    }, [conferentes, conferenteId]);

    const abrirInicio = (c: Caminhao) => { setConferenteId(null); setMarcadas(c.notas.map(n => n.id)); setIniciando(c); };
    const alternarNota = (id: number) => setMarcadas(m => (m.includes(id) ? m.filter(x => x !== id) : [...m, id]));

    // Outras linhas azuis, para juntar notas de outro fornecedor que veio no mesmo caminhão.
    const outrasAzuis = iniciando ? lista.filter(c => c.estado === 'aguardando' && c.recebimento_id === null && c.chave !== iniciando.chave) : [];
    const todasAsNotas = iniciando ? [...iniciando.notas, ...outrasAzuis.flatMap(c => c.notas)] : [];
    const ativasMarcadas = todasAsNotas.filter(n => marcadas.includes(n.id) && !n.cancelada_em).length;

    const irParaDia = (d: string) => router.get(route('chegadas.index'), d === hoje ? {} : { data: d }, { preserveScroll: false });

    const alternarLoja = (l: number) => setLojasSel(s => (s.includes(l) ? s.filter(x => x !== l) : [...s, l].sort((a, b) => a - b)));

    const excelUrl = route('chegadas.excel', { data, lojas: lojasSel });

    // ── O que cada linha mostra ──────────────────────────────────────────────
    const tempoDe = (c: Caminhao): { texto: string; cor: string; forte: boolean } => {
        const desde = (iso: string | null, rotulo: string, pintar: boolean) => {
            if (!ehHoje) return { texto: `${rotulo} desde ${hora(iso)}`, cor: p.TEXT, forte: false };
            const m = minutos(iso, agora);
            const corTempo = pintar && m >= 60 ? (isDark ? '#ff7b72' : '#a40e26') : pintar && m >= 30 ? (isDark ? '#e3b341' : '#7d4e00') : p.TEXT;
            return { texto: `${rotulo} ${ha(m)}`, cor: corTempo, forte: pintar && m >= 30 };
        };
        switch (c.estado) {
            case 'pendente': return desde(c.chegou_em, 'na porta', true);
            case 'aguardando': return desde(c.pronta_em, 'esperando a doca', true);
            case 'iniciado': return desde(c.iniciado_em, 'recebendo', false);
            case 'recebida': return {
                texto: `esperou ${duracao(minutos(c.pronta_em, c.iniciado_em))} · recebimento ${duracao(minutos(c.iniciado_em, c.recebido_em))}`,
                cor: p.TEXT, forte: false,
            };
            default: {
                const cancelada = c.notas.find(n => n.cancelada_em);
                return { texto: `cancelada às ${hora(cancelada?.cancelada_em ?? null)}`, cor: p.MUTED, forte: false };
            }
        }
    };

    const detalheDe = (c: Caminhao): { texto: string; cards: Card[] } => {
        if (c.estado === 'pendente') {
            const ativas = c.notas.filter(n => !n.cancelada_em);
            const faltam = ativas.filter(n => !n.liberada_em);
            const cards = faltam.flatMap(n => n.cards);
            let texto = cards.length ? 'divergência aberta no pré-lote' : 'aguardando análise do pré-lote';
            if (ativas.length > faltam.length && !opcoes.esconderNumeros) texto += ` (${ativas.length - faltam.length} de ${ativas.length} notas já liberadas)`;
            return { texto, cards };
        }
        if (c.estado === 'cancelada') {
            const n = c.notas.find(x => x.cancelada_em);
            return { texto: `${n?.motivo?.trim() || 'cancelada sem motivo escrito'}${n?.cancelada_por ? ` · por ${n.cancelada_por}` : ''}`, cards: [] };
        }
        if (c.estado === 'aguardando') {
            const por = c.notas.map(n => n.liberada_por).find(Boolean);
            const noDia = c.liberada_em?.slice(0, 10) === data;
            const quando = noDia || !c.liberada_em ? `liberada às ${hora(c.liberada_em)}` : `liberada no pré-lote em ${format(parseISO(c.liberada_em), 'dd/MM')}`;
            return { texto: `${quando}${por ? ` por ${por}` : ''}`, cards: [] };
        }
        return { texto: '', cards: [] };
    };

    // Com "não mostrar o número das notas" (o padrão), a linha diz só de quais lojas:
    // o que importa é o caminhão, não quantas notas ele trouxe.
    const notasTexto = (c: Caminhao) => {
        if (c.notas.some(n => n.numero === null)) {
            return `${c.lojas.length === 1 ? 'Loja' : 'Lojas'} ${c.lojas.map(loja2).join(', ')}`;
        }
        return c.notas.map(n => `NF ${n.numero} · Loja ${loja2(n.loja)}${n.cancelada_em ? ' (cancelada)' : ''}`).join(', ');
    };

    /** Uma nota na lista de caixinhas do "Iniciar recebimento". */
    const notaNaLista = (n: NotaDaChegada, comFornecedor: boolean) => {
        const on = marcadas.includes(n.id);
        return (
            <label key={n.id} className="flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm cursor-pointer"
                style={{ background: on ? p.ACCENT + '14' : p.SURFACE, border: `1px solid ${on ? p.ACCENT : p.BORDER}`, color: p.TEXT }}>
                <input type="checkbox" checked={on} onChange={() => alternarNota(n.id)} className="rounded" />
                <span className="min-w-0 flex-1">
                    {comFornecedor && <span className="font-medium">{n.fornecedor} · </span>}
                    {n.numero !== null && <>NF {n.numero} · </>}Loja {loja2(n.loja)}
                    <span style={{ color: p.MUTED }}> · chegou {hora(n.chegou_em)}</span>
                    {n.cancelada_em && <span style={{ color: p.MUTED }}> (cancelada)</span>}
                </span>
            </label>
        );
    };

    // ── Peças de tela ────────────────────────────────────────────────────────
    const pilula = (estado: Estado, texto?: string) => {
        const k = cor(estado);
        return (
            <span className="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[13px] font-semibold whitespace-nowrap"
                style={{ background: p.SURFACE, color: k.texto, border: `1px solid ${k.borda}` }}>
                <span className="w-2 h-2 rounded-full" style={{ background: k.ponto }} />
                {texto ?? ROTULO[estado]}
            </span>
        );
    };

    const chips = (l: Caminhao[], estados: Estado[], ativo: Estado | null, mudar: (e: Estado | null) => void) => (
        <div className="flex flex-wrap gap-1.5 sm:ml-auto">
            {estados.map(e => {
                const on = ativo === e, k = cor(e);
                return (
                    <button key={e} type="button" onClick={() => mudar(on ? null : e)} aria-pressed={on}
                        title={on ? 'Mostrar todas' : `Mostrar só: ${ROTULO[e]}`}
                        className="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-[13px] font-medium transition"
                        style={{ background: on ? k.fundo : p.SURFACE, color: on ? k.texto : p.TEXT, border: `1px solid ${on ? k.ponto : p.BORDER}` }}>
                        <span className="w-2 h-2 rounded-full" style={{ background: k.ponto }} />
                        {ROTULO[e]}
                        <span className="font-bold">{l.filter(c => c.estado === e).length}</span>
                    </button>
                );
            })}
        </div>
    );

    const botao = (tipo: 'pri' | 'ok' | 'fant', rotulo: string, onClick: () => void, desligado: boolean) => {
        const estilo = tipo === 'pri' ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` }
            : tipo === 'ok' ? { background: isDark ? '#238636' : '#1f883d', color: '#fff', border: `1px solid ${isDark ? '#238636' : '#1f883d'}` }
                : { background: 'transparent', color: p.ACCENT, border: '1px solid transparent' };
        return (
            <button type="button" onClick={onClick} disabled={desligado}
                className="rounded-lg px-3 py-1.5 text-[13px] font-medium whitespace-nowrap transition disabled:opacity-50 hover:brightness-110"
                style={estilo}>
                {rotulo}
            </button>
        );
    };

    const thClasse = 'px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-wide whitespace-nowrap';
    const tdClasse = 'px-4 py-2.5 text-sm align-middle';

    const secao = (fase: 1 | 2, titulo: string, sub: string, filtros: ReactNode, vazio: boolean, conteudo: ReactNode) => (
        <section className="rounded-xl overflow-hidden" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-5 py-3.5" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                <span className="text-xs font-bold tracking-wide px-2 py-0.5 rounded-md"
                    style={{ background: isDark ? '#e6edf3' : '#1f2328', color: isDark ? '#0d1117' : '#fff' }}>
                    FASE {fase}
                </span>
                <h2 className="text-[15px] font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                <span className="text-[13px]" style={{ color: p.MUTED }}>{sub}</span>
                {filtros}
            </div>
            <div className="relative overflow-x-auto">{conteudo}</div>
            {vazio && (
                <p className="px-4 py-8 text-center text-sm" style={{ color: p.MUTED }}>
                    {lojasSel.length || filtro1 || filtro2 ? 'Nada nesta fase com esse filtro.' : 'Nada nesta fase neste dia.'}
                </p>
            )}
        </section>
    );

    const fornecedor = (c: Caminhao) => (
        <div>
            <div className="font-semibold" style={{ color: p.TEXT }}>{c.fornecedor}</div>
            <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{notasTexto(c)}</div>
        </div>
    );

    const tile = (titulo: string, valor: ReactNode, sub: string, destaque?: string) => (
        <div className="rounded-xl px-4 py-3.5" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="text-xs font-semibold uppercase tracking-wide" style={{ color: p.MUTED }}>{titulo}</div>
            <div className="text-2xl font-bold mt-1" style={{ color: destaque ?? p.TEXT }}>{valor}</div>
            <div className="text-[13px]" style={{ color: p.MUTED }}>{sub}</div>
        </div>
    );

    const dataLonga = format(parseISO(data), 'dd/MM/yyyy');

    return (
        <AuthenticatedLayout header={null}>
            <Head title="Caminhões" />

            <Modal aberto={!!iniciando} onFechar={() => setIniciando(null)} titulo="Iniciar recebimento" p={p}>
                {iniciando && (
                    <form className="space-y-4" onSubmit={e => { e.preventDefault(); confirmarInicio(); }}>
                        <div>
                            <div className="text-sm font-semibold" style={{ color: p.TEXT }}>{iniciando.fornecedor}</div>
                            {!opcoes.notasNoInicio && <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{notasTexto(iniciando)}</div>}
                        </div>
                        {opcoes.notasNoInicio && (
                            <fieldset className="space-y-2">
                                <legend className="text-sm font-medium mb-1" style={{ color: p.TEXT }}>Notas deste caminhão</legend>
                                <p className="text-xs" style={{ color: p.MUTED }}>
                                    Deixe marcadas só as que vieram neste caminhão. A que você desmarcar volta a ser outra linha.
                                </p>
                                <div className="space-y-1.5">{iniciando.notas.map(n => notaNaLista(n, false))}</div>
                                {outrasAzuis.length > 0 && (
                                    <details className="rounded-lg" open={outrasAzuis.some(c => c.notas.some(n => marcadas.includes(n.id)))}
                                        style={{ border: `1px dashed ${p.BORDER}` }}>
                                        <summary className="cursor-pointer px-3 py-2 text-sm font-medium" style={{ color: p.ACCENT }}>
                                            Veio nota de outro fornecedor neste caminhão? Juntar de outra linha azul ({outrasAzuis.length})
                                        </summary>
                                        <div className="space-y-1.5 px-2 pb-2 max-h-60 overflow-y-auto">
                                            {outrasAzuis.flatMap(c => c.notas.map(n => notaNaLista(n, true)))}
                                        </div>
                                    </details>
                                )}
                            </fieldset>
                        )}
                        <fieldset className="space-y-2">
                            <legend className="text-sm font-medium mb-2" style={{ color: p.TEXT }}>
                                Quem vai conferir? <span className="font-normal" style={{ color: p.MUTED }}>(opcional)</span>
                            </legend>
                            {conferentes.length > 0 ? (
                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
                                    {conferentes.map(c => {
                                        const on = conferenteId === c.id;
                                        return (
                                            <button key={c.id} type="button" aria-pressed={on}
                                                onClick={() => setConferenteId(on ? null : c.id)}
                                                className="rounded-lg px-3 py-2.5 text-sm font-medium text-left transition truncate"
                                                style={{
                                                    background: on ? p.ACCENT + '22' : p.SURFACE,
                                                    color: on ? p.ACCENT : p.TEXT,
                                                    border: `1px solid ${on ? p.ACCENT : p.BORDER}`,
                                                }}>
                                                {c.nome}
                                            </button>
                                        );
                                    })}
                                </div>
                            ) : (
                                <p className="text-sm rounded-lg px-3 py-2.5" style={{ color: p.MUTED, border: `1px dashed ${p.BORDER}` }}>
                                    Nenhum conferente cadastrado.{' '}
                                    {can.gerenciarConfiguracoes
                                        ? <a href={route('configuracoes.conferentes')} className="font-medium underline" style={{ color: p.ACCENT }}>Cadastrar em Configurações › Conferentes</a>
                                        : 'O administrador cadastra em Configurações › Conferentes.'}
                                </p>
                            )}
                            <p className="text-xs" style={{ color: p.MUTED }}>
                                Fica gravado também quem apertou o botão. O caminhão passa para a Fase 2, em salmão.
                            </p>
                        </fieldset>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setIniciando(null)}
                                className="rounded-lg px-4 py-2 text-sm font-medium"
                                style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                Cancelar
                            </button>
                            <button type="submit" disabled={ocupado === iniciando.chave || (opcoes.notasNoInicio && ativasMarcadas === 0)}
                                title={opcoes.notasNoInicio && ativasMarcadas === 0 ? 'Marque pelo menos uma nota' : undefined}
                                className="rounded-lg px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                                style={{ background: p.ACCENT }}>
                                {ocupado === iniciando.chave ? 'Iniciando…'
                                    : opcoes.notasNoInicio ? `Iniciar recebimento (${ativasMarcadas} ${ativasMarcadas === 1 ? 'nota' : 'notas'})` : 'Iniciar recebimento'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <div className="flex-1 w-full py-6 px-4 sm:px-6 lg:px-8 max-w-screen-2xl mx-auto space-y-4" style={{ background: p.BG }}>

                {/* ── Dia, título e ações ───────────────────────────────────── */}
                <div className="flex flex-wrap items-center gap-2.5">
                    <div className="flex items-center gap-1 rounded-lg px-2 py-1.5" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        <button type="button" onClick={() => irParaDia(format(subDays(parseISO(data), 1), 'yyyy-MM-dd'))}
                            className="p-1.5 rounded" style={{ color: p.MUTED }} title="Dia anterior" aria-label="Dia anterior">
                            <Icone path="M15 19l-7-7 7-7" />
                        </button>
                        <input type="date" value={data} max={hoje} onChange={e => e.target.value && irParaDia(e.target.value)}
                            aria-label="Dia"
                            className="border-none text-sm font-medium focus:ring-0 p-0 bg-transparent cursor-pointer min-w-0"
                            style={{ color: p.TEXT, colorScheme: isDark ? 'dark' : 'light' }} />
                        <button type="button" onClick={() => irParaDia(format(addDays(parseISO(data), 1), 'yyyy-MM-dd'))} disabled={ehHoje}
                            className="p-1.5 rounded disabled:opacity-30" style={{ color: p.MUTED }} title="Próximo dia" aria-label="Próximo dia">
                            <Icone path="M9 5l7 7-7 7" />
                        </button>
                    </div>
                    {ehHoje ? (
                        <span className="text-xs font-medium px-2.5 py-1 rounded-md"
                            style={{ background: p.ACCENT + '22', color: p.ACCENT, border: `1px solid ${p.ACCENT}44` }}>
                            Hoje
                        </span>
                    ) : (
                        <button type="button" onClick={() => irParaDia(hoje)} className="text-xs font-medium px-2.5 py-1 rounded-md"
                            style={{ color: p.ACCENT, border: `1px solid ${p.BORDER}` }}>
                            Voltar para hoje
                        </button>
                    )}
                    <h1 className="text-lg font-semibold ml-1" style={{ color: p.TEXT }}>Chegadas do dia</h1>
                    <span className="text-[13px]" style={{ color: p.MUTED }}>
                        uma linha por caminhão, em ordem de chegada
                    </span>
                    <a href={excelUrl}
                        className="sm:ml-auto inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white rounded-lg transition hover:brightness-110"
                        style={{ background: p.ACCENT }}>
                        <Icone path="M12 4v11m0 0l-4-4m4 4l4-4M5 20h14" /> Baixar planilha do dia
                    </a>
                </div>

                {/* ── Lojas ─────────────────────────────────────────────────── */}
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-sm mr-0.5" style={{ color: p.MUTED }}>Lojas:</span>
                    {lojas.map(l => {
                        const on = lojasSel.includes(l);
                        return (
                            <button key={l} type="button" onClick={() => alternarLoja(l)} aria-pressed={on}
                                title={on ? `Desmarcar loja ${loja2(l)}` : 'Mostrar só as lojas marcadas'}
                                className="text-sm px-2.5 py-2 rounded-lg transition font-medium"
                                style={{
                                    background: on ? p.ACCENT + '22' : 'transparent',
                                    border: `1px solid ${on ? p.ACCENT : p.BORDER}`,
                                    color: on ? p.ACCENT : p.TEXT,
                                }}>
                                {loja2(l)}
                            </button>
                        );
                    })}
                    {lojasSel.length > 0 && (
                        <button type="button" onClick={() => setLojasSel([])} className="text-sm px-2 py-2 font-medium" style={{ color: p.ACCENT }}>
                            Mostrar todas
                        </button>
                    )}
                    <span className="text-[13px] ml-1" style={{ color: filtroSalvo === 'erro' ? p.RED : p.MUTED }}>
                        {filtroSalvo === 'erro'
                            ? 'Não foi possível fixar o filtro na sua conta. Tente de novo.'
                            : lojasSel.length
                                ? `📌 Fixado na sua conta: toda vez que você entrar, vê só ${lojasSel.length === 1 ? 'a loja' : 'as lojas'} ${lojasSel.map(loja2).join(', ')}.`
                                : 'Nenhuma marcada: mostrando todas. A loja que você marcar fica fixada na sua conta.'}
                    </span>
                </div>

                {/* ── "Começar do zero" (Configurações › Caminhões) ────────────── */}
                {opcoes.comecaEm && format(parseISO(opcoes.comecaEm), 'yyyy-MM-dd') >= data && (
                    <p className="text-[13px] rounded-lg px-3 py-2" style={{ color: p.MUTED, background: p.SURFACE, border: `1px dashed ${p.BORDER}` }}>
                        {format(parseISO(opcoes.comecaEm), 'yyyy-MM-dd') === data
                            ? <>A tela começou do zero às <strong>{hora(opcoes.comecaEm)}</strong>: mostra só o que chegou a partir daí.</>
                            : <>A tela começou do zero em <strong>{format(parseISO(opcoes.comecaEm), 'dd/MM')} às {hora(opcoes.comecaEm)}</strong>: este dia não aparece.</>}
                        {can.gerenciarConfiguracoes && <> Dá para mudar em <a href={route('configuracoes.caminhoes')} className="underline" style={{ color: p.ACCENT }}>Configurações › Caminhões</a>.</>}
                    </p>
                )}

                {/* ── Números do dia ────────────────────────────────────────── */}
                <div className="grid gap-3 grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
                    {tile('Notas pendentes', f1.filter(c => c.estado === 'pendente').length, 'na porta, esperando o pré-lote liberar')}
                    {tile('Aguardando recebimento', aguardando.length,
                        proximo ? `Próximo: ${proximo.fornecedor}, pronto desde ${hora(proximo.pronta_em)}` : 'ninguém esperando a doca',
                        cor('aguardando').texto)}
                    {tile('Espera até iniciar', media(esperas), 'média do dia, da liberação até iniciar o recebimento')}
                    {tile('Tempo de recebimento', media(recebimentos), 'média do dia, de iniciado até recebida')}
                </div>

                {/* ── Fase 1 ────────────────────────────────────────────────── */}
                {secao(1, 'Nota', 'atualiza sozinha pela tela de Notas', chips(f1, FASE_1, filtro1, setFiltro1), fase1.length === 0, fase1.length > 0 && (
                        <table className="min-w-[1000px] w-full border-separate border-spacing-0">
                            <thead>
                                <tr style={{ color: p.MUTED }}>
                                    <th scope="col" className={thClasse} style={{ width: '7%', borderBottom: `1px solid ${p.BORDER}` }}>Chegada</th>
                                    <th scope="col" className={thClasse} style={{ width: '24%', borderBottom: `1px solid ${p.BORDER}` }}>{opcoes.esconderNumeros ? 'Fornecedor e lojas' : 'Fornecedor e notas'}</th>
                                    <th scope="col" className={thClasse} style={{ width: '19%', borderBottom: `1px solid ${p.BORDER}` }}>Situação</th>
                                    <th scope="col" className={thClasse} style={{ width: '22%', borderBottom: `1px solid ${p.BORDER}` }}>Detalhe</th>
                                    <th scope="col" className={thClasse} style={{ width: '14%', borderBottom: `1px solid ${p.BORDER}` }}>Tempo</th>
                                    <th scope="col" className={thClasse} style={{ width: '14%', borderBottom: `1px solid ${p.BORDER}` }}><span className="sr-only">Ações</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {fase1.map(c => {
                                    const k = cor(c.estado), t = tempoDe(c), d = detalheDe(c);
                                    const td = { background: k.fundo, borderBottom: `1px solid ${p.BORDER}`, color: p.TEXT };
                                    return (
                                        <tr key={c.chave}>
                                            <td className={tdClasse} style={td}><span className="font-semibold tabular-nums">{hora(c.chegou_em)}</span></td>
                                            <td className={tdClasse} style={td}>{fornecedor(c)}</td>
                                            <td className={tdClasse} style={td}>
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    {pilula(c.estado)}
                                                    {proximo?.chave === c.chave && (
                                                        <span className="text-[11px] font-bold tracking-wide px-2 py-0.5 rounded-full text-white" style={{ background: p.ACCENT }}>
                                                            PRÓXIMO
                                                        </span>
                                                    )}
                                                </div>
                                            </td>
                                            <td className={tdClasse} style={td}>
                                                <div className="flex flex-wrap items-center gap-1">
                                                    {d.cards.map(card => <CardBadge key={card.id} card={card} isDark={isDark} />)}
                                                    <span className="text-[13px]">{d.texto}</span>
                                                </div>
                                            </td>
                                            <td className={tdClasse} style={td}>
                                                <span className={`text-[13px] ${t.forte ? 'font-semibold' : ''}`} style={{ color: t.cor }}>{t.texto}</span>
                                            </td>
                                            <td className={tdClasse} style={td}>
                                                <div className="flex justify-end">
                                                    {c.estado === 'aguardando' && can.marcarChegadas ? (
                                                        botao('pri', 'Iniciar recebimento', () => abrirInicio(c), ocupado === c.chave)
                                                    ) : can.verFila ? (
                                                        <a href={route('notas.index', ehHoje ? {} : { data })}
                                                            className="rounded-lg px-3 py-1.5 text-[13px] font-medium whitespace-nowrap" style={{ color: p.ACCENT }}>
                                                            Abrir em Notas
                                                        </a>
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                ))}

                {/* ── Fase 2 ────────────────────────────────────────────────── */}
                {secao(2, 'Recebimento', 'quem está no recebimento marca quando inicia e quando termina', chips(f2, FASE_2, filtro2, setFiltro2), fase2.length === 0, fase2.length > 0 && (
                        <table className="min-w-[1000px] w-full border-separate border-spacing-0">
                            <thead>
                                <tr style={{ color: p.MUTED }}>
                                    <th scope="col" className={thClasse} style={{ width: '7%', borderBottom: `1px solid ${p.BORDER}` }}>Chegada</th>
                                    <th scope="col" className={thClasse} style={{ width: '21%', borderBottom: `1px solid ${p.BORDER}` }}>{opcoes.esconderNumeros ? 'Fornecedor e lojas' : 'Fornecedor e notas'}</th>
                                    <th scope="col" className={thClasse} style={{ width: '15%', borderBottom: `1px solid ${p.BORDER}` }}>Situação</th>
                                    <th scope="col" className={thClasse} style={{ width: '11%', borderBottom: `1px solid ${p.BORDER}` }}>Quem recebe</th>
                                    <th scope="col" className={thClasse} style={{ width: '7%', borderBottom: `1px solid ${p.BORDER}` }}>Início</th>
                                    <th scope="col" className={thClasse} style={{ width: '7%', borderBottom: `1px solid ${p.BORDER}` }}>Fim</th>
                                    <th scope="col" className={thClasse} style={{ width: '13%', borderBottom: `1px solid ${p.BORDER}` }}>Tempo</th>
                                    <th scope="col" className={thClasse} style={{ width: '19%', borderBottom: `1px solid ${p.BORDER}` }}><span className="sr-only">Ações</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {fase2.map(c => {
                                    const k = cor(c.estado), t = tempoDe(c);
                                    const td = { background: k.fundo, borderBottom: `1px solid ${p.BORDER}`, color: p.TEXT };
                                    const quem = c.conferente || c.iniciado_por || '—';
                                    return (
                                        <tr key={c.chave}>
                                            <td className={tdClasse} style={td}><span className="font-semibold tabular-nums">{hora(c.chegou_em)}</span></td>
                                            <td className={tdClasse} style={td}>{fornecedor(c)}</td>
                                            <td className={tdClasse} style={td}>{pilula(c.estado)}</td>
                                            <td className={tdClasse} style={td}>
                                                <span title={c.iniciado_por ? `Iniciado no sistema por ${c.iniciado_por}${c.recebido_por ? `; recebida marcada por ${c.recebido_por}` : ''}` : undefined}>
                                                    {quem}
                                                </span>
                                            </td>
                                            <td className={tdClasse} style={td}><span className="tabular-nums">{hora(c.iniciado_em)}</span></td>
                                            <td className={tdClasse} style={td}><span className="tabular-nums">{hora(c.recebido_em)}</span></td>
                                            <td className={tdClasse} style={td}>
                                                <span className={`text-[13px] ${t.forte ? 'font-semibold' : ''}`} style={{ color: t.cor }}>{t.texto}</span>
                                            </td>
                                            <td className={tdClasse} style={td}>
                                                {can.marcarChegadas && c.recebimento_id && (
                                                    <div className="flex flex-wrap justify-end gap-1.5">
                                                        {c.estado === 'iniciado' ? (
                                                            <>
                                                                {botao('ok', 'Marcar como recebida', () => agir(c.chave, route('chegadas.receber', c.recebimento_id!)), ocupado === c.chave)}
                                                                {botao('fant', 'Desfazer início', () => agir(c.chave, route('chegadas.desfazer', c.recebimento_id!)), ocupado === c.chave)}
                                                            </>
                                                        ) : (
                                                            botao('fant', 'Reabrir', () => agir(c.chave, route('chegadas.reabrir', c.recebimento_id!)), ocupado === c.chave)
                                                        )}
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                ))}

                {/* ── Legenda ───────────────────────────────────────────────── */}
                <section className="rounded-xl px-5 py-4 grid gap-x-8 gap-y-4 grid-cols-1 md:grid-cols-2"
                    style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {([[1, 'Nota', 'sozinha, pela tela de Notas', FASE_1], [2, 'Recebimento', 'marcado na doca', FASE_2]] as const).map(([fase, titulo, sub, estados]) => (
                        <div key={fase} className="space-y-2.5">
                            <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>
                                Fase {fase} · {titulo} <span className="font-normal" style={{ color: p.MUTED }}>({sub})</span>
                            </h2>
                            {estados.map(e => (
                                <div key={e} className="flex items-start gap-2.5 text-[13px]">
                                    <span className="shrink-0 w-9 h-[22px] rounded" style={{ background: cor(e).fundo, border: `1px solid ${cor(e).borda}` }} />
                                    <div>
                                        <div className="font-semibold" style={{ color: p.TEXT }}>{ROTULO[e]}</div>
                                        <div style={{ color: p.MUTED }}>{DESCRICAO[e]}</div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    ))}
                    <p className="md:col-span-2 text-xs" style={{ color: p.MUTED }}>
                        Notas do mesmo fornecedor lançadas com até {janela} minutos de diferença ficam na mesma linha (o mesmo caminhão).
                        Só entra o caminhão que o recebimento lançou na fila Caminhão na porta, inclusive a nota antecipada lançada de novo ali quando o caminhão chega.
                        O que o pré-lote faz (lançar no Pré-lote, liberar, devolver, trocar a fila) não cria caminhão.
                        Dia {dataLonga}.
                    </p>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

