import { useState } from 'react';
import { Botao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { Acordo, alocacao, dataBR, dinheiro, FORMAS_DA_PARCELA, lerDinheiro, Parcela, vencimentoMensal } from '@/lib/campanha/acordos';

/**
 * O plano de pagamento de um acordo. Veio do Hiper Compras (PaymentPlan.jsx):
 * dividir o valor em parcelas mensais, ajustar cada uma e, na lista, marcar a
 * parcela como recebida.
 */

export interface ParcelaEditada { id?: number; valor: string; vencimento: string; forma: string; recebidoEm?: string | null; travada?: boolean }

/** Escondido até a pessoa pedir: o caso comum (pagamento único) fica curto. */
export function CampoDeParcelas({ aberto, aoAbrir, aoFechar, parcelas, total, aoMudar }: {
    aberto: boolean; aoAbrir: () => void; aoFechar: () => void; parcelas: ParcelaEditada[]; total: string; aoMudar: (p: ParcelaEditada[]) => void;
}) {
    if (!aberto && !parcelas.length) return <Botao onClick={aoAbrir}>Dividir em parcelas</Botao>;
    return <EditorDeParcelas parcelas={parcelas} total={total} aoMudar={aoMudar} aoFechar={aoFechar} />;
}

export function EditorDeParcelas({ parcelas, total, aoMudar, aoFechar }: { parcelas: ParcelaEditada[]; total: string; aoMudar: (p: ParcelaEditada[]) => void; aoFechar?: () => void }) {
    const { p } = usePaletas();
    const [quantas, setQuantas] = useState('4');
    const [primeiro, setPrimeiro] = useState('');
    const planejado = parcelas.reduce((s, i) => s + Math.round(lerDinheiro(i.valor) * 100 || 0), 0);
    const totalCentavos = Math.round(lerDinheiro(total) * 100 || 0);
    const n = Number(quantas);
    const podeDividir = Number.isInteger(n) && n >= 1 && n <= 60 && n <= totalCentavos;
    const mudar = (i: number, m: Partial<ParcelaEditada>) => aoMudar(parcelas.map((x, j) => (j === i ? { ...x, ...m } : x)));
    const dividir = () => {
        if (!podeDividir) return;
        const base = Math.floor(totalCentavos / n);
        const resto = totalCentavos % n;
        aoMudar(Array.from({ length: n }, (_, i) => ({
            valor: ((base + (i < resto ? 1 : 0)) / 100).toFixed(2).replace('.', ','), vencimento: vencimentoMensal(primeiro, i), forma: 'pix',
        })));
    };
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    return (
        <div className="w-full space-y-3 rounded-lg p-3" style={{ border: `1px dashed ${p.BORDER}` }}>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <p className="text-sm font-semibold" style={{ color: p.TEXT }}>Pagamento em parcelas</p>
                    <p className="text-xs" style={{ color: p.MUTED }}>O comprador é avisado 7 dias antes de cada vencimento informado.</p>
                </div>
                {!parcelas.length && (
                    <div className="flex flex-wrap items-end gap-2">
                        <label className="text-xs" style={{ color: p.MUTED }}>Parcelas<input type="number" min={1} max={60} value={quantas} onChange={e => setQuantas(e.target.value)} {...entrada} /></label>
                        <label className="text-xs" style={{ color: p.MUTED }}>Primeiro vencimento (opcional)<input type="date" value={primeiro} onChange={e => setPrimeiro(e.target.value)} {...entrada} /></label>
                        <Botao onClick={dividir} disabled={!podeDividir}>Dividir valor</Botao>
                        {aoFechar && <Botao onClick={aoFechar}>Não dividir</Botao>}
                    </div>
                )}
            </div>
            {parcelas.map((x, i) => {
                const travada = !!x.recebidoEm || !!x.travada;
                return (
                    <div key={x.id ?? `nova-${i}`} className="grid items-end gap-2 sm:grid-cols-[6rem_1fr_1fr_1fr_auto]">
                        <span className="pb-2 text-xs font-medium" style={{ color: p.MUTED }}>Parcela {i + 1}</span>
                        <label className="text-xs" style={{ color: p.MUTED }}>Vencimento (opcional)
                            <input type="date" aria-label={`Vencimento da parcela ${i + 1}`} value={x.vencimento} disabled={travada} onChange={e => mudar(i, { vencimento: e.target.value })} {...entrada} /></label>
                        <label className="text-xs" style={{ color: p.MUTED }}>Valor (R$)
                            <input inputMode="decimal" required aria-label={`Valor da parcela ${i + 1}`} value={x.valor} disabled={travada} placeholder="0,00" onChange={e => mudar(i, { valor: e.target.value })} {...entrada} /></label>
                        <label className="text-xs" style={{ color: p.MUTED }}>Forma
                            <select aria-label={`Forma da parcela ${i + 1}`} value={x.forma} disabled={travada} onChange={e => mudar(i, { forma: e.target.value })} {...entrada}>
                                {Object.entries(FORMAS_DA_PARCELA).map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                            </select></label>
                        <Botao disabled={travada} title={travada ? 'Estorne o pagamento antes de excluir.' : undefined} aria-label={`Excluir parcela ${i + 1}`}
                            onClick={() => aoMudar(parcelas.filter((_, j) => j !== i))}>Excluir</Botao>
                    </div>
                );
            })}
            {parcelas.length > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Botao disabled={parcelas.length >= 60} onClick={() => aoMudar([...parcelas, { valor: '', vencimento: '', forma: 'pix' }])}>Adicionar parcela</Botao>
                    <span className="text-xs tabular-nums" style={{ color: planejado > totalCentavos ? p.RED : p.MUTED }}>
                        Planejado: {dinheiro(planejado / 100)} de {dinheiro(totalCentavos / 100)}
                    </span>
                </div>
            )}
        </div>
    );
}

/** O resumo do plano na lista: quantas recebidas, a próxima, e o botão de cada parcela. */
export function ResumoDoPlano({ acordo, aoReceber, aoBonificacao, ocupada }: {
    acordo: Acordo; aoReceber: (a: Acordo, p: Parcela) => void; aoBonificacao: (a: Acordo, p: Parcela) => void; ocupada: number | null;
}) {
    const { p } = usePaletas();
    const parcelas = acordo.parcelasPagamento;
    if (!parcelas.length) {
        return <span className="text-xs" style={{ color: p.MUTED }}>{acordo.vencimentoNota ? `Pagamento integral · ${dataBR(acordo.vencimentoNota)}` : 'Não definido'}</span>;
    }
    const alocado = alocacao(acordo);
    const quitada = (i: number) => !!parcelas[i].recebidoEm || alocado[i] >= parcelas[i].valorCentavos;
    const recebidas = parcelas.filter((_, i) => quitada(i)).length;
    const proxima = parcelas.filter((x, i) => !quitada(i) && x.vencimento).map(x => x.vencimento).sort()[0];

    return (
        <details className="text-xs" style={{ color: p.TEXT }}>
            <summary className="cursor-pointer">{recebidas} de {parcelas.length} recebida(s){proxima ? ` · próxima: ${dataBR(proxima)}` : ''}</summary>
            <ul className="mt-2 space-y-2">
                {parcelas.map((x, i) => (
                    <li key={x.id} className="space-y-1 rounded-md p-2" style={{ background: p.BG }}>
                        <strong className="block">{i + 1}ª · {dinheiro(x.valorCentavos / 100)}</strong>
                        <span className="block" style={{ color: p.MUTED }}>
                            {FORMAS_DA_PARCELA[x.forma] || x.forma} · {x.vencimento ? `vence ${dataBR(x.vencimento)}` : 'sem data'}
                            {x.recebidoEm ? ` · recebida em ${new Date(x.recebidoEm).toLocaleDateString('pt-BR')}` : alocado[i] ? ` · paga fora da nota: ${dinheiro(alocado[i] / 100)}` : ''}
                        </span>
                        {alocado[i] > 0 && !x.recebidoEm ? (
                            <span className="block" style={{ color: p.MUTED }}>{alocado[i] >= x.valorCentavos ? 'Quitada por pagamentos fora da nota' : 'Paga em parte; complete em “Registrar pagamento”'}</span>
                        ) : x.forma === 'bonificacao' && !x.recebidoEm ? (
                            <Botao onClick={() => aoBonificacao(acordo, x)}>Registrar nota de bonificação</Botao>
                        ) : (
                            <Botao disabled={ocupada === x.id} onClick={() => aoReceber(acordo, x)}>{ocupada === x.id ? 'Aguarde…' : x.recebidoEm ? 'Estornar' : 'Marcar recebida'}</Botao>
                        )}
                    </li>
                ))}
            </ul>
        </details>
    );
}
