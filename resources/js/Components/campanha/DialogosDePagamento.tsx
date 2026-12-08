import { FormEvent, ReactNode, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import {
    Acordo, alocacao, centavosExatos, dataBR, dinheiro, FORMAS_DE_PAGAMENTO, hojeBrasil, mensagemDeErro, novoId, numeroDaBonificacao, paraCampo, refAcordo,
} from '@/lib/campanha/acordos';

/**
 * Pagamentos fora da nota fiscal. Vieram do Hiper Compras
 * (ExternalPaymentDialog.jsx e BatchPaymentDialog.jsx). O identificador do
 * pagamento nasce aqui: mandar o mesmo formulário de novo não lança duas vezes.
 */

function Dialogo({ titulo, subtitulo, aoFechar, travado, children }: { titulo: string; subtitulo: ReactNode; aoFechar: () => void; travado: boolean; children: ReactNode }) {
    const { p } = usePaletas();
    useEffect(() => {
        const esc = (e: KeyboardEvent) => { if (e.key === 'Escape' && !travado) aoFechar(); };
        window.addEventListener('keydown', esc);
        return () => window.removeEventListener('keydown', esc);
    }, [aoFechar, travado]);

    return (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/50 p-2 sm:p-6"
            onMouseDown={e => { if (e.target === e.currentTarget && !travado) aoFechar(); }}>
            <section className="w-full max-w-2xl rounded-xl" role="dialog" aria-modal="true" aria-label={titulo} style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                <header className="flex items-start justify-between gap-3 px-5 py-4" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                    <div className="min-w-0">
                        <h2 className="text-base font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
                        <p className="mt-0.5 text-xs" style={{ color: p.MUTED }}>{subtitulo}</p>
                    </div>
                    <Botao onClick={aoFechar} disabled={travado} aria-label="Fechar">Fechar</Botao>
                </header>
                <div className="space-y-4 px-5 py-4">{children}</div>
            </section>
        </div>
    );
}

/** Pagamento de UM acordo, com o histórico e o estorno. */
export function DialogoDePagamento({ acordo, meuId, souAdmin, inicial, aoFechar, aoMudar }: {
    acordo: Acordo; meuId: number; souAdmin: boolean; inicial?: { forma?: string; parcelaId?: string };
    aoFechar: () => void; aoMudar: (mensagem: string) => void;
}) {
    const { p } = usePaletas();
    const [id] = useState(novoId);
    const dataRef = useRef<HTMLInputElement>(null);
    const [f, setF] = useState({ dataPagamento: hojeBrasil(), valor: '', forma: 'transferencia', parcelaId: '', observacao: '', numeroNota: '', ...inicial });
    const [ocupado, setOcupado] = useState(false);
    const [estornando, setEstornando] = useState<string | null>(null);
    const [erro, setErro] = useState('');
    const bonus = f.forma === 'bonificacao';
    const hoje = hojeBrasil();
    const alocado = alocacao(acordo);
    const parcelasAbertas = acordo.parcelasPagamento.map((x, i) => ({ ...x, numero: i + 1, resta: x.valorCentavos - alocado[i] }))
        .filter(x => !x.recebidoEm && x.resta > 0);
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    useEffect(() => { dataRef.current?.focus(); }, []);

    async function registrar(e: FormEvent) {
        e.preventDefault();
        const c = centavosExatos(f.valor);
        if (!c || c > Math.round(acordo.saldo * 100)) { setErro('Informe um valor positivo, com até duas casas decimais, que não ultrapasse o saldo.'); return; }
        const nota = bonus ? numeroDaBonificacao(f.numeroNota) : '';
        if (bonus && !nota) { setErro('Informe o número da nota de bonificação (somente números, até 9 dígitos).'); return; }
        setOcupado(true); setErro('');
        try {
            const { data } = await axios.post(route('campanha.acordos.pagamento', acordo.id), {
                requestId: id, dataPagamento: f.dataPagamento, valor: c / 100, forma: f.forma,
                parcelaId: f.parcelaId ? Number(f.parcelaId) : null, observacao: f.observacao, ...(bonus ? { numeroNota: nota } : {}),
            });
            aoMudar(data.message || 'Pagamento registrado e abatido do saldo.');
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível confirmar. Confira o histórico antes de tentar de novo; repetir este formulário não duplica o lançamento.'));
        } finally { setOcupado(false); }
    }

    async function estornar(pgId: string, valor: number) {
        if (!window.confirm(`Estornar o pagamento de ${dinheiro(valor)} de ${acordo.fornecedor}?`)) return;
        setEstornando(pgId); setErro('');
        try {
            const { data } = await axios.patch(route('campanha.acordos.estornar', [acordo.id, pgId]));
            aoMudar(data.message || 'Pagamento estornado.');
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível estornar. Atualize a lista e tente de novo.'));
        } finally { setEstornando(null); }
    }

    return (
        <Dialogo titulo="Pagamento fora da nota fiscal" travado={ocupado || !!estornando} aoFechar={aoFechar}
            subtitulo={<>{acordo.fornecedor} · Acordo {refAcordo(acordo)} · acordado {dinheiro(acordo.valorInicial)} · saldo <strong>{dinheiro(acordo.saldo)}</strong></>}>
            {acordo.saldo > 0 ? (
                <form onSubmit={registrar} className="grid gap-3 sm:grid-cols-2">
                    <Campo rotulo={bonus ? 'Data da nota' : 'Data do pagamento'}>
                        <input ref={dataRef} type="date" required max={hoje} value={f.dataPagamento} onChange={e => setF({ ...f, dataPagamento: e.target.value })} {...entrada} />
                    </Campo>
                    <Campo rotulo={bonus ? 'Valor da nota de bonificação (R$)' : 'Valor recebido ou descontado (R$)'} dica={`Saldo disponível: ${dinheiro(acordo.saldo)}`}>
                        <div className="flex gap-2">
                            <input required inputMode="decimal" value={f.valor} placeholder="0,00" onChange={e => setF({ ...f, valor: e.target.value })} {...entrada} />
                            <Botao onClick={() => setF({ ...f, valor: paraCampo(acordo.saldo) })}>Total</Botao>
                        </div>
                    </Campo>
                    <Campo rotulo="Forma de pagamento">
                        <select value={f.forma} onChange={e => setF({ ...f, forma: e.target.value })} {...entrada}>
                            {Object.entries(FORMAS_DE_PAGAMENTO).map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                        </select>
                    </Campo>
                    {bonus && (
                        <Campo rotulo="Número da nota de bonificação" dica="A NF-e que veio sem cobrança. Ela aparece na lista de acordos.">
                            <input required inputMode="numeric" maxLength={15} value={f.numeroNota} placeholder="Ex.: 123456" onChange={e => setF({ ...f, numeroNota: e.target.value })} {...entrada} />
                        </Campo>
                    )}
                    {parcelasAbertas.length > 0 && (
                        <Campo rotulo="Vincular a parcela (opcional)">
                            <select value={f.parcelaId} onChange={e => setF({ ...f, parcelaId: e.target.value })} {...entrada}>
                                <option value="">Pagamento geral do acordo</option>
                                {parcelasAbertas.map(x => <option key={x.id} value={x.id}>Parcela {x.numero} · restante {dinheiro(x.resta / 100)}</option>)}
                            </select>
                        </Campo>
                    )}
                    <Campo rotulo="Observação (opcional)" className="sm:col-span-2">
                        <input maxLength={200} value={f.observacao} placeholder="Ex.: desconto na fatura de novembro" onChange={e => setF({ ...f, observacao: e.target.value })} {...entrada} />
                    </Campo>
                    <p className="text-xs sm:col-span-2" style={{ color: p.MUTED }}>
                        {bonus ? 'A nota de bonificação não entra como compra: o valor dela abate o saldo do acordo. A mesma nota não pode ser abatida duas vezes.'
                            : 'O valor é abatido do saldo sem mexer em nenhuma NF-e.'} Escolhendo uma parcela, o que sobrar quita as próximas, até o saldo do acordo.
                    </p>
                    {erro && <div className="sm:col-span-2"><Aviso>{erro}</Aviso></div>}
                    <div className="sm:col-span-2">
                        <button type="submit" disabled={ocupado} className="rounded-md px-4 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {ocupado ? 'Registrando…' : 'Registrar pagamento'}
                        </button>
                    </div>
                </form>
            ) : (
                <>
                    <p className="text-sm" style={{ color: p.MUTED }}>O saldo está quitado. Ainda dá para consultar e estornar os pagamentos abaixo.</p>
                    {erro && <Aviso>{erro}</Aviso>}
                </>
            )}
            <div>
                <h3 className="text-sm font-semibold" style={{ color: p.TEXT }}>Histórico de pagamentos fora da nota</h3>
                {acordo.pagamentosExternos.length ? (
                    <ul className="mt-2 divide-y text-sm" style={{ borderColor: p.BORDER }}>
                        {[...acordo.pagamentosExternos].reverse().map(pg => (
                            <li key={pg.id} className="flex flex-wrap items-center justify-between gap-2 py-2" style={{ borderColor: p.BORDER, opacity: pg.estornadoEm ? 0.6 : 1 }}>
                                <div style={{ color: p.TEXT }}>
                                    <strong>{dinheiro(pg.valorCentavos / 100)}</strong> · {pg.forma === 'bonificacao' ? `Bonificação · NF ${pg.numeroNota || 'não informada'}` : FORMAS_DE_PAGAMENTO[pg.forma] || pg.forma} · {dataBR(pg.dataPagamento)}
                                    <span className="block text-xs" style={{ color: p.MUTED }}>
                                        {pg.registradoPorNome || 'Usuário não identificado'}
                                        {pg.parcelaId ? ` · Parcela ${acordo.parcelasPagamento.findIndex(x => x.id === pg.parcelaId) + 1}` : ''}
                                        {pg.loteId ? ' · Pago junto com outros acordos' : ''}{pg.observacao ? ` · ${pg.observacao}` : ''}
                                        {pg.estornadoEm ? ` · Estornado${pg.estornadoPorNome ? ` por ${pg.estornadoPorNome}` : ''}` : ''}
                                    </span>
                                </div>
                                {!pg.estornadoEm && (souAdmin || pg.registradoPorId === meuId) && (
                                    <Botao disabled={!!estornando || ocupado} onClick={() => estornar(pg.id, pg.valorCentavos / 100)}>{estornando === pg.id ? 'Estornando…' : 'Estornar'}</Botao>
                                )}
                            </li>
                        ))}
                    </ul>
                ) : <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Nenhum pagamento fora da nota registrado.</p>}
            </div>
        </Dialogo>
    );
}

const chaveDoFornecedor = (a: Acordo) => {
    const doc = a.cnpjFornecedor.replace(/\D/g, '');
    return doc ? `doc:${doc}` : `nome:${a.fornecedor.normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase()}`;
};

/**
 * Um pagamento que quita VÁRIOS acordos. A data de cada fornecedor começa
 * vazia: ninguém ganha uma data que ninguém escolheu. Tudo ou nada.
 */
export function DialogoDeLote({ acordos, aoFechar, aoMudar }: { acordos: Acordo[]; aoFechar: () => void; aoMudar: (mensagem: string) => void }) {
    const { p } = usePaletas();
    const [lote] = useState(novoId);
    const [ids] = useState<Record<number, string>>(() => Object.fromEntries(acordos.map(a => [a.id, novoId()])));
    const [itens, setItens] = useState(() => acordos.map(a => ({ acordo: a, valor: paraCampo(a.saldo) })));
    const [datas, setDatas] = useState<Record<string, string>>({});
    const [f, setF] = useState({ forma: 'transferencia', observacao: '', numeroNota: '' });
    const [ocupado, setOcupado] = useState(false);
    const [erro, setErro] = useState('');
    const hoje = hojeBrasil();
    const bonus = f.forma === 'bonificacao';
    const rotuloData = bonus ? 'Data da nota' : 'Data do pagamento';
    const grupos: { chave: string; nome: string; documento: string; itens: typeof itens }[] = [];
    itens.forEach(i => {
        const chave = chaveDoFornecedor(i.acordo);
        let g = grupos.find(x => x.chave === chave);
        if (!g) { g = { chave, nome: i.acordo.fornecedor, documento: i.acordo.cnpjFornecedor, itens: [] }; grupos.push(g); }
        g.itens.push(i);
    });
    const dataOk = (c: string) => !!datas[c] && datas[c] <= hoje;
    const total = itens.reduce((s, i) => s + (centavosExatos(i.valor) || 0), 0);
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    async function registrar(e: FormEvent) {
        e.preventDefault();
        if (!itens.length) { setErro('Inclua pelo menos um acordo no pagamento.'); return; }
        const semData = grupos.find(g => !dataOk(g.chave));
        if (semData) { setErro(`Confirme a ${rotuloData.toLowerCase()} de ${semData.nome}${datas[semData.chave] ? ' (não pode ser uma data futura)' : ''}.`); return; }
        const errado = itens.find(i => { const c = centavosExatos(i.valor); return !c || c > Math.round(i.acordo.saldo * 100); });
        if (errado) { setErro(`Confira o valor de ${errado.acordo.fornecedor} (${refAcordo(errado.acordo)}): positivo, com até duas casas e sem passar do saldo de ${dinheiro(errado.acordo.saldo)}.`); return; }
        const nota = bonus ? numeroDaBonificacao(f.numeroNota) : '';
        if (bonus && !nota) { setErro('Informe o número da nota de bonificação (somente números, até 9 dígitos).'); return; }
        setOcupado(true); setErro('');
        try {
            await axios.post(route('campanha.acordos.lote'), {
                loteId: lote, forma: f.forma, observacao: f.observacao, ...(bonus ? { numeroNota: nota } : {}),
                itens: itens.map(i => ({ acordoId: i.acordo.id, requestId: ids[i.acordo.id], valor: (centavosExatos(i.valor) || 0) / 100, dataPagamento: datas[chaveDoFornecedor(i.acordo)] })),
            });
            aoMudar(`Pagamento de ${dinheiro(total / 100)} registrado em ${itens.length} ${itens.length === 1 ? 'acordo' : 'acordos'} e abatido de cada saldo.`);
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível confirmar. Confira o histórico dos acordos antes de tentar de novo; repetir este formulário não duplica os lançamentos.'));
        } finally { setOcupado(false); }
    }

    return (
        <Dialogo titulo="Pagamento de vários acordos" travado={ocupado} aoFechar={aoFechar}
            subtitulo={<>{itens.length} acordo(s) de {grupos.length} fornecedor(es) · saldo somado <strong>{dinheiro(itens.reduce((s, i) => s + i.acordo.saldo, 0))}</strong></>}>
            <form onSubmit={registrar} noValidate className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo rotulo="Forma de pagamento">
                        <select value={f.forma} onChange={e => setF({ ...f, forma: e.target.value })} {...entrada}>
                            {Object.entries(FORMAS_DE_PAGAMENTO).map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                        </select>
                    </Campo>
                    {bonus && (
                        <Campo rotulo="Número da nota de bonificação" dica="A mesma nota abate cada acordo abaixo, com o valor de cada um.">
                            <input inputMode="numeric" maxLength={15} value={f.numeroNota} onChange={e => setF({ ...f, numeroNota: e.target.value })} {...entrada} />
                        </Campo>
                    )}
                    <Campo rotulo="Observação (opcional)" className={bonus ? 'sm:col-span-2' : ''}>
                        <input maxLength={200} value={f.observacao} placeholder="Ex.: um Pix para os acordos de novembro" onChange={e => setF({ ...f, observacao: e.target.value })} {...entrada} />
                    </Campo>
                </div>
                <p className="text-sm font-medium" style={{ color: p.TEXT }}>Confirme a data e o valor de cada fornecedor</p>
                {grupos.map(g => (
                    <section key={g.chave} className="rounded-lg p-3" style={{ border: `1px solid ${dataOk(g.chave) ? p.GREEN + '80' : p.BORDER}` }}>
                        <div className="flex flex-wrap items-end justify-between gap-2">
                            <div>
                                <h3 className="text-sm font-semibold" style={{ color: p.TEXT }}>{g.nome}</h3>
                                <p className="text-xs" style={{ color: p.MUTED }}>{g.documento ? `${g.documento} · ` : ''}{g.itens.length} acordo(s)</p>
                            </div>
                            <Campo rotulo={rotuloData}>
                                <input type="date" max={hoje} value={datas[g.chave] || ''} disabled={ocupado} aria-label={`${rotuloData} de ${g.nome}`}
                                    onChange={e => { const v = e.target.value; setDatas(d => ({ ...d, [g.chave]: v })); setErro(''); }} {...entrada} />
                            </Campo>
                        </div>
                        <ul className="mt-2 space-y-2">
                            {g.itens.map(i => (
                                <li key={i.acordo.id} className="flex items-center gap-2 text-sm">
                                    <span className="min-w-0 flex-1" style={{ color: p.TEXT }}>
                                        {refAcordo(i.acordo)} <span className="text-xs" style={{ color: p.MUTED }}>{i.acordo.compradorNome ? `${i.acordo.compradorNome} · ` : ''}saldo {dinheiro(i.acordo.saldo)}</span>
                                    </span>
                                    <input inputMode="decimal" value={i.valor} disabled={ocupado} aria-label={`Valor para ${i.acordo.fornecedor} (${refAcordo(i.acordo)})`}
                                        onChange={e => { const v = e.target.value; setItens(x => x.map(y => (y.acordo.id === i.acordo.id ? { ...y, valor: v } : y))); }}
                                        className={`${classeEntrada} w-32`} style={estiloEntrada(p)} />
                                    <Botao disabled={ocupado} aria-label={`Tirar ${i.acordo.fornecedor} do pagamento`} onClick={() => setItens(x => x.filter(y => y.acordo.id !== i.acordo.id))}>Tirar</Botao>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
                <p className="flex justify-between text-sm font-semibold" style={{ color: p.TEXT }}><span>Total do pagamento</span><span className="tabular-nums">{dinheiro(total / 100)}</span></p>
                <p className="text-xs" style={{ color: p.MUTED }}>
                    Cada acordo recebe um pagamento com a data do seu fornecedor e a mesma forma e observação. Se um dos acordos não puder receber o valor, nenhum pagamento é registrado. Para desfazer, estorne no histórico de cada acordo.
                </p>
                <p className="text-xs" role="status" style={{ color: p.MUTED }}>Datas confirmadas: <strong>{grupos.filter(g => dataOk(g.chave)).length} de {grupos.length}</strong></p>
                {erro && <Aviso>{erro}</Aviso>}
                <button type="submit" disabled={ocupado || !itens.length} className="rounded-md px-4 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                    {ocupado ? 'Registrando…' : `Registrar pagamento de ${itens.length} ${itens.length === 1 ? 'acordo' : 'acordos'}`}
                </button>
            </form>
        </Dialogo>
    );
}
