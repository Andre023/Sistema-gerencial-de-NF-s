import { FormEvent, useMemo, useState } from 'react';
import { exportReport, formatCell, selectReportRows } from '@/lib/padaria/reports';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, ICONES, usePaletas } from '@/Components/padaria/ui';

/**
 * O painel que prepara o relatório. Veio do Hiper Compras (ReportPanel.jsx):
 * busca e filtros na tabela, escolha das colunas, das linhas e o arquivo em
 * Excel ou PDF com o que ficou selecionado.
 */

/** type: 'text' | 'money' | 'number' | 'percent' | 'date' (as colunas vêm de lib/padaria/reports.js). */
export interface Coluna { key: string; label: string; type?: string; sum?: boolean }
type Linha = Record<string, any>;

const VAZIO = { search: '', filters: {} as Record<string, string>, dateRange: {} as { from?: string; to?: string } };
const POR_PAGINA = 25;

export default function PainelRelatorio({ title, subtitle = '', rows, columns, defaultColumns, rotaExcel = 'padaria.exportar.excel' }: {
    title: string; subtitle?: string; rows: Linha[]; columns: Coluna[]; defaultColumns?: string[];
    /** Rota do Excel na área da tela (a Campanha tem a dela); sem ela, a da Padaria. */
    rotaExcel?: string;
}) {
    const { p } = usePaletas();
    const [selecionadas, setSelecionadas] = useState<string[]>(() => defaultColumns ?? columns.map(c => c.key));
    const [excluidas, setExcluidas] = useState<Set<number>>(() => new Set());
    const [rascunho, setRascunho] = useState(VAZIO);
    const [aplicado, setAplicado] = useState(VAZIO);
    const [ordem, setOrdem] = useState<{ key?: string; direction?: 'asc' | 'desc' }>({});
    const [pagina, setPagina] = useState(1);
    const [gerando, setGerando] = useState('');
    const [erro, setErro] = useState('');

    const visiveis = columns.filter(c => selecionadas.includes(c.key));
    const encontradas = useMemo(
        () => selectReportRows(rows, columns, aplicado.search, aplicado.filters, ordem, aplicado.dateRange) as { row: Linha; index: number }[],
        [rows, columns, aplicado, ordem],
    );
    const pendente = JSON.stringify(rascunho) !== JSON.stringify(aplicado);
    const datasInvalidas = !!(rascunho.dateRange.from && rascunho.dateRange.to && rascunho.dateRange.from > rascunho.dateRange.to);
    const escolhidas = encontradas.filter(({ index }) => !excluidas.has(index));
    const totalPaginas = Math.max(1, Math.ceil(encontradas.length / POR_PAGINA));
    const atual = Math.min(pagina, totalPaginas);
    const bloqueado = !!gerando || pendente || !escolhidas.length || !visiveis.length;
    const temData = columns.some(c => c.type === 'date');

    const mudarRascunho = (grupo: 'filters' | 'dateRange', chave: string, valor: string) =>
        setRascunho(a => ({ ...a, [grupo]: { ...a[grupo], [chave]: valor } }));
    const recomecar = () => { setExcluidas(new Set()); setPagina(1); setErro(''); };
    const aplicar = (e: FormEvent) => { e.preventDefault(); if (datasInvalidas) return; setAplicado(rascunho); recomecar(); };
    const limpar = () => { setRascunho(VAZIO); setAplicado(VAZIO); recomecar(); };
    const alternarLinha = (i: number) => setExcluidas(a => { const n = new Set(a); if (!n.delete(i)) n.add(i); return n; });
    const todasMarcadas = !!encontradas.length && escolhidas.length === encontradas.length;

    async function baixar(formato: 'xlsx' | 'pdf') {
        setGerando(formato); setErro('');
        try {
            const filtros = columns.filter(c => aplicado.filters[c.key]).map(c => `${c.label}: ${aplicado.filters[c.key]}`);
            if (aplicado.dateRange.from || aplicado.dateRange.to) filtros.push(`Datas: ${aplicado.dateRange.from || 'início'} a ${aplicado.dateRange.to || 'fim'}`);
            await exportReport({
                format: formato, title,
                subtitle: [subtitle, aplicado.search && `Busca: ${aplicado.search}`, ...filtros].filter(Boolean).join(' · '),
                columns: visiveis, rows: escolhidas.map(e => e.row), rotaExcel,
            });
        } catch (falha: any) {
            setErro(falha?.message || 'Não foi possível gerar o arquivo.');
        } finally {
            setGerando('');
        }
    }

    const borda = `1px solid ${p.BORDER}`;

    return (
        <section className="rounded-xl" style={{ background: p.SURFACE, border: borda }} aria-label={`Configurar ${title}`}>
            <div className="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5" style={{ borderBottom: borda }}>
                <div className="min-w-0">
                    <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>{title}</h2>
                    <p className="text-xs" style={{ color: p.MUTED }}>{escolhidas.length} de {encontradas.length} registros selecionados{subtitle ? ` · ${subtitle}` : ''}</p>
                </div>
                <div className="grid shrink-0 grid-cols-2 gap-2 sm:flex">
                    <Botao icone={ICONES.baixar} disabled={bloqueado} onClick={() => baixar('xlsx')} className="whitespace-nowrap">{gerando === 'xlsx' ? 'Preparando…' : 'Baixar Excel'}</Botao>
                    <Botao primario icone={ICONES.baixar} disabled={bloqueado} onClick={() => baixar('pdf')} className="whitespace-nowrap">{gerando === 'pdf' ? 'Preparando…' : 'Baixar PDF'}</Botao>
                </div>
            </div>

            <div className="space-y-3 px-4 py-4 sm:px-5">
                {erro && <Aviso>{erro}</Aviso>}
                <form onSubmit={aplicar} className="space-y-3">
                    {/* Grade: a busca ocupa o que sobra, as datas têm largura de data e os
                        botões ficam juntos no fim da linha (ou embaixo, alinhados, quando falta espaço). */}
                    <div className={`grid grid-cols-1 items-end gap-3 sm:grid-cols-2 ${temData ? 'xl:grid-cols-[minmax(0,1fr)_repeat(2,minmax(9.5rem,11rem))_auto]' : 'lg:grid-cols-[minmax(0,1fr)_auto]'}`}>
                        <Campo rotulo="Buscar neste resultado" className={temData ? 'sm:col-span-2 xl:col-span-1' : ''}>
                            <input value={rascunho.search} onChange={e => setRascunho(a => ({ ...a, search: e.target.value }))} placeholder="Produto, fornecedor ou número" className={classeEntrada} style={estiloEntrada(p)} />
                        </Campo>
                        {temData && (
                            <>
                                <Campo rotulo="Data inicial da seleção"><input type="date" value={rascunho.dateRange.from || ''} onChange={e => mudarRascunho('dateRange', 'from', e.target.value)} className={classeEntrada} style={estiloEntrada(p)} /></Campo>
                                <Campo rotulo="Data final da seleção"><input type="date" value={rascunho.dateRange.to || ''} onChange={e => mudarRascunho('dateRange', 'to', e.target.value)} className={classeEntrada} style={estiloEntrada(p)} /></Campo>
                            </>
                        )}
                        <div className={`grid grid-cols-2 gap-2 sm:flex sm:justify-end ${temData ? 'sm:col-span-2 xl:col-span-1' : 'lg:col-span-1'}`}>
                            <Botao onClick={limpar} className="whitespace-nowrap">Limpar filtros</Botao>
                            <button type="submit" disabled={datasInvalidas}
                                className="whitespace-nowrap rounded-md px-3 py-2 text-sm font-medium text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                                style={{ background: p.ACCENT, outlineColor: p.ACCENT }}>Aplicar filtros na tabela</button>
                        </div>
                    </div>
                    <details>
                        <summary className="cursor-pointer text-sm font-medium" style={{ color: p.TEXT }}>Filtrar por campo</summary>
                        <div className="mt-2 grid gap-2 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-6">
                            {columns.map(c => (
                                <Campo key={c.key} rotulo={c.label}>
                                    <input aria-label={`Filtrar ${c.label}`} value={rascunho.filters[c.key] || ''} onChange={e => mudarRascunho('filters', c.key, e.target.value)} placeholder="Contém…" className={classeEntrada} style={estiloEntrada(p)} />
                                </Campo>
                            ))}
                        </div>
                    </details>
                </form>
                {datasInvalidas && <Aviso>A data final da seleção deve ser igual ou posterior à inicial.</Aviso>}
                <p className="text-xs" role="status" style={{ color: pendente ? p.AMBER : p.MUTED }}>
                    {pendente ? 'Há filtros pendentes. Clique em Aplicar filtros na tabela para atualizar a visualização e os arquivos.' : `Visualizando ${encontradas.length} registros com os filtros confirmados.`}
                </p>
                <details open>
                    <summary className="cursor-pointer text-sm font-medium" style={{ color: p.TEXT }}>Informações que aparecerão no relatório</summary>
                    <div className="mt-2 flex gap-2">
                        <Botao onClick={() => setSelecionadas(columns.map(c => c.key))}>Todas as colunas</Botao>
                        <Botao onClick={() => setSelecionadas([])}>Nenhuma coluna</Botao>
                    </div>
                    {/* Colunas em grade (alinhadas), não em fileira torta. */}
                    <div className="mt-2 grid grid-cols-2 gap-x-4 gap-y-1.5 sm:grid-cols-3 lg:grid-cols-5 2xl:grid-cols-7">
                        {columns.map(c => (
                            <label key={c.key} className="flex min-w-0 items-center gap-1.5 text-sm" style={{ color: p.TEXT }}>
                                <input type="checkbox" checked={selecionadas.includes(c.key)} style={{ accentColor: p.ACCENT }}
                                    onChange={() => setSelecionadas(a => (a.includes(c.key) ? a.filter(k => k !== c.key) : [...a, c.key]))} />
                                {c.label}
                            </label>
                        ))}
                    </div>
                </details>
            </div>

            {!visiveis.length ? <p className="px-4 pb-6 text-center text-sm" style={{ color: p.MUTED }}>Selecione ao menos uma informação acima.</p> : (
                <div className="overflow-x-auto" style={{ borderTop: borda }}>
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                <th className="w-8 px-3 py-2">
                                    <input type="checkbox" aria-label="Selecionar todos os resultados filtrados" checked={todasMarcadas} style={{ accentColor: p.ACCENT }}
                                        onChange={() => setExcluidas(a => { const n = new Set(a); encontradas.forEach(({ index }) => (todasMarcadas ? n.add(index) : n.delete(index))); return n; })} />
                                </th>
                                {visiveis.map(c => {
                                    const ativa = ordem.key === c.key;
                                    return (
                                        <th key={c.key} className={`whitespace-nowrap px-3 py-2 font-medium ${['number', 'money', 'percent'].includes(c.type ?? '') ? 'text-right' : ''}`}>
                                            <button type="button" onClick={() => setOrdem({ key: c.key, direction: ativa && ordem.direction === 'asc' ? 'desc' : 'asc' })}
                                                aria-label={`Ordenar por ${c.label}`} style={{ color: ativa ? p.TEXT : p.MUTED }}>
                                                {c.label}{ativa ? (ordem.direction === 'asc' ? ' ↑' : ' ↓') : ''}
                                            </button>
                                        </th>
                                    );
                                })}
                            </tr>
                        </thead>
                        <tbody>
                            {encontradas.slice((atual - 1) * POR_PAGINA, atual * POR_PAGINA).map(({ row, index }) => (
                                <tr key={index} style={{ borderTop: borda, color: p.TEXT, opacity: excluidas.has(index) ? 0.5 : 1 }}>
                                    <td className="px-3 py-2"><input type="checkbox" aria-label={`Selecionar registro ${index + 1}`} checked={!excluidas.has(index)} onChange={() => alternarLinha(index)} style={{ accentColor: p.ACCENT }} /></td>
                                    {visiveis.map(c => (
                                        <td key={c.key} className={`px-3 py-2 ${['number', 'money', 'percent'].includes(c.type ?? '') ? 'whitespace-nowrap text-right tabular-nums' : ''}`}>{formatCell(row[c.key], c)}</td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                        {!!escolhidas.length && visiveis.some(c => c.sum) && (
                            <tfoot>
                                <tr className="font-semibold" style={{ borderTop: borda, color: p.TEXT, background: p.BG }}>
                                    <th className="px-3 py-2 text-left" aria-label="Totais selecionados">Σ</th>
                                    {visiveis.map(c => (
                                        <th key={c.key} className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                            {c.sum ? formatCell(escolhidas.reduce((s, { row }) => s + Number(row[c.key] || 0), 0), c) : ''}
                                        </th>
                                    ))}
                                </tr>
                            </tfoot>
                        )}
                    </table>
                    {!encontradas.length && <p className="px-4 py-8 text-center text-sm" style={{ color: p.MUTED }}>Nenhum resultado. Revise os filtros para ampliar a consulta.</p>}
                </div>
            )}

            <div className="flex flex-col gap-3 px-4 py-3 text-xs sm:flex-row sm:items-center sm:justify-between" style={{ borderTop: borda, color: p.MUTED }}>
                <span>A prévia mostra {POR_PAGINA} linhas por página. O arquivo inclui todos os registros selecionados.</span>
                <div className="flex shrink-0 items-center justify-end gap-2">
                    <Botao disabled={atual <= 1} onClick={() => setPagina(atual - 1)}>Anterior</Botao>
                    <span className="tabular-nums">{atual} / {totalPaginas}</span>
                    <Botao disabled={atual >= totalPaginas} onClick={() => setPagina(atual + 1)}>Próxima</Botao>
                </div>
            </div>
        </section>
    );
}

/** O botão "Configurar relatório", que abre o painel num diálogo (Uso e consumo, Comparador, Curva ABC). */
export function BotaoRelatorio(props: { title: string; subtitle?: string; rows: Linha[]; columns: Coluna[] }) {
    const { p } = usePaletas();
    const [aberto, setAberto] = useState(false);

    return (
        <>
            <Botao icone={ICONES.baixar} disabled={!props.rows.length} onClick={() => setAberto(true)}>Configurar relatório</Botao>
            {aberto && (
                <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-2 sm:p-6" role="dialog" aria-modal="true" aria-label={props.title}>
                    <div className="fixed inset-0 bg-black/50" onClick={() => setAberto(false)} />
                    <div className="relative w-full max-w-[96vw]">
                        <div className="mb-2 flex justify-end">
                            <button type="button" onClick={() => setAberto(false)} className="rounded-md px-3 py-1.5 text-sm font-medium" style={{ background: p.SURFACE, color: p.TEXT }}>Fechar</button>
                        </div>
                        <PainelRelatorio {...props} />
                    </div>
                </div>
            )}
        </>
    );
}
