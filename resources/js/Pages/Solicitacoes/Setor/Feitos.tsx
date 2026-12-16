import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { classeEntrada, estiloEntrada, LinkBotao, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import LayoutDoSetor, { SetorDoPainel } from '@/Components/solicitacoes/LayoutDoSetor';
import DetalhesDoPedido, { CARTAO_CLICAVEL, cliqueNoCartao, TituloQueAbre } from '@/Components/solicitacoes/DetalhesDoPedido';
import { BotaoDaConversa, codigoParaAbrir } from '@/Components/solicitacoes/Conversa';
import { FiltroDePessoas } from '@/Components/solicitacoes/FiltroDePessoas';
import { ChipPrioridade, ChipStatus, estiloDoCartao, MAIS, SeloDaDemora, SeloDasLojas, useRelogio } from '@/Components/solicitacoes/ui';
import { dataHora, PedidoFeitoPeloSetor, PessoaDoFiltro, StatusSolicitacao } from '@/lib/solicitacoes';

/**
 * "Feitos pelo setor" (pedido do Samuell, 16/12/2026): os pedidos que as
 * pessoas do setor fizeram a OUTROS setores, só para ver, com o filtro por
 * quem do setor pediu.
 *
 * Contam os pedidos feitos no computador conectado com a senha do setor (o
 * formulário pede "Quem está pedindo?") e os feitos com a conta do sistema
 * ligada a alguém do setor, inclusive os de antes desta tela. Como para quem
 * pediu, aparece a situação e a resposta, nunca quem está fazendo no outro
 * setor.
 *
 * Cada pedido tem os comentários: aqui o setor escreve como quem pediu,
 * dizendo qual pessoa do setor está escrevendo.
 */

type Aba = 'abertas' | 'resolvidas' | 'recusadas' | 'todas';

interface Props {
    setor: SetorDoPainel;
    aba: Aba;
    busca: string;
    pessoa: number | null;
    pessoasDoFiltro: PessoaDoFiltro[];
    contagens: Record<StatusSolicitacao, number>;
    pedidos: { dados: PedidoFeitoPeloSetor[]; pagina: number; paginas: number; total: number };
    ultimaId: number;
}

export default function Feitos({ setor, aba, busca, pessoa, pessoasDoFiltro, contagens, pedidos, ultimaId }: Props) {
    const { p } = usePaletas();
    const [termo, setTermo] = useState(busca);
    const primeira = useRef(true);

    const irPara = (params: { aba?: Aba; busca?: string; pessoa?: number | null; page?: number }) => {
        const dados = { aba, busca: termo || undefined, pessoa, ...params };
        router.get(route('solicitacoes.setor.feitos'), { ...dados, aba: dados.aba === 'todas' ? undefined : dados.aba, pessoa: dados.pessoa ?? undefined },
            { preserveState: true, preserveScroll: true, replace: true });
    };

    // Busca enquanto digita, com uma pausa para não consultar a cada letra.
    useEffect(() => {
        if (primeira.current) { primeira.current = false; return; }
        const t = window.setTimeout(() => irPara({ busca: termo || undefined, page: 1 }), 350);
        return () => window.clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [termo]);

    const total = contagens.aberta + contagens.em_andamento + contagens.resolvida + contagens.recusada;
    const abas: { id: Aba; rotulo: string; n?: number }[] = [
        { id: 'todas', rotulo: 'Todas', n: total },
        { id: 'abertas', rotulo: 'Em aberto', n: contagens.aberta + contagens.em_andamento },
        { id: 'resolvidas', rotulo: 'Resolvidas', n: contagens.resolvida },
        { id: 'recusadas', rotulo: 'Recusadas', n: contagens.recusada },
    ];
    const nomeDaPessoa = pessoasDoFiltro.find(x => x.id === pessoa)?.nome;
    const vazio = busca
        ? 'Nenhum pedido encontrado com essa busca.'
        : pessoa !== null ? `Nenhum pedido de ${nomeDaPessoa ?? 'dessa pessoa'} aqui.`
        : aba === 'todas' ? 'O setor ainda não fez pedidos a outros setores (ou foram feitos sem a senha do setor e sem uma conta ligada ao setor).'
        : 'Nenhum pedido aqui.';

    return (
        <LayoutDoSetor setor={setor} titulo="Feitos pelo setor" pagina="feitos" ultimaId={ultimaId}>
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Feitos pelo setor</h1>
                    <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                        Os pedidos que as pessoas do setor {setor.nome} fizeram a outros setores: os feitos neste computador com a senha do
                        setor e os feitos com a conta do sistema de alguém do setor.
                    </p>
                </div>
                <LinkBotao href={route('solicitacoes.publico.setores')} primario icone={MAIS}>Nova solicitação</LinkBotao>
            </header>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-1 rounded-lg p-1" role="tablist" aria-label="Situação" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {abas.map(a => {
                        const ativa = a.id === aba;
                        return (
                            <button key={a.id} type="button" role="tab" aria-selected={ativa} onClick={() => irPara({ aba: a.id, page: 1 })}
                                className="flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                                style={ativa ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED }}>
                                {a.rotulo}
                                {a.n !== undefined && a.n > 0 && (
                                    <span className="rounded-full px-1.5 text-[11px] tabular-nums" style={ativa ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{a.n}</span>
                                )}
                            </button>
                        );
                    })}
                </div>
                <input type="search" value={termo} onChange={e => setTermo(e.target.value)} placeholder="Buscar por nome, texto ou código"
                    aria-label="Buscar pedido" className={`${classeEntrada} sm:max-w-xs`} style={estiloEntrada(p)} />
            </div>

            <FiltroDePessoas pessoas={pessoasDoFiltro} valor={pessoa} onChange={v => irPara({ pessoa: v, page: 1 })}
                explicacao={nome => `Os pedidos que ${nome} fez a outros setores.`} />

            {pedidos.dados.length === 0 ? (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}><Vazio>{vazio}</Vazio></div>
            ) : (
                <ul className="space-y-2.5">
                    {pedidos.dados.map(s => <PedidoFeito key={s.codigo} s={s} />)}
                </ul>
            )}

            {pedidos.paginas > 1 && (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <Paginacao pagina={pedidos.pagina} totalPaginas={pedidos.paginas} onPagina={n => irPara({ page: n })} texto={`${pedidos.total} pedidos`} />
                </div>
            )}
        </LayoutDoSetor>
    );
}

