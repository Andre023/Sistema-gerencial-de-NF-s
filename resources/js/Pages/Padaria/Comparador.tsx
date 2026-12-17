import { FormEvent, useEffect, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { BotaoRelatorio } from '@/Components/padaria/PainelRelatorio';
import { Aviso, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, Metrica, Pagina, Paginacao, paginar, usePaletas, Vazio } from '@/Components/padaria/ui';
import { comparisonColumns } from '@/lib/padaria/reports';
import { moedaBR } from '@/lib/padaria/formatos';

/**
 * Comparador de preços: as últimas compras de um produto entre fornecedores.
 * Veio do Hiper Compras (ComparadorPrecos.jsx).
 */

interface Sugestao { chaveProduto: string; descricao: string; gtin: string; referenciaFornecedor: string; fornecedores: string[]; ocorrencias: number }
interface Compra { dataCompra: string; fornecedor: string; descricao: string; gtin: string; referenciaFornecedor: string; quantidade: number; custoUnitario: number; chaveProduto: string }

const dataBr = (d: string) => d.split('-').reverse().join('/');

export default function Comparador() {
    const { p } = usePaletas();
    const [busca, setBusca] = useState('');
    const [historico, setHistorico] = useState<Compra[]>([]);
    const [carregando, setCarregando] = useState(false);
    const [erro, setErro] = useState('');
    const [pesquisou, setPesquisou] = useState(false);
    const [sugestoes, setSugestoes] = useState<Sugestao[]>([]);
    const [mostrar, setMostrar] = useState(false);
    const [ativa, setAtiva] = useState(-1);
    const [procurando, setProcurando] = useState(false);
    const [escolhido, setEscolhido] = useState<Sugestao | null>(null);
    const [pagina, setPagina] = useState(1);
    const campo = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const termo = busca.trim();
        if (escolhido && termo === escolhido.descricao) return;
        if (termo.length < 2) { setSugestoes([]); setMostrar(false); setAtiva(-1); return; }
        const controle = new AbortController();
        const espera = setTimeout(async () => {
            setProcurando(true);
            try {
                const { data } = await axios.get(route('padaria.compras.sugestoes'), { params: { tipo: 'produto', q: termo }, signal: controle.signal });
                if (!controle.signal.aborted) { setSugestoes(Array.isArray(data) ? data : []); setMostrar(true); setAtiva(-1); }
            } catch { if (!controle.signal.aborted) setSugestoes([]); }
            finally { if (!controle.signal.aborted) setProcurando(false); }
        }, 250);
        return () => { clearTimeout(espera); controle.abort(); };
    }, [busca, escolhido]);

    async function buscarHistorico(e?: FormEvent | null, sugestao: Sugestao | null = escolhido) {
        e?.preventDefault();
        if (busca.trim().length < 2 && !sugestao) return;
        setCarregando(true); setErro(''); setPesquisou(true); setPagina(1);
        try {
            const { data } = await axios.get(route('padaria.comparador.dados'), { params: { q: sugestao?.descricao || busca, chave: sugestao?.chaveProduto } });
            const resultados: Compra[] = Array.isArray(data) ? data : [];
            const distintos = new Set(resultados.map(r => r.chaveProduto).filter(Boolean));
            if (!sugestao && distintos.size > 1) {
                setHistorico([]);
                setErro(`Encontramos ${distintos.size} produtos parecidos. Selecione um item nas sugestões para comparar corretamente.`);
                return;
            }
            setHistorico(resultados);
        } catch (falha: any) {
            setHistorico([]);
            setErro(falha?.response?.data?.message || 'Não foi possível comparar os preços agora.');
        } finally {
            setCarregando(false);
        }
    }

    const escolher = (s: Sugestao) => {
        setBusca(s.descricao); setEscolhido(s); setSugestoes([]); setMostrar(false); setAtiva(-1);
        campo.current?.focus();
        buscarHistorico(null, s);
    };

    const teclado = (e: React.KeyboardEvent) => {
        if (!mostrar || !sugestoes.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); setAtiva(a => Math.min(a + 1, sugestoes.length - 1)); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); setAtiva(a => Math.max(a - 1, 0)); }
        else if (e.key === 'Enter' && ativa >= 0) { e.preventDefault(); escolher(sugestoes[ativa]); }
        else if (e.key === 'Escape') setMostrar(false);
    };

    const validos = historico.filter(h => Number.isFinite(Number(h.custoUnitario)) && Number(h.custoUnitario) > 0);
    const pag = paginar(validos, pagina, 15);
    const precos = validos.map(h => Number(h.custoUnitario));
    const menorHistorico = precos.length ? Math.min(...precos) : 0;
    const ultimas = [...validos].sort((a, b) => b.dataCompra.localeCompare(a.dataCompra))
        .reduce((m, h) => (m.has(h.fornecedor) ? m : m.set(h.fornecedor, h)), new Map<string, Compra>());
    const ofertas = [...ultimas.values()];
    const melhor = ofertas.reduce<Compra | null>((b, a) => (!b || a.custoUnitario < b.custoUnitario ? a : b), null);
    const pior = ofertas.length ? Math.max(...ofertas.map(o => o.custoUnitario)) : 0;
    const medio = precos.length ? precos.reduce((s, v) => s + v, 0) / precos.length : 0;
    const economia = pior > 0 && melhor ? (pior - melhor.custoUnitario) / pior * 100 : 0;

    return (
        <AuthenticatedLayout>
            <Head title="Comparador de preços" />
            <Pagina>
                <CabecalhoPadaria titulo="Comparador de preços" descricao="Compare as últimas compras de um produto entre fornecedores."
                    acoes={<BotaoRelatorio title="Comparação de preços" subtitle={escolhido?.descricao || busca} rows={historico} columns={comparisonColumns} />} />
                <Cartao>
                    <form onSubmit={buscarHistorico} className="relative grid grid-cols-1 items-end gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <Campo rotulo="Produto, referência ou código de barras">
                            <input ref={campo} value={busca} autoComplete="off" placeholder="Digite pelo menos 2 caracteres"
                                onChange={e => { setBusca(e.target.value); setEscolhido(null); setMostrar(true); }}
                                onFocus={() => sugestoes.length > 0 && setMostrar(true)} onKeyDown={teclado}
                                onBlur={() => setTimeout(() => setMostrar(false), 150)}
                                role="combobox" aria-expanded={mostrar && busca.trim().length >= 2} aria-controls="sugestoes-produto"
                                aria-activedescendant={ativa >= 0 ? `sugestao-${ativa}` : undefined}
                                className={classeEntrada} style={estiloEntrada(p)} />
                        </Campo>
                        <button type="submit" disabled={carregando || busca.trim().length < 2} className="whitespace-nowrap rounded-md px-4 py-2 text-sm font-medium text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {carregando ? 'Comparando…' : 'Comparar'}
                        </button>
                        {mostrar && busca.trim().length >= 2 && (
                            <div id="sugestoes-produto" role="listbox" aria-label="Produtos encontrados" className="absolute left-0 right-0 top-full z-20 mt-1 max-h-80 overflow-y-auto rounded-md py-1 shadow-lg" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                                {procurando && <p className="px-3 py-2 text-xs" style={{ color: p.MUTED }}>Procurando produtos…</p>}
                                {!procurando && !sugestoes.length && <p className="px-3 py-2 text-xs" style={{ color: p.MUTED }}>Nenhum produto encontrado. Tente outras palavras, referência ou GTIN.</p>}
                                {sugestoes.map((s, i) => (
                                    <button key={`${s.chaveProduto}-${i}`} id={`sugestao-${i}`} type="button" role="option" aria-selected={ativa === i}
                                        onMouseDown={e => e.preventDefault()} onClick={() => escolher(s)}
                                        className="block w-full px-3 py-2 text-left text-sm" style={{ color: p.TEXT, background: ativa === i ? p.ACCENT + '14' : undefined }}>
                                        <strong className="block font-medium">{s.descricao}</strong>
                                        <span className="text-xs" style={{ color: p.MUTED }}>{s.fornecedores?.length || 1} fornecedor(es) · {s.ocorrencias} compra(s){s.referenciaFornecedor ? ` · Ref. ${s.referenciaFornecedor}` : ''}{s.gtin ? ` · GTIN ${s.gtin}` : ''}</span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </form>
                </Cartao>
                {erro && <Aviso>{erro}</Aviso>}
                {validos.length > 0 && melhor && (
                    <>
                        <div className="rounded-xl p-5" style={{ background: p.GREEN + '12', border: `1px solid ${p.GREEN}40` }}>
                            <p className="text-xs font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>Menor preço entre as últimas compras de cada fornecedor</p>
                            <p className="mt-1 text-lg font-semibold" style={{ color: p.TEXT }}>{melhor.fornecedor} <span style={{ color: p.GREEN }}>{moedaBR(melhor.custoUnitario)}</span></p>
                            <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Compra em {dataBr(melhor.dataCompra)}. Confirme o preço atual com o fornecedor antes de comprar.</p>
                        </div>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <Metrica rotulo="Menor preço no histórico" valor={moedaBR(menorHistorico)} detalhe="Todas as compras encontradas" />
                            <Metrica rotulo="Preço médio no histórico" valor={moedaBR(medio)} detalhe="Média dos preços unitários" />
                            <Metrica rotulo="Diferença entre fornecedores" valor={`${economia.toFixed(1).replace('.', ',')}%`} detalhe="Menor e maior preço da última compra de cada um" />
                        </div>
                        <Cartao titulo="Histórico do produto" detalhe={`${validos.length} compras`} semPadding>
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead><tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}><th className="px-4 py-2">Data</th><th className="px-4 py-2">Fornecedor</th><th className="px-4 py-2">Produto</th><th className="px-4 py-2 text-right">Custo unitário</th></tr></thead>
                                    <tbody>
                                        {pag.itens.map((h, i) => (
                                            <tr key={i} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                <td className="whitespace-nowrap px-4 py-2">{dataBr(h.dataCompra)}</td>
                                                <td className="px-4 py-2">{h.fornecedor}</td>
                                                <td className="px-4 py-2">{h.descricao}<span className="block text-xs" style={{ color: p.MUTED }}>Quantidade comprada: {h.quantidade.toLocaleString('pt-BR')}</span></td>
                                                <td className="px-4 py-2 text-right tabular-nums">{moedaBR(h.custoUnitario)}{h === melhor && <span className="block text-xs" style={{ color: p.GREEN }}>Menor preço recente</span>}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <Paginacao pagina={pag.atual} totalPaginas={pag.totalPaginas} onPagina={setPagina} />
                        </Cartao>
                    </>
                )}
                {!carregando && pesquisou && !validos.length && !erro && <Vazio>Nenhuma compra encontrada para “{busca}”.</Vazio>}
                {!pesquisou && <p className="text-sm" style={{ color: p.MUTED }}>Selecione um produto nas sugestões para comparar somente compras do mesmo item.</p>}
            </Pagina>
        </AuthenticatedLayout>
    );
}
