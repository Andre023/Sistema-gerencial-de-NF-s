import { usePaletas } from '@/Components/padaria/ui';
import { LojaDoFiltro } from '@/lib/solicitacoes';

/**
 * O filtro por loja do Acerto de estoque (pedido do Samuell, 16/12/2026):
 * aparece quando a lista está filtrada por um tipo do ERP. "Todas" e o número
 * de cada loja, com quantos pedidos da lista são dela (o pedido para todas as
 * lojas conta em cada uma).
 *
 * O .txt para o ERP sai de uma loja só: sem loja escolhida, o botão não baixa
 * (ver BarraDoErp).
 */
export function FiltroDeLojas({ lojas, valor, onChange }: { lojas: LojaDoFiltro[]; valor: number | null; onChange: (v: number | null) => void }) {
    const { p } = usePaletas();
    if (lojas.length === 0) return null;

    const botao = (numero: number | null, rotulo: string, n?: number) => {
        const marcado = valor === numero;
        return (
            <button key={String(numero)} type="button" aria-pressed={marcado} onClick={() => onChange(numero)}
                title={numero === null ? 'Os pedidos de todas as lojas' : `Os pedidos da loja ${numero} e os pedidos para todas as lojas`}
                className="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-medium tabular-nums transition-opacity hover:opacity-85 focus-visible:outline focus-visible:outline-2"
                style={marcado
                    ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                    : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                {rotulo}
                {n !== undefined && (
                    <span className="rounded-full px-1.5 text-[11px]" style={marcado ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{n}</span>
                )}
            </button>
        );
    };

    return (
        <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Filtrar por loja">
            <span className="text-xs font-medium" style={{ color: p.MUTED }}>Loja</span>
            {botao(null, 'Todas')}
            {lojas.map(l => botao(l.numero, String(l.numero), l.n))}
        </div>
    );
}
