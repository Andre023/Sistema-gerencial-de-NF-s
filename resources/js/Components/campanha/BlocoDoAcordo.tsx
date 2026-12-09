import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Aviso, Botao, Campo, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { CampoDeParcelas, ParcelaEditada } from '@/Components/campanha/PlanoDePagamento';
import {
    acordoCombina, avisarMudanca, centavosExatos, Comprador, dinheiro, lerDinheiro, mensagemDeErro, OpcaoDeAcordo, paraCampo, refAcordo, rotuloDoAcordo,
} from '@/lib/campanha/acordos';

/**
 * O acordo que a nota da campanha vai abater. Veio do Hiper Compras (bloco
 * "Acordo" do PurchaseForm): o acordo é achado pelo CNPJ/CPF da nota; sem
 * correspondência, a lista toda aparece e a escolha manual precisa ser
 * confirmada — ou dá para criar o acordo ali mesmo.
 */

const digitos = (v: string) => String(v ?? '').replace(/\D/g, '');

export function useAcordoDaNota(fornecedor: string, cnpj: string, original: number | null) {
    const [opcoes, setOpcoes] = useState<OpcaoDeAcordo[]>([]);
    const [modo, setModo] = useState<'' | 'exato' | 'manual'>('');
    const [escolha, setEscolha] = useState(original ? String(original) : '');
    const [confirmado, setConfirmado] = useState(false);
    const [carregando, setCarregando] = useState(false);
    const [erro, setErro] = useState('');
    const [criado, setCriado] = useState<number | null>(null);
    const [criando, setCriando] = useState(false);

    const consultar = useCallback(async (sinal?: AbortSignal) => {
        setCarregando(true); setErro('');
        try {
            const exatos: OpcaoDeAcordo[] = (await axios.get(route('campanha.acordos.opcoes'), { params: { cnpj }, signal: sinal })).data || [];
            const m = exatos.length ? 'exato' : 'manual';
            const lista: OpcaoDeAcordo[] = exatos.length ? exatos : (await axios.get(route('campanha.acordos.opcoes'), { params: { todos: 1 }, signal: sinal })).data || [];
            if (sinal?.aborted) return;
            setOpcoes(lista); setModo(m);
            setEscolha(atual => (atual === 'none' || lista.some(o => String(o.id) === atual) || (original && atual === String(original)) ? atual
                : m === 'exato' && lista.length === 1 ? String(lista[0].id) : ''));
        } catch {
            if (!sinal?.aborted) { setOpcoes([]); setErro('Não foi possível consultar os acordos. Tente de novo antes de salvar.'); }
        } finally { if (!sinal?.aborted) setCarregando(false); }
    }, [cnpj, original]);

    useEffect(() => {
        if (!fornecedor.trim()) { setOpcoes([]); setModo(''); setErro(''); setCarregando(false); return; }
        const controle = new AbortController();
        const t = window.setTimeout(() => consultar(controle.signal), 300);
        return () => { clearTimeout(t); controle.abort(); };
    }, [fornecedor, consultar]);

    const doc = [11, 14].includes(digitos(cnpj).length);
    const exigeConfirmacao = modo === 'manual' && opcoes.some(o => String(o.id) === escolha) && (Number(escolha) !== criado || !doc);
    const limpar = () => { setEscolha(''); setConfirmado(false); setCriado(null); };

    return { opcoes, setOpcoes, modo, escolha, setEscolha, confirmado, setConfirmado, carregando, erro, criado, setCriado, criando, setCriando, exigeConfirmacao, consultar, limpar };
}

export type AcordoDaNota = ReturnType<typeof useAcordoDaNota>;

