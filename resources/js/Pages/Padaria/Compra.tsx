import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, Pagina, usePaletas } from '@/Components/padaria/ui';
import { moedaBR } from '@/lib/padaria/formatos';

/**
 * Nota de compra da Padaria: lançar à mão ou importar a DANFE em PDF, e
 * editar (admin). Veio do Hiper Compras (PurchaseForm.jsx + ImportarNFe.jsx),
 * sem a parte de acordos da campanha de aniversário.
 *
 * A DANFE é lida no navegador (pdf.js + a mesma análise do Hiper Compras); o
 * servidor só confere se o número da NF-e já está cadastrado.
 */

interface Loja { id: number; codigo: number; nome: string; cnpj: string; ativa: boolean }
interface Item { descricao: string; quantidade: string; custoUnitario: string; gtin: string; referenciaFornecedor: string }
interface CompraTela {
    id: number; numeroNFe: string; fornecedor: string; cnpjFornecedor: string; cnpjDestinatario: string;
    dataCompra: string; tipoCompra: string; lojaDestino: number;
    itens: { descricao: string; quantidade: number; custoUnitario: number; gtin: string; referenciaFornecedor: string }[];
}
interface SugestaoFornecedor { fornecedor: string; cnpj: string }
interface SugestaoProduto { descricao: string; gtin: string; custoUnitario: number; referenciaFornecedor: string; fornecedor: string; cnpjFornecedor: string; ocorrencias: number }

const hoje = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const itemVazio = (): Item => ({ descricao: '', quantidade: '1', custoUnitario: '', gtin: '', referenciaFornecedor: '' });
const numeroCampo = (v: string) => Number(String(v ?? '').trim().replace(',', '.'));
const paraTexto = (n: number) => (Number.isFinite(n) ? String(n).replace('.', ',') : '');
const digitos = (v: string) => String(v ?? '').replace(/\D/g, '');

