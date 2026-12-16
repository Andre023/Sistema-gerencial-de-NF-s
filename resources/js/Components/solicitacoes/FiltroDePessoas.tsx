import { usePaletas } from '@/Components/padaria/ui';
import { PessoaDoFiltro } from '@/lib/solicitacoes';

/**
 * O filtro por pessoa do setor no painel do setor (pedido de 16/12/2026), no
 * mesmo jeito do filtro de tipos: "Todas" e as pessoas com mais pedidos, cada
 * uma com quantos pedidos tem. As outras ficam em "Mais pessoas". Quem saiu
 * da lista do setor aparece só se tiver pedido, com "(saiu)".
 *
 * O que conta como "da pessoa" depende da lista: na fila, o que ela está
 * fazendo ou fez e o que pediram para ela; em "Feitos pelo setor", o que ela
 * pediu. Com uma pessoa escolhida, a linha de baixo diz isso (`explicacao`).
 */

/** Quantas pessoas aparecem como botão; o resto vai para a lista "Mais pessoas". */
const VISIVEIS = 8;

export function FiltroDePessoas({ pessoas, valor, onChange, explicacao }: {
    pessoas: PessoaDoFiltro[];
    valor: number | null;
    onChange: (v: number | null) => void;
    explicacao: (nome: string) => string;
}) {
    const { p } = usePaletas();
    if (pessoas.length === 0) return null;

    const principais = pessoas.slice(0, VISIVEIS);
    const resto = pessoas.slice(VISIVEIS);
    const noResto = resto.some(x => x.id === valor);
    const nome = (x: PessoaDoFiltro) => (x.ativo ? x.nome : `${x.nome} (saiu)`);
    const escolhida = pessoas.find(x => x.id === valor);

    const botao = (id: number | null, rotulo: string, n?: number) => {
        const marcado = valor === id;
        return (
            <button key={String(id)} type="button" aria-pressed={marcado} onClick={() => onChange(id)}
                className="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-medium transition-opacity hover:opacity-85 focus-visible:outline focus-visible:outline-2"
                style={marcado
                    ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                    : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                {rotulo}
                {n !== undefined && (
                    <span className="rounded-full px-1.5 text-[11px] tabular-nums" style={marcado ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{n}</span>
                )}
            </button>
        );
    };

    return (
        <div className="space-y-1.5">
            <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Filtrar por pessoa do setor">
                <span className="text-xs font-medium" style={{ color: p.MUTED }}>Pessoa</span>
                {botao(null, 'Todas')}
                {principais.map(x => botao(x.id, nome(x), x.n))}
                {resto.length > 0 && (
                    <select value={noResto ? String(valor) : ''} aria-label="Mais pessoas"
                        onChange={e => onChange(e.target.value === '' ? null : Number(e.target.value))}
                        className="rounded-full px-3 py-1 text-sm outline-none focus-visible:ring-2"
                        style={noResto
                            ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` }
                            : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                        <option value="">Mais pessoas…</option>
                        {resto.map(x => <option key={x.id} value={String(x.id)}>{nome(x)} ({x.n})</option>)}
                    </select>
                )}
            </div>
            {escolhida && <p className="text-xs" style={{ color: p.MUTED }}>{explicacao(escolhida.nome)}</p>}
        </div>
    );
}
