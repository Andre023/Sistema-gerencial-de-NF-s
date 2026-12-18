import { MouseEvent, ReactNode } from 'react';
import { Botao, usePaletas } from '@/Components/padaria/ui';
import { BotaoCopiar, ChipPrioridade, ChipStatus, Dialogo } from '@/Components/solicitacoes/ui';
import { ConversaDoPedido, OndeConversa } from '@/Components/solicitacoes/Conversa';
import { dataHora, EventoSolicitacao, haQuanto, itensDoErp, numeroDaLoja, ROTULO_DO_EVENTO, SolicitacaoPublica } from '@/lib/solicitacoes';

/**
 * "Ver detalhes": o pedido inteiro numa janela grande, no centro da tela, para
 * ler com calma (pedido do Samuell, 14/12/2026). A descrição vem toda; num
 * tipo do ERP, os itens vêm numa tabela de código e quantidade.
 *
 * O que aparece segue quem está vendo: o setor, a conta de quem está no setor
 * e o administrador (visão "setor") veem tudo. Quem pediu (visão "publica")
 * vê quem está fazendo e o histórico só com `comNomes` — a tela de
 * Solicitações da conta, decisão de 18/12/2026 ("com os nomes"); em "Feitos
 * pelo setor", não.
 *
 * O histórico fica junto, logo acima dos comentários: tudo do pedido numa
 * janela só (18/12/2026).
 *
 * Só para ver: as ações (assumir, resolver, editar) continuam no cartão.
 * Abre com um clique em qualquer parte do cartão (cliqueNoCartao) ou, pelo
 * teclado, no título dele (TituloQueAbre).
 *
 * Embaixo, os comentários do pedido (`conversa`: por qual porta a tela fala;
 * ver Conversa.tsx). O botão dos comentários do cartão abre a janela já na
 * conversa (`focarConversa`).
 */

/** Para o cartão do pedido: todo ele abre os detalhes, com um jeito de passar o mouse. */
export const CARTAO_CLICAVEL = 'cursor-pointer transition-shadow hover:shadow-md';

/**
 * O clique no cartão abre os detalhes. Não abre quando o clique foi num botão,
 * link ou campo do cartão (Estou fazendo, Editar, Histórico…), dentro de uma
 * janela aberta por ele, ou no fim de uma seleção de texto (copiar um código).
 */
export function cliqueNoCartao(abrir: () => void) {
    return (e: MouseEvent<HTMLElement>) => {
        const alvo = e.target as HTMLElement;
        if (alvo.closest('button, a, input, select, textarea, label, fieldset, [data-janela]')) return;
        if (window.getSelection()?.toString()) return;
        abrir();
    };
}

/** O título do cartão é o botão de abrir os detalhes para quem usa o teclado. */
export function TituloQueAbre({ children, onClick, className = '' }: { children: ReactNode; onClick: () => void; className?: string }) {
    const { p } = usePaletas();
    return (
        <button type="button" onClick={onClick} title="Ver todos os detalhes"
            className={`rounded text-left text-sm font-semibold hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 ${className}`}
            style={{ color: p.TEXT, outlineColor: p.ACCENT }}>
            {children}
        </button>
    );
}

export interface PedidoParaVer extends SolicitacaoPublica {
    daConta?: boolean;
    pessoa?: { id: number; nome: string } | null;
    /** Nas listas da conta: quem está fazendo. */
    fazendo?: string | null;
    paraVoce?: boolean;
    eventos?: EventoSolicitacao[];
}

