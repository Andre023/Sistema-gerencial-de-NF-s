import { useCallback, useEffect, useMemo, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import FiltrosCompras, { descreverFiltros, Filtros, LojaOpcao, paraConsulta } from '@/Components/padaria/FiltrosCompras';
import PainelRelatorio from '@/Components/padaria/PainelRelatorio';
import { Aviso, Botao, CabecalhoPadaria, Cartao, Metrica, Pagina, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import { BarrasH, Linha } from '@/Components/estatisticas/Graficos';
import { buildReport, money } from '@/lib/padaria/reports';
import { purchaseSeries, rankWithRest, seriesLabel } from '@/lib/padaria/charts';

/**
 * Relatórios e Fornecedores da Padaria. Veio do Hiper Compras (DashBoard.jsx):
 * a consulta traz as notas com os itens (páginas de 1.000) e a tela monta as
 * cinco visões — por nota, item, fornecedor, produto e mês — e os arquivos.
 */

const TITULOS: Record<string, string> = {
    compras: 'Compras por nota', itens: 'Itens das notas', fornecedores: 'Resumo por fornecedor', produtos: 'Resumo por produto', meses: 'Resumo mensal',
};

export default function Relatorios({ visao, lojas, tipos, inicial }: { visao: string; lojas: LojaOpcao[]; tipos: string[]; inicial: Filtros }) {
    const { p, g } = usePaletas();
    const can = usePermissoes();
    const [filtros, setFiltros] = useState<Filtros>(inicial ?? {});
    const [tipo, setTipo] = useState(visao);
    const [notas, setNotas] = useState<any[] | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [progresso, setProgresso] = useState(0);
    const [erro, setErro] = useState('');

    /** Busca todas as páginas da consulta (1.000 notas cada), uma depois da outra. */
    const carregar = useCallback(async (sinal: AbortSignal) => {
        setCarregando(true); setErro(''); setProgresso(0);
        try {
            const todas: any[] = [];
            let cursor: { data: string; id: number } | null = null;
            do {
                const { data }: { data: { rows: any[]; nextCursor: { data: string; id: number } | null } } = await axios.get(route('padaria.relatorio'), {
                    params: { ...paraConsulta(filtros), ...(cursor ? { depoisData: cursor.data, depoisId: cursor.id } : {}) },
                    signal: sinal,
                });
                todas.push(...data.rows);
                setProgresso(todas.length);
                cursor = data.nextCursor;
            } while (cursor && !sinal.aborted);
            if (!sinal.aborted) setNotas(todas);
        } catch (falha: any) {
            if (!axios.isCancel(falha)) setErro(falha?.response?.data?.message || 'Não foi possível preparar o relatório. Tente novamente.');
        } finally {
            if (!sinal.aborted) setCarregando(false);
        }
    }, [filtros]);

    const [recarga, setRecarga] = useState(0);
    useEffect(() => {
        const controle = new AbortController();
        carregar(controle.signal);
        return () => controle.abort();
    }, [carregar, recarga]);

    const relatorio = useMemo(() => buildReport(notas ?? [], tipo), [notas, tipo]);
    const total = useMemo(() => (notas ?? []).reduce((s, n) => s + Number(n.custoTotalCompra || 0), 0), [notas]);
    const fornecedores = useMemo(() => new Set((notas ?? []).map(n => n.fornecedor)).size, [notas]);
    const serie = useMemo(() => purchaseSeries(notas ?? [], filtros), [notas, filtros]);
    const porProduto = ['itens', 'produtos'].includes(tipo);
    const ranking = useMemo(() => {
        const linhas = (tipo === (porProduto ? 'produtos' : 'fornecedores') ? relatorio : buildReport(notas ?? [], porProduto ? 'produtos' : 'fornecedores')).rows;
        return rankWithRest(linhas.map((r: any, i: number) => ({
            key: `${i}`, label: porProduto ? (r.descricao || 'Produto sem descrição') : (r.fornecedor || 'Fornecedor não informado'), value: Number(r.total) || 0,
        })), { limit: 8, restLabel: porProduto ? 'Demais produtos' : 'Demais fornecedores' });
    }, [notas, relatorio, tipo, porProduto]);
    const unidade = serie.granularity === 'mes' ? 'mês' : 'dia';

    return (
        <AuthenticatedLayout>
            <Head title={visao === 'fornecedores' ? 'Fornecedores da Padaria' : 'Relatórios da Padaria'} />
            <Pagina>
                <CabecalhoPadaria titulo={visao === 'fornecedores' ? 'Fornecedores' : 'Relatórios'}
                    descricao="Filtre as notas da Padaria e escolha o que incluir no PDF ou Excel."
                    acoes={<Botao onClick={() => setRecarga(n => n + 1)} disabled={carregando}>Atualizar dados</Botao>} />

                <Cartao>
                    <FiltrosCompras valor={filtros} aoAplicar={setFiltros} carregando={carregando} lojas={lojas} tipos={tipos} />
                    {/* Controle segmentado numa linha só (rola para o lado no celular). */}
                    <div className="mt-4 flex items-center gap-3 overflow-x-auto scrollbar-oculta">
                        <span className="shrink-0 text-xs font-medium" style={{ color: p.MUTED }}>Visualizar como</span>
                        <div className="inline-flex shrink-0 gap-0.5 rounded-lg p-0.5" role="group" aria-label="Visualizar como" style={{ background: p.HOVER_ROW, border: `1px solid ${p.BORDER}` }}>
                            {Object.entries(TITULOS).map(([k, r]) => (
                                <button key={k} type="button" aria-pressed={tipo === k} onClick={() => setTipo(k)}
                                    className="whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition"
                                    style={tipo === k ? { background: p.ACCENT, color: '#fff' } : { color: p.TEXT }}>{r}</button>
                            ))}
                        </div>
                    </div>
                </Cartao>

                {erro ? <Aviso>{erro}</Aviso> : carregando ? (
                    <Vazio>Preparando a consulta…{progresso ? ` ${progresso.toLocaleString('pt-BR')} notas lidas.` : ''}</Vazio>
                ) : (
                    <>
                        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                            <Metrica rotulo="Total das notas" valor={money(total)} />
                            <Metrica rotulo="Notas encontradas" valor={(notas?.length ?? 0).toLocaleString('pt-BR')} />
                            <Metrica rotulo="Valor médio por nota" valor={money(notas?.length ? total / notas.length : 0)} />
                            <Metrica rotulo="Fornecedores encontrados" valor={fornecedores.toLocaleString('pt-BR')} />
                        </div>
                        {can.gerenciarPadaria && !!notas?.length && (
                            <div className="space-y-5">
                                <Cartao titulo={`Total das notas por ${unidade}`} detalhe="Conforme os filtros aplicados">
                                    <Linha p={g} cor={g.ACCENT} dados={serie.points.map((pt: any) => ({ label: seriesLabel(pt.key, serie.granularity), valor: Math.round(pt.total) }))} />
                                </Cartao>
                                <Cartao titulo={porProduto ? 'Produtos com maior gasto' : 'Principais fornecedores'} detalhe="Participação no total">
                                    <BarrasH p={g} cor={g.ACCENT} items={ranking.items.map((it: any) => ({ label: it.label, valor: Math.round(it.value) }))} />
                                </Cartao>
                            </div>
                        )}
                        <PainelRelatorio key={`${tipo}:${JSON.stringify(filtros)}`} title={TITULOS[tipo]} subtitle={descreverFiltros(filtros)} {...relatorio} />
                    </>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
