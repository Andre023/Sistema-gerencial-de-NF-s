import { FormEvent, Fragment, useCallback, useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CabecalhoCampanha } from '@/Components/campanha/CabecalhoCampanha';
import { Aviso, Botao, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, LinkBotao, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import Icone from '@/Components/painel/Icone';
import { avisarMudanca, dataBR, dinheiro } from '@/lib/campanha/acordos';

/**
 * Histórico das notas da campanha (admin): consultar, ver os itens, editar,
 * excluir e corrigir o acordo de cada nota. Veio do Hiper Compras (aba
 * Histórico da área Aniversário).
 */

interface Linha { id: number; numeroNFe: string; fornecedor: string; dataCompra: string; lojaNome: string | null; valorAbatido: number; valorProdutos: number; valorTotalNota: number | null; quantidadeItens: number; acordoId: number | null; acordoFornecedor: string | null }
interface Item { descricao: string; gtin: string; referenciaFornecedor: string; quantidade: number; custoUnitario: number }
const POR_PAGINA = 25;

function Itens({ id }: { id: number }) {
    const { p } = usePaletas();
    const [itens, setItens] = useState<Item[] | null>(null);
    useEffect(() => { axios.get(route('campanha.notas.show', id)).then(r => setItens(r.data.itens)).catch(() => setItens([])); }, [id]);
    if (!itens) return <p className="text-sm" style={{ color: p.MUTED }}>Carregando itens…</p>;
    return (
        <table className="w-full text-sm">
            <thead><tr className="text-left text-xs" style={{ color: p.MUTED }}><th className="py-1">Produto</th><th className="py-1">GTIN / Referência</th><th className="py-1 text-right">Quantidade</th><th className="py-1 text-right">Custo unitário</th></tr></thead>
            <tbody>
                {itens.map((i, k) => (
                    <tr key={k} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                        <td className="py-1.5">{i.descricao}</td><td className="py-1.5">{i.gtin || i.referenciaFornecedor || '—'}</td>
                        <td className="py-1.5 text-right tabular-nums">{Number(i.quantidade).toLocaleString('pt-BR')}</td><td className="py-1.5 text-right tabular-nums">{dinheiro(i.custoUnitario)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

export default function Historico() {
    const { p } = usePaletas();
    const [rascunho, setRascunho] = useState({ q: '', inicio: '', fim: '' });
    const [filtros, setFiltros] = useState(rascunho);
    const [pagina, setPagina] = useState(1);
    const [dados, setDados] = useState<{ rows: Linha[]; total: number; amount: number } | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState('');
    const [aberta, setAberta] = useState<number | null>(null);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            const params = Object.fromEntries(Object.entries({ ...filtros, page: pagina, limit: POR_PAGINA }).filter(([, v]) => v !== ''));
            setDados((await axios.get(route('campanha.notas.lista'), { params })).data); setErro('');
        } catch { setErro('Não foi possível consultar as notas.'); } finally { setCarregando(false); }
    }, [filtros, pagina]);
    useEffect(() => { carregar(); }, [carregar]);

    async function excluir(l: Linha) {
        if (!window.confirm(`Excluir a NF-e ${l.numeroNFe}, de ${l.fornecedor}? O valor dela deixa de abater o acordo.`)) return;
        try {
            await axios.delete(route('campanha.notas.destroy', l.id));
            avisarMudanca();
            if (dados?.rows.length === 1 && pagina > 1) setPagina(pagina - 1); else carregar();
        } catch { setErro('Não foi possível excluir a nota.'); }
    }

    const aplicar = (e: FormEvent) => { e.preventDefault(); setFiltros(rascunho); setPagina(1); setAberta(null); };
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };
    const totalPaginas = Math.max(1, Math.ceil((dados?.total ?? 0) / POR_PAGINA));

    return (
        <AuthenticatedLayout>
            <Head title="Histórico das notas da campanha" />
            <Pagina>
                <CabecalhoCampanha titulo="Histórico das notas" descricao="As notas da campanha e o acordo que cada uma abate."
                    acoes={<LinkBotao href={route('campanha.notas.nova')} primario icone={ICONES.mais}>Nova nota</LinkBotao>} />
                {erro && <Aviso>{erro}</Aviso>}
                <Cartao>
                    <form onSubmit={aplicar} className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_repeat(2,minmax(9.5rem,11rem))_auto]">
                        <Campo rotulo="Pesquisar" className="sm:col-span-2 lg:col-span-1"><input value={rascunho.q} placeholder="NF-e, fornecedor, CNPJ ou produto" onChange={e => setRascunho(r => ({ ...r, q: e.target.value }))} {...entrada} /></Campo>
                        <Campo rotulo="De"><input type="date" value={rascunho.inicio} onChange={e => setRascunho(r => ({ ...r, inicio: e.target.value }))} {...entrada} /></Campo>
                        <Campo rotulo="Até"><input type="date" value={rascunho.fim} onChange={e => setRascunho(r => ({ ...r, fim: e.target.value }))} {...entrada} /></Campo>
                        <div className="grid grid-cols-2 gap-2 sm:col-span-2 sm:flex sm:justify-end lg:col-span-1">
                            <Botao onClick={() => { const v = { q: '', inicio: '', fim: '' }; setRascunho(v); setFiltros(v); setPagina(1); }} className="whitespace-nowrap">Limpar</Botao>
                            <button type="submit" className="whitespace-nowrap rounded-md px-3 py-2 text-sm font-medium text-white transition hover:opacity-90" style={{ background: p.ACCENT }}>Aplicar filtros</button>
                        </div>
                    </form>
                </Cartao>
                <Cartao titulo={carregando ? 'Consultando…' : `${dados?.total ?? 0} notas encontradas`} detalhe={`Valor que abate acordos: ${dinheiro(dados?.amount ?? 0)}`} semPadding>
                    {!dados?.rows.length ? <Vazio>{carregando ? 'Carregando notas…' : 'Nenhuma nota da campanha encontrada.'}</Vazio> : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead><tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                    <th className="px-4 py-2">NF-e / Data</th><th className="px-4 py-2">Fornecedor</th><th className="px-4 py-2">Acordo</th>
                                    <th className="px-4 py-2 text-right">Itens</th><th className="px-4 py-2 text-right">Abate</th><th className="px-4 py-2 text-right">Ações</th>
                                </tr></thead>
                                <tbody>
                                    {dados.rows.map(l => (
                                        <Fragment key={l.id}>
                                            <tr style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                <td className="px-4 py-2.5">
                                                    <button type="button" onClick={() => setAberta(aberta === l.id ? null : l.id)} aria-expanded={aberta === l.id} className="flex items-center gap-1 font-semibold">
                                                        <span className={`transition-transform ${aberta === l.id ? 'rotate-180' : ''}`}><Icone path={ICONES.seta} className="h-3.5 w-3.5" /></span>{l.numeroNFe}
                                                    </button>
                                                    <span className="text-xs" style={{ color: p.MUTED }}>{dataBR(l.dataCompra)}{l.lojaNome ? ` · ${l.lojaNome}` : ''}</span>
                                                </td>
                                                <td className="px-4 py-2.5">{l.fornecedor}</td>
                                                <td className="px-4 py-2.5">
                                                    {l.acordoId ? <span>#{l.acordoId}<span className="block text-xs" style={{ color: p.MUTED }}>{l.acordoFornecedor}</span></span>
                                                        : <Link href={route('campanha.notas.vincular.tela', l.id)} className="text-xs font-medium underline" style={{ color: p.AMBER }}>Sem acordo · vincular</Link>}
                                                </td>
                                                <td className="px-4 py-2.5 text-right tabular-nums">{l.quantidadeItens}</td>
                                                <td className="px-4 py-2.5 text-right tabular-nums">{dinheiro(l.valorAbatido)}
                                                    {l.valorTotalNota ? <span className="block text-xs" style={{ color: p.MUTED }}>Produtos {dinheiro(l.valorProdutos)}</span> : null}
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <div className="flex justify-end gap-1">
                                                        {l.acordoId && <Link href={route('campanha.notas.vincular.tela', l.id)} className="rounded px-1.5 py-1 text-xs" style={{ color: p.ACCENT }}>Trocar acordo</Link>}
                                                        <button type="button" onClick={() => router.visit(route('campanha.notas.editar', l.id))} aria-label={`Editar NF-e ${l.numeroNFe}`} className="rounded p-1.5" style={{ color: p.ACCENT }}><Icone path={ICONES.lapis} className="h-4 w-4" /></button>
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
