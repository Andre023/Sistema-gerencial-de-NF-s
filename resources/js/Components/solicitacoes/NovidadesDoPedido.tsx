import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import Icone from '@/Components/painel/Icone';
import { biparSolicitacao } from '@/lib/som';
import { usePaleta } from '@/lib/tema';
import type { Palette } from '@/lib/tema';
import { AVISO_DA_MUDANCA, BALAO, MudancaDoPedido } from '@/lib/solicitacoes';
import { aindaNaoAnunciados, somLigado } from './AvisosDoSetor';
import { avisarQueMudou } from './Conversa';

/**
 * O aviso para QUEM PEDIU a cada mudança no pedido (pedido do Samuell,
 * 16/12/2026; antes avisava só o "pronto"): alguém do setor começou a fazer,
 * passou para outra pessoa, voltou para a fila, ficou pronto, foi recusado,
 * foi reaberto ou o administrador corrigiu. Chega em qualquer tela do
 * sistema, para a conta que fez o pedido:
 *
 *   • um cartão no canto inferior esquerdo, com a cor da mudança (verde quando
 *     fica pronto), que fica até a pessoa fechar (ou abrir o pedido):
 *     continua na tela ao trocar de página e ao recarregar (guardado na aba,
 *     em sessionStorage). Uma mudança nova no mesmo pedido troca o cartão dele;
 *   • o som das solicitações e o aviso do Windows ("Pedido pronto · setor",
 *     "Pedido recusado · setor"...). Só UMA aba toca o som e avisa o Windows.
 *
 * Como chega: evento ao vivo no canal pessoal da conta (`usuario.{id}`, que o
 * chat e o sino também usam: aqui só se para de ouvir este evento, nunca se sai
 * do canal) e, por garantia, uma conferência ao abrir o sistema e a cada minuto
 * ENQUANTO a conta tiver pedido em aberto (sem pedido esperando, não confere à
 * toa). O que mudou com o sistema fechado aparece ao abrir de novo (até 3 dias,
 * ver NovidadesDoPedido no servidor), porque o navegador lembra o último aviso
 * que já mostrou.
 *
 * O comentário do setor (ou do administrador) no pedido também avisa: o
 * cartão traz o texto, com o nome do setor (nunca o de quem escreveu), e
 * "Responder" abre a página do pedido já na conversa.
 */

interface Novidade {
    /** O número da linha no histórico do pedido (a mudança mais recente dele). */
    id: number;
    evento: MudancaDoPedido;
    codigo: string; setor: string | null; tipo: string | null; resumo: string;
    resposta: string | null; lojas: string | null; link: string;
    /** Na correção do administrador: o que mudou ("tipo, prioridade"). */
    mudou: string | null;
    /** No comentário: quem escreveu (o setor ou "Administrador do sistema") e o texto. */
    comentario?: { lado: string; nome: string; texto: string } | null;
}

interface EstadoDaConta { ultima?: number; conferida: number; esperando: boolean; naTela: Novidade[] }

const RELOGIO = 'M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z';
const VOLTA = 'M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3';

/** Como cada mudança aparece: o título e a frase (os mesmos da página do pedido), a cor e o desenho do cartão. */
const COMO: Record<MudancaDoPedido, { titulo: string; frase: string; cor: (p: Palette) => string; icone: string }> = {
    assumida:  { ...AVISO_DA_MUDANCA.assumida, cor: p => p.ACCENT, icone: RELOGIO },
    trocou:    { ...AVISO_DA_MUDANCA.trocou, cor: p => p.ACCENT, icone: RELOGIO },
    devolvida: { ...AVISO_DA_MUDANCA.devolvida, cor: p => p.AMBER, icone: VOLTA },
    resolvida: { ...AVISO_DA_MUDANCA.resolvida, cor: p => p.GREEN, icone: 'M4.5 12.75l6 6 9-13.5' },
    recusada:  { ...AVISO_DA_MUDANCA.recusada, cor: p => p.RED, icone: 'M6 18L18 6M6 6l12 12' },
    reaberta:  { ...AVISO_DA_MUDANCA.reaberta, cor: p => p.AMBER, icone: VOLTA },
    editada:   { ...AVISO_DA_MUDANCA.editada, cor: p => p.ACCENT, icone: 'M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z' },
    comentario: { ...AVISO_DA_MUDANCA.comentario, cor: p => p.TEAL, icone: BALAO },
};

