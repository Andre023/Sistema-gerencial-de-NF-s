import { ReactNode, useEffect, useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import Icone from '@/Components/painel/Icone';
import { Botao, usePaletas } from '@/Components/padaria/ui';
import { useTheme } from '@/Contexts/ThemeContext';
import { copiar, corDaPrioridade, corDaSolicitacao, corDoStatus, INBOX, Prioridade, PRIORIDADES, ROTULO_PRIORIDADE, StatusSolicitacao, STATUS_PUBLICO, STATUS_SETOR, textoSobre } from '@/lib/solicitacoes';

/** Peças comuns às telas de Solicitações. */

const SOL = 'M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707M17.657 17.657l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z';
const LUA = 'M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z';
export const CASA = 'M2.25 12l8.954-8.955a1.126 1.126 0 011.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25';
export const MAIS = 'M12 4.5v15m7.5-7.5h-15';

/**
 * Quem está neste navegador: a conta do sistema (se entrou nela) e o setor
 * (se entrou com a senha do setor). Vem das props que todo pedido recebe.
 */
export function useQuemEsta(): { temConta: boolean; setor: { nome: string } | null } {
    const props = usePage().props as { auth?: { user?: unknown | null }; setorSolicitacoes?: { nome: string } | null };
    return { temConta: !!props.auth?.user, setor: props.setorSolicitacoes ?? null };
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

/** As páginas sem login: pedir, acompanhar e entrar como setor. */
export function LayoutPublico({ titulo, children, largura = 'max-w-2xl' }: { titulo: string; children: ReactNode; largura?: string }) {
    const { p } = usePaletas();
    const { temConta, setor } = useQuemEsta();
    return (
        <main className="min-h-screen px-4 pb-12 pt-4 sm:pt-6" style={{ background: p.BG }}>
            <Head title={titulo} />
            <div className={`mx-auto ${largura} space-y-5`}>
                {/* Quem chegou aqui de dentro do sistema ou da fila do setor tem o caminho de volta. */}
                {(temConta || setor) && (
                    <nav aria-label="Voltar" className="-mb-2 -ml-2.5 flex flex-wrap items-center gap-x-1">
                        {temConta && <LinkTelaInicial />}
                        {setor && (
                            <Link href={route('solicitacoes.setor.painel')}
                                className="inline-flex items-center gap-1.5 rounded-md px-2.5 py-2 text-sm font-medium hover:opacity-80 focus-visible:outline focus-visible:outline-2"
                                style={{ color: p.MUTED, outlineColor: p.ACCENT }}>
                                <Icone path={INBOX} className="h-[18px] w-[18px] shrink-0" />
                                <span className="truncate">Fila do setor {setor.nome}</span>
                            </Link>
                        )}
                    </nav>
                )}
                <header className="flex items-center justify-between gap-3">
                    <Link href={route('solicitacoes.publico.setores')} className="flex min-w-0 items-center gap-2 rounded-md">
                        <MarcaSolicitacoes />
                        <span className="truncate text-sm font-semibold" style={{ color: p.TEXT }}>Solicitações</span>
                    </Link>
                    <nav className="flex shrink-0 items-center gap-1">
                        <Link href={route('solicitacoes.publico.buscar')} className="rounded-md px-2.5 py-2 text-sm font-medium hover:opacity-80" style={{ color: p.ACCENT }}>
                            Acompanhar um pedido
                        </Link>
                        <BotaoTema />
                    </nav>
                </header>
                {children}
            </div>
        </main>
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

/** Janela por cima da tela (resolver, recusar, trocar senha). */
export function Dialogo({ titulo, subtitulo, aoFechar, travado = false, children }: { titulo: string; subtitulo?: ReactNode; aoFechar: () => void; travado?: boolean; children: ReactNode }) {
    const { p } = usePaletas();
    useEffect(() => {
        const esc = (e: KeyboardEvent) => { if (e.key === 'Escape' && !travado) aoFechar(); };
        window.addEventListener('keydown', esc);
        return () => window.removeEventListener('keydown', esc);
    }, [aoFechar, travado]);

    return (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/50 p-2 sm:p-6 sm:pt-20"
            onMouseDown={e => { if (e.target === e.currentTarget && !travado) aoFechar(); }}>
            <section className="w-full max-w-lg rounded-xl" role="dialog" aria-modal="true" aria-label={titulo} style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                <header className="flex items-start justify-between gap-3 px-5 py-4" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                    <div className="min-w-0">
                        <h2 className="text-base font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                        {subtitulo && <p className="mt-0.5 text-xs" style={{ color: p.MUTED }}>{subtitulo}</p>}
                    </div>
                    <Botao onClick={aoFechar} disabled={travado}>Fechar</Botao>
                </header>
                <div className="space-y-4 px-5 py-4">{children}</div>
            </section>
        </div>
    );
}

/** Contador de caracteres embaixo de um campo de texto. */
export function Contador({ atual, maximo }: { atual: number; maximo: number }) {
    const { p } = usePaletas();
    return <span className="mt-1 block text-right text-xs tabular-nums" style={{ color: atual > maximo ? p.RED : p.MUTED }}>{atual}/{maximo}</span>;
}
