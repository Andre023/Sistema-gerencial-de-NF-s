import { createContext, ReactNode, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import Icone from '@/Components/painel/Icone';
import { biparSolicitacao } from '@/lib/som';
import { usePaleta } from '@/lib/tema';
import { corDaSolicitacao } from '@/lib/solicitacoes';

/**
 * Os avisos de pedido novo para quem está logado como setor.
 *
 * Valem no painel do setor e em QUALQUER tela do sistema aberta no mesmo
 * navegador (o login do setor convive com a conta). Para ninguém confundir com
 * os avisos de nota ou com o chat, tudo aqui tem identidade própria:
 *   • cartão no canto inferior ESQUERDO (os de nota ficam à direita), com a
 *     cor das solicitações e o selo "Solicitação";
 *   • som de três notas (o sino tem duas, o chat tem duas mais graves);
 *   • aviso do Windows com o título "Nova solicitação · <setor>".
 *
 * Como chega: evento ao vivo no canal do setor e, por garantia (tempo real
 * fora do ar, computador que dormiu), uma conferência a cada 45 segundos.
 * Só UMA aba toca o som e avisa o Windows por pedido.
 */

export interface NovaSolicitacao { id: number; codigo: string; tipo: string | null; solicitante: string; resumo: string; status: string }
interface SetorConectado { id: number; nome: string; abertas?: number }

const INTERVALO = 45_000;
const DURACAO = 15_000;
const CHAVE_SOM = 'solicitacoes:som';

/** O último pedido que cada setor já conhecia. Fica no módulo: sobrevive à troca de página. */
const ultimaPorSetor = new Map<number, number>();

export const INBOX = 'M9 3.75H6.912a2.25 2.25 0 00-2.15 1.588L2.35 13.177a2.25 2.25 0 00-.1.661V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18v-4.162c0-.224-.034-.447-.1-.661L19.24 5.338a2.25 2.25 0 00-2.15-1.588H15M2.25 13.5h3.86a2.25 2.25 0 012.012 1.244l.256.512a2.25 2.25 0 002.013 1.244h3.218a2.25 2.25 0 002.013-1.244l.256-.512a2.25 2.25 0 012.013-1.244h3.859M12 3v8.25m0 0l-3-3m3 3l3-3';

export function somLigado(): boolean {
    try { return localStorage.getItem(CHAVE_SOM) !== '0'; } catch { return true; }
}
export function ligarSom(ligado: boolean): void {
    try { localStorage.setItem(CHAVE_SOM, ligado ? '1' : '0'); } catch { /* sem armazenamento */ }
}

/** Dos pedidos recebidos, os que nenhuma outra aba deste navegador já anunciou. */
async function aindaNaoAnunciados(setorId: number, ids: number[]): Promise<number[]> {
    const chave = `solicitacoes:anunciado:${setorId}`;
    const separar = () => {
        const ja = Number(localStorage.getItem(chave) ?? 0);
        const novos = ids.filter(id => id > ja);
        if (novos.length) localStorage.setItem(chave, String(Math.max(...novos)));
        return novos;
    };
    try {
        const locks = (navigator as Navigator & { locks?: { request: (n: string, f: () => unknown) => Promise<unknown> } }).locks;
        return (locks ? await locks.request('solicitacoes-avisos', separar) : separar()) as number[];
    } catch {
        return ids;
    }
}

function avisarNoWindows(setorNome: string, n: NovaSolicitacao): void {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    try {
        const aviso = new Notification(`Nova solicitação · ${setorNome}`, {
            body: `${n.solicitante}${n.tipo ? ` pediu: ${n.tipo}` : ' fez um pedido'}\n${n.resumo}`,
            tag: `solicitacao-${n.id}`,
            icon: '/favicon-32.png',
        });
        aviso.onclick = () => {
            window.focus();
            router.visit(route('solicitacoes.setor.painel'));
            aviso.close();
        };
    } catch { /* alguns navegadores só deixam avisar por service worker; o cartão na tela continua */ }
}

interface ValorDoContexto {
    setor: SetorConectado | null;
    abertas: number | null;
    encerrado: boolean;
}

const Contexto = createContext<ValorDoContexto>({ setor: null, abertas: null, encerrado: false });
export const useSetorConectado = () => useContext(Contexto);

interface AvisoNaTela extends NovaSolicitacao { chave: string }

/**
 * Liga os avisos de um setor. Sem `setor`, usa o setor logado neste navegador
 * (o que a barra do sistema recebe em `setorSolicitacoes`); sem nenhum, não faz nada.
 */
export function AvisosDoSetorProvider({ setor: setorDado, ultimaId, aoMudar, aoEncerrar, children }: {
    setor?: SetorConectado | null;
    ultimaId?: number;
    aoMudar?: () => void;
    aoEncerrar?: () => void;
    children: ReactNode;
}) {
    const doNavegador = (usePage().props as { setorSolicitacoes?: SetorConectado | null }).setorSolicitacoes ?? null;
    const setor = setorDado === undefined ? doNavegador : setorDado;
    const setorId = setor?.id ?? null;
    const setorNome = setor?.nome ?? '';

    const [avisos, setAvisos] = useState<AvisoNaTela[]>([]);
    const [abertas, setAbertas] = useState<number | null>(setor?.abertas ?? null);
    const [encerrado, setEncerrado] = useState(false);

    const aoMudarRef = useRef(aoMudar);
    aoMudarRef.current = aoMudar;
    const aoEncerrarRef = useRef(aoEncerrar);
    aoEncerrarRef.current = aoEncerrar;
    const emCurso = useRef(false);
    const deNovo = useRef(false);

    if (setorId !== null && ultimaId !== undefined && !ultimaPorSetor.has(setorId)) {
        ultimaPorSetor.set(setorId, ultimaId);
    }

    /** `recarregar`: avisar a tela quando chegar pedido novo (o evento ao vivo já avisa por conta própria). */
    const verificar = useCallback(async (recarregar = true): Promise<void> => {
        if (setorId === null) return;
        if (emCurso.current) { deNovo.current = true; return; }
        emCurso.current = true;
        try {
            const anterior = ultimaPorSetor.get(setorId);
            const { data } = await axios.get(route('solicitacoes.setor.avisos'), { params: anterior === undefined ? {} : { depois: anterior } });
            setAbertas(data.abertas);
            ultimaPorSetor.set(setorId, Math.max(anterior ?? 0, data.ultimaId ?? 0));

            const novas: NovaSolicitacao[] = data.novas ?? [];
            if (anterior !== undefined && novas.length) {
                if (recarregar) aoMudarRef.current?.();
                const pedidos = novas.filter(n => n.status === 'aberta');
                if (pedidos.length) {
                    setAvisos(a => [...pedidos.reverse().map(n => ({ ...n, chave: `${n.id}` })), ...a].slice(0, 4));
                    const anunciar = await aindaNaoAnunciados(setorId, pedidos.map(n => n.id));
                    if (anunciar.length) {
                        if (somLigado()) biparSolicitacao();
                        pedidos.filter(n => anunciar.includes(n.id)).forEach(n => avisarNoWindows(setorNome, n));
                    }
                }
            }
        } catch (e) {
            if (axios.isAxiosError(e) && e.response?.status === 401) {
                setEncerrado(true);
                aoEncerrarRef.current?.();
            }
        } finally {
            emCurso.current = false;
            if (deNovo.current) { deNovo.current = false; void verificar(); }
        }
    }, [setorId, setorNome]);

    useEffect(() => {
        if (setorId === null) return;
        setEncerrado(false);
        void verificar();

        const canal = `solicitacoes.setor.${setorId}`;
        let inscrito = false;
        try {
            window.Echo?.private(canal).listen('.SolicitacaoAtualizada', () => {
                // Qualquer mudança na fila: a lista recarrega; pedido novo, avisa.
                aoMudarRef.current?.();
                void verificar(false);
            });
            inscrito = true;
        } catch { /* sem tempo real: a conferência periódica cobre */ }

        const relogio = window.setInterval(() => void verificar(), INTERVALO);
        const aoVoltar = () => { if (document.visibilityState === 'visible') { aoMudarRef.current?.(); void verificar(false); } };
        document.addEventListener('visibilitychange', aoVoltar);

        return () => {
            window.clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            if (inscrito) window.Echo?.leave(canal);
        };
    }, [setorId, verificar]);

    const fechar = useCallback((chave: string) => setAvisos(a => a.filter(x => x.chave !== chave)), []);

    return (
        <Contexto.Provider value={{ setor: encerrado ? null : setor, abertas, encerrado }}>
            {children}
            {!encerrado && setor && <PilhaDeSolicitacoes avisos={avisos} setorNome={setor.nome} onFechar={fechar} />}
        </Contexto.Provider>
    );
}

/** Os cartões de pedido novo, no canto inferior esquerdo. */
function PilhaDeSolicitacoes({ avisos, setorNome, onFechar }: { avisos: AvisoNaTela[]; setorNome: string; onFechar: (chave: string) => void }) {
    if (!avisos.length) return null;

    return (
        <div className="pointer-events-none fixed bottom-4 left-4 z-[60] flex w-[22rem] max-w-[calc(100vw-2rem)] flex-col gap-2" aria-live="polite">
            {avisos.map(a => <CartaoDeSolicitacao key={a.chave} aviso={a} setorNome={setorNome} onFechar={() => onFechar(a.chave)} />)}
        </div>
    );
}

function CartaoDeSolicitacao({ aviso, setorNome, onFechar }: { aviso: AvisoNaTela; setorNome: string; onFechar: () => void }) {
    const { p } = usePaleta();
    const cor = corDaSolicitacao(p);
    const [parado, setParado] = useState(false);

    useEffect(() => {
        if (parado) return;
        const t = window.setTimeout(onFechar, DURACAO);
        return () => window.clearTimeout(t);
    }, [parado, onFechar]);

    return (
        <section
            role="status"
            onMouseEnter={() => setParado(true)}
            onMouseLeave={() => setParado(false)}
            className="aviso-solicitacao pointer-events-auto overflow-hidden rounded-lg shadow-lg"
            style={{ background: p.SURFACE, border: `1px solid ${cor}66`, borderLeft: `4px solid ${cor}` }}
        >
            <div className="flex items-center gap-2 px-3 pt-2.5">
                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md" style={{ background: cor + '22', color: cor }}>
                    <Icone path={INBOX} className="h-4 w-4" />
                </span>
                <span className="min-w-0 flex-1 truncate text-[11px] font-semibold uppercase tracking-wide" style={{ color: cor }}>
                    Solicitação · {setorNome}
                </span>
                <button type="button" onClick={onFechar} aria-label="Fechar aviso"
                    className="flex h-6 w-6 items-center justify-center rounded-md text-base leading-none hover:opacity-70" style={{ color: p.MUTED }}>
                    ×
                </button>
            </div>
            <div className="px-3 pb-3 pt-1.5">
                <p className="text-sm font-medium" style={{ color: p.TEXT }}>
                    {aviso.solicitante}{aviso.tipo ? <span style={{ color: p.MUTED }}> · {aviso.tipo}</span> : null}
                </p>
                <p className="mt-0.5 line-clamp-2 text-sm" style={{ color: p.MUTED }}>{aviso.resumo}</p>
                <Link href={route('solicitacoes.setor.painel')} onClick={onFechar}
                    className="mt-2 inline-flex rounded-md px-2.5 py-1 text-xs font-semibold"
                    style={{ background: cor + '1f', color: cor }}>
                    Abrir a fila do setor
                </Link>
            </div>
        </section>
    );
}

/**
 * Na barra do sistema: o setor que está conectado neste navegador e quantos
 * pedidos estão na fila. Só aparece com o login do setor.
 */
export function PilulaDoSetor({ compacta = false }: { compacta?: boolean }) {
    const { p } = usePaleta();
    const { setor, abertas } = useSetorConectado();
    if (!setor) return null;
    const cor = corDaSolicitacao(p);
    const n = abertas ?? 0;
    const titulo = `Conectado como setor ${setor.nome}: ${n === 0 ? 'nenhum pedido na fila' : n === 1 ? '1 pedido na fila' : `${n} pedidos na fila`}`;

    return (
        <Link href={route('solicitacoes.setor.painel')} title={titulo} aria-label={titulo}
            className="flex h-9 max-w-[14rem] items-center gap-1.5 rounded-full px-2.5 text-xs font-semibold transition-opacity hover:opacity-85"
            style={{ background: cor + '1a', color: cor, border: `1px solid ${cor}55` }}>
            <Icone path={INBOX} className="h-4 w-4 shrink-0" />
            {!compacta && <span className="truncate">{setor.nome}</span>}
            {n > 0 && (
                <span className="min-w-[1.25rem] rounded-full px-1.5 text-center text-[11px] leading-5 text-white tabular-nums" style={{ background: cor }}>
                    {n > 99 ? '99+' : n}
                </span>
            )}
        </Link>
    );
}