/** A frase do cartão: no comentário do administrador, diz que foi ele. */
const fraseDa = (x: Novidade): string =>
    x.evento === 'comentario' && x.comentario?.lado === 'admin' ? 'O administrador escreveu no seu pedido' : COMO[x.evento].frase;

/** Só pronto e recusado têm a resposta do setor (no recusado, é o motivo). */
const rotuloDaResposta = (x: Novidade): string | null =>
    x.evento === 'resolvida' ? 'Resposta' : x.evento === 'recusada' ? 'Motivo' : null;

const INTERVALO = 60_000;
/** Ao trocar de tela, só confere de novo se a última conferência tiver mais que isto. */
const ENTRE_TELAS = 20_000;
const EVENTO = '.NovidadeNoPedido';
const MAXIMO_NA_TELA = 4;
/** Mais mudanças que isto de uma vez (ex.: ao abrir depois do fim de semana): um aviso do Windows só, com o total. */
const AVISOS_SEPARADOS = 3;

/**
 * Os cartões na tela desta aba: sobrevivem ao recarregar, somem ao fechar a
 * aba. O nome da chave é o da primeira versão (só "pronto"): o cartão que
 * estava na tela continua depois da atualização.
 */
const chaveDaAba = (userId: number) => `solicitacoes:prontas-na-tela:${userId}`;

function lerDaAba(userId: number): Novidade[] {
    try {
        const lista = JSON.parse(sessionStorage.getItem(chaveDaAba(userId)) ?? '[]');
        return Array.isArray(lista)
            ? lista
                .filter(x => x && typeof x.id === 'number' && typeof x.link === 'string' && x.link.startsWith(`${window.location.origin}/`))
                // Cartão da primeira versão: era sempre "pronto".
                .map(x => ({ ...x, evento: x.evento in COMO ? x.evento : 'resolvida', mudou: x.mudou ?? null, comentario: x.comentario ?? null }))
                .slice(0, MAXIMO_NA_TELA)
            : [];
    } catch { return []; }
}

function guardarNaAba(userId: number, lista: Novidade[]): void {
    try {
        if (lista.length) sessionStorage.setItem(chaveDaAba(userId), JSON.stringify(lista));
        else sessionStorage.removeItem(chaveDaAba(userId));
    } catch { /* sem armazenamento: só não sobrevive ao recarregar */ }
}

/** Fica no módulo: sobrevive à troca de página (e é separado por conta). */
const porConta = new Map<number, EstadoDaConta>();
const estadoDa = (userId: number): EstadoDaConta => {
    let e = porConta.get(userId);
    if (!e) { e = { conferida: 0, esperando: false, naTela: lerDaAba(userId) }; porConta.set(userId, e); }
    return e;
};

/**
 * A mesma marca que aindaNaoAnunciados(`pronto:<conta>`) usa: o último aviso
 * que este navegador já mostrou. O nome é o da primeira versão, de propósito:
 * o que ficou pronto com o sistema fechado ainda avisa depois da atualização.
 */
const MARCA = (userId: number) => `pronto:${userId}`;
const chaveDoNavegador = (userId: number) => `solicitacoes:anunciado:${MARCA(userId)}`;

function lerMarca(userId: number): number | undefined {
    try {
        const n = Number(localStorage.getItem(chaveDoNavegador(userId)));
        return n > 0 ? n : undefined;
    } catch { return undefined; }
}

function avisarNoWindows(titulo: string, corpo: string, tag: string, link: string | null): void {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    try {
        const aviso = new Notification(titulo, { body: corpo, tag, icon: '/favicon-32.png' });
        aviso.onclick = () => {
            window.focus();
            if (link) router.visit(link);
            aviso.close();
        };
    } catch { /* alguns navegadores só deixam avisar por service worker; o cartão na tela continua */ }
}

