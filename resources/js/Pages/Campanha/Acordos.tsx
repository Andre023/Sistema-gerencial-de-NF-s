import { FormEvent, useCallback, useDeferredValue, useEffect, useMemo, useRef, useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CabecalhoCampanha } from '@/Components/campanha/CabecalhoCampanha';
import CampoFornecedor from '@/Components/campanha/CampoFornecedor';
import { CampoDeParcelas, ParcelaEditada, ResumoDoPlano } from '@/Components/campanha/PlanoDePagamento';
import { DialogoDeLote, DialogoDePagamento } from '@/Components/campanha/DialogosDePagamento';
import { Aviso, Botao, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, Pagina, Paginacao, paginar, usePaletas, Vazio } from '@/Components/padaria/ui';
import {
    Acordo, acordoCombina, alocacao, avisarMudanca, centavosExatos, Comprador, dataBR, dinheiro, lerDinheiro, mensagemDeErro, naoExclui, pagavel, Parcela, paraCampo, refAcordo,
} from '@/lib/campanha/acordos';

/**
 * Acordos da campanha (valores a receber). Veio do Hiper Compras
 * (SupplierReceivables.jsx): cadastrar e ajustar o acordo com o plano de
 * pagamento, ver quanto foi pago (em notas e fora delas) e quanto falta,
 * marcar parcelas e registrar pagamentos — de um acordo ou de vários.
 */

/** Cifrão num círculo: "Registrar pagamento". */
const ICONE_PAGAMENTO = 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z';

const vazio = () => ({ fornecedor: '', cnpjFornecedor: '', fornecedorId: null as number | null, faturamento: null as number | null,
    compradorId: '', valorInicial: '', vencimentoNota: '', observacoes: '', parcelar: false, parcelas: [] as ParcelaEditada[] });

