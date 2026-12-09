import { FormEvent, useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, LinkBotao, Metrica, Pagina, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import { BarrasH, Linha } from '@/Components/estatisticas/Graficos';
import { money } from '@/lib/padaria/reports';
import { fillSeries, overviewRange, percent, seriesLabel, seriesStats } from '@/lib/padaria/charts';

/**
 * Visão geral da Padaria: compras e fornecedores no período escolhido. Veio do
 * Hiper Compras (Init.jsx). Os gráficos aparecem para o admin, como lá.
 */

interface Periodo { mode: 'todos' | 'mes' | 'intervalo'; month: string; inicio: string; fim: string }
interface Grupo { _id: string | number; nome?: string; total: number; count: number }
interface Resumo { total: number; count: number; supplierCount: number; previousTotal: number | null; suppliers: Grupo[]; days: Grupo[]; stores: Grupo[]; types: Grupo[]; seriesGranularity: 'mes' | 'dia' }

const inicial = (): Periodo => {
    const d = new Date();
    return { mode: 'todos', month: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`, inicio: '', fim: '' };
};
const br = (v: string) => v.split('-').reverse().join('/');
const rotulo = (p: Periodo) => p.mode === 'todos' ? 'Todo o histórico' : p.mode === 'mes' ? `Mês de ${br(p.month)}` : `${br(p.inicio)} a ${br(p.fim)}`;
const notas = (n: number) => `${n.toLocaleString('pt-BR')} ${n === 1 ? 'nota' : 'notas'}`;

export default function Inicio() {
    const { p, g } = usePaletas();
    const can = usePermissoes();
    const [rascunho, setRascunho] = useState(inicial);
    const [aplicado, setAplicado] = useState(inicial);
    const [dados, setDados] = useState<Resumo | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');

    const carregar = useCallback(async () => {
        setCarregando(true); setErro('');
        const params = aplicado.mode === 'mes' ? { periodo: 'mes', ano: aplicado.month.slice(0, 4), mes: aplicado.month.slice(5, 7) }
            : aplicado.mode === 'intervalo' ? { periodo: 'intervalo', inicio: aplicado.inicio, fim: aplicado.fim } : { periodo: 'todos' };
        try {
            setDados((await axios.get(route('padaria.resumo'), { params })).data);
        } catch (falha: any) {
            setErro(falha?.response?.data?.message || 'Não foi possível carregar o resumo.');
        } finally {
            setCarregando(false);
        }
    }, [aplicado]);
    useEffect(() => { carregar(); }, [carregar]);

    const aplicar = (e: FormEvent) => {
        e.preventDefault();
        if (rascunho.mode === 'mes' && !/^\d{4}-(0[1-9]|1[0-2])$/.test(rascunho.month)) { setErro('Escolha um mês válido.'); return; }
        if (rascunho.mode === 'intervalo' && (!rascunho.inicio || !rascunho.fim || rascunho.inicio > rascunho.fim)) { setErro('Informe as duas datas em ordem cronológica.'); return; }
        if (JSON.stringify(rascunho) !== JSON.stringify(aplicado)) setAplicado(rascunho); else carregar();
    };

    const porMes = dados?.seriesGranularity === 'mes';
    const faixa = overviewRange(aplicado);
    const chave = (v?: string) => v && (porMes ? v.slice(0, 7) : v);
    const pontos = fillSeries(dados?.days ?? [], porMes ? 'mes' : 'dia', { start: chave(faixa.start), end: chave(faixa.end) });
    const stats = pontos.some((pt: any) => pt.total || pt.count) ? seriesStats(pontos) : null;
    const unidade = porMes ? 'mês' : 'dia';
    const variacao = dados?.previousTotal ? (dados.total - dados.previousTotal) / dados.previousTotal * 100 : null;
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    return (
        <AuthenticatedLayout>
            <Head title="Padaria" />
            <Pagina>
                <CabecalhoPadaria titulo="Visão geral" descricao="Compras e fornecedores da Padaria no período que você escolher."
                    acoes={<>
                        <LinkBotao href={route('padaria.compras.nova')} primario icone={ICONES.upload}>Importar uma nota</LinkBotao>
                        <LinkBotao href={route('padaria.relatorios')} icone={ICONES.arquivo}>Preparar relatório</LinkBotao>
                    </>} />

                <Cartao>
                    <form onSubmit={aplicar} className="flex flex-wrap items-end gap-3" aria-label="Período da visão geral">
                        <Campo rotulo="Mostrar">
                            <select value={rascunho.mode} onChange={e => setRascunho(a => ({ ...a, mode: e.target.value as Periodo['mode'] }))} {...entrada}>
                                <option value="todos">Todo o período</option><option value="mes">Um mês</option><option value="intervalo">Intervalo de datas</option>
                            </select>
                        </Campo>
                        {rascunho.mode === 'mes' && <Campo rotulo="Mês de referência"><input type="month" value={rascunho.month} onChange={e => setRascunho(a => ({ ...a, month: e.target.value }))} {...entrada} /></Campo>}
                        {rascunho.mode === 'intervalo' && <>
                            <Campo rotulo="De"><input type="date" value={rascunho.inicio} onChange={e => setRascunho(a => ({ ...a, inicio: e.target.value }))} {...entrada} /></Campo>
                            <Campo rotulo="Até"><input type="date" value={rascunho.fim} onChange={e => setRascunho(a => ({ ...a, fim: e.target.value }))} {...entrada} /></Campo>
                        </>}
                        <button type="submit" disabled={carregando} className="rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {carregando ? 'Consultando…' : 'Aplicar período'}
                        </button>
                    </form>
                    <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Exibindo: <strong>{rotulo(aplicado)}</strong></p>
                </Cartao>

                {erro && <Aviso>{erro}</Aviso>}
                {!dados ? <Vazio>Carregando resumo…</Vazio> : (
                    <div className={`space-y-5 transition-opacity ${carregando ? 'opacity-60' : ''}`}>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <Metrica rotulo="Compras no período" valor={money(dados.total)}
                                detalhe={aplicado.mode === 'mes' ? (variacao === null ? `Mês anterior: ${money(dados.previousTotal ?? 0)}` : `${variacao >= 0 ? '+' : '−'}${percent(Math.abs(variacao))} vs mês anterior (${money(dados.previousTotal ?? 0)})`) : undefined} />
                            <Metrica rotulo="Notas registradas" valor={dados.count.toLocaleString('pt-BR')} detalhe={dados.count ? `Média de ${money(dados.total / dados.count)} por nota` : undefined} />
                            <Metrica rotulo="Fornecedores" valor={dados.supplierCount.toLocaleString('pt-BR')} />
                        </div>

                        {can.gerenciarPadaria && (
                            <>
                                <Cartao titulo={`Compras por ${unidade}`} detalhe="Todo o movimento no período escolhido">
                                    {stats ? (
                                        <>
                                            <div className="mb-3 grid gap-3 text-sm sm:grid-cols-3" style={{ color: p.MUTED }}>
                                                <span>Maior {unidade}<strong className="block text-base" style={{ color: p.TEXT }}>{money(stats.peak.total)}</strong>{seriesLabel(stats.peak.key, porMes ? 'mes' : 'dia', true)}</span>
                                                <span>Média por {unidade}<strong className="block text-base" style={{ color: p.TEXT }}>{money(stats.average)}</strong>{pontos.length} {porMes ? 'meses' : 'dias'}</span>
                                                <span>{porMes ? 'Meses' : 'Dias'} com compras<strong className="block text-base" style={{ color: p.TEXT }}>{stats.active} de {pontos.length}</strong></span>
                                            </div>
                                            <Linha p={g} cor={g.ACCENT} dados={pontos.map((pt: any) => ({ label: seriesLabel(pt.key, porMes ? 'mes' : 'dia'), valor: Math.round(pt.total) }))} />
                                        </>
                                    ) : <Vazio>Ainda não há compras neste período.</Vazio>}
                                </Cartao>
                                <div className="grid gap-5 lg:grid-cols-2">
                                    <Cartao titulo="Principais fornecedores" detalhe={dados.supplierCount > dados.suppliers.length ? `8 de ${dados.supplierCount}` : undefined}>
                                        <BarrasH p={g} cor={g.ACCENT} items={dados.suppliers.map(s => ({ label: String(s._id || 'Fornecedor não informado'), valor: Math.round(s.total) }))} />
                                    </Cartao>
                                    <div className="space-y-5">
                                        {dados.stores.length > 1 && <Cartao titulo="Compras por loja"><BarrasH p={g} cor={g.GREEN} items={dados.stores.map(s => ({ label: s.nome || 'Loja', valor: Math.round(s.total) }))} /></Cartao>}
                                        {dados.types.length > 1 && <Cartao titulo="Compras por tipo"><BarrasH p={g} cor={g.PURPLE} items={dados.types.map(s => ({ label: String(s._id), valor: Math.round(s.total) }))} /></Cartao>}
                                    </div>
                                </div>
                            </>
                        )}
                        {!can.gerenciarPadaria && dados.suppliers.length > 0 && (
                            <Cartao titulo="Principais fornecedores no período" semPadding>
                                <ul>
                                    {dados.suppliers.map((s, i) => (
                                        <li key={i} className="flex justify-between gap-3 px-4 py-2.5 text-sm" style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined, color: p.TEXT }}>
                                            <span>{s._id}<span className="ml-2 text-xs" style={{ color: p.MUTED }}>{notas(s.count)}</span></span>
                                            <span className="tabular-nums">{money(s.total)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </Cartao>
                        )}
                    </div>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
