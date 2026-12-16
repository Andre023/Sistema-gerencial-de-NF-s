import { createContext, ReactNode, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import Icone from '@/Components/painel/Icone';
import { biparSolicitacao } from '@/lib/som';
import { usePaleta } from '@/lib/tema';
import { BALAO, corDaPrioridade, corDaSolicitacao, INBOX, maisUrgentePrimeiro, Prioridade, prioridadeQueFica, ROTULO_PRIORIDADE } from '@/lib/solicitacoes';
import { ChipPrioridade } from './ui';
import { avisarQueMudou } from './Conversa';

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
 *
 * Prioridade: o cartão mostra a prioridade na cor dela e, se quem pediu
 * escolheu, para quem é. Urgente vem por cima, e alta e urgente ficam na tela
 * até alguém fechar (as outras somem em 15 segundos).
 *
 * Pedido em que quem pediu escolheu uma pessoa: a fila mostra, mas o AVISO só
 * aparece no navegador em que a conta dessa pessoa está aberta junto com o
 * setor (o servidor filtra, ver PainelDoSetorController::avisos). Antes,
 * todo computador logado no setor recebia (defeito de 14/12/2026).
 *
 * O cartão e a pilha também servem aos avisos da CONTA de quem está na lista
 * do setor (ver AvisosDaConta).
 *
 * Comentário novo de quem pediu (ou do administrador) num pedido do setor
 * também avisa (pedido de 16/12/2026): o cartão "Comentário novo" com o texto,
 * que fica até alguém fechar, o som e o aviso do Windows. "Responder" abre a
 * fila já na conversa do pedido. A marca dos comentários é outra (o número do
 * comentário), guardada à parte da marca dos pedidos.
 */

export interface NovaSolicitacao {
    id: number; codigo: string; tipo: string | null; solicitante: string; resumo: string; status: string;
    prioridade: Prioridade; paraQuem: string | null;
    /** "Todas as lojas" ou os nomes das lojas escolhidas; pedido sem loja: nulo. */
    lojas?: string | null;
    /** Nos avisos da conta: quem pediu escolheu esta pessoa. */
    paraVoce?: boolean;
    /** Aviso de comentário novo no pedido (de quem pediu ou do administrador). */
    comentario?: ComentarioDoAviso | null;
    codigoLegivel?: string;
}

export interface ComentarioDoAviso { id: number; lado: string; nome: string; detalhe: string | null; texto: string }
interface SetorConectado { id: number; nome: string; abertas?: number }

const INTERVALO = 45_000;
const DURACAO = 15_000;
const CHAVE_SOM = 'solicitacoes:som';

/** O último pedido que cada setor já conhecia. Fica no módulo: sobrevive à troca de página. */
const ultimaPorSetor = new Map<number, number>();
/** O último comentário que cada setor já conhecia (a marca dos comentários é à parte). */
const ultimoComentarioPorSetor = new Map<number, number>();

export { INBOX };

export function somLigado(): boolean {
    try { return localStorage.getItem(CHAVE_SOM) !== '0'; } catch { return true; }
}
export function ligarSom(ligado: boolean): void {
    try { localStorage.setItem(CHAVE_SOM, ligado ? '1' : '0'); } catch { /* sem armazenamento */ }
}

/**
 * Dos pedidos recebidos, os que nenhuma outra aba deste navegador já anunciou.
 * `quem`: o setor (número) ou a conta ("conta:7"), cada um com a sua marca.
 */
export async function aindaNaoAnunciados(quem: number | string, ids: number[]): Promise<number[]> {
    const chave = `solicitacoes:anunciado:${quem}`;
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

/** Alta e urgente aparecem no título do aviso do Windows, que fica até a pessoa fechar. */
export function avisarNoWindows(setorNome: string, n: NovaSolicitacao, destino: string = route('solicitacoes.setor.painel')): void {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    const fica = prioridadeQueFica(n.prioridade);
    try {
        const aviso = new Notification(`${fica ? `${ROTULO_PRIORIDADE[n.prioridade].toUpperCase()} · ` : ''}Nova solicitação · ${setorNome}`, {
            body: `${n.solicitante}${n.tipo ? ` pediu: ${n.tipo}` : ' fez um pedido'}${n.paraQuem ? ` (para ${n.paraQuem})` : ''}${n.lojas ? `\n${n.lojas}` : ''}\n${n.resumo}`,
            tag: `solicitacao-${n.id}`,
            icon: '/favicon-32.png',
            requireInteraction: fica,
        });
        aviso.onclick = () => {
            window.focus();
            router.visit(destino);
            aviso.close();
        };
    } catch { /* alguns navegadores só deixam avisar por service worker; o cartão na tela continua */ }
}

/** O aviso do Windows de comentário novo: quem escreveu, o texto e o pedido. */
export function avisarComentarioNoWindows(setorNome: string, n: NovaSolicitacao, destino: string): void {
    const c = n.comentario;
    if (!c || typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    try {
        const aviso = new Notification(`Comentário novo · ${setorNome}`, {
            body: `${c.nome}${c.detalhe ? ` (${c.detalhe})` : ''}: ${c.texto}\n${n.tipo ?? 'Pedido'} · ${n.codigoLegivel ?? n.codigo}`,
            tag: `solicitacao-comentario-${c.id}`,
            icon: '/favicon-32.png',
        });
        aviso.onclick = () => {
            window.focus();
            router.visit(destino);
            aviso.close();
        };
    } catch { /* o cartão na tela continua */ }
}

/**
 * Os cartões dos comentários novos: um por pedido, com o comentário mais novo
 * (o servidor manda do mais novo para o mais antigo). `chave`: a marca do
 * cartão na tela; `link`: onde "Responder" leva.
 */
export function cartoesDeComentario(comentarios: NovaSolicitacao[], prefixo: string, link: (codigo: string) => string): AvisoNaTela[] {
    const vistos = new Set<number>();
    return comentarios.filter(n => n.comentario && !vistos.has(n.id) && vistos.add(n.id))
        .map(n => ({ ...n, chave: `${prefixo}${n.comentario!.id}`, link: { href: link(n.codigo), rotulo: 'Responder' } }));
}

/** Para os comentários: a fila do setor já com a conversa do pedido aberta. */
export const conversaNaFila = (codigo: string) => route('solicitacoes.setor.painel', { aba: 'todas', busca: codigo, abrir: codigo });

/** Junta os pedidos novos aos que já estão na tela: urgente por cima, no máximo 4. */
export function juntarAvisos<T extends NovaSolicitacao>(naTela: T[], novos: T[]): T[] {
    const ids = new Set(novos.map(n => n.id));
    return [...novos, ...naTela.filter(a => !ids.has(a.id))].sort(maisUrgentePrimeiro).slice(0, 4);
}

interface ValorDoContexto {
    setor: SetorConectado | null;
    abertas: number | null;
    encerrado: boolean;
}

const Contexto = createContext<ValorDoContexto>({ setor: null, abertas: null, encerrado: false });
export const useSetorConectado = () => useContext(Contexto);

export interface AvisoNaTela extends NovaSolicitacao {
    chave: string;
    /** Só no cartão de comentário: "Responder" leva à conversa do pedido. */
    link?: LinkDoAviso;
}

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
            const comentarioAnterior = ultimoComentarioPorSetor.get(setorId);
            const { data } = await axios.get(route('solicitacoes.setor.avisos'), {
                params: {
                    ...(anterior === undefined ? {} : { depois: anterior }),
                    ...(comentarioAnterior === undefined ? {} : { comentarioDepois: comentarioAnterior }),
                },
            });
            setAbertas(data.abertas);
            ultimaPorSetor.set(setorId, Math.max(anterior ?? 0, data.ultimaId ?? 0));
            ultimoComentarioPorSetor.set(setorId, Math.max(comentarioAnterior ?? 0, data.ultimoComentario ?? 0));

            // Comentário novo de quem pediu (ou do administrador): cartão, som e Windows, com a marca própria.
            const comentarios: NovaSolicitacao[] = data.comentarios ?? [];
            if (comentarioAnterior !== undefined && comentarios.length) {
                const cartoes = cartoesDeComentario(comentarios, 'comentario-', conversaNaFila);
                setAvisos(a => juntarAvisos(a, cartoes));
                const anunciar = await aindaNaoAnunciados(`comentario:${setorId}`, cartoes.map(n => n.comentario!.id));
                if (anunciar.length) {
                    if (somLigado()) biparSolicitacao();
                    cartoes.filter(n => anunciar.includes(n.comentario!.id)).forEach(n => avisarComentarioNoWindows(setorNome, n, conversaNaFila(n.codigo)));
                }
            }

            // A lista recarrega com qualquer pedido novo; o AVISO (cartão, som, Windows) só
            // vem dos que o servidor mandou: pedido para uma pessoa só avisa a conta dela.
            if (recarregar && anterior !== undefined && (data.ultimaId ?? 0) > anterior) aoMudarRef.current?.();
            const novas: NovaSolicitacao[] = data.novas ?? [];
            if (anterior !== undefined && novas.length) {
                const pedidos = novas.filter(n => n.status === 'aberta');
                if (pedidos.length) {
                    setAvisos(a => juntarAvisos(a, pedidos.map(n => ({ ...n, chave: `${n.id}` }))));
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
            window.Echo?.private(canal).listen('.SolicitacaoAtualizada', (e: { id?: number } | undefined) => {
                // Qualquer mudança na fila: a lista recarrega (e a conversa aberta do pedido confere); pedido novo ou comentário, avisa.
                avisarQueMudou(e?.id);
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
            {!encerrado && setor && (
                <PilhaDeSolicitacoes avisos={avisos} titulo={`Solicitação · ${setor.nome}`} onFechar={fechar}
                    link={{ href: route('solicitacoes.setor.painel'), rotulo: 'Abrir a fila do setor' }} />
            )}
        </Contexto.Provider>
    );
}

interface LinkDoAviso { href: string; rotulo: string }

/** Os cartões de pedido novo, no canto inferior esquerdo, urgente por cima. */
export function PilhaDeSolicitacoes({ avisos, titulo, link, onFechar }: { avisos: AvisoNaTela[]; titulo: string; link: LinkDoAviso; onFechar: (chave: string) => void }) {
    if (!avisos.length) return null;

    return (
        <div className="pointer-events-none fixed bottom-4 left-4 z-[60] flex w-[22rem] max-w-[calc(100vw-2rem)] flex-col gap-2" aria-live="polite">
            {avisos.map(a => <CartaoDeSolicitacao key={a.chave} aviso={a} titulo={titulo} link={link} onFechar={() => onFechar(a.chave)} />)}
        </div>
    );
}

function CartaoDeSolicitacao({ aviso, titulo, link: linkDaPilha, onFechar }: { aviso: AvisoNaTela; titulo: string; link: LinkDoAviso; onFechar: () => void }) {
    const { p } = usePaleta();
    const cor = corDaSolicitacao(p);
    const corPrioridade = corDaPrioridade(aviso.prioridade, p);
    const comentario = aviso.comentario ?? null;
    // Comentário é recado direto: fica até alguém fechar, como alta e urgente.
    const fica = prioridadeQueFica(aviso.prioridade) || !!comentario;
    const link = aviso.link ?? linkDaPilha;
    const [parado, setParado] = useState(false);

    // Alta e urgente não somem sozinhas: ficam até alguém fechar ou abrir.
    useEffect(() => {
        if (parado || fica) return;
        const t = window.setTimeout(onFechar, DURACAO);
        return () => window.clearTimeout(t);
    }, [parado, fica, onFechar]);

    return (
        <section
            role={aviso.prioridade === 'urgente' ? 'alert' : 'status'}
            onMouseEnter={() => setParado(true)}
            onMouseLeave={() => setParado(false)}
            className="aviso-solicitacao pointer-events-auto overflow-hidden rounded-lg shadow-lg"
            style={{ background: p.SURFACE, border: `1px solid ${fica ? corPrioridade : cor + '66'}`, borderLeft: `4px solid ${corPrioridade}` }}
        >
            <div className="flex items-center gap-2 px-3 pt-2.5">
                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md" style={{ background: cor + '22', color: cor }}>
                    <Icone path={comentario ? BALAO : INBOX} className="h-4 w-4" />
                </span>
                <span className="min-w-0 flex-1 truncate text-[11px] font-semibold uppercase tracking-wide" style={{ color: cor }}>
                    {comentario ? titulo.replace(/^Solicitação/, 'Comentário novo') : titulo}
                </span>
                <ChipPrioridade prioridade={aviso.prioridade} compacto />
                <button type="button" onClick={onFechar} aria-label="Fechar aviso"
                    className="flex h-6 w-6 items-center justify-center rounded-md text-base leading-none hover:opacity-70" style={{ color: p.MUTED }}>
                    ×
                </button>
            </div>
            {comentario ? (
                <div className="px-3 pb-3 pt-1.5">
                    <p className="text-sm font-medium" style={{ color: p.TEXT }}>
                        {comentario.nome}{comentario.detalhe && <span style={{ color: p.MUTED }}> · {comentario.detalhe}</span>}
                    </p>
                    <p className="truncate text-xs" style={{ color: p.MUTED }}>
                        {aviso.tipo ?? 'Pedido'} · <span className="font-mono">{aviso.codigoLegivel ?? aviso.codigo}</span>
                    </p>
                    <p className="mt-1 line-clamp-3 whitespace-pre-wrap break-words text-sm" style={{ color: p.TEXT }}>{comentario.texto}</p>
                    <Link href={link.href} onClick={onFechar}
                        className="mt-2 inline-flex rounded-md px-2.5 py-1 text-xs font-semibold"
                        style={{ background: cor + '1f', color: cor }}>
                        {link.rotulo}
                    </Link>
                </div>
            ) : (
                <div className="px-3 pb-3 pt-1.5">
                    <p className="text-sm font-medium" style={{ color: p.TEXT }}>
                        {aviso.solicitante}{aviso.tipo ? <span style={{ color: p.MUTED }}> · {aviso.tipo}</span> : null}
                    </p>
                    {(aviso.paraVoce || aviso.paraQuem) && (
                        <p className="text-xs font-medium" style={{ color: p.ACCENT }}>{aviso.paraVoce ? 'Para você' : `Para ${aviso.paraQuem}`}</p>
                    )}
                    {aviso.lojas && <p className="truncate text-xs" style={{ color: p.MUTED }} title={aviso.lojas}>{aviso.lojas}</p>}
                    <p className="mt-0.5 line-clamp-2 text-sm" style={{ color: p.MUTED }}>{aviso.resumo}</p>
                    <Link href={link.href} onClick={onFechar}
                        className="mt-2 inline-flex rounded-md px-2.5 py-1 text-xs font-semibold"
                        style={{ background: cor + '1f', color: cor }}>
                        {link.rotulo}
                    </Link>
                </div>
            )}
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
