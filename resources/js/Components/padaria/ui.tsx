import { ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK as G_DARK, LIGHT as G_LIGHT } from '@/Components/estatisticas/Graficos';
import { DARK, LIGHT, Palette } from '@/lib/tema';
import { Permissoes } from '@/types';
import Icone from '@/Components/painel/Icone';

/**
 * Peças comuns das telas da Padaria, no desenho do resto do sistema (paleta do
 * painel nas telas; a dos gráficos, a mesma de Estatísticas, nos gráficos).
 */

export function usePaletas() {
    const { isDark } = useTheme();
    return { p: isDark ? DARK : LIGHT, g: isDark ? G_DARK : G_LIGHT, isDark };
}

export function usePermissoes(): Permissoes {
    return (usePage().props as unknown as { auth: { can: Permissoes } }).auth.can;
}

const ABAS: { rota: string; rotulo: string; admin?: boolean; ativas?: string[] }[] = [
    { rota: 'padaria.inicio', rotulo: 'Visão geral' },
    { rota: 'padaria.compras.nova', rotulo: 'Nova nota', ativas: ['padaria.compras.nova', 'padaria.compras.editar'] },
    { rota: 'padaria.compras.historico', rotulo: 'Histórico', admin: true },
    { rota: 'padaria.relatorios', rotulo: 'Relatórios' },
    { rota: 'padaria.fornecedores', rotulo: 'Fornecedores' },
    { rota: 'padaria.uso-consumo', rotulo: 'Uso e consumo' },
    { rota: 'padaria.comparador', rotulo: 'Comparador' },
    { rota: 'padaria.curva-abc', rotulo: 'Curva ABC' },
    { rota: 'padaria.lojas', rotulo: 'Lojas' },
    { rota: 'padaria.transferencias', rotulo: 'Transferências' },
];

/** O topo de toda tela da Padaria: as telas da área, o título e as ações. */
export function CabecalhoPadaria({ titulo, descricao, acoes }: { titulo: string; descricao?: string; acoes?: ReactNode }) {
    const { p } = usePaletas();
    const can = usePermissoes();

    return (
        <header className="space-y-4">
            <nav className="-mx-1 flex gap-1 overflow-x-auto scrollbar-oculta" aria-label="Telas da Padaria">
                {ABAS.filter(a => !a.admin || can.gerenciarPadaria).map(a => {
                    const ativa = (a.ativas ?? [a.rota]).some(r => route().current(r));
                    return (
                        <Link key={a.rota} href={route(a.rota)} aria-current={ativa ? 'page' : undefined}
                            className="shrink-0 rounded-md px-3 py-1.5 text-sm font-medium transition"
                            style={ativa ? { background: p.ACCENT + '1a', color: p.ACCENT } : { color: p.MUTED }}>
                            {a.rotulo}
                        </Link>
                    );
                })}
            </nav>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>{titulo}</h1>
                    {descricao && <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>{descricao}</p>}
                </div>
                {acoes && <div className="flex flex-wrap gap-2">{acoes}</div>}
            </div>
        </header>
    );
}

/**
 * A moldura das telas (Padaria, Campanha, Cadastro, Hiper, Solicitações).
 *
 * Ocupa a largura toda da tela, como a barra do sistema (pedido de 17/12/2026:
 * "use pelo menos uns 90%+ da tela"; antes ficava em 1.152 px e os botões
 * quebravam). `largo` ficou sem efeito: todas são largas.
 */
export function Pagina({ children }: { children: ReactNode; largo?: boolean }) {
    return <div className="mx-auto w-full space-y-5 px-4 py-6 sm:px-6 lg:px-8">{children}</div>;
}

export function Cartao({ titulo, detalhe, children, className = '', semPadding }: { titulo?: string; detalhe?: ReactNode; children: ReactNode; className?: string; semPadding?: boolean }) {
    const { p } = usePaletas();
    return (
        <section className={`rounded-xl ${className}`} style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            {titulo && (
                <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                    <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                    {detalhe && <span className="text-xs" style={{ color: p.MUTED }}>{detalhe}</span>}
                </div>
            )}
            <div className={semPadding ? '' : 'p-4 sm:p-5'}>{children}</div>
        </section>
    );
}

