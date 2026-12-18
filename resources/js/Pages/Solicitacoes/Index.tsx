import { useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Botao, classeEntrada, estiloEntrada, ICONES, LinkBotao, Pagina, Paginacao, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import FormularioDoPedido, { DadosDoFormulario } from '@/Components/solicitacoes/FormularioDoPedido';
import DetalhesDoPedido, { CARTAO_CLICAVEL, cliqueNoCartao, TituloQueAbre } from '@/Components/solicitacoes/DetalhesDoPedido';
import { BotaoDaConversa, codigoParaAbrir, OndeConversa } from '@/Components/solicitacoes/Conversa';
import { BarraDoErp } from '@/Components/solicitacoes/Erp';
import { FiltroDeTipos, ValorDoTipo } from '@/Components/solicitacoes/FiltroDeTipos';
import { FiltroDeLojas } from '@/Components/solicitacoes/FiltroDeLojas';
import { ChipPrioridade, ChipStatus, Dialogo, estiloDoCartao, SeloDaDemora, SeloDasLojas, useRelogio } from '@/Components/solicitacoes/ui';
import DesfazerPedido from '@/Components/solicitacoes/DesfazerPedido';
import { dataHora, EventoSolicitacao, LojaDoFiltro, ResumoDoErp, SolicitacaoPublica, StatusSolicitacao, TipoDoFiltro } from '@/lib/solicitacoes';

/**
 * Solicitações, dentro do sistema: pedir algo a um setor e acompanhar os
 * pedidos. Três listas (quem está na lista de um setor, com a conta ligada,
 * vê as três; as outras contas, só a primeira):
 *
 *   • Feitos por mim: os pedidos feitos com a conta;
 *   • Para mim: os pedidos em que quem pediu escolheu esta pessoa, e os que
 *     ela está fazendo;
 *   • Fila do setor: todos os pedidos do setor dela, só para ver (assumir e
 *     resolver é na fila do setor, com a senha do setor).
 *
 * Cada lista tem os filtros da fila do setor: situação, tipo (os mais pedidos
 * primeiro) e busca. Nas listas do setor, filtrada por um tipo do ERP, baixa o
 * .txt com os itens dos pedidos, de uma loja só (aparece o filtro por loja).
 *
 * Cada pedido tem os comentários: nos próprios pedidos, a pessoa escreve como
 * quem pediu; nas listas do setor, como a pessoa do setor ligada à conta.
 *
 * Tudo numa tela só (18/12/2026: "o fluxo está chato e complexo"): o "Novo
 * pedido" abre o formulário do setor numa janela aqui mesmo; enviado, o pedido
 * aparece na lista já aberto (?abrir=código&novo=1). A janela do pedido junta a
 * situação, a descrição, quem está fazendo, o histórico e os comentários; não
 * há mais o "Acompanhar" que levava para a página pública do pedido.
 */

type Ver = 'meus' | 'para-mim' | 'fila';
type Aba = 'abertas' | 'resolvidas' | 'recusadas' | 'todas';

interface PedidoDaLista extends SolicitacaoPublica {
    /** Só nas listas do setor ("Para mim" e a fila). */
    id?: number;
    tipoId: number | null;
    paraVoce: boolean;
    fazendo: string | null;
    /** Só nas listas do setor ("Para mim" e a fila). */
    daConta?: boolean;
    eventos?: EventoSolicitacao[];
}

interface Props {
    setores: { nome: string; slug: string }[];
    setorLogado: { id: number; nome: string; abertas: number } | null;
    noSetor: { setor: string } | null;
    ver: Ver;
    visoes: { id: Ver; abertas: number }[];
    filtros: { aba: Aba; busca: string; tipo: ValorDoTipo; loja?: number | null };
    contagens: Record<StatusSolicitacao, number>;
    tipos: TipoDoFiltro[];
    erp: ResumoDoErp | null;
    /** No tipo do ERP (listas do setor): as lojas do filtro. */
    lojasDoFiltro?: LojaDoFiltro[] | null;
    pedidos: { dados: PedidoDaLista[]; pagina: number; paginas: number; total: number };
}

const ROTULO_DA_VISAO: Record<Ver, string> = { meus: 'Feitos por mim', 'para-mim': 'Para mim', fila: 'Fila do setor' };

/** Voltou do "Novo pedido" (?novo=1): o pedido abre na janela do pedido, não na conversa. */
const pedidoNovo = () => { try { return new URLSearchParams(window.location.search).get('novo') === '1'; } catch { return false; } };

export default function Index({ setores, setorLogado, noSetor, ver, visoes, filtros, contagens, tipos, erp, lojasDoFiltro, pedidos }: Props) {
    const { p } = usePaletas();
    const can = usePermissoes();

    const [novo, setNovo] = useState(false);
    const podePedir = setores.length > 0;

    return (
        <AuthenticatedLayout>
            <Head title="Solicitações" />
            <Pagina largo>
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Solicitações</h1>
                        <p className="mt-1 max-w-2xl text-sm" style={{ color: p.MUTED }}>
                            Peça algo a outro setor e acompanhe aqui mesmo: cada pedido mostra em que pé está, o histórico e os comentários.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {can.gerenciarSolicitacoes && (
                            <>
                                <LinkBotao href={route('solicitacoes.todas.index')}>Todas as solicitações</LinkBotao>
                                <LinkBotao href={route('solicitacoes.setores.index')}>Setores e senhas</LinkBotao>
                                <LinkBotao href={route('solicitacoes.lojas.index')}>Lojas</LinkBotao>
                            </>
                        )}
                        {podePedir && <Botao primario icone={ICONES.mais} onClick={() => setNovo(true)}>Novo pedido</Botao>}
                    </div>
                </header>

                {!podePedir && (
                    <p className="rounded-lg px-4 py-3 text-sm" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}`, color: p.MUTED }}>
                        Nenhum setor recebe pedidos ainda.{can.gerenciarSolicitacoes && ' Crie o primeiro em “Setores e senhas”.'}
                    </p>
                )}

                {/* Quem atende pedidos: uma faixa só, com o caminho para a fila do setor. */}
                {(setorLogado || noSetor) && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg px-4 py-3 text-sm"
                        style={{ background: p.ACCENT + '12', border: `1px solid ${p.ACCENT}40`, color: p.TEXT }}>
                        {setorLogado ? (
                            <span>
                                Este navegador está conectado como o setor <strong>{setorLogado.nome}</strong>
                                <span style={{ color: p.MUTED }}> · {setorLogado.abertas === 0 ? 'nenhum pedido na fila' : setorLogado.abertas === 1 ? '1 pedido na fila' : `${setorLogado.abertas} pedidos na fila`}</span>
                            </span>
                        ) : (
                            <span>
                                Você atende pedidos do setor <strong>{noSetor!.setor}</strong>. Os pedidos para você chegam em qualquer tela; para assumir e resolver, entre na fila do setor.
                            </span>
                        )}
                        <LinkBotao href={setorLogado ? route('solicitacoes.setor.painel') : route('solicitacoes.setor.entrar')} primario={!!setorLogado}>
                            {setorLogado ? 'Abrir a fila do setor' : 'Entrar como setor'}
                        </LinkBotao>
                    </div>
                )}

                <ListaDePedidos ver={ver} visoes={visoes} noSetor={noSetor} filtros={filtros} contagens={contagens}
                    tipos={tipos} erp={erp} lojasDoFiltro={lojasDoFiltro} pedidos={pedidos} setorLogado={!!setorLogado && setorLogado.nome === noSetor?.setor}
                    aoPedir={podePedir ? () => setNovo(true) : undefined} />

                {!setorLogado && !noSetor && (
                    <p className="text-xs" style={{ color: p.MUTED }}>
                        Atende pedidos de um setor? <Link href={route('solicitacoes.setor.entrar')} className="font-medium underline" style={{ color: p.ACCENT }}>Entrar como setor</Link>
                    </p>
                )}
            </Pagina>

            {novo && <NovoPedido setores={setores} aoFechar={() => setNovo(false)} />}
        </AuthenticatedLayout>
    );
}

/**
 * "Novo pedido": escolher o setor (se houver mais de um) e preencher o
 * formulário dele, numa janela, sem sair da tela. Enviado, o servidor volta
 * para esta tela com o pedido novo aberto.
 */
function NovoPedido({ setores, aoFechar }: { setores: { nome: string; slug: string }[]; aoFechar: () => void }) {
    const { p } = usePaletas();
    const [slug, setSlug] = useState<string | null>(setores.length === 1 ? setores[0].slug : null);
    const [dados, setDados] = useState<DadosDoFormulario | null>(null);
    const [erro, setErro] = useState(false);
    const [tentativa, setTentativa] = useState(0);

    useEffect(() => {
        setDados(null);
        setErro(false);
        if (!slug) return;
        let vivo = true;
        window.axios.get(route('solicitacoes.novo', slug))
            .then(r => { if (vivo) setDados(r.data); })
            .catch(() => { if (vivo) setErro(true); });
        return () => { vivo = false; };
    }, [slug, tentativa]);

    const nome = dados?.setor.nome ?? setores.find(x => x.slug === slug)?.nome;

    return (
        <Dialogo largo titulo={slug && nome ? `Novo pedido para ${nome}` : 'Novo pedido'} aoFechar={aoFechar}
            subtitulo={slug ? undefined : 'Escolha o setor que vai atender.'}>
            {!slug ? (
                <ul className="grid gap-2 sm:grid-cols-2">
                    {setores.map(x => (
                        <li key={x.slug}>
                            <button type="button" onClick={() => setSlug(x.slug)}
                                className="flex w-full items-center justify-between gap-3 rounded-lg px-4 py-3 text-left text-sm font-medium transition-opacity hover:opacity-85"
                                style={{ background: p.BG, border: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                {x.nome}
                                <span aria-hidden style={{ color: p.MUTED }}>›</span>
                            </button>
                        </li>
                    ))}
                </ul>
            ) : erro ? (
                <div className="space-y-3 text-sm" style={{ color: p.TEXT }}>
                    <p>Não foi possível abrir o formulário deste setor. Confira a internet e tente de novo.</p>
                    <div className="flex gap-2">
                        <Botao primario onClick={() => setTentativa(t => t + 1)}>Tentar de novo</Botao>
                        {setores.length > 1 && <Botao onClick={() => setSlug(null)}>Escolher outro setor</Botao>}
                    </div>
                </div>
            ) : !dados ? (
                <p className="py-6 text-center text-sm" style={{ color: p.MUTED }}>Abrindo o formulário…</p>
            ) : (
                <FormularioDoPedido {...dados} naLista
                    rodape={(
                        <>
                            {setores.length > 1 && <Botao onClick={() => setSlug(null)}>Trocar o setor</Botao>}
                            <Botao onClick={aoFechar}>Cancelar</Botao>
                        </>
                    )} />
            )}
        </Dialogo>
    );
}

/**
 * As listas de pedidos da conta, com as abas (Feitos por mim, Para mim, Fila do
 * setor), a situação, o tipo e a busca.
 */
function ListaDePedidos({ ver, visoes, noSetor, filtros, contagens, tipos, erp, lojasDoFiltro, pedidos, setorLogado, aoPedir }: Omit<Props, 'setores' | 'setorLogado'> & { setorLogado: boolean; aoPedir?: () => void }) {
    const { p } = usePaletas();
    const [termo, setTermo] = useState(filtros.busca);
    const primeira = useRef(true);
    const doSetor = ver !== 'meus';

    const loja = filtros.loja ?? null;
    const irPara = (params: Partial<{ ver: Ver; aba: Aba; tipo: ValorDoTipo; loja: number | null; busca: string; page: number }>) => {
        // Trocar de lista começa do zero: situação, tipo e busca de cada lista são
        // outros, e a tela monta de novo (a busca digitada não vai junto).
        const outraLista = !!params.ver && params.ver !== ver;
        const dados = outraLista
            ? { ver: params.ver }
            : { ver, aba: filtros.aba, tipo: filtros.tipo, loja, busca: termo, ...params };
        router.get(route('solicitacoes.index'), {
            ver: dados.ver === 'meus' ? undefined : dados.ver,
            aba: 'aba' in dados ? dados.aba : undefined,
            tipo: 'tipo' in dados ? dados.tipo ?? undefined : undefined,
            loja: 'loja' in dados ? dados.loja ?? undefined : undefined,
            busca: 'busca' in dados ? dados.busca || undefined : undefined,
            page: 'page' in dados ? dados.page : undefined,
        }, { preserveState: !outraLista, preserveScroll: true, replace: true });
    };

    // Busca enquanto digita, com uma pausa para não consultar a cada letra.
    useEffect(() => {
        if (primeira.current) { primeira.current = false; return; }
        const t = window.setTimeout(() => irPara({ busca: termo, page: 1 }), 350);
        return () => window.clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [termo]);

    const tiposDoErp = new Set(tipos.filter(t => t.erp).map(t => t.id));
    const abas: { id: Aba; rotulo: string; n?: number }[] = [
        { id: 'abertas', rotulo: 'Em aberto', n: contagens.aberta + contagens.em_andamento },
        { id: 'resolvidas', rotulo: 'Resolvidas', n: contagens.resolvida },
        { id: 'recusadas', rotulo: 'Recusadas', n: contagens.recusada },
        { id: 'todas', rotulo: 'Todas' },
    ];
    const explicacao: Record<Ver, string> = {
        meus: 'Os pedidos que você fez com a sua conta.',
        'para-mim': `Os pedidos ao setor ${noSetor?.setor ?? ''} em que quem pediu escolheu você, e os que você está fazendo.`,
        fila: `Todos os pedidos ao setor ${noSetor?.setor ?? ''}, só para ver. Para assumir e resolver, abra a fila do setor.`,
    };
    const vazio = filtros.busca
        ? 'Nenhum pedido encontrado com essa busca.'
        : loja !== null ? `Nenhum pedido desse tipo para a loja ${loja} aqui.`
        : filtros.tipo !== null ? 'Nenhum pedido desse tipo aqui.'
            : ver === 'meus' && filtros.aba === 'todas' ? 'Os pedidos que você fizer com a sua conta aparecem aqui.'
                : 'Nenhum pedido aqui.';

    return (
        <section id="pedidos" className="scroll-mt-20 space-y-3" aria-label="Pedidos">
            {visoes.length > 1 ? (
                <div className="flex flex-wrap gap-1 rounded-lg p-1" role="tablist" aria-label="Lista" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {visoes.map(v => {
                        const ativa = v.id === ver;
                        return (
                            <button key={v.id} type="button" role="tab" aria-selected={ativa} onClick={() => irPara({ ver: v.id })}
                                className="flex flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-md px-3 py-2 text-sm font-semibold transition-colors"
                                style={ativa ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED }}>
                                {ROTULO_DA_VISAO[v.id]}
                                {v.abertas > 0 && (
                                    <span className="rounded-full px-1.5 text-[11px] tabular-nums" title="Em aberto"
                                        style={ativa ? { background: '#ffffff33' } : { background: p.BORDER, color: p.TEXT }}>{v.abertas}</span>
                                )}
                            </button>
                        );
                    })}
                </div>
            ) : (
                <h2 className="text-base font-semibold" style={{ color: p.TEXT }}>Meus pedidos</h2>
            )}
            <p className="text-sm" style={{ color: p.MUTED }}>{explicacao[ver]}</p>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-1 rounded-lg p-1" role="tablist" aria-label="Situação" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {abas.map(a => {
                        const ativa = a.id === filtros.aba;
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

            {/* Trocar o tipo tira a loja: o filtro por loja é do tipo do ERP. */}
            <FiltroDeTipos tipos={tipos} valor={filtros.tipo} onChange={v => irPara({ tipo: v, loja: null, page: 1 })} />

            {erp && doSetor && lojasDoFiltro && <FiltroDeLojas lojas={lojasDoFiltro} valor={loja} onChange={v => irPara({ loja: v, page: 1 })} />}

            {erp && doSetor && (
                <BarraDoErp erp={erp} href={route('solicitacoes.erp', { ver, aba: filtros.aba, tipo: filtros.tipo ?? undefined, loja: loja ?? undefined, busca: filtros.busca || undefined })} />
            )}

            {pedidos.dados.length === 0 ? (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <Vazio>{vazio}</Vazio>
                    {ver === 'meus' && !filtros.busca && filtros.tipo === null && aoPedir && (
                        <div className="-mt-4 flex justify-center pb-6"><Botao primario icone={ICONES.mais} onClick={aoPedir}>Novo pedido</Botao></div>
                    )}
                </div>
            ) : (
                <ul className="space-y-2.5">
                    {pedidos.dados.map(s => <Pedido key={s.codigo} s={s} doSetor={doSetor} doErp={s.tipoId !== null && tiposDoErp.has(s.tipoId)} />)}
                </ul>
            )}

            {pedidos.paginas > 1 && (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <Paginacao pagina={pedidos.pagina} totalPaginas={pedidos.paginas} onPagina={n => irPara({ page: n })} texto={`${pedidos.total} pedidos`} />
                </div>
            )}

            {doSetor && (
                <div className="flex flex-wrap items-center gap-2">
                    <LinkBotao href={route('solicitacoes.setor.painel')}>
                        {setorLogado ? 'Abrir a fila do setor' : 'Abrir a fila do setor para assumir e resolver (pede a senha do setor)'}
                    </LinkBotao>
                </div>
            )}
        </section>
    );
}

/**
 * Um pedido da lista, só para ver. Nos próprios pedidos, o que quem pediu vê
 * (com o link para acompanhar); nas listas do setor, também quem está fazendo
 * e para quem é.
 */
function Pedido({ s, doSetor, doErp }: { s: PedidoDaLista; doSetor: boolean; doErp: boolean }) {
    const { p } = usePaletas();
    const [inteiro, setInteiro] = useState(false);
    // O aviso de comentário novo abre a lista já com a conversa deste pedido aberta;
    // o pedido que acabou de ser enviado (?novo=1) abre a janela do pedido.
    const [vendo, setVendo] = useState<false | 'pedido' | 'conversa'>(() => (codigoParaAbrir() === s.codigo ? (pedidoNovo() ? 'pedido' : 'conversa') : false));
    const longo = s.descricao.length > 240 || s.descricao.split('\n').length > 3;
    const titulo = doSetor ? (s.tipo ?? 'Pedido') : `${s.setor ?? ''}${s.tipo ? ` · ${s.tipo}` : ''}`;
    // Nos próprios pedidos, escreve como quem pediu (pelo código); nas listas do setor, como a pessoa do setor.
    const conversa: OndeConversa = doSetor && s.id ? { tipo: 'conta', id: s.id } : { tipo: 'publico', codigo: s.codigo };
    const concluida = s.status === 'resolvida' || s.status === 'recusada';
    // A cor do cartão é a da demora (amarelo → laranja → vermelho); "Para você" fica no texto.
    const agora = useRelogio();

    return (
        <li className={`rounded-xl ${CARTAO_CLICAVEL}`} onClick={cliqueNoCartao(() => setVendo('pedido'))} style={estiloDoCartao(s, p, agora)}>
            <div className="space-y-2 px-4 py-3 sm:px-5">
                <div className="flex flex-wrap items-center gap-2">
                    <ChipPrioridade prioridade={s.prioridade} compacto />
                    <ChipStatus status={s.status} visao={doSetor ? 'setor' : 'publica'}>
                        {s.status === 'em_andamento' && s.fazendo ? `Fazendo: ${s.fazendo}` : undefined}
                    </ChipStatus>
                    <TituloQueAbre onClick={() => setVendo('pedido')}>{titulo}</TituloQueAbre>
                    {doSetor && (s.paraVoce || s.paraQuem) && (
                        <span className="text-xs font-medium" style={{ color: s.paraVoce ? p.ACCENT : p.MUTED }}>{s.paraVoce ? 'Para você' : `Para ${s.paraQuem}`}</span>
                    )}
                    <SeloDasLojas lojas={s.lojas} />
                    <span className="ml-auto"><SeloDaDemora criadaEm={s.criadaEm} status={s.status} agora={agora} /></span>
                </div>

                <div>
                    <p className={`whitespace-pre-wrap break-words text-sm ${doErp ? 'font-mono tabular-nums' : ''} ${longo && !inteiro ? 'line-clamp-3' : ''}`} style={{ color: p.TEXT }}>{s.descricao}</p>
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
                    {doSetor && <span>Pedido por <strong className="font-medium" style={{ color: p.TEXT }}>{s.solicitante}</strong></span>}
                    {!doSetor && s.paraQuem && <span>Para <strong className="font-medium" style={{ color: p.TEXT }}>{s.paraQuem}</strong></span>}
                    <span className="font-mono">{s.codigoLegivel}</span>
                    <span>{dataHora(s.criadaEm)}</span>
                    <span className="ml-auto flex flex-wrap items-center gap-3">
                        <BotaoDaConversa resumo={s.conversa} lado={doSetor ? 'setor' : 'quem_pediu'} onClick={() => setVendo('conversa')} />
                        {/* Ninguém do setor pegou ainda: dá para desfazer (não há editar). */}
                        {!doSetor && <DesfazerPedido codigo={s.codigo} codigoLegivel={s.codigoLegivel} setor={s.setor} pode={s.status === 'aberta'} voltarParaLista compacto />}
                        <button type="button" onClick={() => setVendo('pedido')} className="font-medium" style={{ color: p.ACCENT }}
                            title="Abrir o pedido: situação, histórico e comentários">
                            Abrir
                        </button>
                    </span>
                </p>
            </div>
            {vendo && (
                <DetalhesDoPedido s={s} visao={doSetor ? 'setor' : 'publica'} comNomes doErp={doErp} aoFechar={() => setVendo(false)}
                    conversa={conversa} focarConversa={vendo === 'conversa'}
                    rodape={!doSetor && <DesfazerPedido codigo={s.codigo} codigoLegivel={s.codigoLegivel} setor={s.setor} pode={s.status === 'aberta'} voltarParaLista />} />
            )}
        </li>
    );
}