export default function Acordos({ compradores, percentualSugerido }: { compradores: Comprador[]; percentualSugerido: number }) {
    const { p } = usePaletas();
    const { auth } = usePage().props as unknown as { auth: { user: { id: number; name: string; role: string } } };
    const meuId = auth.user.id;
    const souAdmin = auth.user.role === 'admin';
    const [acordos, setAcordos] = useState<Acordo[]>([]);
    const [carregando, setCarregando] = useState(true);
    const [erroLista, setErroLista] = useState('');
    const [form, setForm] = useState(vazio);
    const [editando, setEditando] = useState<number | null>(null);
    const [salvando, setSalvando] = useState(false);
    const [erro, setErro] = useState('');
    const [mensagem, setMensagem] = useState(() => new URLSearchParams(window.location.search).get('vinculada') ? 'Nota vinculada ao acordo. O saldo foi atualizado.' : '');
    const [busca, setBusca] = useState('');
    const buscaAdiada = useDeferredValue(busca);
    const [comprador, setComprador] = useState('todos');
    const [pagina, setPagina] = useState(1);
    const [selecionados, setSelecionados] = useState<number[]>([]);
    const [pagando, setPagando] = useState<{ acordo: Acordo; inicial?: { forma?: string; parcelaId?: string } } | null>(null);
    const [lote, setLote] = useState<Acordo[] | null>(null);
    const [recebendo, setRecebendo] = useState<number | null>(null);
    const [excluindo, setExcluindo] = useState<number | null>(null);
    const topo = useRef<HTMLDivElement>(null);
    const valorRef = useRef<HTMLInputElement>(null);

    const carregar = useCallback(async () => {
        try {
            const { data } = await axios.get(route('campanha.acordos.lista'));
            setAcordos(data); setErroLista('');
        } catch {
            setErroLista('Não foi possível carregar os acordos.');
        } finally { setCarregando(false); }
    }, []);
    useEffect(() => { carregar(); }, [carregar]);
    // Acordo quitado, inativado ou excluído sai da seleção.
    useEffect(() => { setSelecionados(s => s.filter(id => acordos.some(a => a.id === id && pagavel(a)))); }, [acordos]);

    const mudou = (texto: string) => { setPagando(null); setLote(null); setMensagem(texto); setErro(''); carregar(); avisarMudanca(); };
    const limpar = () => { setEditando(null); setForm(vazio()); setErro(''); };

    const ajustar = (a: Acordo) => {
        const alocado = alocacao(a);
        setEditando(a.id); setMensagem(''); setErro('');
        setForm({ fornecedor: a.fornecedor, cnpjFornecedor: a.cnpjFornecedor, fornecedorId: a.fornecedorId, faturamento: a.faturamento,
            compradorId: a.compradorId ? String(a.compradorId) : '', valorInicial: paraCampo(a.valorInicial), vencimentoNota: a.vencimentoNota,
            observacoes: a.observacoes, parcelar: a.parcelasPagamento.length > 0,
            parcelas: a.parcelasPagamento.map((x, i) => ({ id: x.id, valor: paraCampo(x.valorCentavos / 100), vencimento: x.vencimento, forma: x.forma, recebidoEm: x.recebidoEm, travada: alocado[i] > 0 })) });
        topo.current?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        setTimeout(() => valorRef.current?.focus({ preventScroll: true }), 50);
    };

    async function salvar(e: FormEvent) {
        e.preventDefault();
        const valor = centavosExatos(form.valorInicial);
        if (!valor) { setErro('Informe um valor maior que zero, com até duas casas decimais.'); return; }
        const parcelas = form.parcelas.map(x => ({ ...(x.id ? { id: x.id } : {}), valor: lerDinheiro(x.valor), vencimento: x.vencimento, forma: x.forma }));
        if (parcelas.some(x => !(x.valor > 0)) || parcelas.reduce((s, x) => s + Math.round(x.valor * 100), 0) > valor) {
            setErro('Confira as parcelas: valores positivos, sem passar do valor do acordo.'); return;
        }
        setSalvando(true); setErro(''); setMensagem('');
        try {
            const comum = { valorInicial: valor / 100, parcelasPagamento: parcelas, vencimentoNota: parcelas.length ? '' : form.vencimentoNota,
                observacoes: form.observacoes.trim(), ...(form.compradorId ? { compradorId: Number(form.compradorId) } : {}) };
            if (editando) {
                await axios.put(route('campanha.acordos.update', editando), comum);
            } else {
                await axios.post(route('campanha.acordos.store'), { ...comum, fornecedor: form.fornecedor.trim(), cnpjFornecedor: form.cnpjFornecedor,
                    fornecedorId: form.fornecedorId, faturamento: form.faturamento });
            }
            limpar();
            mudou(editando ? 'Acordo atualizado.' : 'Acordo cadastrado. As próximas notas deste fornecedor poderão abatê-lo.');
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível confirmar a gravação. Atualize a lista antes de tentar de novo.'));
        } finally { setSalvando(false); }
    }

    async function receber(a: Acordo, x: Parcela) {
        const recebido = !x.recebidoEm;
        if (!window.confirm(`${recebido ? 'Confirmar recebimento' : 'Estornar recebimento'} de ${dinheiro(x.valorCentavos / 100)} de ${a.fornecedor}?`)) return;
        setRecebendo(x.id); setMensagem(''); setErro('');
        try {
            await axios.patch(route('campanha.acordos.parcela', [a.id, x.id]), { recebido });
            if (editando === a.id) limpar();
            mudou(recebido ? 'Pagamento registrado e abatido do saldo.' : 'Pagamento estornado; o saldo foi atualizado.');
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível atualizar o pagamento. Atualize a lista e tente de novo.'));
            carregar();
        } finally { setRecebendo(null); }
    }

    async function excluir(a: Acordo) {
        if (naoExclui(a) || !window.confirm(`Excluir o acordo de ${a.fornecedor} (${dinheiro(a.valorInicial)})?`)) return;
        setExcluindo(a.id); setMensagem(''); setErro('');
        try {
            await axios.delete(route('campanha.acordos.destroy', a.id));
            if (editando === a.id) limpar();
            mudou('Acordo excluído.');
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível excluir. Atualize a lista e tente de novo.'));
        } finally { setExcluindo(null); }
    }

    // Sem conta aqui (veio do Hiper), o comprador é filtrado pelo nome: chave "nome:…".
    const chaveDoComprador = (a: Acordo) => (a.compradorId ? String(a.compradorId) : a.compradorNome ? `nome:${a.compradorNome}` : 'sem');
    const doComprador = comprador === 'todos' ? acordos : acordos.filter(a => chaveDoComprador(a) === comprador);
    const visiveis = useMemo(() => doComprador.filter(a => acordoCombina(a, buscaAdiada)), [doComprador, buscaAdiada]);
    const pag = paginar(visiveis, pagina, 15);
    const escolhidos = acordos.filter(a => selecionados.includes(a.id) && pagavel(a));
    const daPagina = pag.itens.filter(pagavel);
    const todaPagina = daPagina.length > 0 && daPagina.every(a => selecionados.includes(a.id));
    const opcoesDeComprador = [...new Map([...compradores.map(c => [String(c.id), c.nome] as const),
        ...acordos.filter(a => a.compradorId).map(a => [String(a.compradorId), a.compradorNome || 'Comprador anterior'] as const),
        ...acordos.filter(a => !a.compradorId && a.compradorNome).map(a => [`nome:${a.compradorNome}`, `${a.compradorNome} (sem conta)`] as const)]).entries()]
        .sort((x, y) => x[1].localeCompare(y[1], 'pt-BR'));
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };
    const emEdicao = acordos.find(a => a.id === editando);

    return (
        <AuthenticatedLayout>
            <Head title="Acordos da campanha" />
            <Pagina>
                <div ref={topo} />
                <CabecalhoCampanha titulo="Acordos" descricao="Acordos com os fornecedores: quanto foi combinado, quanto já foi pago (em notas e fora delas) e quanto falta." />
                {mensagem && <Aviso tom="ok">{mensagem}</Aviso>}

                <Cartao titulo={editando ? `Ajustar acordo · ${emEdicao?.fornecedor ?? form.fornecedor}` : 'Novo acordo'}>
                    <form onSubmit={salvar} className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div className="sm:col-span-2">
                                <Campo rotulo="Fornecedor" dica={form.cnpjFornecedor ? `CNPJ/CPF: ${form.cnpjFornecedor}` : undefined}>
                                    <CampoFornecedor id="acordo-fornecedor" valor={form.fornecedor} desabilitado={!!editando}
                                        aoDigitar={v => setForm(f => ({ ...f, fornecedor: v, fornecedorId: null }))}
                                        aoEscolher={s => setForm(f => ({ ...f, fornecedor: s.fornecedor, cnpjFornecedor: s.cnpj || f.cnpjFornecedor, fornecedorId: s.fornecedorId,
                                            faturamento: s.faturamento, valorInicial: f.valorInicial || (s.faturamento ? paraCampo(Math.round(s.faturamento * percentualSugerido) / 100) : '') }))} />
                                </Campo>
                            </div>
                            {!editando && (
                                <Campo rotulo="CNPJ/CPF (para a nota achar o acordo)">
                                    <input inputMode="numeric" value={form.cnpjFornecedor} onChange={e => setForm(f => ({ ...f, cnpjFornecedor: e.target.value }))} {...entrada} />
                                </Campo>
                            )}
                            <Campo rotulo="Comprador">
                                <select value={form.compradorId || (editando ? '' : String(meuId))} onChange={e => setForm(f => ({ ...f, compradorId: e.target.value }))} {...entrada}>
                                    {editando && !emEdicao?.compradorId && <option value="">Não registrado</option>}
                                    {compradores.map(c => <option key={c.id} value={c.id}>{c.nome}{c.id === meuId ? ' (você)' : ''}</option>)}
                                </select>
                            </Campo>
                            <Campo rotulo="Valor do acordo (R$)" dica={form.faturamento ? `Faturamento na base: ${dinheiro(form.faturamento)}` : undefined}>
                                <input ref={valorRef} required inputMode="decimal" value={form.valorInicial} placeholder="0,00" onChange={e => setForm(f => ({ ...f, valorInicial: e.target.value }))} {...entrada} />
                            </Campo>
                            {!form.parcelas.length && (
                                <Campo rotulo="Data do pagamento (opcional)">
                                    <input type="date" value={form.vencimentoNota} onChange={e => setForm(f => ({ ...f, vencimentoNota: e.target.value }))} {...entrada} />
                                </Campo>
                            )}
                            <Campo rotulo="Observações (opcional)" className="sm:col-span-2" dica={`${form.observacoes.length}/1000`}>
                                <textarea rows={2} maxLength={1000} value={form.observacoes} onChange={e => setForm(f => ({ ...f, observacoes: e.target.value }))} {...entrada} />
                            </Campo>
                        </div>
                        <CampoDeParcelas aberto={form.parcelar} aoAbrir={() => setForm(f => ({ ...f, parcelar: true }))} aoFechar={() => setForm(f => ({ ...f, parcelar: false }))}
                            parcelas={form.parcelas} total={form.valorInicial}
                            aoMudar={parcelas => setForm(f => ({ ...f, parcelas, ...(parcelas.length ? { vencimentoNota: '' } : {}) }))} />
                        {erro && <Aviso>{erro}</Aviso>}
                        <div className="flex gap-2">
                            <button type="submit" disabled={salvando} className="rounded-md px-4 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                                {salvando ? 'Salvando…' : editando ? 'Salvar alterações' : 'Cadastrar acordo'}
                            </button>
                            {editando && <Botao onClick={limpar}>Cancelar</Botao>}
                        </div>
                    </form>
                </Cartao>

                <Cartao titulo="Acordos" detalhe={`${visiveis.length} de ${acordos.length}`} semPadding>
                    <div className="space-y-3 px-4 py-3 sm:px-5" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                        <Campo rotulo="Buscar acordo">
                            <input type="search" value={busca} maxLength={80} placeholder="Empresa, CNPJ/CPF, nº do acordo (#12) ou nº da nota de bonificação"
                                onChange={e => { setBusca(e.target.value); setPagina(1); }} {...entrada} />
                        </Campo>
                        {/* Uma linha só, que rola para o lado quando há muitos compradores. */}
                        <div className="-mx-1 flex items-center gap-1 overflow-x-auto px-1 scrollbar-oculta" role="group" aria-label="Filtrar por comprador">
                            <span className="mr-1 shrink-0 text-xs font-medium" style={{ color: p.MUTED }}>Comprador</span>
                            {[['todos', 'Todos'], ...opcoesDeComprador, ...(acordos.some(a => chaveDoComprador(a) === 'sem') ? [['sem', 'Não registrado']] : [])].map(([v, r]) => (
                                <button key={v} type="button" aria-pressed={comprador === v} onClick={() => { setComprador(v); setPagina(1); }}
                                    className="shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium"
                                    style={comprador === v ? { background: p.ACCENT, color: '#fff' } : { color: p.TEXT, border: `1px solid ${p.BORDER}` }}>{r}</button>
                            ))}
                        </div>
                    </div>
                    {erroLista && <div className="p-4"><Aviso>{erroLista}</Aviso></div>}
                    {carregando ? <Vazio>Carregando acordos…</Vazio> : !visiveis.length ? (
                        <Vazio>{busca ? `Nenhum acordo encontrado para “${busca}”.` : acordos.length ? 'Nenhum acordo para este comprador.' : 'Nenhum acordo cadastrado ainda.'}</Vazio>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}>
                                        <th className="w-8 px-3 py-2">
                                            <input type="checkbox" aria-label="Selecionar os acordos desta página" checked={todaPagina} disabled={!daPagina.length} style={{ accentColor: p.ACCENT }}
                                                onChange={() => setSelecionados(s => (todaPagina ? s.filter(id => !daPagina.some(a => a.id === id)) : [...new Set([...s, ...daPagina.map(a => a.id)])]))} />
                                        </th>
                                        <th className="px-3 py-2">Fornecedor</th><th className="px-3 py-2">Comprador</th>
                                        <th className="px-3 py-2 text-right">Acordado</th><th className="px-3 py-2 text-right">Pago</th><th className="px-3 py-2 text-right">Falta</th>
                                        <th className="px-3 py-2">Parcelas</th><th className="px-3 py-2 text-right">Ações</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {pag.itens.map(a => {
                                        const bonus = a.pagamentosExternos.filter(x => x.forma === 'bonificacao' && !x.estornadoEm);
                                        return (
                                            <tr key={a.id} className="align-top" style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT, background: selecionados.includes(a.id) && pagavel(a) ? p.ACCENT + '0d' : undefined }}>
                                                <td className="px-3 py-3">
                                                    <input type="checkbox" aria-label={`Selecionar acordo de ${a.fornecedor} (${refAcordo(a)})`} disabled={!pagavel(a)} style={{ accentColor: p.ACCENT }}
                                                        checked={pagavel(a) && selecionados.includes(a.id)} title={pagavel(a) ? undefined : a.ativo ? 'Acordo quitado' : 'Acordo inativo'}
                                                        onChange={() => setSelecionados(s => (s.includes(a.id) ? s.filter(x => x !== a.id) : [...s, a.id]))} />
                                                </td>
                                                <td className="px-3 py-3">
                                                    <strong className="font-medium">{a.fornecedor}</strong>
                                                    <span className="block text-xs" style={{ color: p.MUTED }}>
                                                        {refAcordo(a)}{a.createdAt ? ` · ${dataBR(a.createdAt)}` : ''}{a.cnpjFornecedor ? ` · ${a.cnpjFornecedor}` : ''}{!a.ativo ? ' · inativo' : ''}
                                                        {a.origem === 'atendidos' ? ' · veio da lista de atendidos' : a.origem === 'hiper' ? ' · veio do Hiper Compras' : ''}
                                                    </span>
                                                    {a.observacoes && <span className="mt-0.5 block max-w-xs truncate text-xs" title={a.observacoes} style={{ color: p.MUTED }}>{a.observacoes}</span>}
                                                </td>
                                                <td className="px-3 py-3">{a.compradorNome || <span style={{ color: p.MUTED }}>Não registrado</span>}
                                                    {a.lancadoPorNome && a.lancadoPorId !== a.compradorId && <span className="block text-xs" style={{ color: p.MUTED }}>Lançado por {a.lancadoPorNome}</span>}
                                                </td>
                                                <td className="px-3 py-3 text-right tabular-nums">{dinheiro(a.valorInicial)}</td>
                                                <td className="px-3 py-3 text-right tabular-nums">{dinheiro(a.valorAbatido + a.valorRecebido)}
                                                    <span className="block text-xs" style={{ color: p.MUTED }}>Notas {dinheiro(a.valorAbatido)} · Fora da nota {dinheiro(a.valorRecebido)}</span>
                                                    {bonus.length > 0 && <span className="block text-xs" style={{ color: p.MUTED }}>Bonificação: {bonus.map(x => `NF ${x.numeroNota}`).join(' · ')}</span>}
                                                </td>
                                                <td className="px-3 py-3 text-right tabular-nums"><strong>{dinheiro(a.saldo)}</strong>
                                                    {a.excedente > 0 && <span className="block text-xs" style={{ color: p.AMBER }}>Excedente: {dinheiro(a.excedente)}</span>}
                                                </td>
                                                <td className="px-3 py-3"><ResumoDoPlano acordo={a} ocupada={recebendo} aoReceber={receber}
                                                    aoBonificacao={(ac, x) => { setMensagem(''); setPagando({ acordo: ac, inicial: { forma: 'bonificacao', parcelaId: String(x.id) } }); }} /></td>
                                                <td className="px-3 py-3">
                                                    {/* Só ícones, lado a lado (pedido de 18/12/2026: com texto, os três
                                                        ficavam um embaixo do outro). O nome aparece ao passar o mouse. */}
                                                    <div className="flex flex-nowrap items-center justify-end gap-1">
                                                        <Botao icone={ICONE_PAGAMENTO} className="!px-2" title="Registrar pagamento"
                                                            aria-label={`Registrar pagamento do acordo de ${a.fornecedor}`}
                                                            onClick={() => { setMensagem(''); setPagando({ acordo: a }); }} />
                                                        <Botao icone={ICONES.lapis} className="!px-2" title="Ajustar"
                                                            aria-label={`Ajustar acordo de ${a.fornecedor}`} onClick={() => ajustar(a)} />
                                                        <Botao icone={ICONES.lixeira} perigo className="!px-2" disabled={excluindo === a.id || naoExclui(a)}
                                                            title={excluindo === a.id ? 'Excluindo…' : naoExclui(a) ? 'Excluir: há notas ou pagamentos ativos; estorne os pagamentos antes de excluir.' : 'Excluir'}
                                                            aria-label={`Excluir acordo de ${a.fornecedor}`} onClick={() => excluir(a)} />
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Paginacao pagina={pag.atual} totalPaginas={pag.totalPaginas} onPagina={setPagina} texto="15 acordos por página" />
                </Cartao>

                {escolhidos.length > 0 && !lote && (
                    <div className="sticky bottom-3 z-30 flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3 shadow-lg"
                        role="region" aria-label="Acordos selecionados" style={{ background: p.SURFACE, border: `1px solid ${p.ACCENT}66` }}>
                        <p className="text-sm" style={{ color: p.TEXT }}>
                            <strong>{escolhidos.length} {escolhidos.length === 1 ? 'acordo selecionado' : 'acordos selecionados'}</strong> · saldo somado {dinheiro(escolhidos.reduce((s, a) => s + a.saldo, 0))}
                        </p>
                        <div className="flex gap-2">
                            <Botao onClick={() => setSelecionados([])}>Limpar seleção</Botao>
                            <Botao primario onClick={() => { setMensagem(''); setLote(escolhidos); }}>Registrar pagamento dos selecionados</Botao>
                        </div>
                    </div>
                )}
            </Pagina>
            {pagando && <DialogoDePagamento acordo={pagando.acordo} inicial={pagando.inicial} meuId={meuId} souAdmin={souAdmin} aoFechar={() => setPagando(null)} aoMudar={mudou} />}
            {lote && <DialogoDeLote acordos={lote} aoFechar={() => setLote(null)} aoMudar={t => { setSelecionados([]); mudou(t); }} />}
        </AuthenticatedLayout>
    );
}
