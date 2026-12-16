import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import Icone from '@/Components/painel/Icone';
import { biparSolicitacao } from '@/lib/som';
import { usePaleta } from '@/lib/tema';
import { aindaNaoAnunciados, somLigado } from './AvisosDoSetor';

/**
 * O aviso para QUEM PEDIU: o setor marcou o pedido como resolvido (pedido do
 * Samuell, 16/12/2026). Chega em qualquer tela do sistema, para a conta que
 * fez o pedido:
 *
 *   • cartão VERDE no canto inferior esquerdo, que fica até a pessoa fechar
 *     (ou abrir o pedido): continua na tela ao trocar de página e ao
 *     recarregar (guardado na aba, em sessionStorage);
 *   • o som das solicitações e o aviso do Windows ("Pedido pronto · setor").
 *     Só UMA aba toca o som e avisa o Windows por pedido.
 *
 * Como chega: evento ao vivo no canal pessoal da conta (`usuario.{id}`, que o
 * chat e o sino também usam: aqui só se para de ouvir este evento, nunca se sai
 * do canal) e, por garantia, uma conferência ao abrir o sistema e a cada minuto
 * ENQUANTO a conta tiver pedido em aberto (sem pedido esperando, não confere à
 * toa). O que ficou pronto com o sistema fechado aparece ao abrir de novo (até
 * 3 dias, ver AvisosDePronto no servidor), porque o navegador lembra o último
 * aviso que já mostrou.
 */

interface Pronta {
    /** O número da linha "resolvida" no histórico do pedido. */
    id: number;
    codigo: string; setor: string | null; tipo: string | null; resumo: string;
    resposta: string | null; lojas: string | null; link: string;
}

interface EstadoDaConta { ultima?: number; conferida: number; esperando: boolean; naTela: Pronta[] }

const INTERVALO = 60_000;
/** Ao trocar de tela, só confere de novo se a última conferência tiver mais que isto. */
const ENTRE_TELAS = 20_000;
const EVENTO = '.SolicitacaoPronta';
const MAXIMO_NA_TELA = 4;

/** Os cartões na tela desta aba: sobrevivem ao recarregar, somem ao fechar a aba. */
const chaveDaAba = (userId: number) => `solicitacoes:prontas-na-tela:${userId}`;

function lerDaAba(userId: number): Pronta[] {
    try {
        const lista = JSON.parse(sessionStorage.getItem(chaveDaAba(userId)) ?? '[]');
        return Array.isArray(lista) ? lista.filter(x => x && typeof x.id === 'number' && typeof x.link === 'string' && x.link.startsWith(`${window.location.origin}/`)).slice(0, MAXIMO_NA_TELA) : [];
    } catch { return []; }
}