/** Um pedido que o setor fez, só para ver: para que setor, quem do setor pediu, em que pé está. */
function PedidoFeito({ s }: { s: PedidoFeitoPeloSetor }) {
    const { p } = usePaletas();
    const [inteiro, setInteiro] = useState(false);
    const [vendo, setVendo] = useState<false | 'pedido' | 'conversa'>(() => (codigoParaAbrir() === s.codigo ? 'conversa' : false));
    const longo = s.descricao.length > 240 || s.descricao.split('\n').length > 3;
    const concluida = s.status === 'resolvida' || s.status === 'recusada';
    // A cor do cartão é a da demora (amarelo → laranja → vermelho); pronto fica verde.
    const agora = useRelogio();

    return (
        <li className={`rounded-xl ${CARTAO_CLICAVEL}`} onClick={cliqueNoCartao(() => setVendo('pedido'))} style={estiloDoCartao(s, p, agora)}>
            <div className="space-y-2 px-4 py-3 sm:px-5">
                <div className="flex flex-wrap items-center gap-2">
                    <ChipPrioridade prioridade={s.prioridade} compacto />
                    <ChipStatus status={s.status} visao="publica" />
                    <TituloQueAbre onClick={() => setVendo('pedido')}>{`Para ${s.setor ?? 'outro setor'}${s.tipo ? ` · ${s.tipo}` : ''}`}</TituloQueAbre>
                    <SeloDasLojas lojas={s.lojas} />
                    <span className="ml-auto"><SeloDaDemora criadaEm={s.criadaEm} status={s.status} agora={agora} /></span>
                </div>

                <div>
                    <p className={`whitespace-pre-wrap break-words text-sm ${longo && !inteiro ? 'line-clamp-3' : ''}`} style={{ color: p.TEXT }}>{s.descricao}</p>
                    {longo && (
                        <button type="button" onClick={() => setInteiro(v => !v)} className="mt-1 text-xs font-medium" style={{ color: p.ACCENT }}>
                            {inteiro ? 'Mostrar menos' : 'Ler tudo'}
                        </button>
                    )}
                </div>

                {concluida && s.resposta && (
                    <div className="rounded-lg px-3 py-2 text-sm" style={{ background: p.BG, color: p.TEXT }}>
                        <span className="block text-xs font-medium" style={{ color: p.MUTED }}>{s.status === 'recusada' ? 'Motivo do setor' : 'Resposta do setor'}</span>
                        <span className="whitespace-pre-wrap">{s.resposta}</span>
                    </div>
                )}

                <p className="flex flex-wrap items-center gap-x-2 text-xs" style={{ color: p.MUTED }}>
                    <span>Pedido por <strong className="font-medium" style={{ color: p.TEXT }}>{s.quemPediu ?? s.solicitante}</strong></span>
                    {s.paraQuem && <span>· para <strong className="font-medium" style={{ color: p.TEXT }}>{s.paraQuem}</strong></span>}
                    <span className="font-mono">{s.codigoLegivel}</span>
                    <span>{dataHora(s.criadaEm)}</span>
                    <span className="ml-auto flex flex-wrap items-center gap-3">
                        <BotaoDaConversa resumo={s.conversa} lado="quem_pediu" onClick={() => setVendo('conversa')} />
                        <Link href={route('solicitacoes.publico.acompanhar', s.codigo)} className="font-medium" style={{ color: p.ACCENT }}>Acompanhar</Link>
                    </span>
                </p>
            </div>
            {vendo && (
                <DetalhesDoPedido s={s} visao="publica" aoFechar={() => setVendo(false)}
                    conversa={{ tipo: 'publico', codigo: s.codigo }} focarConversa={vendo === 'conversa'}
                    rodape={<LinkBotao href={route('solicitacoes.publico.acompanhar', s.codigo)}>Abrir a página do pedido</LinkBotao>} />
            )}
        </li>
    );
}