function avisarNovidades(lista: Novidade[]): void {
    if (lista.length > AVISOS_SEPARADOS) {
        avisarNoWindows(`${lista.length} pedidos seus mudaram`,
            lista.slice(0, 5).map(x => `${COMO[x.evento].titulo}${x.tipo ? `: ${x.tipo}` : ''}${x.setor ? ` (${x.setor})` : ''}`).join('\n'),
            'solicitacao-novidades', null);
        return;
    }
    lista.forEach(x => {
        const resposta = rotuloDaResposta(x);
        avisarNoWindows(
            `${COMO[x.evento].titulo} · ${x.setor ?? 'Solicitações'}`,
            x.comentario
                ? `${x.comentario.nome}: ${x.comentario.texto}${x.tipo ? `\n${x.tipo}` : ''}`
                : `${fraseDa(x)}.${x.tipo ? `\n${x.tipo}` : ''}${x.lojas ? ` · ${x.lojas}` : ''}\n${x.resumo}`
                    + `${resposta && x.resposta ? `\n${resposta}: ${x.resposta}` : ''}${x.mudou ? `\nMudou: ${x.mudou}` : ''}`,
            // Uma mudança nova no mesmo pedido troca o aviso dele.
            `solicitacao-novidade-${x.codigo}`, x.link);
    });
}

export default function NovidadesDoPedido() {
    const props = usePage().props as { auth?: { user?: { id: number } | null } };
    const userId = props.auth?.user?.id ?? null;

    const [naTela, setNaTela] = useState<Novidade[]>(() => (userId === null ? [] : estadoDa(userId).naTela));
    const emCurso = useRef(false);
    const deNovo = useRef(false);

    const mostrar = useCallback((lista: Novidade[]) => {
        if (userId === null) return;
        estadoDa(userId).naTela = lista;
        guardarNaAba(userId, lista);
        setNaTela(lista);
    }, [userId]);

    const verificar = useCallback(async (): Promise<void> => {
        if (userId === null) return;
        if (emCurso.current) { deNovo.current = true; return; }
        emCurso.current = true;
        const estado = estadoDa(userId);
        try {
            const depois = estado.ultima ?? lerMarca(userId);
            const { data } = await axios.get(route('solicitacoes.novidades'), { params: depois === undefined ? {} : { depois } });
            estado.conferida = Date.now();
            estado.esperando = !!data.esperando;
            estado.ultima = Math.max(depois ?? 0, Number(data.ultimaId) || 0);

            if (depois === undefined) {
                // Primeira vez neste navegador: só marca de onde partir, sem avisar o que é antigo.
                try { localStorage.setItem(chaveDoNavegador(userId), String(estado.ultima)); } catch { /* sem armazenamento */ }
                return;
            }

            const novidades: Novidade[] = (data.novidades ?? []).filter((x: Novidade) => x.evento in COMO);
            if (!novidades.length) return;

            // Um cartão por pedido: a mudança nova troca o cartão antigo do mesmo pedido.
            const pedidos = new Set(novidades.map(x => x.codigo));
            mostrar([...novidades, ...estado.naTela.filter(x => !pedidos.has(x.codigo))].slice(0, MAXIMO_NA_TELA));

            const anunciar = await aindaNaoAnunciados(MARCA(userId), novidades.map(x => x.id));
            if (anunciar.length) {
                if (somLigado()) biparSolicitacao();
                avisarNovidades(novidades.filter(x => anunciar.includes(x.id)));
            }
        } catch {
            /* sem rede ou sessão vencida: a próxima conferência tenta de novo */
        } finally {
            emCurso.current = false;
            if (deNovo.current) { deNovo.current = false; void verificar(); }
        }
    }, [userId, mostrar]);

    useEffect(() => {
        if (userId === null) return;
        if (Date.now() - estadoDa(userId).conferida > ENTRE_TELAS) void verificar();

        const canal = `usuario.${userId}`;
        let ouvindo = false;
        try {
            window.Echo?.private(canal).listen(EVENTO, () => { avisarQueMudou(); void verificar(); });
            ouvindo = true;
        } catch { /* sem tempo real: a conferência periódica cobre */ }

        const relogio = window.setInterval(() => { if (estadoDa(userId).esperando) void verificar(); }, INTERVALO);
        const aoVoltar = () => {
            if (document.visibilityState === 'visible' && Date.now() - estadoDa(userId).conferida > ENTRE_TELAS) void verificar();
        };
        document.addEventListener('visibilitychange', aoVoltar);

        return () => {
            window.clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            // O canal é dividido com o chat e o sino: só para de ouvir este evento.
            if (ouvindo) { try { window.Echo?.private(canal).stopListening(EVENTO); } catch { /* */ } }
        };
    }, [userId, verificar]);

    const fechar = useCallback((id: number) => {
        if (userId === null) return;
        mostrar(estadoDa(userId).naTela.filter(x => x.id !== id));
    }, [userId, mostrar]);

    if (userId === null || !naTela.length) return null;

    // Canto inferior esquerdo, o canto dos avisos de Solicitações.
    return (
        <div className="pointer-events-none fixed bottom-4 left-4 z-[61] flex w-[22rem] max-w-[calc(100vw-2rem)] flex-col gap-2" aria-live="polite">
            {naTela.map(x => <CartaoDaNovidade key={x.id} novidade={x} onFechar={() => fechar(x.id)} />)}
        </div>
    );
}

