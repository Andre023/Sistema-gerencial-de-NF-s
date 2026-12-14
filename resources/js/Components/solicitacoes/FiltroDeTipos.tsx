import { usePaletas } from '@/Components/padaria/ui';
import { TipoDoFiltro } from '@/lib/solicitacoes';

/**
 * O filtro por tipo das listas de pedidos (fila do setor, Solicitações e Todas
 * as solicitações): "Todos" e os tipos mais pedidos, do mais pedido para o
 * menos, cada um com quantos pedidos tem. Os outros ficam em "Mais tipos".
 *
 * Tipo com o formato do ERP leva a marca "ERP": filtrado por ele, a lista
 * mostra o botão do .txt (BarraDoErp, em ./Erp).
 */

export type ValorDoTipo = number | 'outro' | null;

/** Quantos tipos aparecem como botão; o resto vai para a lista "Mais tipos". */
const VISIVEIS = 6;

export function FiltroDeTipos({ tipos, valor, onChange }: { tipos: TipoDoFiltro[]; valor: ValorDoTipo; onChange: (v: ValorDoTipo) => void }) {
    const { p } = usePaletas();
    if (tipos.length === 0) return null;

    const principais = tipos.slice(0, VISIVEIS);
    const resto = tipos.slice(VISIVEIS);
    const noResto = resto.some(t => t.id === valor);
    const nome = (t: TipoDoFiltro) => (t.setor ? `${t.nome} (${t.setor})` : t.nome);

    const botao = (id: ValorDoTipo, rotulo: string, n?: number, erp?: boolean) => {
        const marcado = valor === id;
        return (
            <button key={String(id)} type="button" aria-pressed={marcado} onClick={() => onChange(id)}
                className="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-medium transition-opacity hover:opacity-85 focus-visible:outline focus-visible:outline-2"
                style={marcado
                    ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                    : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                {rotulo}
                {erp && (
                    <span className="rounded px-1 text-[10px] font-semibold uppercase tracking-wide"
                        style={marcado ? { background: '#ffffff33' } : { background: p.TEAL + '1f', color: p.TEAL }}
                        title="Com o formato do ERP: filtrado por este tipo, a lista baixa o .txt">ERP</span>
                )}
                {n !== undefined && (
                    <span className="rounded-full px-1.5 text-[11px] tabular-nums" style={marcado ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{n}</span>
                )}
            </button>
        );
    };

    return (
        <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Filtrar por tipo de pedido">
            <span className="text-xs font-medium" style={{ color: p.MUTED }}>Tipo</span>
            {botao(null, 'Todos')}
            {principais.map(t => botao(t.id, nome(t), t.n, t.erp))}
            {resto.length > 0 && (
                <select value={noResto ? String(valor) : ''} aria-label="Mais tipos"
                    onChange={e => onChange(e.target.value === '' ? null : e.target.value === 'outro' ? 'outro' : Number(e.target.value))}
                    className="rounded-full px-3 py-1 text-sm outline-none focus-visible:ring-2"
                    style={noResto
                        ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` }
                        : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                    <option value="">Mais tipos…</option>
                    {resto.map(t => <option key={String(t.id)} value={String(t.id)}>{nome(t)} ({t.n}){t.erp ? ' · ERP' : ''}</option>)}
                </select>
            )}
        </div>
    );
}