export default function BlocoDoAcordo({ estado, valorTotalNota, aoMudarTotal, somaProdutos, totalNaoLido, importada, editando, fornecedor, cnpj, compradores, meuId }: {
    estado: AcordoDaNota; valorTotalNota: string; aoMudarTotal: (v: string) => void; somaProdutos: number; totalNaoLido: boolean;
    importada: boolean; editando: boolean; fornecedor: string; cnpj: string; compradores: Comprador[]; meuId: number;
}) {
    const { p } = usePaletas();
    const [busca, setBusca] = useState('');
    const [criarAberto, setCriarAberto] = useState(false);
    const [rascunho, setRascunho] = useState({ valor: '', compradorId: '', vencimento: '', observacoes: '', parcelar: false, parcelas: [] as ParcelaEditada[] });
    const [erroCriar, setErroCriar] = useState('');
    const e = estado;
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };
    const docInvalido = digitos(cnpj).length > 0 && ![11, 14].includes(digitos(cnpj).length);
    const filtrando = e.opcoes.length > 5 && busca.trim() !== '';
    const visiveis = filtrando ? e.opcoes.filter(o => String(o.id) === e.escolha || acordoCombina({ ...o, pagamentosExternos: [] }, busca)) : e.opcoes;
    const valorDaNota = centavosExatos(valorTotalNota) ? lerDinheiro(valorTotalNota) : somaProdutos;

    async function criar() {
        const valor = centavosExatos(rascunho.valor);
        if (fornecedor.trim().length < 2 || docInvalido) { setErroCriar('Informe o fornecedor e, se houver documento, um CNPJ/CPF válido na nota.'); return; }
        if (!valor) { setErroCriar('Informe um valor de acordo maior que zero.'); return; }
        const parcelas = rascunho.parcelas.map(x => ({ valor: lerDinheiro(x.valor), vencimento: x.vencimento, forma: x.forma }));
        if (parcelas.some(x => !(x.valor > 0)) || parcelas.reduce((s, x) => s + Math.round(x.valor * 100), 0) > valor) {
            setErroCriar('Confira as parcelas; a soma não pode passar do valor do acordo.'); return;
        }
        e.setCriando(true); setErroCriar('');
        try {
            const { data } = await axios.post(route('campanha.acordos.store'), {
                fornecedor: fornecedor.trim(), cnpjFornecedor: cnpj, valorInicial: valor / 100, parcelasPagamento: parcelas,
                vencimentoNota: parcelas.length ? '' : rascunho.vencimento, observacoes: rascunho.observacoes.trim(),
                ...(rascunho.compradorId ? { compradorId: Number(rascunho.compradorId) } : {}),
            });
            e.setOpcoes(o => [{ id: data.id, fornecedor: data.fornecedor, cnpjFornecedor: data.cnpjFornecedor, descricaoAcordo: '', observacoes: data.observacoes,
                compradorNome: data.compradorNome, createdAt: data.createdAt, valorInicial: data.valorInicial, saldo: data.saldo }, ...o]);
            e.setEscolha(String(data.id)); e.setCriado(data.id); e.setConfirmado(false);
            setCriarAberto(false); avisarMudanca();
        } catch (falha) {
            setErroCriar(mensagemDeErro(falha, 'Não foi possível criar o acordo. Confira os dados.'));
        } finally { e.setCriando(false); }
    }

    return (
        <Cartao titulo="Acordo">
            <div className="space-y-4">
                <Campo rotulo={`Valor total da nota (R$)${importada ? ' *' : ''}`}>
                    <input inputMode="decimal" required={importada} value={valorTotalNota} placeholder={paraCampo(somaProdutos)}
                        onChange={ev => aoMudarTotal(ev.target.value.replace(/[^\d.,]/g, ''))} {...entrada} />
                    {totalNaoLido && !valorTotalNota ? (
                        <span className="mt-1 block text-xs" style={{ color: p.AMBER }}>Não deu para ler o valor total desta nota. Digite o “Valor total da nota” impresso no DANFE (produtos + impostos).</span>
                    ) : (
                        <span className="mt-1 block text-xs" style={{ color: p.MUTED }}>É o valor que abate o acordo: produtos ({dinheiro(somaProdutos)}) mais impostos, como ICMS ST e IPI.{importada ? '' : ' Em branco, vale a soma dos produtos.'}</span>
                    )}
                </Campo>

                <div className="space-y-2">
                    <Campo rotulo="Acordo para abatimento">
                        {e.opcoes.length > 5 && !e.carregando && (
                            <input type="search" value={busca} placeholder="Buscar acordo por empresa, CNPJ ou nº (#12)" onChange={ev => setBusca(ev.target.value)} {...entrada} />
                        )}
                        <select value={e.escolha} disabled={e.carregando} onChange={ev => { e.setEscolha(ev.target.value); e.setConfirmado(false); }} className={`${classeEntrada} mt-1`} style={estiloEntrada(p)}>
                            <option value="">{e.carregando ? 'Consultando acordos…' : e.opcoes.length ? (filtrando ? `Selecione entre os ${visiveis.length} encontrados` : 'Selecione o acordo') : 'Nenhum acordo ativo encontrado'}</option>
                            {e.escolha && /^\d+$/.test(e.escolha) && !e.opcoes.some(o => String(o.id) === e.escolha) && <option value={e.escolha}>Acordo já vinculado (#{e.escolha})</option>}
                            {visiveis.map(o => <option key={o.id} value={o.id}>{rotuloDoAcordo(o, e.modo === 'manual')}</option>)}
                            {!importada && <option value="none">Salvar sem abater um acordo</option>}
                        </select>
                    </Campo>
                    {e.criado ? <Aviso tom="ok">Acordo #{e.criado} criado e selecionado. Agora é só salvar a nota.</Aviso>
                        : e.modo === 'manual' && !e.carregando && !e.erro ? <Aviso tom="atencao">Nenhum acordo ativo tem o CNPJ {cnpj || 'informado na nota'}. {e.opcoes.length ? 'Crie um acordo para esta nota ou escolha um da lista.' : 'Crie um acordo para esta nota.'}</Aviso>
                            : e.modo === 'exato' && e.opcoes.length > 1 ? <p className="text-xs" style={{ color: p.MUTED }}>Este fornecedor tem mais de um acordo. Escolha qual vai abater a nota.</p>
                                : e.modo === 'exato' && e.opcoes.length === 1 ? <p className="text-xs" style={{ color: p.MUTED }}>Acordo encontrado pelo CNPJ da nota. O valor será abatido ao salvar.</p> : null}
                    {e.exigeConfirmacao && (
                        <label className="flex items-start gap-2 text-sm" style={{ color: p.TEXT }}>
                            <input type="checkbox" checked={e.confirmado} onChange={ev => e.setConfirmado(ev.target.checked)} style={{ accentColor: p.ACCENT }} className="mt-0.5" />
                            Confirmei que este acordo deve receber o abatimento, mesmo sem o mesmo CNPJ.
                        </label>
                    )}
                    {e.erro && <Aviso>{e.erro}</Aviso>}
                </div>

                {!editando && e.modo === 'manual' && !e.criado && !e.carregando && !e.erro && (
                    <div className="space-y-3">
                        <Botao onClick={() => { setRascunho(r => ({ ...r, valor: r.valor || paraCampo(valorDaNota) })); setCriarAberto(a => !a); }}>
                            {criarAberto ? 'Fechar o cadastro do acordo' : 'Criar acordo para esta nota'}
                        </Botao>
                        {criarAberto && (
                            <div className="space-y-3 rounded-lg p-3" style={{ border: `1px solid ${p.BORDER}` }} aria-label="Novo acordo para esta nota">
                                <p className="text-sm font-semibold" style={{ color: p.TEXT }}>Novo acordo · {fornecedor || 'fornecedor não informado'}</p>
                                <p className="text-xs" style={{ color: p.MUTED }}>O acordo é salvo primeiro; depois, salve a nota.</p>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Campo rotulo="Valor do acordo (R$)"><input inputMode="decimal" value={rascunho.valor} onChange={ev => setRascunho(r => ({ ...r, valor: ev.target.value }))} {...entrada} /></Campo>
                                    <Campo rotulo="Comprador">
                                        <select value={rascunho.compradorId} onChange={ev => setRascunho(r => ({ ...r, compradorId: ev.target.value }))} {...entrada}>
                                            <option value="">Eu</option>
                                            {compradores.filter(c => c.id !== meuId).map(c => <option key={c.id} value={c.id}>{c.nome}</option>)}
                                        </select>
                                    </Campo>
                                    {!rascunho.parcelas.length && (
                                        <Campo rotulo="Data do pagamento (opcional)"><input type="date" value={rascunho.vencimento} onChange={ev => setRascunho(r => ({ ...r, vencimento: ev.target.value }))} {...entrada} /></Campo>
                                    )}
                                    <Campo rotulo="Observações (opcional)"><input maxLength={1000} value={rascunho.observacoes} onChange={ev => setRascunho(r => ({ ...r, observacoes: ev.target.value }))} {...entrada} /></Campo>
                                </div>
                                <CampoDeParcelas aberto={rascunho.parcelar} aoAbrir={() => setRascunho(r => ({ ...r, parcelar: true }))} aoFechar={() => setRascunho(r => ({ ...r, parcelar: false }))}
                                    parcelas={rascunho.parcelas} total={rascunho.valor} aoMudar={parcelas => setRascunho(r => ({ ...r, parcelas, vencimento: parcelas.length ? '' : r.vencimento }))} />
                                {erroCriar && <Aviso>{erroCriar}</Aviso>}
                                <Botao primario disabled={e.criando || docInvalido} onClick={criar}>{e.criando ? 'Criando acordo…' : 'Salvar e selecionar o acordo'}</Botao>
                                {!digitos(cnpj) && <p className="text-xs" style={{ color: p.MUTED }}>Sem CNPJ/CPF na nota, será preciso confirmar o vínculo antes de salvar.</p>}
                                {docInvalido && <p className="text-xs" style={{ color: p.RED }}>Corrija o CNPJ ou CPF antes de criar o acordo.</p>}
                            </div>
                        )}
                    </div>
                )}
                <p className="text-xs" style={{ color: p.MUTED }}>Acordo escolhido: {e.escolha && /^\d+$/.test(e.escolha) ? refAcordo({ id: Number(e.escolha) }) : e.escolha === 'none' ? 'nenhum (a nota não abate acordo)' : 'nenhum ainda'}.</p>
            </div>
        </Cartao>
    );
}
