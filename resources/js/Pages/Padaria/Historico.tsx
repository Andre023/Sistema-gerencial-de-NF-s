import { Fragment, useCallback, useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import FiltrosCompras, { Filtros, LojaOpcao, paraConsulta } from '@/Components/padaria/FiltrosCompras';
import { Aviso, CabecalhoPadaria, Cartao, ICONES, LinkBotao, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import Icone from '@/Components/painel/Icone';
import { formatCell, money } from '@/lib/padaria/reports';

/**
 * Histórico de compras da Padaria (admin): as notas, com os itens de cada uma,
 * editar e excluir. Veio do Hiper Compras (Purchases.jsx).
 */

interface Linha { id: number; numeroNFe: string; fornecedor: string; dataCompra: string; tipoCompra: string; lojaNome: string | null; custoTotalCompra: number; quantidadeItens: number }
interface Item { descricao: string; gtin: string; referenciaFornecedor: string; quantidade: number; custoUnitario: number }

const POR_PAGINA = 25;

function Itens({ id }: { id: number }) {
    const { p } = usePaletas();
    const [itens, setItens] = useState<Item[] | null>(null);
    const [erro, setErro] = useState('');
    useEffect(() => {
        axios.get(route('padaria.compras.show', id)).then(r => setItens(r.data.itens)).catch(() => setErro('Não foi possível carregar os itens.'));
    }, [id]);
    if (erro) return <Aviso>{erro}</Aviso>;
    if (!itens) return <p className="text-sm" role="status" style={{ color: p.MUTED }}>Carregando itens…</p>;
    return (
        <table className="w-full text-sm">
            <thead><tr className="text-left text-xs" style={{ color: p.MUTED }}><th className="py-1">Produto</th><th className="py-1">GTIN / Referência</th><th className="py-1 text-right">Quantidade</th><th className="py-1 text-right">Custo unitário</th><th className="py-1 text-right">Subtotal</th></tr></thead>
            <tbody>
                {itens.map((i, k) => (
                    <tr key={k} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                        <td className="py-1.5">{i.descricao}</td>
                        <td className="py-1.5">{i.gtin || i.referenciaFornecedor || '—'}</td>
                        <td className="py-1.5 text-right tabular-nums">{Number(i.quantidade).toLocaleString('pt-BR')}</td>
                        <td className="py-1.5 text-right tabular-nums">{money(i.custoUnitario)}</td>
                        <td className="py-1.5 text-right tabular-nums">{money(i.quantidade * i.custoUnitario)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

export default function Historico({ lojas, tipos }: { lojas: LojaOpcao[]; tipos: string[] }) {
    const { p } = usePaletas();
    const [filtros, setFiltros] = useState<Filtros>({});
    const [pagina, setPagina] = useState(1);
    const [dados, setDados] = useState<{ rows: Linha[]; total: number; amount: number } | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');
    const [aberta, setAberta] = useState<number | null>(null);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            const { data } = await axios.get(route('padaria.compras.lista'), { params: { ...paraConsulta(filtros), page: pagina, limit: POR_PAGINA } });
            setDados(data); setErro('');
        } catch (falha: any) {
            setErro(falha?.response?.data?.message || 'Não foi possível consultar as compras. Tente novamente.');
        } finally {
            setCarregando(false);
        }
    }, [filtros, pagina]);

    useEffect(() => { carregar(); }, [carregar]);

    async function excluir(l: Linha) {
        if (!window.confirm(`Excluir a NF-e ${l.numeroNFe || 'sem número'}, de ${l.fornecedor}? Esta ação não pode ser desfeita.`)) return;
        try {
            await axios.delete(route('padaria.compras.destroy', l.id));
            setAberta(null);
            if (dados?.rows.length === 1 && pagina > 1) setPagina(pagina - 1); else carregar();
        } catch {
            setErro('Não foi possível confirmar a exclusão. Atualize a consulta antes de tentar novamente.');
        }
    }

    const totalPaginas = Math.max(1, Math.ceil((dados?.total ?? 0) / POR_PAGINA));

    return (
        <AuthenticatedLayout>
            <Head title="Histórico de compras" />
            <Pagina>
                <CabecalhoPadaria titulo="Histórico de compras" descricao="Consulte as notas da Padaria e confira os itens de cada compra."
                    acoes={<>
                        <LinkBotao href={route('padaria.relatorios', paraConsulta(filtros))} icone={ICONES.arquivo}>Preparar relatório</LinkBotao>
                        <LinkBotao href={route('padaria.compras.nova')} primario icone={ICONES.mais}>Nova nota</LinkBotao>
                    </>} />
                {erro && <Aviso>{erro}</Aviso>}
                <Cartao>
                    <FiltrosCompras valor={filtros} carregando={carregando} lojas={lojas} tipos={tipos}
                        aoAplicar={f => { setFiltros(f); setPagina(1); setAberta(null); }} />
                </Cartao>
                <Cartao titulo={carregando ? 'Consultando…' : `${dados?.total ?? 0} notas encontradas`} detalhe={`Total filtrado: ${money(dados?.amount ?? 0)}`} semPadding>
                    {!dados?.rows.length ? <Vazio>{carregando ? 'Carregando compras…' : 'Nenhuma nota encontrada. Confira os filtros ou adicione uma nova nota.'}</Vazio> : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                        <th className="px-4 py-2 font-medium">NF-e / Data</th><th className="px-4 py-2 font-medium">Fornecedor</th>
                                        <th className="px-4 py-2 font-medium">Loja / Tipo</th><th className="px-4 py-2 text-right font-medium">Itens</th>
                                        <th className="px-4 py-2 text-right font-medium">Total</th><th className="px-4 py-2 text-right font-medium">Ações</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {dados.rows.map(l => (
                                        <Fragment key={l.id}>
                                            <tr style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                <td className="px-4 py-2.5">
                                                    <button type="button" onClick={() => setAberta(aberta === l.id ? null : l.id)} aria-expanded={aberta === l.id} className="flex items-center gap-1 font-semibold">
                                                        <span className={`transition-transform ${aberta === l.id ? 'rotate-180' : ''}`}><Icone path={ICONES.seta} className="h-3.5 w-3.5" /></span>
                                                        {l.numeroNFe || 'Sem número'}
                                                    </button>
                                                    <span className="text-xs" style={{ color: p.MUTED }}>{formatCell(l.dataCompra, { type: 'date' })}</span>
                                                </td>
                                                <td className="px-4 py-2.5">{l.fornecedor}</td>
                                                <td className="px-4 py-2.5">{l.lojaNome || '—'}<span className="block text-xs" style={{ color: p.MUTED }}>{l.tipoCompra}</span></td>
                                                <td className="px-4 py-2.5 text-right tabular-nums">{l.quantidadeItens}</td>
                                                <td className="px-4 py-2.5 text-right tabular-nums">{money(l.custoTotalCompra)}</td>
                                                <td className="px-4 py-2.5">
                                                    <div className="flex justify-end gap-1">
                                                        <button type="button" onClick={() => router.visit(route('padaria.compras.editar', l.id))} aria-label={`Editar NF-e ${l.numeroNFe}`} className="rounded p-1.5" style={{ color: p.ACCENT }}><Icone path={ICONES.lapis} className="h-4 w-4" /></button>
                                                        <button type="button" onClick={() => excluir(l)} aria-label={`Excluir NF-e ${l.numeroNFe}`} className="rounded p-1.5" style={{ color: p.RED }}><Icone path={ICONES.lixeira} className="h-4 w-4" /></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            {aberta === l.id && <tr><td colSpan={6} className="px-4 pb-4" style={{ background: p.BG }}><Itens id={l.id} /></td></tr>}
                                        </Fragment>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Paginacao pagina={pagina} totalPaginas={totalPaginas} onPagina={n => { setPagina(n); setAberta(null); }} texto={`${POR_PAGINA} notas por página`} />
                </Cartao>
            </Pagina>
        </AuthenticatedLayout>
    );
}