export default function Compra({ compra, lojas, tipos }: { compra: CompraTela | null; lojas: Loja[]; tipos: string[] }) {
    const { p } = usePaletas();
    const editando = !!compra;

    const [dataCompra, setDataCompra] = useState(compra?.dataCompra ?? hoje());
    const [numeroNFe, setNumeroNFe] = useState(compra?.numeroNFe ?? '');
    const [fornecedor, setFornecedor] = useState(compra?.fornecedor ?? '');
    const [cnpjFornecedor, setCnpjFornecedor] = useState(compra?.cnpjFornecedor ?? '');
    const [cnpjDestinatario, setCnpjDestinatario] = useState(compra?.cnpjDestinatario ?? '');
    const [lojaDestino, setLojaDestino] = useState(compra ? String(compra.lojaDestino) : '');
    const [tipoCompra, setTipoCompra] = useState(compra?.tipoCompra ?? 'Para venda');
    const [itens, setItens] = useState<Item[]>(() => compra
        ? compra.itens.map(i => ({ descricao: i.descricao, quantidade: paraTexto(i.quantidade), custoUnitario: paraTexto(i.custoUnitario), gtin: i.gtin, referenciaFornecedor: i.referenciaFornecedor }))
        : [itemVazio()]);
    const [importada, setImportada] = useState(false);
    const [leituraNaoConferida, setLeituraNaoConferida] = useState(false);
    const [lendoPdf, setLendoPdf] = useState(false);
    const [erroPdf, setErroPdf] = useState('');
    const [salvando, setSalvando] = useState(false);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [erroGeral, setErroGeral] = useState('');
    const [sugFornecedor, setSugFornecedor] = useState<SugestaoFornecedor[]>([]);
    const [sugProduto, setSugProduto] = useState<{ indice: number; lista: SugestaoProduto[] }>({ indice: -1, lista: [] });
    const seletorPdf = useRef<HTMLInputElement>(null);
    const pedidos = useRef<Record<string, { timer: number; controle: AbortController }>>({});

    useEffect(() => () => Object.values(pedidos.current).forEach(r => { clearTimeout(r.timer); r.controle.abort(); }), []);

    /** Sugestões com espera curta: cada tecla cancela o pedido anterior. */
    const sugerir = (canal: string, tipo: 'fornecedor' | 'produto', texto: string, aoReceber: (r: any[]) => void) => {
        const anterior = pedidos.current[canal];
        if (anterior) { clearTimeout(anterior.timer); anterior.controle.abort(); }
        if (texto.trim().length < 2) { aoReceber([]); return; }
        const controle = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const { data } = await axios.get(route('padaria.compras.sugestoes'), { params: { tipo, q: texto }, signal: controle.signal });
                if (!controle.signal.aborted) aoReceber(Array.isArray(data) ? data : []);
            } catch { /* sem sugestão, a digitação manual continua */ }
        }, 350);
        pedidos.current[canal] = { timer, controle };
    };

    const lojasAtivas = lojas.filter(l => l.ativa || String(l.id) === lojaDestino);
    const destino = digitos(cnpjDestinatario);
    const lojaEscolhida = lojas.find(l => String(l.id) === lojaDestino);
    const destinoDiferente = importada && destino.length === 14 && lojaEscolhida && digitos(lojaEscolhida.cnpj) !== destino;
    const total = useMemo(() => itens.reduce((s, i) => s + (numeroCampo(i.quantidade) || 0) * (numeroCampo(i.custoUnitario) || 0), 0), [itens]);
    const docFornecedor = digitos(cnpjFornecedor);
    const docInvalido = docFornecedor.length > 0 && ![11, 14].includes(docFornecedor.length);

    const mudarItem = (i: number, campo: keyof Item, valor: string) => {
        setItens(a => a.map((it, j) => (j === i ? { ...it, [campo]: valor } : it)));
        if (campo === 'descricao') sugerir('produto', 'produto', valor, lista => setSugProduto({ indice: i, lista }));
    };

    const escolherProduto = (i: number, s: SugestaoProduto) => {
        setItens(a => a.map((it, j) => (j === i ? { ...it, descricao: s.descricao, gtin: s.gtin || '', custoUnitario: paraTexto(s.custoUnitario), referenciaFornecedor: s.referenciaFornecedor || '' } : it)));
        setSugProduto({ indice: -1, lista: [] });
        if (s.fornecedor && !fornecedor) { setFornecedor(s.fornecedor); setCnpjFornecedor(s.cnpjFornecedor || ''); }
    };

    async function importarPdf(e: React.ChangeEvent<HTMLInputElement>) {
        const arquivo = e.target.files?.[0];
        e.target.value = '';
        if (!arquivo) return;
        setErroPdf(''); setLendoPdf(true);
        try {
            const [{ extractPdfText }, { analisarDanfe }] = await Promise.all([
                import('@/lib/padaria/danfe/extrairTextoPdf'),
                import('@/lib/padaria/danfe/analisarDanfe'),
            ]);
            const texto = await extractPdfText(arquivo);
            const resultado = analisarDanfe(texto) as { erro?: string; dados?: any };
            if (resultado.erro) { setErroPdf(resultado.erro); return; }
            const d = resultado.dados;
            if (d.numeroNFe) {
                const { data } = await axios.get(route('padaria.compras.existe'), { params: { numero: d.numeroNFe } });
                if (data.existe) { setErroPdf(`A NF-e número ${d.numeroNFe} já está cadastrada. Nenhum dado foi importado novamente.`); return; }
            }
            setDataCompra(d.dataNota || hoje());
            setNumeroNFe(d.numeroNFe || '');
            setFornecedor(d.fornecedor || '');
            setCnpjFornecedor(d.cnpjFornecedor || '');
            setCnpjDestinatario(d.cnpjDestinatario || '');
            setItens((d.itens || []).map((i: any) => ({ descricao: i.descricao, quantidade: paraTexto(i.quantidade), custoUnitario: paraTexto(i.custoUnitario), gtin: i.gtin || '', referenciaFornecedor: i.referenciaFornecedor || '' })));
            setLeituraNaoConferida(d.diagnostico?.totalConferido === false);
            setImportada(true);
            // A loja vem do CNPJ do destinatário, quando só uma loja ativa tem esse CNPJ.
            const cnpjDest = digitos(d.cnpjDestinatario || '');
            const iguais = lojas.filter(l => l.ativa && digitos(l.cnpj) === cnpjDest);
            if (cnpjDest.length === 14 && iguais.length === 1) setLojaDestino(String(iguais[0].id));
            document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: { sucesso: `DANFE lida: ${d.itens?.length ?? 0} produto(s). Confira e salve.` } }));
        } catch (falha: any) {
            setErroPdf(falha?.message || 'Não foi possível ler este PDF.');
        } finally {
            setLendoPdf(false);
        }
    }

    async function salvar(e: FormEvent) {
        e.preventDefault();
        setErros({}); setErroGeral('');
        if (fornecedor.trim().length < 2) { setErros({ fornecedor: 'Informe o fornecedor.' }); return; }
        if (docInvalido) { setErros({ cnpjFornecedor: 'Informe um CNPJ (14 dígitos) ou CPF (11 dígitos).' }); return; }

        const corpo = {
            numeroNFe: digitos(numeroNFe), dataCompra, fornecedor: fornecedor.trim(), cnpjFornecedor, cnpjDestinatario,
            lojaDestino: Number(lojaDestino) || null, tipoCompra,
            itens: itens.map(i => ({ descricao: i.descricao.trim(), quantidade: numeroCampo(i.quantidade), custoUnitario: numeroCampo(i.custoUnitario), gtin: i.gtin.trim(), referenciaFornecedor: i.referenciaFornecedor.trim() })),
        };

        setSalvando(true);
        try {
            if (editando) {
                await axios.put(route('padaria.compras.update', compra!.id), corpo);
                router.visit(route('padaria.compras.historico'));
            } else {
                await axios.post(route('padaria.compras.store'), corpo);
                document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: { sucesso: `Nota ${corpo.numeroNFe} salva (${moedaBR(total)}).` } }));
                setNumeroNFe(''); setFornecedor(''); setCnpjFornecedor(''); setCnpjDestinatario('');
                setItens([itemVazio()]); setImportada(false); setLeituraNaoConferida(false); setDataCompra(hoje());
                window.scrollTo({ top: 0 });
            }
        } catch (falha: any) {
            const resposta = falha?.response;
            if (resposta?.status === 422 && resposta.data?.errors) {
                const e2: Record<string, string> = {};
                for (const [k, v] of Object.entries(resposta.data.errors)) e2[k] = (v as string[])[0];
                setErros(e2);
                setErroGeral('Confira os campos destacados.');
            } else {
                setErroGeral(resposta?.data?.message || 'Falha ao salvar a compra. Verifique os dados informados.');
            }
        } finally {
            setSalvando(false);
        }
    }

    const entrada = (erro?: string) => ({ className: classeEntrada, style: estiloEntrada(p, !!erro) });

    return (
        <AuthenticatedLayout>
            <Head title={editando ? 'Editar nota da Padaria' : 'Nova nota da Padaria'} />
            <Pagina>
                <CabecalhoPadaria titulo={editando ? `Editar NF-e ${compra!.numeroNFe}` : 'Nova nota'}
                    descricao={editando ? 'Corrija os dados da nota. O total é recalculado pelos itens.' : 'Importe a DANFE em PDF ou registre a nota à mão.'} />

                {!editando && (
                    <Cartao>
                        <div className="flex flex-wrap items-center gap-4">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-semibold" style={{ color: p.TEXT }}>Importar DANFE (PDF)</p>
                                <p className="text-xs" style={{ color: p.MUTED }}>O PDF é lido aqui no computador; fornecedor, número, data e itens já entram no formulário para você conferir.</p>
                            </div>
                            <Botao primario icone={ICONES.upload} disabled={lendoPdf} onClick={() => seletorPdf.current?.click()}>
                                {lendoPdf ? 'Lendo a nota…' : 'Escolher PDF'}
                            </Botao>
                            <input ref={seletorPdf} type="file" accept="application/pdf,.pdf" className="sr-only" tabIndex={-1} aria-label="Escolher a DANFE em PDF" onChange={importarPdf} />
                        </div>
                        {erroPdf && <div className="mt-3"><Aviso>{erroPdf}</Aviso></div>}
                    </Cartao>
                )}

                {leituraNaoConferida && <Aviso tom="atencao">A soma dos produtos lidos não bate com o valor total dos produtos impresso na nota. Confira os itens antes de salvar.</Aviso>}
                {destinoDiferente && <Aviso tom="atencao">O CNPJ do destinatário da nota ({cnpjDestinatario}) não é o da loja escolhida ({lojaEscolhida?.nome}). Confira a loja.</Aviso>}
                {erroGeral && <Aviso>{erroGeral}</Aviso>}

                <form onSubmit={salvar} className="space-y-5">
                    <Cartao titulo="Dados da nota">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <Campo rotulo="Data da compra" erro={erros.dataCompra}><input type="date" required value={dataCompra} onChange={e => setDataCompra(e.target.value)} {...entrada(erros.dataCompra)} /></Campo>
                            <Campo rotulo="Número da NF-e" erro={erros.numeroNFe}><input required inputMode="numeric" maxLength={11} value={numeroNFe} onChange={e => setNumeroNFe(e.target.value)} {...entrada(erros.numeroNFe)} /></Campo>
                            <Campo rotulo="Loja de destino" erro={erros.lojaDestino}>
                                <select required value={lojaDestino} onChange={e => setLojaDestino(e.target.value)} {...entrada(erros.lojaDestino)}>
                                    <option value="">Selecione…</option>
                                    {lojasAtivas.map(l => <option key={l.id} value={l.id}>{l.nome}</option>)}
                                </select>
                            </Campo>
                            <Campo rotulo="Tipo de compra" erro={erros.tipoCompra}>
                                <select value={tipoCompra} onChange={e => setTipoCompra(e.target.value)} {...entrada(erros.tipoCompra)}>
                                    {tipos.map(t => <option key={t}>{t}</option>)}
                                </select>
                            </Campo>
                            <div className="relative sm:col-span-2">
                                <Campo rotulo="Fornecedor" erro={erros.fornecedor}>
                                    <input required value={fornecedor} autoComplete="off"
                                        onChange={e => { setFornecedor(e.target.value); sugerir('fornecedor', 'fornecedor', e.target.value, setSugFornecedor); }}
                                        onBlur={() => setTimeout(() => setSugFornecedor([]), 150)} {...entrada(erros.fornecedor)} />
                                </Campo>
                                {sugFornecedor.length > 0 && (
                                    <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-md py-1 shadow-lg" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }} role="listbox">
                                        {sugFornecedor.map((s, i) => (
                                            <li key={i}>
                                                <button type="button" onMouseDown={ev => ev.preventDefault()}
                                                    onClick={() => { setFornecedor(s.fornecedor); setCnpjFornecedor(s.cnpj || ''); setSugFornecedor([]); }}
                                                    className="block w-full px-3 py-2 text-left text-sm hover:opacity-80" style={{ color: p.TEXT }}>
                                                    {s.fornecedor}{s.cnpj && <span className="ml-2 text-xs" style={{ color: p.MUTED }}>{s.cnpj}</span>}
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                            <Campo rotulo="CNPJ/CPF do fornecedor" erro={erros.cnpjFornecedor}>
                                <input inputMode="numeric" value={cnpjFornecedor} onChange={e => { setCnpjFornecedor(e.target.value); sugerir('fornecedor', 'fornecedor', e.target.value, setSugFornecedor); }} {...entrada(erros.cnpjFornecedor)} />
                            </Campo>
                            <Campo rotulo="CNPJ do destinatário" dica="Vem da DANFE; escolhe a loja sozinho.">
                                <input inputMode="numeric" value={cnpjDestinatario} onChange={e => setCnpjDestinatario(e.target.value)} {...entrada()} />
                            </Campo>
                        </div>
                    </Cartao>

                    <Cartao titulo="Itens da nota" detalhe={`${itens.length} item(ns) · total ${moedaBR(total)}`} semPadding>
                        {erros.itens && <div className="px-4 pt-3"><Aviso>{erros.itens}</Aviso></div>}
                        <div className="divide-y" style={{ borderColor: p.BORDER }}>
                            {itens.map((it, i) => (
                                <div key={i} className="grid gap-3 px-4 py-4 sm:grid-cols-12" style={{ borderColor: p.BORDER }}>
                                    <div className="relative sm:col-span-12 lg:col-span-5">
                                        <Campo rotulo={`Produto ${i + 1}`} erro={erros[`itens.${i}.descricao`]}>
                                            <input required value={it.descricao} autoComplete="off" onChange={e => mudarItem(i, 'descricao', e.target.value)}
                                                onBlur={() => setTimeout(() => setSugProduto(s => (s.indice === i ? { indice: -1, lista: [] } : s)), 150)}
                                                {...entrada(erros[`itens.${i}.descricao`])} />
                                        </Campo>
                                        {sugProduto.indice === i && sugProduto.lista.length > 0 && (
                                            <ul className="absolute z-20 mt-1 max-h-72 w-full overflow-y-auto rounded-md py-1 shadow-lg" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }} role="listbox">
                                                {sugProduto.lista.map((s, j) => (
                                                    <li key={j}>
                                                        <button type="button" onMouseDown={ev => ev.preventDefault()} onClick={() => escolherProduto(i, s)}
                                                            className="block w-full px-3 py-2 text-left text-sm hover:opacity-80" style={{ color: p.TEXT }}>
                                                            <strong className="block font-medium">{s.descricao}</strong>
                                                            <span className="text-xs" style={{ color: p.MUTED }}>{moedaBR(s.custoUnitario)} · {s.fornecedor}{s.gtin ? ` · GTIN ${s.gtin}` : ''} · {s.ocorrencias} compra(s)</span>
                                                        </button>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                    <Campo rotulo="GTIN" className="sm:col-span-4 lg:col-span-2"><input inputMode="numeric" value={it.gtin} onChange={e => mudarItem(i, 'gtin', e.target.value)} {...entrada()} /></Campo>
                                    <Campo rotulo="Referência" className="sm:col-span-4 lg:col-span-2"><input value={it.referenciaFornecedor} onChange={e => mudarItem(i, 'referenciaFornecedor', e.target.value)} {...entrada()} /></Campo>
                                    <Campo rotulo="Quantidade" className="sm:col-span-2 lg:col-span-1" erro={erros[`itens.${i}.quantidade`]}>
                                        <input required inputMode="decimal" value={it.quantidade} onChange={e => mudarItem(i, 'quantidade', e.target.value)} {...entrada(erros[`itens.${i}.quantidade`])} />
                                    </Campo>
                                    <Campo rotulo="Custo unitário" className="sm:col-span-2 lg:col-span-1" erro={erros[`itens.${i}.custoUnitario`]}>
                                        <input required inputMode="decimal" value={it.custoUnitario} onChange={e => mudarItem(i, 'custoUnitario', e.target.value)} {...entrada(erros[`itens.${i}.custoUnitario`])} />
                                    </Campo>
                                    <div className="flex items-end justify-between gap-2 sm:col-span-12 lg:col-span-1 lg:flex-col lg:items-end">
                                        <span className="text-sm tabular-nums" style={{ color: p.TEXT }}>{moedaBR((numeroCampo(it.quantidade) || 0) * (numeroCampo(it.custoUnitario) || 0))}</span>
                                        <button type="button" disabled={itens.length === 1} onClick={() => setItens(a => a.filter((_, j) => j !== i))}
                                            aria-label={`Remover produto ${i + 1}`} className="rounded p-1.5 disabled:opacity-30" style={{ color: p.RED }}>
                                            <svg className="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.75} d={ICONES.lixeira} /></svg>
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                            <Botao icone={ICONES.mais} onClick={() => setItens(a => [...a, itemVazio()])}>Adicionar item</Botao>
                            <span className="text-base font-semibold tabular-nums" style={{ color: p.TEXT }}>Total: {moedaBR(total)}</span>
                        </div>
                    </Cartao>

                    <div className="flex flex-wrap gap-2">
                        <button type="submit" disabled={salvando} className="rounded-md px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {salvando ? 'Salvando…' : editando ? 'Salvar alterações' : 'Salvar nota'}
                        </button>
                        {editando && <Botao onClick={() => router.visit(route('padaria.compras.historico'))}>Cancelar</Botao>}
                    </div>
                </form>
            </Pagina>
        </AuthenticatedLayout>
    );
}
