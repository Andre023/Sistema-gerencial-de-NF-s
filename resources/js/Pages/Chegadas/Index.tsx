import { ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { addDays, format, parseISO, subDays } from 'date-fns';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import Modal from '@/Components/painel/Modal';
import CardBadge from '@/Components/painel/CardBadge';
import CampoFornecedor from '@/Components/painel/CampoFornecedor';
import { Card, Fornecedor } from '@/types';

/*
 * Chegadas — a planilha de chegada dos caminhões dentro do sistema.
 *
 * Fase 1 (nota): sai sozinha da tela de Notas. Lançar nota como "Caminhão na
 * porta" → nota pendente (amarelo); o pré-lote liberar → aguardando
 * recebimento (azul); cancelar → recusada ou recolhida (vermelho).
 * Fase 2 (recebimento): quem tem "Pode mexer" (liberado por pessoa em
 * Configurações › Caminhões) marca o início (salmão) e o fim (verde); quem tem
 * "Só vê", só vê.
 * Só entra caminhão que o recebimento lançou (ver ChegadasDoDia).
 *
 * 17/12/2026: "Lançar caminhão" (sem nota, entra como aguardando recebimento)
 * e comentários em cada caminhão — os dois de quem pode mexer; quem só vê lê.
 *
 * Uma linha por caminhão: notas do mesmo fornecedor e da mesma loja lançadas
 * com até `janela` minutos uma da outra (ver App\Support\Chegadas\ChegadasDoDia).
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
    /** Caminhão lançado à mão ("Lançar caminhão"), sem nota. */
    manual: { id: number; observacao: string | null; lancado_por: string | null; lancado_em: string | null } | null;
    /** "Recusado / recolhido" marcado nesta tela (18/12/2026): só o caminhão; a nota em Notas não muda. */
    recusa: { motivo: string; por: string | null; em: string | null } | null;
    comentarios: Comentario[];
}

interface Comentario { id: number; texto: string; autor: string | null; autor_id: number | null; em: string | null }

/** Onde o comentário fica preso: numa nota do caminhão, ou no caminhão lançado à mão. */
type Alvo = { nota_id: number } | { caminhao_manual_id: number };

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
    /** Só quando o "Lançar caminhão" abre (Inertia::optional). */
    fornecedores?: Fornecedor[];
}

interface FormCaminhao {
    fornecedor: { id: number | ''; nome: string };
    foraDaLista: boolean;
    nome: string;
    lojas: number[];
    hora: string;
    observacao: string;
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
    cancelada: 'cancelada na tela de Notas (com o motivo), com card de Recusa aberto, ou marcada aqui como “Recusado / recolhido”',
    aguardando: 'liberada pelo pré-lote, esperando a doca',
    iniciado: 'alguém começou a conferir e descarregar',
    recebida: 'recebimento terminado, com a hora do fim',
};

const FASE_1: Estado[] = ['pendente', 'cancelada', 'aguardando'];
const FASE_2: Estado[] = ['iniciado', 'recebida'];


const hora = (iso: string | null) => (iso ? format(parseISO(iso), 'HH:mm') : '—');
/** A hora; se for de outro dia que não o da tela, com o dia na frente ("22/12 18:30"). */
const horaNoDia = (iso: string | null, dia: string) =>
    iso && format(parseISO(iso), 'yyyy-MM-dd') !== dia ? format(parseISO(iso), 'dd/MM HH:mm') : hora(iso);
const minutos = (de: string | null, ate: string | number | null) =>
    de && ate !== null ? Math.max(0, Math.round(((typeof ate === 'number' ? ate : parseISO(ate).getTime()) - parseISO(de).getTime()) / 60000)) : 0;
const duracao = (m: number) => (m < 60 ? `${m} min` : `${Math.floor(m / 60)}h${m % 60 ? String(m % 60).padStart(2, '0') : ''}`);
const ha = (m: number) => (m < 1 ? 'agora mesmo' : `há ${duracao(m)}`);
const loja2 = (l: number) => String(l).padStart(2, '0');
const media = (xs: number[]) => (xs.length ? duracao(Math.round(xs.reduce((a, b) => a + b, 0) / xs.length)) : '—');

/** Para a busca: sem acento e sem maiúscula ("açougue" acha "ACOUGUE"). */
const semAcento = (t: string | null | undefined) => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/** O caminhão bate com a busca pelo fornecedor, pelo número da nota, por quem recebe ou pela observação do lançado à mão. */
const bateComBusca = (c: Caminhao, termo: string) =>
    [c.fornecedor, c.conferente, c.iniciado_por, c.manual?.observacao, ...c.notas.flatMap(n => [n.fornecedor, n.numero])]
        .some(v => semAcento(v).includes(termo));

const avisar = (msg: { sucesso?: string; erro?: string }) =>
    document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: msg }));