export default function DetalhesDoPedido({ s, visao, doErp = false, aoFechar, rodape, conversa, focarConversa = false, comNomes = false }: {
    s: PedidoParaVer; visao: 'publica' | 'setor'; doErp?: boolean; aoFechar: () => void; rodape?: ReactNode;
    conversa?: OndeConversa; focarConversa?: boolean;
    /** Quem pediu, pela conta: vê quem está fazendo e o histórico, com os nomes. */
    comNomes?: boolean;
}) {
    const { p } = usePaletas();
    const doSetor = visao === 'setor';
    const veNomes = doSetor || comNomes;
    const fazendo = veNomes ? (s.pessoa?.nome ?? s.fazendo ?? null) : null;
    const itens = doErp ? itensDoErp(s.descricao) : null;
    const concluida = s.status === 'resolvida' || s.status === 'recusada';
    // Só o número de cada loja: "2, 12", ou "Todas as lojas".
    const lojas = !s.lojas ? null : s.lojas.todas ? 'Todas as lojas' : (s.lojas.lojas.map(numeroDaLoja).join(', ') || null);

    const dados: { rotulo: string; valor: ReactNode }[] = [
        { rotulo: 'Pedido por', valor: <>{s.solicitante}{s.daConta && <span style={{ color: p.MUTED }}> · conta do sistema</span>}</> },
        // Pedido feito antes da escolha de lojas não tem loja: a linha não aparece.
        ...(lojas ? [{ rotulo: s.lojas?.todas ? 'Lojas' : (s.lojas?.lojas.length === 1 ? 'Loja' : 'Lojas'), valor: lojas }] : []),
        { rotulo: 'Para quem', valor: s.paraVoce ? 'Você' : (s.paraQuem ?? 'Qualquer pessoa do setor') },
        ...(veNomes ? [{ rotulo: 'Quem está fazendo', valor: fazendo ?? '—' }] : []),
        { rotulo: 'Feito em', valor: <>{dataHora(s.criadaEm)} <span style={{ color: p.MUTED }}>({haQuanto(s.criadaEm)})</span></> },
        { rotulo: 'Começou em', valor: s.assumidaEm ? dataHora(s.assumidaEm) : '—' },
        { rotulo: concluida ? (s.status === 'recusada' ? 'Recusado em' : 'Resolvido em') : 'Concluído em', valor: s.concluidaEm ? dataHora(s.concluidaEm) : '—' },
    ];

    return (
        <Dialogo largo titulo={s.tipo ?? 'Pedido'} aoFechar={aoFechar}
            subtitulo={<>{s.setor ?? ''} · <span className="font-mono">{s.codigoLegivel}</span></>}>
            <div className="flex flex-wrap items-center gap-2">
                <ChipPrioridade prioridade={s.prioridade} />
                <ChipStatus status={s.status} visao={visao}>{s.status === 'em_andamento' && fazendo ? `Fazendo: ${fazendo}` : undefined}</ChipStatus>
                {s.paraVoce && <span className="text-xs font-semibold" style={{ color: p.ACCENT }}>Para você</span>}
            </div>

            <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                {dados.map(d => (
                    <div key={d.rotulo} className="min-w-0">
                        <dt className="text-xs font-medium" style={{ color: p.MUTED }}>{d.rotulo}</dt>
                        <dd className="mt-0.5 break-words" style={{ color: p.TEXT }}>{d.valor}</dd>
                    </div>
                ))}
            </dl>

            <section aria-label="Descrição">
                <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-xs font-medium" style={{ color: p.MUTED }}>
                        {itens ? `Itens para o ERP · ${itens.length} ${itens.length === 1 ? 'item' : 'itens'}` : 'Descrição'}
                    </h3>
                    <BotaoCopiar texto={s.descricao} rotulo={itens ? 'Copiar os itens' : 'Copiar o texto'} />
                </div>
                {itens ? (
                    <div className="max-h-[50vh] overflow-auto rounded-lg" style={{ border: `1px solid ${p.BORDER}` }}>
                        <table className="w-full text-sm">
                            <thead className="sticky top-0" style={{ background: p.BG }}>
                                <tr className="text-left text-xs" style={{ color: p.MUTED }}>
                                    <th className="w-12 px-3 py-2 font-medium">#</th>
                                    <th className="px-3 py-2 font-medium">Código</th>
                                    <th className="px-3 py-2 text-right font-medium">Quantidade</th>
                                </tr>
                            </thead>
                            <tbody className="font-mono tabular-nums" style={{ color: p.TEXT }}>
                                {itens.map((x, i) => (
                                    <tr key={i} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <td className="px-3 py-1.5 text-xs" style={{ color: p.MUTED }}>{i + 1}</td>
                                        <td className="px-3 py-1.5">{x.codigo}</td>
                                        <td className="px-3 py-1.5 text-right">{x.quantidade}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <p className={`whitespace-pre-wrap break-words rounded-lg px-4 py-3 text-base leading-relaxed ${doErp ? 'font-mono tabular-nums' : ''}`}
                        style={{ background: p.BG, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                        {s.descricao}
                    </p>
                )}
            </section>

            {s.resposta && (concluida || doSetor) && (
                <section className="rounded-lg px-4 py-3 text-sm" style={{ background: p.BG, color: p.TEXT }}>
                    <h3 className="text-xs font-medium" style={{ color: p.MUTED }}>{s.status === 'recusada' ? 'Motivo do setor' : 'Resposta do setor'}</h3>
                    <p className="mt-1 whitespace-pre-wrap break-words">{s.resposta}</p>
                </section>
            )}

            {veNomes && s.eventos && s.eventos.length > 0 && (
                <section aria-label="Histórico">
                    <h3 className="mb-1.5 text-xs font-medium" style={{ color: p.MUTED }}>Histórico</h3>
                    <ol className="space-y-1.5 border-l pl-4 text-sm" style={{ borderColor: p.BORDER }}>
                        {s.eventos.map((e, i) => (
                            <li key={i} style={{ color: p.MUTED }}>
                                <span className="tabular-nums">{dataHora(e.em)}</span> ·{' '}
                                <span style={{ color: p.TEXT }}>
                                    {ROTULO_DO_EVENTO[e.tipo] ?? e.tipo}
                                    {e.tipo === 'criada' ? `, por ${s.solicitante}` : e.pessoa ? `: ${e.pessoa}` : ''}
                                </span>
                                {e.texto && <span className="block whitespace-pre-wrap pl-2">“{e.texto}”</span>}
                            </li>
                        ))}
                    </ol>
                </section>
            )}

            {conversa && (
                <div className="pt-1" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                    <div className="pt-3"><ConversaDoPedido onde={conversa} focar={focarConversa} /></div>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-end gap-2 pt-1">
                {rodape}
                <Botao onClick={aoFechar}>Fechar</Botao>
            </div>
        </Dialogo>
    );
}