function guardarNaAba(userId: number, lista: Pronta[]): void {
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

/** A mesma marca que aindaNaoAnunciados(`pronto:<conta>`) usa: o último aviso que este navegador já mostrou. */
const chaveDoNavegador = (userId: number) => `solicitacoes:anunciado:pronto:${userId}`;

function lerMarca(userId: number): number | undefined {
    try {
        const n = Number(localStorage.getItem(chaveDoNavegador(userId)));
        return n > 0 ? n : undefined;
    } catch { return undefined; }
}

function avisarNoWindows(x: Pronta): void {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    try {
        const aviso = new Notification(`Pedido pronto · ${x.setor ?? 'Solicitações'}`, {
            body: `${x.tipo ?? 'Seu pedido'} foi resolvido.${x.lojas ? `\n${x.lojas}` : ''}\n${x.resumo}${x.resposta ? `\nResposta: ${x.resposta}` : ''}`,
            tag: `solicitacao-pronta-${x.id}`,
            icon: '/favicon-32.png',
        });
        aviso.onclick = () => {
            window.focus();
            router.visit(x.link);
            aviso.close();
        };
    } catch { /* alguns navegadores só deixam avisar por service worker; o cartão na tela continua */ }
}

export default function AvisosDePronto() {
    const props = usePage().props as { auth?: { user?: { id: number } | null } };
    const userId = props.auth?.user?.id ?? null;

    const [naTela, setNaTela] = useState<Pronta[]>(() => (userId === null ? [] : estadoDa(userId).naTela));
    const emCurso = useRef(false);
    const deNovo = useRef(false);

    const mostrar = useCallback((lista: Pronta[]) => {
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
            const { data } = await axios.get(route('solicitacoes.prontas'), { params: depois === undefined ? {} : { depois } });
            estado.conferida = Date.now();
            estado.esperando = !!data.esperando;
            estado.ultima = Math.max(depois ?? 0, Number(data.ultimaId) || 0);

            if (depois === undefined) {
                // Primeira vez neste navegador: só marca de onde partir, sem avisar o que é antigo.
                try { localStorage.setItem(chaveDoNavegador(userId), String(estado.ultima)); } catch { /* sem armazenamento */ }
                return;
            }

            const prontas: Pronta[] = data.prontas ?? [];
            if (!prontas.length) return;

            const ids = new Set(prontas.map(x => x.id));
            mostrar([...prontas, ...estado.naTela.filter(x => !ids.has(x.id))].slice(0, MAXIMO_NA_TELA));

            const anunciar = await aindaNaoAnunciados(`pronto:${userId}`, prontas.map(x => x.id));
            if (anunciar.length) {
                if (somLigado()) biparSolicitacao();
                prontas.filter(x => anunciar.includes(x.id)).forEach(avisarNoWindows);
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
            window.Echo?.private(canal).listen(EVENTO, () => void verificar());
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
            {naTela.map(x => <CartaoDePronto key={x.id} pronta={x} onFechar={() => fechar(x.id)} />)}
        </div>
    );
}

const VISTO = 'M4.5 12.75l6 6 9-13.5';

function CartaoDePronto({ pronta: x, onFechar }: { pronta: Pronta; onFechar: () => void }) {
    const { p } = usePaleta();
    const cor = p.GREEN;

    return (
        <section role="status" className="aviso-solicitacao pointer-events-auto overflow-hidden rounded-lg shadow-lg"
            style={{ backgroundColor: p.SURFACE, backgroundImage: `linear-gradient(${cor}14, ${cor}14)`, border: `1px solid ${cor}99`, borderLeft: `4px solid ${cor}` }}>
            <div className="flex items-center gap-2 px-3 pt-2.5">
                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md" style={{ background: cor, color: '#fff' }}>
                    <Icone path={VISTO} className="h-4 w-4" />
                </span>
                <span className="min-w-0 flex-1 truncate text-[11px] font-semibold uppercase tracking-wide" style={{ color: cor }}>
                    Pedido pronto{x.setor ? ` · ${x.setor}` : ''}
                </span>
                <button type="button" onClick={onFechar} aria-label="Fechar aviso"
                    className="flex h-6 w-6 items-center justify-center rounded-md text-base leading-none hover:opacity-70" style={{ color: p.MUTED }}>
                    ×
                </button>
            </div>
            <div className="px-3 pb-3 pt-1.5">
                <p className="text-sm font-medium" style={{ color: p.TEXT }}>{x.tipo ?? 'Seu pedido'} foi resolvido</p>
                {x.lojas && <p className="truncate text-xs" style={{ color: p.MUTED }} title={x.lojas}>{x.lojas}</p>}
                <p className="mt-0.5 line-clamp-2 text-sm" style={{ color: p.MUTED }}>{x.resumo}</p>
                {x.resposta && (
                    <p className="mt-1 line-clamp-3 text-sm" style={{ color: p.TEXT }}>
                        <span className="font-medium">Resposta: </span>{x.resposta}
                    </p>
                )}
                <Link href={x.link} onClick={onFechar}
                    className="mt-2 inline-flex rounded-md px-2.5 py-1 text-xs font-semibold"
                    style={{ background: cor + '1f', color: cor }}>
                    Ver o pedido
                </Link>
            </div>
        </section>
    );
}