export default function Chegadas({ data, hoje, lojas, chegadas, conferentes, janela, opcoes: opcoesIniciais, lojasFixas, fornecedores }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { can, user } = usePage().props.auth;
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

    // ── Busca ────────────────────────────────────────────────────────────────
    // Procura um caminhão nas duas fases. Os números do dia (os quadros de
    // cima) e o PRÓXIMO não mudam com a busca: eles falam do dia inteiro.
    const [busca, setBusca] = useState('');
    const termo = semAcento(busca.trim());
    const achados = useMemo(() => (termo ? daLoja.filter(c => bateComBusca(c, termo)) : daLoja), [daLoja, termo]);
    const v1 = termo ? achados.filter(c => c.fase === 1) : f1;
    const v2 = termo ? achados.filter(c => c.fase === 2) : f2;

    const fase1 = filtro1 ? v1.filter(c => c.estado === filtro1) : v1;
    const fase2 = (filtro2 ? v2.filter(c => c.estado === filtro2) : v2).slice().sort((a, b) => {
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
            // O dia da tela vai junto: mexer num caminhão de ontem pela tela de hoje
            // devolve a lista de hoje.
            const { data: r } = await window.axios.post(url, { data, ...corpo });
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
        if (iniciando.manual) {
            const ok = await agir(iniciando.chave, route('chegadas.manual.iniciar', iniciando.manual.id), { conferente_id: conferenteId });
            if (ok) setIniciando(null);
            else router.reload({ only: ['conferentes'] });
            return;
        }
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

    // ── Lançar caminhão à mão ────────────────────────────────────────────────
    const formVazio = (): FormCaminhao => ({
        fornecedor: { id: '', nome: '' }, foraDaLista: false, nome: '',
        // Quem fixou uma loja só no filtro já começa com ela marcada.
        lojas: lojasSel.length === 1 ? [...lojasSel] : [],
        hora: format(new Date(), 'HH:mm'), observacao: '',
    });
    const [lancando, setLancando] = useState(false);
    const [formCaminhao, setFormCaminhao] = useState<FormCaminhao>(formVazio);
    const [errosCaminhao, setErrosCaminhao] = useState<Record<string, string>>({});
    const [salvandoCaminhao, setSalvandoCaminhao] = useState(false);
    /** Muda um campo e some com o aviso dele (a pessoa já está corrigindo). */
    const mudarCaminhao = (avisos: string[], mudar: (f: FormCaminhao) => FormCaminhao) => {
        setFormCaminhao(mudar);
        setErrosCaminhao(e => (avisos.some(a => e[a]) ? Object.fromEntries(Object.entries(e).filter(([k]) => !avisos.includes(k))) : e));
    };

    const abrirLancar = () => {
        setFormCaminhao(formVazio());
        setErrosCaminhao({});
        setLancando(true);
        if (!fornecedores) router.reload({ only: ['fornecedores'] });
    };

    const lancarCaminhao = async () => {
        const f = formCaminhao;
        setSalvandoCaminhao(true);
        setErrosCaminhao({});
        try {
            const { data: r } = await window.axios.post(route('chegadas.manual.lancar'), {
                fornecedor_id: f.foraDaLista ? null : f.fornecedor.id || null,
                fornecedor_novo: f.foraDaLista,
                fornecedor_nome: f.foraDaLista ? f.nome : null,
                lojas: f.lojas, hora: f.hora || null, observacao: f.observacao,
            });
            setLista(r.chegadas ?? []);
            if (r.opcoes) setOpcoes(r.opcoes);
            setLancando(false);
            avisar({ sucesso: r.mensagem });
        } catch (e: any) {
            const r = e?.response?.data;
            if (r?.errors) {
                const erros: Record<string, string> = {};
                for (const [campo, msgs] of Object.entries(r.errors as Record<string, string[]>)) erros[campo.startsWith('lojas') ? 'lojas' : campo] = msgs[0];
                setErrosCaminhao(erros);
            } else {
                avisar({ erro: r?.erro ?? r?.message ?? 'Não foi possível lançar. Tente de novo.' });
            }
        } finally {
            setSalvandoCaminhao(false);
        }
    };

    const excluirManual = (c: Caminhao) => {
        if (!c.manual) return;
        if (!confirm(`Excluir o caminhão ${c.fornecedor} lançado à mão?`)) return;
        agir(c.chave, route('chegadas.manual.excluir', c.manual.id));
    };

    // ── Comentários ──────────────────────────────────────────────────────────
    // A janela segue o caminhão pelo que o prende (a nota ou o lançado à mão),
    // não pela chave da linha: a chave muda quando o recebimento começa.
    const alvoDe = (c: Caminhao): Alvo => (c.manual ? { caminhao_manual_id: c.manual.id } : { nota_id: c.notas[0]?.id });
    const [alvoAberto, setAlvoAberto] = useState<Alvo | null>(null);
    const [textoComentario, setTextoComentario] = useState('');
    const [salvandoComentario, setSalvandoComentario] = useState(false);
    const linhaComentada = alvoAberto
        ? lista.find(c => ('caminhao_manual_id' in alvoAberto
            ? c.manual?.id === alvoAberto.caminhao_manual_id
            : c.notas.some(n => n.id === alvoAberto.nota_id))) ?? null
        : null;

    const abrirComentarios = (c: Caminhao) => { setTextoComentario(''); setAlvoAberto(alvoDe(c)); };

    const comentar = async () => {
        if (!linhaComentada || !textoComentario.trim()) return;
        setSalvandoComentario(true);
        try {
            const { data: r } = await window.axios.post(route('chegadas.comentar'), { data, ...alvoDe(linhaComentada), texto: textoComentario });
            setLista(r.chegadas ?? []);
            setTextoComentario('');
        } catch (e: any) {
            const r = e?.response?.data;
            if (r?.chegadas) setLista(r.chegadas);
            avisar({ erro: r?.erro ?? r?.message ?? 'Não foi possível salvar o comentário. Tente de novo.' });
        } finally {
            setSalvandoComentario(false);
        }
    };

    const apagarComentario = async (k: Comentario) => {
        if (!confirm('Apagar este comentário?')) return;
        setSalvandoComentario(true);
        try {
            const { data: r } = await window.axios.post(route('chegadas.comentario.apagar', k.id), { data });
            setLista(r.chegadas ?? []);
        } catch (e: any) {
            const r = e?.response?.data;
            if (r?.chegadas) setLista(r.chegadas);
            avisar({ erro: r?.erro ?? r?.message ?? 'Não foi possível apagar. Tente de novo.' });
        } finally {
            setSalvandoComentario(false);
        }
    };
    // ── "Recusado / recolhido" (18/12/2026) ──────────────────────────────────
    // Marca só o caminhão (vermelho, com o motivo); a nota em Notas não muda.
    const [recusando, setRecusando] = useState<Caminhao | null>(null);
    const [motivoRecusa, setMotivoRecusa] = useState('');
    const abrirRecusa = (c: Caminhao) => { setMotivoRecusa(''); setRecusando(c); };
    const confirmarRecusa = async () => {
        if (!recusando || !motivoRecusa.trim()) return;
        const ok = await agir(recusando.chave, route('chegadas.recusar'), { ...alvoDe(recusando), motivo: motivoRecusa });
        if (ok) setRecusando(null);
    };
    const desfazerRecusa = (c: Caminhao) => agir(c.chave, route('chegadas.recusa.desfazer'), alvoDe(c));

    // ── Fim do recebimento com dia e hora (23/12/2026) ───────────────────────
    // O caminhão que ficou de um dia para o outro "recebendo" (ninguém marcou o
    // fim na hora): o recebimento escolhe o dia e a hora em que terminou.
    const [finalizando, setFinalizando] = useState<Caminhao | null>(null);
    const [fimAgora, setFimAgora] = useState(false);
    const [fimDia, setFimDia] = useState('');
    const [fimHora, setFimHora] = useState('');
    const comecouAntesDeHoje = (c: Caminhao) => !!c.iniciado_em && format(parseISO(c.iniciado_em), 'yyyy-MM-dd') < hoje;
    const marcarRecebida = (c: Caminhao) => {
        if (!comecouAntesDeHoje(c)) {
            agir(c.chave, route('chegadas.receber', c.recebimento_id!));
            return;
        }
        setFimAgora(false);
        setFimDia(format(parseISO(c.iniciado_em!), 'yyyy-MM-dd'));
        setFimHora('');
        setFinalizando(c);
    };
    // O que está errado no dia e hora escolhidos (a mesma conferência do servidor).
    const erroDoFim = (() => {
        if (!finalizando || fimAgora) return null;
        if (!fimDia || !fimHora) return 'Escolha o dia e a hora em que o recebimento terminou.';
        const escolhido = parseISO(`${fimDia}T${fimHora}`).getTime();
        if (Number.isNaN(escolhido)) return 'Escolha o dia e a hora em que o recebimento terminou.';
        const inicio = parseISO(finalizando.iniciado_em!);
        inicio.setSeconds(0, 0);
        if (escolhido < inicio.getTime()) return `O fim não pode ser antes do início (${format(parseISO(finalizando.iniciado_em!), 'dd/MM')} às ${hora(finalizando.iniciado_em)}).`;
        if (escolhido > Date.now()) return 'O fim não pode ser depois de agora.';
        return null;
    })();
    const confirmarFim = async () => {
        if (!finalizando || erroDoFim) return;
        const ok = await agir(finalizando.chave, route('chegadas.receber', finalizando.recebimento_id!),
            fimAgora ? {} : { recebido_em: `${fimDia} ${fimHora}` });
        if (ok) setFinalizando(null);
    };

    const alternarNota = (id: number) => setMarcadas(m => (m.includes(id) ? m.filter(x => x !== id) : [...m, id]));

    // Outras linhas azuis, para juntar notas de outro fornecedor que veio no mesmo caminhão.
    const outrasAzuis = iniciando ? lista.filter(c => c.estado === 'aguardando' && c.recebimento_id === null && !c.manual && c.chave !== iniciando.chave) : [];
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
                if (c.recusa) return { texto: `marcado às ${hora(c.recusa.em)}`, cor: p.MUTED, forte: false };
                const cancelada = c.notas.find(n => n.cancelada_em);
                if (!cancelada) return desde(c.chegou_em, 'na porta', false); // recusa aberta
                return { texto: `cancelada às ${hora(cancelada.cancelada_em)}`, cor: p.MUTED, forte: false };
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
        if (c.estado === 'cancelada' && c.recusa) {
            return { texto: `recusado / recolhido: ${c.recusa.motivo}${c.recusa.por ? ` · por ${c.recusa.por}` : ''}`, cards: [] };
        }
        if (c.estado === 'cancelada') {
            const n = c.notas.find(x => x.cancelada_em);
            if (!n) {
                // Vermelho por card de Recusa aberto (a nota não foi cancelada).
                const recusas = c.notas.flatMap(x => x.cards.filter(k => k.tipo === 'recusa'));
                return { texto: recusas.map(k => k.detalhe?.trim()).filter(Boolean).join(' · ') || 'recusa aberta na tela de Notas', cards: recusas };
            }
            return { texto: `${n?.motivo?.trim() || 'cancelada sem motivo escrito'}${n?.cancelada_por ? ` · por ${n.cancelada_por}` : ''}`, cards: [] };
        }
        if (c.estado === 'aguardando' && c.manual) {
            const texto = `lançado à mão${c.manual.lancado_por ? ` por ${c.manual.lancado_por}` : ''}${c.manual.lancado_em ? ` às ${hora(c.manual.lancado_em)}` : ''}`;
            return { texto: c.manual.observacao ? `${texto} · ${c.manual.observacao}` : texto, cards: [] };
        }
        if (c.estado === 'aguardando') {
            const por = c.notas.map(n => n.liberada_por).find(Boolean);
            const diaLib = c.liberada_em ? format(parseISO(c.liberada_em), 'yyyy-MM-dd') : null;
            const quando = !c.liberada_em || diaLib === data ? `liberada às ${hora(c.liberada_em)}`
                : diaLib === ontem ? `liberada ontem às ${hora(c.liberada_em)}`
                    : `liberada no pré-lote em ${format(parseISO(c.liberada_em), 'dd/MM')}`;
            return { texto: `${quando}${por ? ` por ${por}` : ''}`, cards: [] };
        }
        return { texto: '', cards: [] };
    };

    // Com "não mostrar o número das notas" (o padrão), a linha diz só de quais lojas:
    // o que importa é o caminhão, não quantas notas ele trouxe.
    const notasTexto = (c: Caminhao) => {
        if (c.manual || c.notas.some(n => n.numero === null)) {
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

    // A hora da chegada; o caminhão que veio de outro dia (passou para hoje)
    // mostra também o dia, para ninguém achar que chegou agora de manhã.
    const ontem = format(subDays(parseISO(data), 1), 'yyyy-MM-dd');
    const chegada = (c: Caminhao) => {
        const dia = format(parseISO(c.chegou_em), 'yyyy-MM-dd');
        return (
            <div>
                <span className="font-semibold tabular-nums">{hora(c.chegou_em)}</span>
                {dia !== data && (
                    <span className="mt-0.5 block whitespace-nowrap text-[11px] font-semibold" style={{ color: isDark ? '#e3b341' : '#7d4e00' }}
                        title="Chegou em outro dia e ainda não terminou: continua na lista até ser recebido ou recusado">
                        {dia === ontem ? 'ontem' : format(parseISO(c.chegou_em), 'dd/MM')}
                    </span>
                )}
            </div>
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
                        className="inline-flex items-center gap-1.5 rounded-lg px-2 sm:px-2.5 py-1.5 text-xs sm:text-[13px] font-medium transition"
                        style={{ background: on ? k.fundo : p.SURFACE, color: on ? k.texto : p.TEXT, border: `1px solid ${on ? k.ponto : p.BORDER}` }}>
                        <span className="w-2 h-2 rounded-full" style={{ background: k.ponto }} />
                        {ROTULO[e]}
                        <span className="font-bold">{l.filter(c => c.estado === e).length}</span>
                    </button>
                );
            })}
        </div>
    );

    /** `celular`: o botão do cartão, alto o bastante para o dedo e dividindo a largura com os outros. */
    /** `perigo`: o "Recusado / recolhido", em vermelho, sem fundo (não compete com o Iniciar). */
    const botao = (tipo: 'pri' | 'ok' | 'fant' | 'perigo', rotulo: string, onClick: () => void, desligado: boolean, celular = false) => {
        const corTexto = tipo === 'perigo' ? (isDark ? '#ff7b72' : '#cf222e') : p.ACCENT;
        const estilo = tipo === 'pri' ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` }
            : tipo === 'ok' ? { background: isDark ? '#238636' : '#1f883d', color: '#fff', border: `1px solid ${isDark ? '#238636' : '#1f883d'}` }
                : celular ? { background: p.SURFACE, color: corTexto, border: `1px solid ${p.BORDER}` }
                    : { background: 'transparent', color: corTexto, border: `1px solid ${tipo === 'perigo' ? corTexto + '55' : 'transparent'}` };
        return (
            <button type="button" onClick={onClick} disabled={desligado}
                className={`rounded-lg font-medium whitespace-nowrap transition disabled:opacity-50 hover:brightness-110 ${celular
                    ? 'flex-1 px-3 py-2.5 text-sm text-center' : 'px-3 py-1.5 text-[13px]'}`}
                style={estilo}>
                {rotulo}
            </button>
        );
    };

    const thClasse = 'px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-wide whitespace-nowrap';
    const tdClasse = 'px-4 py-2.5 text-sm align-middle';

    /** `tabela` no computador; abaixo de 1024px, os `cartoes` empilhados (como na tela de Notas). */
    const secao = (fase: 1 | 2, titulo: string, sub: string, filtros: ReactNode, linhas: Caminhao[], tabela: ReactNode) => (
        <section className="rounded-xl overflow-hidden" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 sm:px-5 py-3 sm:py-3.5" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                <span className="text-xs font-bold tracking-wide px-2 py-0.5 rounded-md"
                    style={{ background: isDark ? '#e6edf3' : '#1f2328', color: isDark ? '#0d1117' : '#fff' }}>
                    FASE {fase}
                </span>
                <h2 className="text-[15px] font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                <span className="hidden sm:inline text-[13px]" style={{ color: p.MUTED }}>{sub}</span>
                {filtros}
            </div>
            {linhas.length > 0 && (
                <>
                    <div className="hidden lg:block relative overflow-x-auto">{tabela}</div>
                    <div className="lg:hidden">{linhas.map(cartao)}</div>
                </>
            )}
            {linhas.length === 0 && (
                <p className="px-4 py-8 text-center text-sm" style={{ color: p.MUTED }}>
                    {termo ? <>Nenhum caminhão com “{busca.trim()}” nesta fase.</>
                        : lojasSel.length || filtro1 || filtro2 ? 'Nada nesta fase com esse filtro.' : 'Nada nesta fase neste dia.'}
                </p>
            )}
        </section>
    );

    const fornecedor = (c: Caminhao) => {
        const ultimo = c.comentarios[c.comentarios.length - 1];
        return (
            <div className="min-w-0">
                <div className="font-semibold" style={{ color: p.TEXT }}>{c.fornecedor}</div>
                <div className="text-xs mt-0.5 flex flex-wrap items-center gap-x-1.5" style={{ color: p.MUTED }}>
                    <span>{notasTexto(c)}</span>
                    {c.manual && (
                        <span className="text-[11px] font-semibold px-1.5 py-px rounded" style={{ color: p.TEXT, border: `1px dashed ${p.MUTED}` }}>
                            lançado à mão
                        </span>
                    )}
                </div>
                {/* O último comentário à vista, como o texto livre da planilha de papel. */}
                {ultimo && (
                    <button type="button" onClick={() => abrirComentarios(c)}
                        className="mt-1 block max-w-full text-left text-xs truncate hover:underline"
                        style={{ color: p.TEXT }} title={ultimo.texto}>
                        <span className="font-semibold">{ultimo.autor?.split(' ')[0] ?? '—'}:</span> {ultimo.texto}
                    </button>
                )}
            </div>
        );
    };

    /** O botão dos comentários: mostra quantos; quem só vê também abre para ler. */
    const botaoComentarios = (c: Caminhao, celular = false) => {
        const n = c.comentarios.length;
        if (!n && !can.marcarChegadas) return null;
        return (
            <button type="button" onClick={() => abrirComentarios(c)}
                aria-label={n ? `Comentários (${n})` : 'Comentar'} title={n ? `${n} ${n === 1 ? 'comentário' : 'comentários'}` : 'Comentar'}
                className={`inline-flex items-center justify-center gap-1 rounded-lg font-medium whitespace-nowrap transition hover:brightness-110 ${celular
                    ? 'shrink-0 px-3 py-2.5 text-sm' : 'px-2 py-1.5 text-[13px]'}`}
                style={celular
                    ? { color: n ? p.ACCENT : p.MUTED, border: `1px solid ${n ? p.ACCENT + '66' : p.BORDER}`, background: p.SURFACE }
                    : { color: n ? p.ACCENT : p.MUTED, border: `1px solid ${n ? p.ACCENT + '66' : 'transparent'}`, background: n ? p.SURFACE : 'transparent' }}>
                <Icone path="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
                {n > 0 && <span className="tabular-nums">{n}</span>}
            </button>
        );
    };

    // ── Ações de cada linha — as mesmas na tabela e no cartão do celular ──────
    const acoesFase1 = (c: Caminhao, celular = false) => {
        const excluir = c.manual && c.estado === 'aguardando' && can.marcarChegadas
            ? botao('fant', 'Excluir', () => excluirManual(c), ocupado === c.chave, celular) : null;
        const recusa = !can.marcarChegadas || c.recebimento_id !== null ? null
            : c.recusa ? botao('fant', 'Desfazer recusa', () => desfazerRecusa(c), ocupado === c.chave, celular)
                : c.estado === 'pendente' || c.estado === 'aguardando'
                    ? botao('perigo', 'Recusado / recolhido', () => abrirRecusa(c), ocupado === c.chave, celular) : null;
        const principal = c.estado === 'aguardando' && can.marcarChegadas ? (
            botao('pri', 'Iniciar recebimento', () => abrirInicio(c), ocupado === c.chave, celular)
        ) : can.verFila && !c.manual ? (
            <a href={route('notas.index', ehHoje ? {} : { data })}
                className={`rounded-lg font-medium whitespace-nowrap ${celular ? 'flex-1 px-3 py-2.5 text-sm text-center' : 'px-3 py-1.5 text-[13px]'}`}
                style={celular ? { color: p.ACCENT, background: p.SURFACE, border: `1px solid ${p.BORDER}` } : { color: p.ACCENT }}>
                Abrir em Notas
            </a>
        ) : null;
        return excluir || recusa || principal ? <>{excluir}{recusa}{principal}</> : null;
    };

    const acoesFase2 = (c: Caminhao, celular = false) =>
        can.marcarChegadas && c.recebimento_id ? (c.estado === 'iniciado' ? (
            <>
                {botao('ok', 'Marcar como recebida', () => marcarRecebida(c), ocupado === c.chave, celular)}
                {botao('fant', 'Desfazer início', () => agir(c.chave, route('chegadas.desfazer', c.recebimento_id!)), ocupado === c.chave, celular)}
            </>
        ) : (
            botao('fant', 'Reabrir', () => agir(c.chave, route('chegadas.reabrir', c.recebimento_id!)), ocupado === c.chave, celular)
        )) : null;

    // ── Cartão do caminhão (celular) ─────────────────────────────────────────
    // O mesmo caminhão da tabela, empilhado, como os cartões da tela de Notas:
    // abaixo de 1024px as colunas só cabiam rolando para o lado. Botões com
    // altura de dedo, na largura toda.
    const cartao = (c: Caminhao) => {
        const k = cor(c.estado), t = tempoDe(c);
        const d = c.fase === 1 ? detalheDe(c) : { texto: '', cards: [] as Card[] };
        const quem = c.conferente || c.iniciado_por;
        const acoes = c.fase === 1 ? acoesFase1(c, true) : acoesFase2(c, true);
        const comentarios = botaoComentarios(c, true);
        return (
            <div key={c.chave} className="px-4 py-3 space-y-2"
                style={{ background: k.fundo, borderBottom: `1px solid ${p.BORDER}`, borderLeft: `4px solid ${k.ponto}`, color: p.TEXT }}>
                <div className="flex items-start gap-3">
                    <div className="text-base leading-tight">{chegada(c)}</div>
                    <div className="flex flex-wrap items-center gap-1.5 min-w-0">
                        {pilula(c.estado)}
                        {proximo?.chave === c.chave && (
                            <span className="text-[11px] font-bold tracking-wide px-2 py-0.5 rounded-full text-white" style={{ background: p.ACCENT }}>
                                PRÓXIMO
                            </span>
                        )}
                    </div>
                </div>

                {fornecedor(c)}

                {(d.texto || d.cards.length > 0) && (
                    <div className="flex flex-wrap items-center gap-1 text-[13px]">
                        {d.cards.map(card => <CardBadge key={card.id} card={card} isDark={isDark} />)}
                        <span className="break-words">{d.texto}</span>
                    </div>
                )}

                {c.fase === 2 && (
                    <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[13px]">
                        {quem && <span><span style={{ color: p.MUTED }}>Quem recebe:</span> <span className="font-medium">{quem}</span></span>}
                        <span><span style={{ color: p.MUTED }}>Início</span> <span className="tabular-nums font-medium">{horaNoDia(c.iniciado_em, data)}</span></span>
                        {c.recebido_em && <span><span style={{ color: p.MUTED }}>Fim</span> <span className="tabular-nums font-medium">{horaNoDia(c.recebido_em, data)}</span></span>}
                    </div>
                )}

                <div className={`text-[13px] ${t.forte ? 'font-semibold' : ''}`} style={{ color: t.cor }}>{t.texto}</div>

                {(acoes || comentarios) && (
                    <div className="flex flex-wrap items-stretch gap-2 pt-1">
                        {comentarios}
                        {acoes}
                    </div>
                )}
            </div>
        );
    };

    const tile = (titulo: string, valor: ReactNode, sub: string, destaque?: string) => (
        <div className="rounded-xl px-3 py-3 sm:px-4 sm:py-3.5 min-w-0" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="text-[11px] sm:text-xs font-semibold uppercase tracking-wide" style={{ color: p.MUTED }}>{titulo}</div>
            <div className="text-xl sm:text-2xl font-bold mt-1" style={{ color: destaque ?? p.TEXT }}>{valor}</div>
            <div className="text-xs sm:text-[13px] line-clamp-2 sm:line-clamp-none" style={{ color: p.MUTED }} title={sub}>{sub}</div>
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
                            {(!opcoes.notasNoInicio || iniciando.manual) && <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{notasTexto(iniciando)}{iniciando.manual && ' · lançado à mão'}</div>}
                            {iniciando.manual?.observacao && <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{iniciando.manual.observacao}</div>}
                        </div>
                        {opcoes.notasNoInicio && !iniciando.manual && (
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
                        <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                            <button type="button" onClick={() => setIniciando(null)}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium"
                                style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                Cancelar
                            </button>
                            <button type="submit" disabled={ocupado === iniciando.chave || (opcoes.notasNoInicio && !iniciando.manual && ativasMarcadas === 0)}
                                title={opcoes.notasNoInicio && !iniciando.manual && ativasMarcadas === 0 ? 'Marque pelo menos uma nota' : undefined}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium text-white disabled:opacity-50"
                                style={{ background: p.ACCENT }}>
                                {ocupado === iniciando.chave ? 'Iniciando…'
                                    : opcoes.notasNoInicio && !iniciando.manual ? `Iniciar recebimento (${ativasMarcadas} ${ativasMarcadas === 1 ? 'nota' : 'notas'})` : 'Iniciar recebimento'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <Modal aberto={!!finalizando} onFechar={() => setFinalizando(null)} titulo="Marcar como recebida" p={p}>
                {finalizando && (
                    <form className="space-y-4" onSubmit={e => { e.preventDefault(); confirmarFim(); }}>
                        <div>
                            <div className="text-sm font-semibold" style={{ color: p.TEXT }}>{finalizando.fornecedor}</div>
                            <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>
                                {notasTexto(finalizando)} · recebimento começou em {format(parseISO(finalizando.iniciado_em!), 'dd/MM')} às {hora(finalizando.iniciado_em)}
                                {finalizando.conferente || finalizando.iniciado_por ? ` · ${finalizando.conferente || finalizando.iniciado_por}` : ''}
                            </div>
                        </div>
                        <fieldset className="space-y-2">
                            <legend className="text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>Quando o recebimento terminou?</legend>
                            {[
                                { agora: false, titulo: 'Em outro dia e hora', sub: 'o recebimento terminou antes e ninguém marcou na hora' },
                                { agora: true, titulo: 'Agora', sub: `${format(agora, 'dd/MM')} às ${format(agora, 'HH:mm')}` },
                            ].map(o => {
                                const on = fimAgora === o.agora;
                                return (
                                    <label key={o.titulo} className="flex items-start gap-2.5 rounded-lg px-3 py-2.5 text-sm cursor-pointer"
                                        style={{ background: on ? p.ACCENT + '14' : p.SURFACE, border: `1px solid ${on ? p.ACCENT : p.BORDER}`, color: p.TEXT }}>
                                        <input type="radio" name="fim-recebimento" checked={on} onChange={() => setFimAgora(o.agora)} className="mt-0.5" />
                                        <span>
                                            <span className="font-medium">{o.titulo}</span>
                                            <span className="block text-xs" style={{ color: p.MUTED }}>{o.sub}</span>
                                        </span>
                                    </label>
                                );
                            })}
                        </fieldset>
                        {!fimAgora && (
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label htmlFor="fim-dia" className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>Dia</label>
                                    <input id="fim-dia" type="date" value={fimDia} onChange={e => setFimDia(e.target.value)}
                                        min={format(parseISO(finalizando.iniciado_em!), 'yyyy-MM-dd')} max={hoje}
                                        className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                                        style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}`, colorScheme: isDark ? 'dark' : 'light' }} />
                                </div>
                                <div>
                                    <label htmlFor="fim-hora" className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>Hora</label>
                                    <input id="fim-hora" type="time" value={fimHora} onChange={e => setFimHora(e.target.value)} autoFocus
                                        className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                                        style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}`, colorScheme: isDark ? 'dark' : 'light' }} />
                                </div>
                            </div>
                        )}
                        {erroDoFim && (fimDia && fimHora) && <p className="text-xs" style={{ color: p.RED }}>{erroDoFim}</p>}
                        <p className="text-xs" style={{ color: p.MUTED }}>
                            O caminhão fica verde (Nota recebida) com o fim no dia e na hora escolhidos, e a planilha mostra esse fim.
                            Se foi engano, o botão “Reabrir” volta para recebimento iniciado.
                        </p>
                        <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                            <button type="button" onClick={() => setFinalizando(null)}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium"
                                style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                Cancelar
                            </button>
                            <button type="submit" disabled={ocupado === finalizando.chave || !!erroDoFim}
                                title={erroDoFim ?? undefined}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium text-white disabled:opacity-50"
                                style={{ background: isDark ? '#238636' : '#1f883d' }}>
                                {ocupado === finalizando.chave ? 'Marcando…' : 'Marcar como recebida'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <Modal aberto={!!recusando} onFechar={() => setRecusando(null)} titulo="Recusado / recolhido" p={p}>
                {recusando && (
                    <form className="space-y-4" onSubmit={e => { e.preventDefault(); confirmarRecusa(); }}>
                        <div>
                            <div className="text-sm font-semibold" style={{ color: p.TEXT }}>{recusando.fornecedor}</div>
                            <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>
                                {notasTexto(recusando)} · chegou {hora(recusando.chegou_em)} · {ROTULO[recusando.estado]}
                            </div>
                        </div>
                        <div>
                            <label htmlFor="motivo-recusa" className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                                Motivo<span style={{ color: p.RED }} className="ml-0.5">*</span>
                            </label>
                            <textarea id="motivo-recusa" value={motivoRecusa} maxLength={500} rows={3} autoFocus
                                onChange={e => setMotivoRecusa(e.target.value)}
                                placeholder="Ex.: nota recolhida pelo fornecedor; mercadoria recusada na doca"
                                className="block w-full rounded-lg text-sm px-3 py-2 outline-none resize-y"
                                style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                        </div>
                        <p className="text-xs" style={{ color: p.MUTED }}>
                            O caminhão fica vermelho (Recusada ou recolhida), sai da vez do PRÓXIMO e o motivo vai para a planilha.
                            A nota na tela de Notas não muda. Se foi engano, o botão “Desfazer recusa” volta a linha como estava.
                        </p>
                        <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                            <button type="button" onClick={() => setRecusando(null)}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium"
                                style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                Cancelar
                            </button>
                            <button type="submit" disabled={ocupado === recusando.chave || !motivoRecusa.trim()}
                                title={!motivoRecusa.trim() ? 'Escreva o motivo' : undefined}
                                className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium text-white disabled:opacity-50"
                                style={{ background: isDark ? '#da3633' : '#cf222e' }}>
                                {ocupado === recusando.chave ? 'Marcando…' : 'Marcar como recusado / recolhido'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <Modal aberto={lancando} onFechar={() => setLancando(false)} titulo="Lançar caminhão" p={p}>
                <form className="space-y-4" onSubmit={e => { e.preventDefault(); lancarCaminhao(); }}>
                    <p className="text-xs" style={{ color: p.MUTED }}>
                        Para o caminhão que chegou sem nota lançada. Ele entra como <strong>aguardando recebimento</strong> e segue o recebimento de sempre.
                    </p>
                    <div>
                        <label className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                            Fornecedor<span style={{ color: p.RED }} className="ml-0.5">*</span>
                        </label>
                        {formCaminhao.foraDaLista ? (
                            <input type="text" value={formCaminhao.nome} autoComplete="off" maxLength={255}
                                onChange={e => mudarCaminhao(['fornecedor_nome'], f => ({ ...f, nome: e.target.value }))}
                                placeholder="Nome do fornecedor"
                                className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                                style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${errosCaminhao.fornecedor_nome ? p.RED : p.INPUT_BORDER}` }} />
                        ) : (
                            <CampoFornecedor fornecedores={fornecedores ?? []} carregando={!fornecedores} valor={formCaminhao.fornecedor}
                                onChange={v => mudarCaminhao(['fornecedor_id'], f => ({ ...f, fornecedor: v }))} erro={errosCaminhao.fornecedor_id} p={p} />
                        )}
                        {formCaminhao.foraDaLista && errosCaminhao.fornecedor_nome && <p className="text-xs mt-1" style={{ color: p.RED }}>{errosCaminhao.fornecedor_nome}</p>}
                        <label className="flex items-center gap-2 mt-2 cursor-pointer select-none">
                            <input type="checkbox" checked={formCaminhao.foraDaLista}
                                onChange={e => mudarCaminhao(['fornecedor_id', 'fornecedor_nome'], f => ({ ...f, foraDaLista: e.target.checked }))}
                                style={{ accentColor: p.ACCENT }} />
                            <span className="text-sm" style={{ color: p.MUTED }}>Não está na lista: escrever o nome</span>
                        </label>
                    </div>
                    <fieldset>
                        <legend className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                            Lojas<span style={{ color: p.RED }} className="ml-0.5">*</span>
                        </legend>
                        <div className="flex flex-wrap gap-1.5">
                            {lojas.map(l => {
                                const on = formCaminhao.lojas.includes(l);
                                return (
                                    <button key={l} type="button" aria-pressed={on}
                                        onClick={() => mudarCaminhao(['lojas'], f => ({ ...f, lojas: on ? f.lojas.filter(x => x !== l) : [...f.lojas, l].sort((a, b) => a - b) }))}
                                        className="text-sm px-2.5 py-2 rounded-lg transition font-medium"
                                        style={{ background: on ? p.ACCENT + '22' : 'transparent', border: `1px solid ${on ? p.ACCENT : p.BORDER}`, color: on ? p.ACCENT : p.TEXT }}>
                                        {loja2(l)}
                                    </button>
                                );
                            })}
                        </div>
                        {errosCaminhao.lojas && <p className="text-xs mt-1" style={{ color: p.RED }}>{errosCaminhao.lojas}</p>}
                    </fieldset>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label htmlFor="hora-caminhao" className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>Chegou às</label>
                            <input id="hora-caminhao" type="time" value={formCaminhao.hora}
                                onChange={e => mudarCaminhao(['hora'], f => ({ ...f, hora: e.target.value }))}
                                className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                                style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${errosCaminhao.hora ? p.RED : p.INPUT_BORDER}`, colorScheme: isDark ? 'dark' : 'light' }} />
                            {errosCaminhao.hora && <p className="text-xs mt-1" style={{ color: p.RED }}>{errosCaminhao.hora}</p>}
                        </div>
                        <div className="sm:col-span-2">
                            <label htmlFor="obs-caminhao" className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                                Observação <span className="font-normal">(opcional)</span>
                            </label>
                            <input id="obs-caminhao" type="text" value={formCaminhao.observacao} maxLength={500}
                                onChange={e => mudarCaminhao(['observacao'], f => ({ ...f, observacao: e.target.value }))}
                                placeholder="Ex.: troca, devolução, sem nota"
                                className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                                style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${errosCaminhao.observacao ? p.RED : p.INPUT_BORDER}` }} />
                        </div>
                    </div>
                    <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 pt-1">
                        <button type="button" onClick={() => setLancando(false)} className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium"
                            style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                            Cancelar
                        </button>
                        <button type="submit" disabled={salvandoCaminhao}
                            className="w-full sm:w-auto rounded-lg px-4 py-2.5 sm:py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {salvandoCaminhao ? 'Lançando…' : 'Lançar caminhão'}
                        </button>
                    </div>
                </form>
            </Modal>

            <Modal aberto={!!alvoAberto} onFechar={() => setAlvoAberto(null)} titulo="Comentários do caminhão" p={p}>
                {alvoAberto && !linhaComentada && (
                    <p className="text-sm" style={{ color: p.MUTED }}>Este caminhão saiu da lista do dia.</p>
                )}
                {linhaComentada && (
                    <div className="space-y-4">
                        <div>
                            <div className="text-sm font-semibold" style={{ color: p.TEXT }}>{linhaComentada.fornecedor}</div>
                            <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>
                                {notasTexto(linhaComentada)} · chegou {hora(linhaComentada.chegou_em)} · {ROTULO[linhaComentada.estado]}
                            </div>
                        </div>
                        <ul className="space-y-2 max-h-80 overflow-y-auto pr-1" aria-label="Comentários">
                            {linhaComentada.comentarios.length === 0 && (
                                <li className="text-sm text-center py-4" style={{ color: p.MUTED }}>Nenhum comentário ainda.</li>
                            )}
                            {linhaComentada.comentarios.map(k => (
                                <li key={k.id} className="rounded-lg px-3 py-2" style={{ background: p.HOVER_ROW, border: `1px solid ${p.BORDER}` }}>
                                    <div className="flex items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                                        <span className="font-semibold" style={{ color: p.TEXT }}>{k.autor ?? '—'}</span>
                                        <span className="tabular-nums">{k.em ? format(parseISO(k.em), k.em.slice(0, 10) === data ? 'HH:mm' : 'dd/MM HH:mm') : ''}</span>
                                        {can.marcarChegadas && (k.autor_id === user.id || user.role === 'admin') && (
                                            <button type="button" onClick={() => apagarComentario(k)} disabled={salvandoComentario}
                                                className="ml-auto font-medium hover:underline disabled:opacity-50" style={{ color: p.RED }}>
                                                Apagar
                                            </button>
                                        )}
                                    </div>
                                    <p className="text-sm mt-0.5 whitespace-pre-wrap break-words" style={{ color: p.TEXT }}>{k.texto}</p>
                                </li>
                            ))}
                        </ul>
                        {can.marcarChegadas ? (
                            <form className="space-y-2" onSubmit={e => { e.preventDefault(); comentar(); }}>
                                <label htmlFor="texto-comentario" className="sr-only">Comentário</label>
                                <textarea id="texto-comentario" value={textoComentario} maxLength={1000} rows={3}
                                    onChange={e => setTextoComentario(e.target.value)}
                                    onKeyDown={e => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); comentar(); } }}
                                    placeholder="Ex.: tem troca, esperando o boleto, não está na porta…"
                                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none resize-y"
                                    style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                                <div className="flex items-center justify-end gap-2">
                                    <span className="text-xs mr-auto" style={{ color: p.MUTED }}>Todos que veem a aba leem.</span>
                                    <button type="submit" disabled={salvandoComentario || !textoComentario.trim()}
                                        className="rounded-lg px-4 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                                        {salvandoComentario ? 'Salvando…' : 'Comentar'}
                                    </button>
                                </div>
                            </form>
                        ) : (
                            <p className="text-xs" style={{ color: p.MUTED }}>Só quem pode mexer nos Caminhões comenta.</p>
                        )}
                    </div>
                )}
            </Modal>

            <div className="flex-1 w-full py-6 px-4 sm:px-6 lg:px-8 mx-auto space-y-4" style={{ background: p.BG }}>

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
                    <h1 className="w-full sm:w-auto text-lg font-semibold sm:ml-1" style={{ color: p.TEXT }}>Chegadas do dia</h1>
                    <span className="hidden sm:inline text-[13px]" style={{ color: p.MUTED }}>
                        uma linha por caminhão, em ordem de chegada
                    </span>
                    {/* Estatísticas e Histórico, só do admin: pedido de 23/12/2026. */}
                    {(can.verEstatisticasCaminhoes || can.verHistoricoCaminhoes) && (
                        <nav aria-label="Mais da aba Caminhões" className="flex items-center gap-1 text-[13px] font-medium">
                            {can.verEstatisticasCaminhoes && (
                                <Link href={route('estatisticas.caminhoes')} className="inline-flex items-center gap-1 rounded-md px-2 py-1 hover:underline underline-offset-2" style={{ color: p.ACCENT }}>
                                    <Icone path="M4 19V9m6 10V5m6 14v-7m4 7H2" /> Estatísticas
                                </Link>
                            )}
                            {can.verHistoricoCaminhoes && (
                                <Link href={route('chegadas.historico')} className="inline-flex items-center gap-1 rounded-md px-2 py-1 hover:underline underline-offset-2" style={{ color: p.ACCENT }}>
                                    <Icone path="M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z" /> Histórico
                                </Link>
                            )}
                        </nav>
                    )}
                    {/* No celular os dois botões dividem uma linha inteira. */}
                    <div className="flex w-full sm:w-auto sm:ml-auto gap-2">
                        {can.marcarChegadas && ehHoje && (
                            <button type="button" onClick={abrirLancar}
                                className="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 px-4 py-2.5 sm:py-2 text-sm font-medium rounded-lg transition hover:brightness-110 whitespace-nowrap"
                                style={{ background: p.SURFACE, color: p.ACCENT, border: `1px solid ${p.ACCENT}` }}>
                                <Icone path="M12 4v16m8-8H4" /> Lançar caminhão
                            </button>
                        )}
                        <a href={excelUrl}
                            className="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 px-4 py-2.5 sm:py-2 text-sm font-medium text-white rounded-lg transition hover:brightness-110 whitespace-nowrap"
                            style={{ background: p.ACCENT }}>
                            <Icone path="M12 4v11m0 0l-4-4m4 4l4-4M5 20h14" />
                            <span className="sm:hidden">Planilha do dia</span>
                            <span className="hidden sm:inline">Baixar planilha do dia</span>
                        </a>
                    </div>
                </div>

                {/* ── Busca e lojas ─────────────────────────────────────────────
                    No celular: a busca na largura toda e as lojas numa faixa
                    que rola para o lado (são muitas para 375px), como em Notas. */}
                <div className="flex flex-wrap items-center gap-x-2.5 gap-y-2">
                    <div className="relative w-full sm:w-72">
                        <input type="search" value={busca} onChange={e => setBusca(e.target.value)}
                            onKeyDown={e => { if (e.key === 'Escape') setBusca(''); }}
                            placeholder={opcoes.esconderNumeros ? 'Buscar fornecedor ou conferente…' : 'Buscar fornecedor, nota ou conferente…'}
                            aria-label="Buscar caminhão"
                            className="w-full rounded-lg text-sm pl-8 pr-3 py-2.5 sm:py-2 outline-none"
                            style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${termo ? p.ACCENT : p.INPUT_BORDER}` }} />
                        <span className="absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" style={{ color: p.MUTED }}>
                            <Icone path="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </span>
                    </div>
                    <div className="flex items-center gap-1.5 max-w-full rolagem-x scrollbar-oculta -my-1 py-1">
                        <span className="text-sm mr-0.5 shrink-0" style={{ color: p.MUTED }}>Lojas:</span>
                        {lojas.map(l => {
                            const on = lojasSel.includes(l);
                            return (
                                <button key={l} type="button" onClick={() => alternarLoja(l)} aria-pressed={on}
                                    title={on ? `Desmarcar loja ${loja2(l)}` : 'Mostrar só as lojas marcadas'}
                                    className="text-sm px-2.5 py-2 rounded-lg transition font-medium shrink-0"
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
                            <button type="button" onClick={() => setLojasSel([])} className="text-sm px-2 py-2 font-medium shrink-0 whitespace-nowrap" style={{ color: p.ACCENT }}>
                                Mostrar todas
                            </button>
                        )}
                    </div>
                    <span className="w-full lg:w-auto text-xs sm:text-[13px] lg:ml-1" style={{ color: filtroSalvo === 'erro' ? p.RED : p.MUTED }}>
                        {filtroSalvo === 'erro'
                            ? 'Não foi possível fixar o filtro na sua conta. Tente de novo.'
                            : lojasSel.length
                                ? `📌 Fixado na sua conta: toda vez que você entrar, vê só ${lojasSel.length === 1 ? 'a loja' : 'as lojas'} ${lojasSel.map(loja2).join(', ')}.`
                                : 'Nenhuma marcada: mostrando todas. A loja que você marcar fica fixada na sua conta.'}
                    </span>
                </div>

                {termo && (
                    <div className="flex flex-wrap items-center gap-2 text-[13px]" role="status" style={{ color: p.TEXT }}>
                        <span>
                            {achados.length === 0 ? <>Nenhum caminhão com “<strong>{busca.trim()}</strong>”</>
                                : <><strong>{achados.length}</strong> {achados.length === 1 ? 'caminhão encontrado' : 'caminhões encontrados'} com “<strong>{busca.trim()}</strong>”</>}
                            {lojasSel.length > 0 && <span style={{ color: p.MUTED }}> (só nas lojas marcadas)</span>}
                        </span>
                        <button type="button" onClick={() => setBusca('')} className="font-medium underline" style={{ color: p.ACCENT }}>
                            Limpar busca
                        </button>
                    </div>
                )}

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
                <div className="grid gap-2 sm:gap-3 grid-cols-2 xl:grid-cols-4">
                    {tile('Notas pendentes', f1.filter(c => c.estado === 'pendente').length, 'na porta, esperando o pré-lote liberar')}
                    {tile('Aguardando recebimento', aguardando.length,
                        proximo ? `Próximo: ${proximo.fornecedor}, pronto desde ${hora(proximo.pronta_em)}` : 'ninguém esperando a doca',
                        cor('aguardando').texto)}
                    {tile('Espera até iniciar', media(esperas), 'média do dia, da liberação até iniciar o recebimento')}
                    {tile('Tempo de recebimento', media(recebimentos), 'média do dia, de iniciado até recebida')}
                </div>

                {/* ── Fase 1 ────────────────────────────────────────────────── */}
                {secao(1, 'Nota', 'atualiza sozinha pela tela de Notas', chips(v1, FASE_1, filtro1, setFiltro1), fase1, (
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
                                            <td className={tdClasse} style={td}>{chegada(c)}</td>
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
                                                <div className="flex flex-wrap items-center justify-end gap-1.5">
                                                    {botaoComentarios(c)}
                                                    {acoesFase1(c)}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                ))}

                {/* ── Fase 2 ────────────────────────────────────────────────── */}
                {secao(2, 'Recebimento', 'quem está no recebimento marca quando inicia e quando termina', chips(v2, FASE_2, filtro2, setFiltro2), fase2, (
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
                                            <td className={tdClasse} style={td}>{chegada(c)}</td>
                                            <td className={tdClasse} style={td}>{fornecedor(c)}</td>
                                            <td className={tdClasse} style={td}>{pilula(c.estado)}</td>
                                            <td className={tdClasse} style={td}>
                                                <span title={c.iniciado_por ? `Iniciado no sistema por ${c.iniciado_por}${c.recebido_por ? `; recebida marcada por ${c.recebido_por}` : ''}` : undefined}>
                                                    {quem}
                                                </span>
                                            </td>
                                            <td className={tdClasse} style={td}><span className="tabular-nums whitespace-nowrap">{horaNoDia(c.iniciado_em, data)}</span></td>
                                            <td className={tdClasse} style={td}><span className="tabular-nums whitespace-nowrap">{horaNoDia(c.recebido_em, data)}</span></td>
                                            <td className={tdClasse} style={td}>
                                                <span className={`text-[13px] ${t.forte ? 'font-semibold' : ''}`} style={{ color: t.cor }}>{t.texto}</span>
                                            </td>
                                            <td className={tdClasse} style={td}>
                                                <div className="flex flex-wrap items-center justify-end gap-1.5">
                                                    {botaoComentarios(c)}
                                                    {acoesFase2(c)}
                                                </div>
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
                        Notas do mesmo fornecedor e da mesma loja lançadas com até {janela} minutos de diferença ficam na mesma linha (o mesmo caminhão); loja diferente é outro caminhão.
                        Só entra o caminhão que o recebimento lançou na fila Caminhão na porta, inclusive a nota antecipada lançada de novo ali quando o caminhão chega.
                        O que o pré-lote faz (lançar no Pré-lote, liberar, devolver, trocar a fila) não cria caminhão.
                        Caminhão sem nota: “Lançar caminhão” (entra como aguardando recebimento). Os comentários de cada caminhão saem também na planilha.
                        Caminhão que foi embora ou teve a nota recolhida: “Recusado / recolhido”, com o motivo (fica vermelho só aqui; a nota em Notas não muda).
                        Nota com uma tag desligada em Configurações › Caminhões (CEASA, CONSIG., FEIRA, USO/CONS.) não vira caminhão.
                        Caminhão que não terminou passa para o dia seguinte (com a data em que chegou) até ser recebido ou recusado, por até 7 dias.
                        Dia {dataLonga}.
                    </p>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

