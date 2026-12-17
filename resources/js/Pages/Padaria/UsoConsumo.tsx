import { useEffect, useMemo, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { BotaoRelatorio } from '@/Components/padaria/PainelRelatorio';
import { Aviso, Botao, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, Pagina, Paginacao, paginar, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import { BarrasH } from '@/Components/estatisticas/Graficos';
import { dataBR, moedaBR, numeroBR } from '@/lib/padaria/formatos';

/**
 * Uso e consumo: os produtos das notas desse tipo, pelo gasto acumulado.
 * Veio do Hiper Compras (Produtos.jsx). A soma é feita no servidor.
 */

interface Produto { descricao: string; gtin: string; quantidadeTotal: number; gastoTotal: number; vezesComprado: number; ultimaCompra: string; fornecedores: string[] }

export default function UsoConsumo() {
    const { p, g } = usePaletas();
    const can = usePermissoes();
    const [produtos, setProdutos] = useState<Produto[]>([]);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');
    const [busca, setBusca] = useState('');
    const [pagina, setPagina] = useState(1);

    useEffect(() => {
        axios.get(route('padaria.uso-consumo.dados'))
            .then(r => setProdutos(r.data))
            .catch(() => setErro('Não foi possível carregar os produtos. Atualize a página para tentar novamente.'))
            .finally(() => setCarregando(false));
    }, []);

    const termo = busca.toLowerCase();
    const filtrados = useMemo(() => produtos.filter(pr => pr.descricao?.toLowerCase().includes(termo) || pr.gtin?.toLowerCase().includes(termo)), [produtos, termo]);
    const pag = paginar(filtrados, pagina, 15);

    return (
        <AuthenticatedLayout>
            <Head title="Uso e consumo" />
            <Pagina>
                <CabecalhoPadaria titulo="Uso e consumo" descricao="Produtos das notas de uso e consumo, ordenados pelo gasto acumulado."
                    acoes={<BotaoRelatorio title="Uso e consumo" subtitle="Produtos consolidados de todo o histórico" rows={filtrados} columns={[
                        { key: 'descricao', label: 'Produto' }, { key: 'gtin', label: 'GTIN' }, { key: 'quantidadeTotal', label: 'Quantidade', type: 'number' },
                        { key: 'gastoTotal', label: 'Gasto (R$)', type: 'money', sum: true }, { key: 'ultimaCompra', label: 'Última compra', type: 'date' },
                    ]} />} />
                <Cartao>
                    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <Campo rotulo="Produto ou GTIN">
                            <input placeholder="Buscar insumo ou GTIN…" value={busca} onChange={e => { setBusca(e.target.value); setPagina(1); }} className={classeEntrada} style={estiloEntrada(p)} />
                        </Campo>
                        <Botao onClick={() => setBusca('')} className="whitespace-nowrap">Limpar filtro</Botao>
                    </div>
                </Cartao>
                {erro && <Aviso>{erro}</Aviso>}
                {can.gerenciarPadaria && !carregando && filtrados.length > 1 && (
                    <Cartao titulo="Maiores gastos" detalhe={busca ? 'Produtos filtrados' : 'Uso e consumo'}>
                        <BarrasH p={g} cor={g.ACCENT} items={filtrados.slice(0, 10).map(pr => ({ label: pr.descricao || 'Produto sem descrição', valor: Math.round(pr.gastoTotal) }))} />
                    </Cartao>
                )}
                <Cartao titulo="Produtos" detalhe={`${filtrados.length} resultados`} semPadding>
                    {carregando ? <Vazio>Carregando produtos…</Vazio> : !filtrados.length ? <Vazio>Nenhum produto de uso e consumo encontrado para este filtro.</Vazio> : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead><tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                    <th className="px-4 py-2">#</th><th className="px-4 py-2">Produto / insumo</th><th className="px-4 py-2 text-right">Quantidade</th><th className="px-4 py-2">Última compra</th><th className="px-4 py-2 text-right">Gasto acumulado</th>
                                </tr></thead>
                                <tbody>
                                    {pag.itens.map((pr, i) => (
                                        <tr key={`${pr.gtin}-${pr.descricao}`} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                            <td className="px-4 py-2 tabular-nums" style={{ color: p.MUTED }}>{(pag.atual - 1) * 15 + i + 1}</td>
                                            <td className="px-4 py-2"><strong className="font-medium">{pr.descricao}</strong><span className="block text-xs" style={{ color: p.MUTED }}>GTIN: {pr.gtin}</span></td>
                                            <td className="px-4 py-2 text-right tabular-nums">{numeroBR(pr.quantidadeTotal)}</td>
                                            <td className="px-4 py-2"><span className="whitespace-nowrap">{pr.ultimaCompra ? dataBR(`${pr.ultimaCompra}T12:00:00`) : '—'}</span><span className="block text-xs" style={{ color: p.MUTED }}>{pr.fornecedores.filter(Boolean).join(' · ')}</span></td>
                                            <td className="px-4 py-2 text-right tabular-nums">{moedaBR(pr.gastoTotal)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Paginacao pagina={pag.atual} totalPaginas={pag.totalPaginas} onPagina={setPagina} />
                </Cartao>
            </Pagina>
        </AuthenticatedLayout>
    );
}
