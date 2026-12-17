import { useEffect, useMemo, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { BotaoRelatorio } from '@/Components/padaria/PainelRelatorio';
import { Aviso, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, Metrica, Pagina, Paginacao, paginar, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import { BarrasH } from '@/Components/estatisticas/Graficos';
import { abcColumns } from '@/lib/padaria/reports';
import { percent } from '@/lib/padaria/charts';
import { moedaBR, numeroBR } from '@/lib/padaria/formatos';

/**
 * Curva ABC dos produtos da Padaria: classe A até 80% do gasto acumulado, B
 * até 95%, C o resto. Veio do Hiper Compras (CurvaABC.jsx); a soma por produto
 * é feita no servidor.
 */

interface Produto {
    ranking: number; descricao: string; gtin: string; classe: 'A' | 'B' | 'C'; quantidadeTotal: number; totalGasto: number;
    precoMedioPonderado: number; percentualIndividual: number; percentualAcumulado: number; numeroCompras: number; fornecedores: string[];
}

const PERIODOS: [string, string][] = [['todos', 'Todo o histórico'], ['12', 'Últimos 12 meses'], ['6', 'Últimos 6 meses'], ['3', 'Últimos 3 meses']];
const LEGENDA: Record<string, string> = { A: 'Classe A · até 80% do gasto acumulado', B: 'Classe B · de 80% a 95%', C: 'Classe C · restante' };

export default function CurvaAbc() {
    const { p, g } = usePaletas();
    const can = usePermissoes();
    const [periodo, setPeriodo] = useState('todos');
    const [dados, setDados] = useState<{ totalGastoGeral: number; curvaABC: Produto[] }>({ totalGastoGeral: 0, curvaABC: [] });
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');
    const [classe, setClasse] = useState('Todas');
    const [busca, setBusca] = useState('');
    const [pagina, setPagina] = useState(1);
    const cor: Record<string, string> = { A: p.GREEN, B: p.AMBER, C: p.MUTED };

    useEffect(() => {
        setCarregando(true); setErro('');
        axios.get(route('padaria.curva-abc.dados'), { params: { periodo } })
            .then(r => setDados(r.data))
            .catch(() => setErro('Não foi possível carregar a Curva ABC.'))
            .finally(() => setCarregando(false));
    }, [periodo]);

    const porClasse = (c: string) => dados.curvaABC.filter(pr => pr.classe === c);
    const filtrados = useMemo(() => dados.curvaABC.filter(pr => (classe === 'Todas' || pr.classe === classe)
        && (!busca || pr.descricao.toLowerCase().includes(busca.toLowerCase()) || pr.gtin.includes(busca))), [dados, classe, busca]);
    const pag = paginar(filtrados, pagina, 20);

    return (
        <AuthenticatedLayout>
            <Head title="Curva ABC" />
            <Pagina>
                <CabecalhoPadaria titulo="Curva ABC" descricao="Os produtos que concentram o gasto da Padaria."
                    acoes={<BotaoRelatorio title="Curva ABC" subtitle={PERIODOS.find(([v]) => v === periodo)?.[1]} rows={filtrados} columns={abcColumns} />} />
                <Cartao>
                    {/* Período | busca (o que sobra) | classe: uma linha no computador, empilhado no celular. */}
                    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(11rem,14rem)_minmax(0,1fr)_auto]">
                        <Campo rotulo="Período">
                            <select value={periodo} onChange={e => { setPeriodo(e.target.value); setPagina(1); }} className={classeEntrada} style={estiloEntrada(p)}>
                                {PERIODOS.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                            </select>
                        </Campo>
                        <Campo rotulo="Produto ou GTIN">
                            <input value={busca} onChange={e => { setBusca(e.target.value); setPagina(1); }} placeholder="Buscar produto…" className={classeEntrada} style={estiloEntrada(p)} />
                        </Campo>
                        <div className="grid grid-cols-4 gap-1 sm:col-span-2 lg:col-span-1 lg:flex" role="group" aria-label="Classe">
                            {['Todas', 'A', 'B', 'C'].map(c => (
                                <button key={c} type="button" aria-pressed={classe === c} onClick={() => { setClasse(c); setPagina(1); }}
                                    className="whitespace-nowrap rounded-md px-3 py-2 text-sm font-medium"
                                    style={classe === c ? { background: p.ACCENT, color: '#fff' } : { color: p.TEXT, border: `1px solid ${p.BORDER}` }}>{c === 'Todas' ? 'Todas' : `Classe ${c}`}</button>
                            ))}
                        </div>
                    </div>
                </Cartao>
                {erro && <Aviso>{erro}</Aviso>}
                {carregando ? <Vazio>Calculando a curva…</Vazio> : !dados.curvaABC.length ? <Vazio>Ainda não há compras com valor neste período.</Vazio> : (
                    <>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                            <Metrica rotulo="Gasto no período" valor={moedaBR(dados.totalGastoGeral)} detalhe={`${dados.curvaABC.length} produtos`} />
                            {(['A', 'B', 'C'] as const).map(c => {
                                const lista = porClasse(c);
                                const gasto = lista.reduce((s, pr) => s + pr.totalGasto, 0);
                                return <Metrica key={c} rotulo={LEGENDA[c]} valor={`${lista.length} produtos`} detalhe={`${moedaBR(gasto)} · ${percent(dados.totalGastoGeral ? gasto / dados.totalGastoGeral * 100 : 0)} do gasto`} />;
                            })}
                        </div>
                        {can.gerenciarPadaria && (
                            <Cartao titulo="Produtos que mais pesam no gasto" detalhe="Os 10 primeiros da curva">
                                <BarrasH p={g} cor={g.GREEN} items={dados.curvaABC.slice(0, 10).map(pr => ({ label: pr.descricao, valor: Math.round(pr.totalGasto) }))} />
                            </Cartao>
                        )}
                        <Cartao titulo="Produtos" detalhe={`${filtrados.length} resultados`} semPadding>
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead><tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                        <th className="px-4 py-2">#</th><th className="px-4 py-2">Produto</th><th className="px-4 py-2">Classe</th><th className="px-4 py-2 text-right">Quantidade</th>
                                        <th className="px-4 py-2 text-right">Custo médio</th><th className="px-4 py-2 text-right">Gasto</th><th className="px-4 py-2 text-right">Participação</th><th className="px-4 py-2 text-right">Acumulado</th>
                                    </tr></thead>
                                    <tbody>
                                        {pag.itens.map(pr => (
                                            <tr key={`${pr.ranking}`} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                <td className="px-4 py-2 tabular-nums" style={{ color: p.MUTED }}>{pr.ranking}</td>
                                                <td className="px-4 py-2"><strong className="font-medium">{pr.descricao}</strong>{pr.gtin && <span className="block text-xs" style={{ color: p.MUTED }}>GTIN {pr.gtin}</span>}</td>
                                                <td className="px-4 py-2"><span className="rounded px-1.5 py-0.5 text-xs font-semibold" style={{ background: cor[pr.classe] + '1f', color: cor[pr.classe] }}>{pr.classe}</span></td>
                                                <td className="px-4 py-2 text-right tabular-nums">{numeroBR(pr.quantidadeTotal, { maximumFractionDigits: 4 })}</td>
                                                <td className="px-4 py-2 text-right tabular-nums">{moedaBR(pr.precoMedioPonderado)}</td>
                                                <td className="px-4 py-2 text-right tabular-nums">{moedaBR(pr.totalGasto)}</td>
                                                <td className="px-4 py-2 text-right tabular-nums">{percent(pr.percentualIndividual, 2)}</td>
                                                <td className="px-4 py-2 text-right tabular-nums">{percent(pr.percentualAcumulado, 2)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <Paginacao pagina={pag.atual} totalPaginas={pag.totalPaginas} onPagina={setPagina} />
                        </Cartao>
                    </>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