export function Botao({ children, primario, perigo, icone, className = '', ...resto }: React.ButtonHTMLAttributes<HTMLButtonElement> & { primario?: boolean; perigo?: boolean; icone?: string }) {
    const { p } = usePaletas();
    return (
        <button type="button" {...resto}
            className={`inline-flex items-center justify-center gap-1.5 rounded-md px-3 py-2 text-sm font-medium transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 ${className}`}
            style={primario
                ? { background: p.ACCENT, color: '#fff', outlineColor: p.ACCENT }
                : { background: p.SURFACE, color: perigo ? p.RED : p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
            {icone && <Icone path={icone} className="h-4 w-4" />}
            {children}
        </button>
    );
}

export function LinkBotao({ href, children, primario, icone }: { href: string; children: ReactNode; primario?: boolean; icone?: string }) {
    const { p } = usePaletas();
    return (
        <Link href={href} className="inline-flex items-center justify-center gap-1.5 rounded-md px-3 py-2 text-sm font-medium transition hover:opacity-90"
            style={primario ? { background: p.ACCENT, color: '#fff' } : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
            {icone && <Icone path={icone} className="h-4 w-4" />}
            {children}
        </Link>
    );
}

/** Rótulo + controle, empilhados. */
export function Campo({ rotulo, children, className = '', erro, dica }: { rotulo: string; children: ReactNode; className?: string; erro?: string; dica?: string }) {
    const { p } = usePaletas();
    return (
        <label className={`block text-sm ${className}`}>
            <span className="mb-1 block text-xs font-medium" style={{ color: p.MUTED }}>{rotulo}</span>
            {children}
            {dica && !erro && <span className="mt-1 block text-xs" style={{ color: p.MUTED }}>{dica}</span>}
            {erro && <span className="mt-1 block text-xs" style={{ color: p.RED }}>{erro}</span>}
        </label>
    );
}

/** Estilo dos campos de formulário (input, select, textarea). */
export function estiloEntrada(p: Palette, erro?: boolean): React.CSSProperties {
    return { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${erro ? p.RED : p.INPUT_BORDER}` };
}
export const classeEntrada = 'block w-full rounded-md px-2.5 py-2 text-sm outline-none focus-visible:ring-2';

export function Aviso({ tom = 'erro', children }: { tom?: 'erro' | 'atencao' | 'ok' | 'info'; children: ReactNode }) {
    const { p } = usePaletas();
    const cor = tom === 'erro' ? p.RED : tom === 'atencao' ? p.AMBER : tom === 'ok' ? p.GREEN : p.ACCENT;
    return (
        <div role={tom === 'erro' ? 'alert' : 'status'} className="rounded-lg px-4 py-3 text-sm"
            style={{ background: cor + '14', color: tom === 'atencao' || tom === 'info' ? p.TEXT : cor, border: `1px solid ${cor}40` }}>
            {children}
        </div>
    );
}

export function Vazio({ children }: { children: ReactNode }) {
    const { p } = usePaletas();
    return <p className="px-4 py-10 text-center text-sm" style={{ color: p.MUTED }}>{children}</p>;
}

/** Indicador grande (o mesmo desenho dos KpiCard de Estatísticas). */
export function Metrica({ rotulo, valor, detalhe }: { rotulo: string; valor: ReactNode; detalhe?: ReactNode }) {
    const { p } = usePaletas();
    return (
        <div className="flex min-w-0 flex-col gap-1.5 rounded-xl p-4" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <span className="text-[11px] font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>{rotulo}</span>
            <strong className="break-words text-2xl font-bold leading-none tabular-nums" style={{ color: p.TEXT }}>{valor}</strong>
            {detalhe && <span className="text-xs" style={{ color: p.MUTED }}>{detalhe}</span>}
        </div>
    );
}

export function Paginacao({ pagina, totalPaginas, onPagina, texto }: { pagina: number; totalPaginas: number; onPagina: (n: number) => void; texto?: string }) {
    const { p } = usePaletas();
    if (totalPaginas <= 1 && !texto) return null;
    return (
        <nav className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm" style={{ borderTop: `1px solid ${p.BORDER}`, color: p.MUTED }} aria-label="Páginas">
            <span>{texto ?? ''}</span>
            {totalPaginas > 1 && (
                <div className="flex items-center gap-2">
                    <Botao disabled={pagina <= 1} onClick={() => onPagina(pagina - 1)}>Anterior</Botao>
                    <span className="tabular-nums">{pagina} / {totalPaginas}</span>
                    <Botao disabled={pagina >= totalPaginas} onClick={() => onPagina(pagina + 1)}>Próxima</Botao>
                </div>
            )}
        </nav>
    );
}

/** Pagina uma lista na tela (tabelas calculadas no navegador). */
export function paginar<T>(lista: T[], pagina: number, porPagina: number) {
    const totalPaginas = Math.max(1, Math.ceil(lista.length / porPagina));
    const atual = Math.min(pagina, totalPaginas);
    return { itens: lista.slice((atual - 1) * porPagina, atual * porPagina), totalPaginas, atual };
}

export const ICONES = {
    mais: 'M12 4v16m8-8H4',
    lixeira: 'M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16',
    lapis: 'M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z',
    arquivo: 'M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z',
    upload: 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12',
    baixar: 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4',
    seta: 'M19 9l-7 7-7-7',
    x: 'M6 18L18 6M6 6l12 12',
    salvar: 'M5 13l4 4L19 7',
};