function CartaoDaNovidade({ novidade: x, onFechar }: { novidade: Novidade; onFechar: () => void }) {
    const { p } = usePaleta();
    const como = COMO[x.evento];
    const cor = como.cor(p);
    const resposta = rotuloDaResposta(x);
    const detalhe = [x.tipo, x.lojas].filter(Boolean).join(' · ');

    return (
        <section role="status" className="aviso-solicitacao pointer-events-auto overflow-hidden rounded-lg shadow-lg"
            style={{ backgroundColor: p.SURFACE, backgroundImage: `linear-gradient(${cor}14, ${cor}14)`, border: `1px solid ${cor}99`, borderLeft: `4px solid ${cor}` }}>
            <div className="flex items-center gap-2 px-3 pt-2.5">
                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md" style={{ background: cor, color: '#fff' }}>
                    <Icone path={como.icone} className="h-4 w-4" />
                </span>
                <span className="min-w-0 flex-1 truncate text-[11px] font-semibold uppercase tracking-wide" style={{ color: cor }}>
                    {como.titulo}{x.setor ? ` · ${x.setor}` : ''}
                </span>
                <button type="button" onClick={onFechar} aria-label="Fechar aviso"
                    className="flex h-6 w-6 items-center justify-center rounded-md text-base leading-none hover:opacity-70" style={{ color: p.MUTED }}>
                    ×
                </button>
            </div>
            <div className="px-3 pb-3 pt-1.5">
                <p className="text-sm font-medium" style={{ color: p.TEXT }}>{fraseDa(x)}</p>
                {detalhe && <p className="truncate text-xs" style={{ color: p.MUTED }} title={detalhe}>{detalhe}</p>}
                {x.comentario ? (
                    <p className="mt-1 line-clamp-3 whitespace-pre-wrap break-words text-sm" style={{ color: p.TEXT }}>
                        <span className="font-medium">{x.comentario.nome}: </span>{x.comentario.texto}
                    </p>
                ) : (
                    <p className="mt-0.5 line-clamp-2 text-sm" style={{ color: p.MUTED }}>{x.resumo}</p>
                )}
                {resposta && x.resposta && (
                    <p className="mt-1 line-clamp-3 text-sm" style={{ color: p.TEXT }}>
                        <span className="font-medium">{resposta}: </span>{x.resposta}
                    </p>
                )}
                {x.mudou && (
                    <p className="mt-1 text-sm" style={{ color: p.TEXT }}>
                        <span className="font-medium">Mudou: </span>{x.mudou}
                    </p>
                )}
                <Link href={x.link} onClick={onFechar}
                    className="mt-2 inline-flex rounded-md px-2.5 py-1 text-xs font-semibold"
                    style={{ background: cor + '1f', color: cor }}>
                    {x.evento === 'comentario' ? 'Responder' : 'Ver o pedido'}
                </Link>
            </div>
        </section>
    );
}
