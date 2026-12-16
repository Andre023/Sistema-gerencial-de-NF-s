import { CSSProperties, ReactNode, useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import Icone from '@/Components/painel/Icone';
import { Botao, usePaletas } from '@/Components/padaria/ui';
import { useTheme } from '@/Contexts/ThemeContext';
import type { Palette } from '@/lib/tema';
import {
    copiar, corDaDemora, corDaPrioridade, corDaSolicitacao, corDoStatus, dataHora, DEMORA, haQuanto, INBOX, Loja, LojasDoPedido, nivelDaDemora,
    numeroDaLoja, Prioridade, PRIORIDADES, ROTULO_PRIORIDADE, StatusSolicitacao, STATUS_PUBLICO, STATUS_SETOR, textoDasLojas, textoSobre,
} from '@/lib/solicitacoes';

/** Peças comuns às telas de Solicitações. */

const SOL = 'M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707M17.657 17.657l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z';
const LUA = 'M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z';
export const CASA = 'M2.25 12l8.954-8.955a1.126 1.126 0 011.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25';
export const MAIS = 'M12 4.5v15m7.5-7.5h-15';

/**
 * Quem está neste navegador: a conta do sistema (se entrou nela) e o setor
 * (se entrou com a senha do setor). Vem das props que todo pedido recebe.
 * `admin`: a conta é de administrador do sistema, o único que vê os ajustes
 * dos setores (o servidor confere de novo em cada rota).
 */
export function useQuemEsta(): { temConta: boolean; admin: boolean; setor: { nome: string } | null } {
    const props = usePage().props as {
        auth?: { user?: unknown | null; can?: { gerenciarSolicitacoes?: boolean } | null };
        setorSolicitacoes?: { nome: string } | null;
    };
    return { temConta: !!props.auth?.user, admin: !!props.auth?.can?.gerenciarSolicitacoes, setor: props.setorSolicitacoes ?? null };
}

/** "Tela inicial" do sistema: o /dashboard leva cada conta à tela que ela usa. */
export function LinkTelaInicial({ compacto = false }: { compacto?: boolean }) {
    const { p } = usePaletas();
    return (
        <Link href={route('dashboard')} title="Voltar à tela inicial do sistema"
            className="inline-flex items-center gap-1.5 rounded-md px-2.5 py-2 text-sm font-medium hover:opacity-80 focus-visible:outline focus-visible:outline-2"
            style={{ color: p.MUTED, outlineColor: p.ACCENT }}>
            <Icone path={CASA} className="h-[18px] w-[18px] shrink-0" />
            <span className={compacto ? 'hidden sm:inline' : ''}>Tela inicial</span>
        </Link>
    );
}

export function BotaoTema() {
    const { isDark, toggleTheme } = useTheme();
    const { p } = usePaletas();
    const rotulo = isDark ? 'Mudar para modo claro' : 'Mudar para modo escuro';
    return (
        <button type="button" onClick={toggleTheme} title={rotulo} aria-label={rotulo}
            className="flex h-9 w-9 items-center justify-center rounded-md transition-opacity hover:opacity-70 focus-visible:outline focus-visible:outline-2"
            style={{ color: p.MUTED, outlineColor: p.ACCENT }}>
            <Icone path={isDark ? SOL : LUA} className="h-[18px] w-[18px]" />
        </button>
    );
}

/** A marca do balcão: a caixa de entrada na cor das solicitações. */
export function MarcaSolicitacoes({ tamanho = 'h-8 w-8' }: { tamanho?: string }) {
    const { p } = usePaletas();
    const cor = corDaSolicitacao(p);
    return (
        <span className={`flex shrink-0 items-center justify-center rounded-lg ${tamanho}`} style={{ background: cor + '1f', color: cor }}>
            <Icone path={INBOX} className="h-[18px] w-[18px]" />
        </span>
    );
}

export function ChipStatus({ status, visao, children }: { status: StatusSolicitacao; visao: 'publica' | 'setor'; children?: ReactNode }) {
    const { p } = usePaletas();
    const cor = corDoStatus(status, p);
    return (
        <span className="inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold"
            style={{ background: cor + '1c', color: status === 'recusada' ? p.TEXT : cor, border: `1px solid ${cor}40` }}>
            <span className="h-1.5 w-1.5 shrink-0 rounded-full" style={{ background: cor }} aria-hidden />
            <span className="truncate">{children ?? (visao === 'publica' ? STATUS_PUBLICO[status] : STATUS_SETOR[status])}</span>
        </span>
    );
}

/**
 * A prioridade do pedido, na cor dela (verde, azul, laranja, vermelho). Urgente
 * vem cheio, para saltar aos olhos na fila e no aviso.
 */
export function ChipPrioridade({ prioridade, compacto }: { prioridade: Prioridade; compacto?: boolean }) {
    const { p } = usePaletas();
    const cor = corDaPrioridade(prioridade, p);
    const cheio = prioridade === 'urgente';
    return (
        <span className={`inline-flex shrink-0 items-center gap-1 rounded-full font-semibold ${compacto ? 'px-2 text-[11px] leading-5' : 'px-2.5 py-0.5 text-xs'}`}
            title={`Prioridade ${ROTULO_PRIORIDADE[prioridade].toLowerCase()}`}
            style={cheio ? { background: cor, color: textoSobre(cor), border: `1px solid ${cor}` } : { background: cor + '1c', color: cor, border: `1px solid ${cor}55` }}>
            {!compacto && <span className="sr-only">Prioridade </span>}
            {ROTULO_PRIORIDADE[prioridade] ?? 'Normal'}
        </span>
    );
}

/** Os botões de escolher a prioridade, cada um na sua cor; o escolhido fica cheio. */
export function EscolhaDePrioridade({ valor, onChange }: { valor: Prioridade; onChange: (prioridade: Prioridade) => void }) {
    const { p } = usePaletas();
    return (
        <div role="radiogroup" aria-label="Prioridade" className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {PRIORIDADES.map(x => {
                const cor = corDaPrioridade(x.id, p);
                const marcado = x.id === valor;
                const texto = marcado ? textoSobre(cor) : cor;
                return (
                    <button key={x.id} type="button" role="radio" aria-checked={marcado} onClick={() => onChange(x.id)}
                        className="rounded-lg px-3 py-2 text-left transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                        style={{ background: marcado ? cor : cor + '14', border: `1.5px solid ${marcado ? cor : cor + '66'}`, outlineColor: cor }}>
                        <span className="flex items-center gap-1.5 text-sm font-semibold" style={{ color: texto }}>
                            <span className="h-2 w-2 shrink-0 rounded-full" style={{ background: texto }} aria-hidden />
                            {x.rotulo}
                        </span>
                        <span className="mt-0.5 block text-xs" style={{ color: marcado ? texto : p.MUTED, opacity: marcado ? 0.85 : 1 }}>{x.dica}</span>
                    </button>
                );
            })}
        </div>
    );
}

const VISTO = 'M4.5 12.75l6 6 9-13.5';
export const LOJA = 'M13.5 21v-7.5a.75.75 0 01.75-.75h3a.75.75 0 01.75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349m-16.5 11.65V9.35m0 0a3.001 3.001 0 003.75-.615A2.993 2.993 0 009.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 002.25 1.016c.896 0 1.7-.393 2.25-1.016a3.001 3.001 0 003.75.614m-16.5 0a3.004 3.004 0 01-.621-4.72L4.318 3.44A1.5 1.5 0 015.378 3h13.243a1.5 1.5 0 011.06.44l1.19 1.189a3 3 0 01-.621 4.72m-13.5 8.65h3.75a.75.75 0 00.75-.75V13.5a.75.75 0 00-.75-.75H6.75a.75.75 0 00-.75.75v3.75c0 .415.336.75.75.75z';

/**
 * As lojas do pedido (pedido de 15/12/2026): botões de marcar, como os de
 * "Quem precisa atender?", mas dá para marcar mais de uma. "Todas as lojas"
 * marca todas de uma vez (e, com todas marcadas, desmarca todas); com todas
 * marcadas, um clique numa loja tira só ela. A loja marcada ganha um visto.
 * Cada botão mostra só o número da loja.
 */
export function EscolhaDeLojas({ lojas, valor, onChange }: { lojas: Loja[]; valor: number[]; onChange: (ids: number[]) => void }) {
    const { p } = usePaletas();
    const marcadas = new Set(valor);
    const todas = lojas.length > 0 && lojas.every(l => marcadas.has(l.id));
    const botoes = [
        { chave: 'todas', nome: 'Todas as lojas', leitor: undefined, marcado: todas, clique: () => onChange(todas ? [] : lojas.map(l => l.id)) },
        ...lojas.map(l => ({
            chave: String(l.id), nome: l.rotulo ?? numeroDaLoja(l), leitor: `Loja ${l.rotulo ?? numeroDaLoja(l)}`, marcado: marcadas.has(l.id),
            clique: () => onChange(marcadas.has(l.id) ? valor.filter(x => x !== l.id) : [...valor, l.id]),
        })),
    ];

    return (
        <div role="group" aria-label="Lojas" className="flex flex-wrap gap-2">
            {botoes.map(b => (
                <button key={b.chave} type="button" role="checkbox" aria-checked={b.marcado} aria-label={b.leitor} onClick={b.clique}
                    className="inline-flex min-w-[2.75rem] items-center justify-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium tabular-nums transition focus-visible:outline focus-visible:outline-2"
                    style={b.marcado
                        ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                        : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                    {b.marcado && <Icone path={VISTO} className="-ml-0.5 h-3.5 w-3.5 shrink-0" />}
                    {b.nome}
                </button>
            ))}
        </div>
    );
}

/**
 * As lojas do pedido num selo, nos cartões das listas: "Todas as lojas" ou os
 * números ("Lojas 2, 12"). Muitas lojas cortam no fim; a lista inteira aparece
 * ao passar o mouse e na janela de detalhes. Pedido sem loja: nada.
 */
export function SeloDasLojas({ lojas }: { lojas: LojasDoPedido | null | undefined }) {
    const { p } = usePaletas();
    const texto = textoDasLojas(lojas);
    if (!texto) return null;
    return (
        <span className="inline-flex min-w-0 max-w-full items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium"
            title={texto} style={{ background: p.BG, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
            <span className="shrink-0" style={{ color: p.MUTED }}><Icone path={LOJA} className="h-3.5 w-3.5" /></span>
            <span className="truncate tabular-nums">{texto}</span>
        </span>
    );
}

/** Copia um texto (o link do pedido, o link do setor) e confirma no próprio botão. */
export function BotaoCopiar({ texto, rotulo = 'Copiar link', primario }: { texto: string; rotulo?: string; primario?: boolean }) {
    const [copiado, setCopiado] = useState<boolean | null>(null);
    useEffect(() => {
        if (copiado === null) return;
        const t = window.setTimeout(() => setCopiado(null), 2500);
        return () => window.clearTimeout(t);
    }, [copiado]);

    return (
        <Botao primario={primario} onClick={async () => setCopiado(await copiar(texto))} aria-live="polite">
            {copiado === true ? 'Copiado' : copiado === false ? 'Não deu para copiar' : rotulo}
        </Botao>
    );
}

/**
 * Janela por cima da tela (resolver, recusar, trocar senha). `largo`: maior e
 * no centro da tela, com o cabeçalho parado e o conteúdo rolando (para ler um
 * pedido inteiro em "Ver detalhes").
 */
export function Dialogo({ titulo, subtitulo, aoFechar, travado = false, largo = false, children }: {
    titulo: string; subtitulo?: ReactNode; aoFechar: () => void; travado?: boolean; largo?: boolean; children: ReactNode;
}) {
    const { p } = usePaletas();
    useEffect(() => {
        const esc = (e: KeyboardEvent) => { if (e.key === 'Escape' && !travado) aoFechar(); };
        window.addEventListener('keydown', esc);
        return () => window.removeEventListener('keydown', esc);
    }, [aoFechar, travado]);

    return (
        <div className={largo
            ? 'fixed inset-0 z-50 flex overflow-y-auto bg-black/50 p-2 sm:p-6'
            : 'fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/50 p-2 sm:p-6 sm:pt-20'}
            data-janela onMouseDown={e => { if (e.target === e.currentTarget && !travado) aoFechar(); }}>
            <section className={largo ? 'm-auto flex max-h-full w-full max-w-3xl flex-col rounded-xl shadow-2xl' : 'w-full max-w-lg rounded-xl'}
                role="dialog" aria-modal="true" aria-label={titulo} style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                <header className="flex shrink-0 items-start justify-between gap-3 px-5 py-4" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                    <div className="min-w-0">
                        <h2 className="text-base font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                        {subtitulo && <p className="mt-0.5 text-xs" style={{ color: p.MUTED }}>{subtitulo}</p>}
                    </div>
                    <Botao onClick={aoFechar} disabled={travado}>Fechar</Botao>
                </header>
                <div className={`space-y-4 px-5 py-4 ${largo ? 'min-h-0 overflow-y-auto' : ''}`}>{children}</div>
            </section>
        </div>
    );
}

/**
 * A hora de agora, renovada de tempos em tempos: com a fila aberta o dia
 * inteiro, a cor da demora dos cartões muda sozinha, sem recarregar.
 */
export function useRelogio(ms = 5 * 60_000): number {
    const [agora, setAgora] = useState(() => Date.now());
    useEffect(() => {
        const t = window.setInterval(() => setAgora(Date.now()), ms);
        return () => window.clearInterval(t);
    }, [ms]);
    return agora;
}

const LEGENDA_DA_DEMORA = `Amarelo: menos de ${DEMORA.laranja / 24} dia. Laranja: de ${DEMORA.laranja / 24} a ${DEMORA.vermelho / 24} dias. Vermelho: ${DEMORA.vermelho / 24} dias ou mais.`;

/**
 * O cartão de um pedido na lista. Em aberto (na fila ou sendo feito), a borda
 * e o fundo ganham a cor da demora: amarelo, laranja e vermelho conforme os
 * dias passam, para saltar aos olhos o que está demorando. Resolvido fica
 * VERDE (pedido de 16/12/2026); recusado fica neutro. O vermelho ganha um
 * contorno a mais (outline, que não empurra o layout nem apaga a sombra do
 * passar do mouse).
 */
export function estiloDoCartao(s: { criadaEm: string | null; status: StatusSolicitacao }, p: Palette, agora: number): CSSProperties {
    if (s.status === 'resolvida') {
        return { backgroundColor: p.SURFACE, backgroundImage: `linear-gradient(${p.GREEN}14, ${p.GREEN}14)`, border: `1px solid ${p.GREEN}99` };
    }
    const nivel = nivelDaDemora(s.criadaEm, s.status, agora);
    if (!nivel) return { background: p.SURFACE, border: `1px solid ${p.BORDER}` };
    const cor = corDaDemora(nivel, p);
    const tinta = { amarelo: '10', laranja: '14', vermelho: '1a' }[nivel];
    return {
        backgroundColor: p.SURFACE,
        backgroundImage: `linear-gradient(${cor}${tinta}, ${cor}${tinta})`,
        border: `1px solid ${cor}${nivel === 'amarelo' ? '99' : ''}`,
        ...(nivel === 'vermelho' ? { outline: `1px solid ${cor}`, outlineOffset: 0 } : {}),
    };
}

/**
 * Há quanto tempo o pedido foi feito. Em aberto, na cor da demora e com o
 * relógio; resolvido ou recusado, discreto como antes.
 */
export function SeloDaDemora({ criadaEm, status, agora }: { criadaEm: string | null; status: StatusSolicitacao; agora: number }) {
    const { p } = usePaletas();
    const nivel = nivelDaDemora(criadaEm, status, agora);
    if (!nivel) return <span className="text-xs" style={{ color: p.MUTED }} title={dataHora(criadaEm)}>{haQuanto(criadaEm)}</span>;
    const cor = corDaDemora(nivel, p);
    return (
        <span className="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold"
            style={nivel === 'vermelho' ? { background: cor, color: textoSobre(cor) } : { background: cor + '1f', color: cor }}
            title={`Feito em ${dataHora(criadaEm)}. ${LEGENDA_DA_DEMORA}`}>
            <Icone path={RELOGIO} className="h-3.5 w-3.5" />
            {haQuanto(criadaEm)}
        </span>
    );
}

const RELOGIO = 'M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z';

/** Contador de caracteres embaixo de um campo de texto. */
export function Contador({ atual, maximo }: { atual: number; maximo: number }) {
    const { p } = usePaletas();
    return <span className="mt-1 block text-right text-xs tabular-nums" style={{ color: atual > maximo ? p.RED : p.MUTED }}>{atual}/{maximo}</span>;
}
