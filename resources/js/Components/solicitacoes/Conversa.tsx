import { FormEvent, KeyboardEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import Icone from '@/Components/painel/Icone';
import { Aviso, Botao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { Contador } from './ui';
import {
    BALAO, Comentario, dataHora, LadoDoComentario, lembrarNome, MAX_COMENTARIO, nomeLembrado, ResumoDaConversa, VozDaConversa,
} from '@/lib/solicitacoes';

/**
 * Os comentários do pedido (pedido do Samuell, 16/12/2026): quem pediu, o
 * setor e o administrador conversam pelo próprio pedido para resolver o que
 * faltar. Dá para comentar sempre, até com o pedido resolvido ou recusado.
 *
 * Cada tela abre a conversa pela sua porta (`onde`), e o servidor diz quem vai
 * escrever ("voz"): no computador de um setor, pergunta qual pessoa do setor
 * está escrevendo; sem conta, pergunta o nome. Quem pediu vê o comentário do
 * setor com o nome do setor, nunca o de quem escreveu.
 *
 * Com a conversa aberta, os comentários novos chegam sozinhos: na hora, pelo
 * aviso ao vivo (avisarQueMudou), e por garantia a cada 20 segundos. Na página
 * do pedido, a conversa vem junto com a atualização da própria página
 * (`conferirSozinha` falso): quem não tem conta não faz o dobro de consultas.
 */

export type OndeConversa =
    | { tipo: 'publico'; codigo: string }
    | { tipo: 'setor'; id: number }
    | { tipo: 'conta'; id: number }
    | { tipo: 'admin'; id: number };

function enderecos(onde: OndeConversa): { ver: string; enviar: string } {
    switch (onde.tipo) {
        case 'publico': return { ver: route('solicitacoes.publico.conversa', onde.codigo), enviar: route('solicitacoes.publico.comentar', onde.codigo) };
        case 'setor': return { ver: route('solicitacoes.setor.conversa', onde.id), enviar: route('solicitacoes.setor.comentar', onde.id) };
        case 'conta': return { ver: route('solicitacoes.conversa', onde.id), enviar: route('solicitacoes.comentar', onde.id) };
        case 'admin': return { ver: route('solicitacoes.todas.conversa', onde.id), enviar: route('solicitacoes.todas.comentar', onde.id) };
    }
}

/** De que lado está quem vê: o seu lado fica à direita. */
export const ladoDe = (onde: OndeConversa): LadoDoComentario =>
    onde.tipo === 'publico' ? 'quem_pediu' : onde.tipo === 'admin' ? 'admin' : 'setor';

const EVENTO = 'solicitacoes:mudou';

/**
 * Algo mudou num pedido (o aviso ao vivo chegou): a conversa aberta confere na
 * hora. Sem `id` (a página de quem pediu não conhece o número), toda conversa
 * aberta confere.
 */
export function avisarQueMudou(id?: number | null): void {
    try { window.dispatchEvent(new CustomEvent(EVENTO, { detail: { id: id ?? null } })); } catch { /* */ }
}

/** O pedido que um aviso de comentário mandou abrir (`?abrir=CODIGO` no endereço). */
export function codigoParaAbrir(): string | null {
    try { return new URLSearchParams(window.location.search).get('abrir'); } catch { return null; }
}

const CONFERIR = 20_000;

/** Quem escreveu por último neste computador do setor: vem primeiro na lista. */
const chaveQuemEscreve = (setorId: number) => `solicitacoes:quem-escreve:${setorId}`;

const ROTULO_DO_ULTIMO: Record<LadoDoComentario, string> = {
    quem_pediu: 'quem pediu escreveu', setor: 'o setor escreveu', admin: 'o administrador escreveu',
};

export function ConversaDoPedido({ onde, inicial, conferirSozinha = true, focar = false, comTitulo = true, aoChegar }: {
    onde: OndeConversa;
    /** A conversa que já veio com a página (a página do pedido): não precisa buscar. Mudou (a página recarregou): entra a nova. */
    inicial?: { comentarios: Comentario[]; voz: VozDaConversa };
    /** Falso: quem atualiza é a página (pelo `inicial`); aqui só se confere na hora do aviso ao vivo. */
    conferirSozinha?: boolean;
    /** Abriu pelo botão dos comentários ou pelo aviso: rola até a conversa e põe o cursor na caixa. */
    focar?: boolean;
    comTitulo?: boolean;
    /** Comentários do outro lado que chegaram com a tela aberta. */
    aoChegar?: (novos: Comentario[]) => void;
}) {
    const { p } = usePaletas();
    const chave = onde.tipo === 'publico' ? `publico:${onde.codigo}` : `${onde.tipo}:${onde.id}`;
    const id = onde.tipo === 'publico' ? null : onde.id;
    // eslint-disable-next-line react-hooks/exhaustive-deps
    const urls = useMemo(() => enderecos(onde), [chave]);
    const lado = ladoDe(onde);

    const [comentarios, setComentarios] = useState<Comentario[] | null>(inicial?.comentarios ?? null);
    const [voz, setVoz] = useState<VozDaConversa | null>(inicial?.voz ?? null);
    const [texto, setTexto] = useState('');
    const [pessoa, setPessoa] = useState<number | null>(inicial?.voz.eu ?? null);
    const [nome, setNome] = useState(() => (inicial?.voz.pergunta === 'nome' ? (nomeLembrado() || inicial.voz.nome || '') : ''));
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState('');
    const [falhou, setFalhou] = useState(false);

    const secao = useRef<HTMLElement>(null);
    const caixa = useRef<HTMLTextAreaElement>(null);
    const lista = useRef<HTMLOListElement>(null);
    const visto = useRef<number | null>(inicial ? Math.max(0, ...inicial.comentarios.map(c => c.id)) : null);
    const iniciada = useRef(!!inicial);
    const aoChegarRef = useRef(aoChegar);
    aoChegarRef.current = aoChegar;

    const receber = useCallback((data: { comentarios: Comentario[]; voz: VozDaConversa }) => {
        const anterior = visto.current;
        const novos = anterior === null ? [] : data.comentarios.filter(c => c.id > anterior && c.lado !== lado);
        visto.current = Math.max(anterior ?? 0, ...data.comentarios.map(c => c.id));
        setComentarios(data.comentarios);
        setVoz(data.voz);
        if (!iniciada.current) {
            // Primeira vez: a pessoa da conta (se houver) já vem marcada; o nome lembrado já vem escrito.
            iniciada.current = true;
            setPessoa(data.voz.eu ?? null);
            if (data.voz.pergunta === 'nome') setNome(nomeLembrado() || data.voz.nome || '');
        }
        if (novos.length) aoChegarRef.current?.(novos);
    }, [lado]);

    const carregar = useCallback(async () => {
        try {
            const { data } = await axios.get(urls.ver);
            receber(data);
            setFalhou(false);
        } catch {
            setFalhou(true);
        }
    }, [urls.ver, receber]);

    useEffect(() => {
        if (!inicial) void carregar();
        const relogio = conferirSozinha
            ? window.setInterval(() => { if (document.visibilityState === 'visible') void carregar(); }, CONFERIR)
            : undefined;
        const aoMudar = (e: Event) => {
            const doPedido = (e as CustomEvent<{ id: number | null }>).detail?.id ?? null;
            if (id === null || doPedido === null || doPedido === id) void carregar();
        };
        window.addEventListener(EVENTO, aoMudar);
        return () => { window.clearInterval(relogio); window.removeEventListener(EVENTO, aoMudar); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [carregar, id, conferirSozinha]);

    // A página recarregou a conversa: entra a nova (a primeira já está na tela).
    const primeiroInicial = useRef(inicial);
    useEffect(() => {
        if (inicial && inicial !== primeiroInicial.current) receber(inicial);
    }, [inicial, receber]);

    // Comentário novo: a lista desce até o fim.
    const total = comentarios?.length ?? 0;
    useEffect(() => {
        if (lista.current) lista.current.scrollTop = lista.current.scrollHeight;
    }, [total]);

    // Veio pelo botão ou pelo aviso: mostra a conversa e põe o cursor na caixa.
    const focou = useRef(false);
    useEffect(() => {
        if (!focar || focou.current || !voz) return;
        focou.current = true;
        secao.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        caixa.current?.focus({ preventScroll: true });
    }, [focar, voz]);

    const enviar = async (e?: FormEvent) => {
        e?.preventDefault();
        if (!voz?.pode || enviando || !texto.trim()) return;
        if (voz.pergunta === 'pessoa' && pessoa === null) { setErro('Escolha quem está escrevendo.'); return; }
        if (voz.pergunta === 'nome' && !nome.trim()) { setErro('Diga o seu nome.'); return; }
        setEnviando(true); setErro('');
        try {
            const { data } = await axios.post(urls.enviar, { texto, pessoa_id: pessoa, nome });
            setTexto('');
            if (voz.pergunta === 'pessoa' && voz.setorId && pessoa !== null) {
                try { localStorage.setItem(chaveQuemEscreve(voz.setorId), String(pessoa)); } catch { /* */ }
            }
            if (voz.pergunta === 'nome') lembrarNome(nome);
            receber(data);
            caixa.current?.focus();
        } catch (x) {
            if (axios.isAxiosError(x)) {
                const r = x.response;
                setErro(r?.status === 429 ? 'Muitos comentários seguidos. Espere um minuto e envie de novo.'
                    : r?.status === 404 ? 'Este pedido não existe mais.'
                    : r?.status === 419 ? 'A página ficou aberta muito tempo. Recarregue a página e envie de novo.'
                    : r?.data?.errors ? String(Object.values(r.data.errors)[0]) : r?.data?.message ?? 'Não foi possível enviar. Tente de novo.');
            } else {
                setErro('Não foi possível enviar. Tente de novo.');
            }
        } finally {
            setEnviando(false);
        }
    };

    // Ctrl+Enter (ou Cmd+Enter) envia; Enter sozinho pula linha.
    const atalho = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); void enviar(); }
    };

    // Na lista do setor: quem está com a conta aberta, depois quem escreveu por último aqui.
    const ultimo = (() => { try { return voz?.setorId ? Number(localStorage.getItem(chaveQuemEscreve(voz.setorId))) : 0; } catch { return 0; } })();
    const peso = (pid: number) => (pid === voz?.eu ? 2 : pid === ultimo ? 1 : 0);
    const pessoas = [...(voz?.pessoas ?? [])].sort((a, b) => peso(b.id) - peso(a.id));

    const vazio = {
        quem_pediu: 'Nenhum comentário ainda. Precisa explicar algo ou tirar uma dúvida? Escreva aqui: o setor recebe o aviso.',
        setor: 'Nenhum comentário ainda. Precisa de alguma informação de quem pediu? Escreva aqui: quem pediu recebe o aviso.',
        admin: 'Nenhum comentário ainda. O que você escrever aqui avisa quem pediu e o setor.',
    }[lado];
    // Quem pediu nunca vê quem do setor escreveu: a tela conta isso a quem escreve.
    const comoAparece = lado === 'setor' ? `Quem pediu vê “${voz?.setor ?? 'o setor'}” como autor, não o nome da pessoa.`
        : lado === 'admin' ? 'Quem pediu vê “Administrador do sistema” como autor.' : null;

    return (
        <section ref={secao} aria-label="Comentários" className="scroll-mt-4 space-y-3">
            {comTitulo && (
                <h3 className="text-xs font-medium" style={{ color: p.MUTED }}>
                    Comentários{total > 0 && <span className="tabular-nums"> · {total}</span>}
                </h3>
            )}

            {comentarios === null ? (
                <p className="text-sm" style={{ color: p.MUTED }}>{falhou ? 'Não foi possível carregar os comentários. Tentando de novo…' : 'Carregando os comentários…'}</p>
            ) : comentarios.length === 0 ? (
                <p className="text-sm" style={{ color: p.MUTED }}>{vazio}</p>
            ) : (
                <ol ref={lista} className="max-h-[24rem] space-y-2 overflow-y-auto pr-1" aria-live="polite">
                    {comentarios.map(c => {
                        const meu = c.lado === lado;
                        return (
                            <li key={c.id} className={`flex ${meu ? 'justify-end' : 'justify-start'}`}>
                                <div className="min-w-0 max-w-[88%] rounded-lg px-3 py-2"
                                    style={meu ? { background: p.ACCENT + '14', border: `1px solid ${p.ACCENT}40` } : { background: p.BG, border: `1px solid ${p.BORDER}` }}>
                                    <p className="text-xs" style={{ color: p.MUTED }}>
                                        <strong className="font-semibold" style={{ color: c.lado === 'admin' ? p.AMBER : p.TEXT }}>{c.nome}</strong>
                                        {c.detalhe && <> · {c.detalhe}</>}
                                        {c.em && <> · <time dateTime={c.em} className="tabular-nums">{dataHora(c.em)}</time></>}
                                    </p>
                                    <p className="mt-0.5 whitespace-pre-wrap break-words text-sm" style={{ color: p.TEXT }}>{c.texto}</p>
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}

            {voz && !voz.pode && (
                <p className="rounded-lg px-3 py-2 text-sm" style={{ background: p.BG, color: p.MUTED, border: `1px solid ${p.BORDER}` }}>
                    {voz.motivo}
                    {voz.link && <> <Link href={voz.link} className="font-semibold" style={{ color: p.ACCENT }}>Abrir o pedido na fila</Link></>}
                </p>
            )}

            {voz?.pode && (
                <form onSubmit={enviar} className="space-y-2">
                    {voz.pergunta === 'pessoa' && (
                        <fieldset>
                            <legend className="mb-1 text-xs font-medium" style={{ color: p.MUTED }}>Quem está escrevendo?</legend>
                            <div className="flex flex-wrap gap-1.5">
                                {pessoas.map(x => {
                                    const marcada = x.id === pessoa;
                                    return (
                                        <button key={x.id} type="button" aria-pressed={marcada} onClick={() => { setPessoa(x.id); setErro(''); }}
                                            className="rounded-full px-3 py-1 text-sm font-medium transition hover:opacity-85"
                                            style={marcada ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` } : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                            {x.nome}
                                        </button>
                                    );
                                })}
                            </div>
                        </fieldset>
                    )}
                    {voz.pergunta === 'nome' && (
                        <label className="block text-sm">
                            <span className="mb-1 block text-xs font-medium" style={{ color: p.MUTED }}>Seu nome</span>
                            <input value={nome} onChange={e => setNome(e.target.value)} maxLength={80} autoComplete="name"
                                className={`${classeEntrada} sm:max-w-xs`} style={estiloEntrada(p)} />
                        </label>
                    )}
                    <textarea ref={caixa} value={texto} onChange={e => { setTexto(e.target.value); if (erro) setErro(''); }} onKeyDown={atalho}
                        rows={3} maxLength={MAX_COMENTARIO} aria-label="Escrever um comentário"
                        placeholder={lado === 'quem_pediu' ? 'Escreva para o setor…' : lado === 'setor' ? 'Escreva para quem pediu…' : 'Escreva para quem pediu e para o setor…'}
                        className={classeEntrada} style={estiloEntrada(p)} />
                    {erro && <Aviso>{erro}</Aviso>}
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <p className="min-w-0 flex-1 text-xs" style={{ color: p.MUTED }}>
                            {!voz.pergunta && voz.nome && <>Você escreve como <strong className="font-medium" style={{ color: p.TEXT }}>{voz.nome}</strong>. </>}
                            {comoAparece && <>{comoAparece} </>}
                            <span className="hidden sm:inline">Ctrl+Enter envia.</span>
                        </p>
                        <div className="flex items-center gap-2">
                            {texto.length > MAX_COMENTARIO * 0.8 && <Contador atual={texto.length} maximo={MAX_COMENTARIO} />}
                            <Botao primario type="submit" disabled={enviando || !texto.trim()}>{enviando ? 'Enviando…' : 'Enviar'}</Botao>
                        </div>
                    </div>
                </form>
            )}
        </section>
    );
}

/**
 * No cartão do pedido: quantos comentários ele tem (ou "Comentar"). Quando o
 * último é do outro lado, o botão ganha a cor e diz quem escreveu.
 */
export function BotaoDaConversa({ resumo, lado, onClick }: { resumo?: ResumoDaConversa | null; lado: LadoDoComentario; onClick: () => void }) {
    const { p } = usePaletas();
    const total = resumo?.total ?? 0;
    const ultimo = total > 0 ? resumo?.ultimoLado ?? null : null;
    const doOutroLado = ultimo !== null && ultimo !== lado;

    return (
        <button type="button" onClick={onClick}
            className="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium transition hover:opacity-85 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={doOutroLado
                ? { background: p.ACCENT + '1f', color: p.ACCENT, border: `1px solid ${p.ACCENT}66`, outlineColor: p.ACCENT }
                : { background: p.SURFACE, color: p.MUTED, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
            <Icone path={BALAO} className="h-3.5 w-3.5" />
            {total === 0 ? 'Comentar' : `${total} ${total === 1 ? 'comentário' : 'comentários'}`}
            {doOutroLado && ultimo && <span className="font-normal">· {ROTULO_DO_ULTIMO[ultimo]}</span>}
        </button>
    );
}
