import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, LinkBotao, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import LayoutDoSetor, { SetorDoPainel } from '@/Components/solicitacoes/LayoutDoSetor';
import DetalhesDoPedido, { CARTAO_CLICAVEL, cliqueNoCartao, TituloQueAbre } from '@/Components/solicitacoes/DetalhesDoPedido';
import { BotaoDaConversa, codigoParaAbrir } from '@/Components/solicitacoes/Conversa';
import { BarraDoErp } from '@/Components/solicitacoes/Erp';
import { FiltroDeTipos, ValorDoTipo } from '@/Components/solicitacoes/FiltroDeTipos';
import { FiltroDePessoas } from '@/Components/solicitacoes/FiltroDePessoas';
import { FiltroDeLojas } from '@/Components/solicitacoes/FiltroDeLojas';
import { BotaoCopiar, ChipPrioridade, ChipStatus, Contador, Dialogo, estiloDoCartao, MAIS, SeloDaDemora, SeloDasLojas, useQuemEsta, useRelogio } from '@/Components/solicitacoes/ui';
import { dataHora, LojaDoFiltro, Pessoa, PessoaDoFiltro, ResumoDoErp, ROTULO_DO_EVENTO, SolicitacaoDoSetor, StatusSolicitacao, TipoDoFiltro } from '@/lib/solicitacoes';

/**
 * A fila do setor: o que pediram, quem está fazendo, o que já foi resolvido.
 *
 *   Na fila  ──"Estou fazendo" + quem──▶  Fazendo  ──"Resolvido"──▶  Resolvida
 *
 * Quem está fazendo só aparece aqui (quem pediu vê só "em andamento").
 * Cada pedido mostra a prioridade (na cor dela) e, se quem pediu escolheu,
 * para quem é; na fila, urgente vem primeiro.
 *
 * Filtros: situação, tipo (os mais pedidos primeiro), pessoa do setor (o que
 * ela está fazendo ou fez e o que pediram para ela) e busca. Filtrada por um
 * tipo com o formato do ERP, a fila baixa o .txt com os itens dos pedidos dela,
 * de uma loja só: aparece o filtro por loja, e o arquivo sai da loja escolhida.
 *
 * O que o setor pediu a outros setores fica na aba "Feitos pelo setor".
 *
 * Cada pedido tem os comentários (o botão do balão abre a conversa com quem
 * pediu). O aviso de comentário novo abre a fila já no pedido (`?abrir=`).
 */

type Aba = 'abertas' | 'resolvidas' | 'recusadas' | 'todas';

interface Props {
    setor: SetorDoPainel;
    pessoas: Pessoa[];
    aba: Aba;
    busca: string;
    tipo: ValorDoTipo;
    pessoa: number | null;
    pessoasDoFiltro: PessoaDoFiltro[];
    /** No tipo do ERP: a loja escolhida e as lojas do filtro (o .txt sai de uma loja só). */
    loja: number | null;
    lojasDoFiltro: LojaDoFiltro[] | null;
    tipos: TipoDoFiltro[];
    erp: ResumoDoErp | null;
    contagens: Record<StatusSolicitacao, number>;
    solicitacoes: { dados: SolicitacaoDoSetor[]; pagina: number; paginas: number; total: number };
    ultimaId: number;
}

// A aba e a busca vêm junto com a lista: se a recarga do aviso ao vivo chegar
// depois do clique numa aba, a aba marcada e a lista continuam batendo.
const RECARREGAR = ['solicitacoes', 'contagens', 'pessoas', 'ultimaId', 'aba', 'busca', 'tipo', 'tipos', 'erp', 'pessoa', 'pessoasDoFiltro', 'loja', 'lojasDoFiltro'];

export default function Painel({ setor, pessoas, aba, busca, tipo, pessoa, pessoasDoFiltro, loja, lojasDoFiltro, tipos, erp, contagens, solicitacoes, ultimaId }: Props) {
    const { p } = usePaletas();
    const { admin } = useQuemEsta();
    const [termo, setTermo] = useState(busca);
    const primeira = useRef(true);

    const recarregar = useCallback(() => router.reload({ only: RECARREGAR }), []);
    const irPara = (params: { aba?: Aba; busca?: string; tipo?: ValorDoTipo; pessoa?: number | null; loja?: number | null; page?: number }) => {
        const dados = { aba, busca: termo || undefined, tipo, pessoa, loja, ...params };
        router.get(route('solicitacoes.setor.painel'), { ...dados, tipo: dados.tipo ?? undefined, pessoa: dados.pessoa ?? undefined, loja: dados.loja ?? undefined },
            { preserveState: true, preserveScroll: true, replace: true });
    };
    const nomeDaPessoa = pessoasDoFiltro.find(x => x.id === pessoa)?.nome;
    // Os tipos do ERP: a descrição desses pedidos é a lista código;quantidade.
    const tiposDoErp = new Set(tipos.filter(t => t.erp).map(t => t.id));

    // Busca enquanto digita, com uma pausa para não consultar a cada letra.
    useEffect(() => {
        if (primeira.current) { primeira.current = false; return; }
        const t = window.setTimeout(() => irPara({ busca: termo || undefined, page: 1 }), 350);
        return () => window.clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [termo]);

    const abas: { id: Aba; rotulo: string; n?: number }[] = [
        { id: 'abertas', rotulo: 'Em aberto', n: contagens.aberta + contagens.em_andamento },
        { id: 'resolvidas', rotulo: 'Resolvidas', n: contagens.resolvida },
        { id: 'recusadas', rotulo: 'Recusadas', n: contagens.recusada },
        { id: 'todas', rotulo: 'Todas' },
    ];

    const vazio = busca
        ? 'Nenhum pedido encontrado com essa busca.'
        : loja !== null ? `Nenhum pedido desse tipo para a loja ${loja} aqui.`
        : tipo !== null ? 'Nenhum pedido desse tipo aqui.'
        : pessoa !== null ? `Nenhum pedido de ${nomeDaPessoa ?? 'dessa pessoa'} aqui.`
        : { abertas: 'Nenhum pedido em aberto. Os pedidos novos aparecem aqui sozinhos, com aviso e som.', resolvidas: 'Nenhum pedido resolvido ainda.', recusadas: 'Nenhum pedido recusado.', todas: 'O setor ainda não recebeu pedidos.' }[aba];

    return (
        <LayoutDoSetor setor={setor} titulo="Fila" ultimaId={ultimaId} aoMudar={recarregar}>
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Fila do setor</h1>
                    <p className="mt-1 max-w-2xl text-sm" style={{ color: p.MUTED }}>
                        {contagens.aberta === 0 ? 'Ninguém esperando.' : contagens.aberta === 1 ? '1 pedido esperando alguém pegar.' : `${contagens.aberta} pedidos esperando alguém pegar.`}
                        {contagens.em_andamento > 0 && ` ${contagens.em_andamento} sendo ${contagens.em_andamento === 1 ? 'feito' : 'feitos'}.`}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <span className="hidden text-xs sm:inline" style={{ color: p.MUTED }}>Link para pedir ao setor</span>
                    <BotaoCopiar texto={setor.link} />
                    {/* Pedido novo, para este ou outro setor: escolhe o setor e preenche. A página de pedido tem o caminho de volta para esta fila. */}
                    <LinkBotao href={route('solicitacoes.publico.setores')} primario icone={MAIS}>Nova solicitação</LinkBotao>
                </div>
            </header>

            {pessoas.length === 0 && (
                <Aviso tom="info">
                    {admin ? (
                        <>Cadastre quem trabalha no setor em <Link href={route('solicitacoes.setores.ajustes', setor.id)} className="font-semibold underline">Ajustes</Link> para
                        escolher quem está fazendo cada pedido.</>
                    ) : (
                        <>Para escolher quem está fazendo cada pedido, peça ao administrador do sistema para cadastrar quem trabalha no setor.</>
                    )}
                </Aviso>
            )}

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

            {/* Trocar o tipo tira a loja: o filtro por loja é do tipo do ERP. */}
            <FiltroDeTipos tipos={tipos} valor={tipo} onChange={v => irPara({ tipo: v, loja: null, page: 1 })} />

            <FiltroDePessoas pessoas={pessoasDoFiltro} valor={pessoa} onChange={v => irPara({ pessoa: v, page: 1 })}
                explicacao={nome => `Os pedidos que ${nome} está fazendo ou já fez, e os que quem pediu escolheu para ${nome}.`} />

            {erp && lojasDoFiltro && <FiltroDeLojas lojas={lojasDoFiltro} valor={loja} onChange={v => irPara({ loja: v, page: 1 })} />}

            {erp && <BarraDoErp erp={erp} href={route('solicitacoes.setor.erp', { aba, tipo: tipo ?? undefined, pessoa: pessoa ?? undefined, loja: loja ?? undefined, busca: busca || undefined })} />}

            {solicitacoes.dados.length === 0 ? (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}><Vazio>{vazio}</Vazio></div>
            ) : (
                <ul className="space-y-3">
                    {solicitacoes.dados.map(s => (
                        <CartaoDoPedido key={s.id} s={s} pessoas={pessoas} setorId={setor.id} aoMudar={recarregar} doErp={s.tipoId !== null && tiposDoErp.has(s.tipoId)} />
                    ))}
                </ul>
            )}

            {solicitacoes.paginas > 1 && (
                <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <Paginacao pagina={solicitacoes.pagina} totalPaginas={solicitacoes.paginas} onPagina={n => irPara({ page: n })} texto={`${solicitacoes.total} pedidos`} />
                </div>
            )}
        </LayoutDoSetor>
    );
}

type Acao = 'assumir' | 'pessoa' | 'devolver' | 'resolver' | 'recusar' | 'reabrir';

/** Quem fez o último "Estou fazendo" neste computador vem primeiro na lista. */
const chavePessoa = (setorId: number) => `solicitacoes:pessoa:${setorId}`;

function CartaoDoPedido({ s: inicial, pessoas, setorId, aoMudar, doErp }: { s: SolicitacaoDoSetor; pessoas: Pessoa[]; setorId: number; aoMudar: () => void; doErp: boolean }) {
    const { p } = usePaletas();
    const [s, setS] = useState(inicial);
    const [escolhendo, setEscolhendo] = useState<'assumir' | 'pessoa' | null>(null);
    const [dialogo, setDialogo] = useState<'resolver' | 'recusar' | null>(null);
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState('');
    const [historico, setHistorico] = useState(false);
    const [inteiro, setInteiro] = useState(false);
    // O aviso de comentário novo abre a fila já com a conversa deste pedido aberta.
    const [vendo, setVendo] = useState<false | 'pedido' | 'conversa'>(() => (codigoParaAbrir() === inicial.codigo ? 'conversa' : false));

    useEffect(() => setS(inicial), [inicial]);

    const fazer = async (acao: Acao, dados: Record<string, unknown> = {}): Promise<boolean> => {
        setEnviando(true); setErro('');
        try {
            const { data } = await axios.post(route(`solicitacoes.setor.acoes.${acao}`, s.id), dados);
            setS(data.solicitacao);
            setEscolhendo(null);
            if (dados.pessoa_id) { try { localStorage.setItem(chavePessoa(setorId), String(dados.pessoa_id)); } catch { /* */ } }
            aoMudar();
            return true;
        } catch (e) {
            if (axios.isAxiosError(e)) {
                const r = e.response?.data;
                if (e.response?.status === 409 && r?.solicitacao) { setS(r.solicitacao); aoMudar(); }
                if (e.response?.status === 404) {
                    // Quem pediu desfez o pedido (ou o administrador excluiu) enquanto a tela estava aberta.
                    setErro('Este pedido não existe mais: quem pediu desfez o pedido. A lista foi atualizada.');
                    aoMudar();
                } else {
                    setErro(r?.errors ? String(Object.values(r.errors)[0]) : r?.message ?? 'Não foi possível salvar. Tente de novo.');
                }
            } else {
                setErro('Não foi possível salvar. Tente de novo.');
            }
            setEscolhendo(null);
            return false;
        } finally {
            setEnviando(false);
        }
    };

    // Quem pediu escolheu alguém? Essa pessoa vem primeiro e marcada; senão,
    // quem fez o último "Estou fazendo" neste computador.
    const ultimaPessoa = (() => { try { return Number(localStorage.getItem(chavePessoa(setorId))); } catch { return 0; } })();
    const destaque = s.paraPessoaId ?? ultimaPessoa;
    const ordem = [...pessoas].sort((a, b) => (b.id === destaque ? 1 : 0) - (a.id === destaque ? 1 : 0));
    // A cor do cartão é a da demora (amarelo → laranja → vermelho); a prioridade fica no selo.
    const agora = useRelogio();
    const longo = s.descricao.length > 320 || s.descricao.split('\n').length > 5;

    const comecar = (acao: 'assumir' | 'pessoa') => {
        if (pessoas.length === 0) { void fazer(acao); return; }
        setEscolhendo(escolhendo === acao ? null : acao);
    };

    return (
        <li className={`rounded-xl ${CARTAO_CLICAVEL}`} style={estiloDoCartao(s, p, agora)} onClick={cliqueNoCartao(() => setVendo('pedido'))}>
            <div className="space-y-3 p-4 sm:p-5">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <ChipPrioridade prioridade={s.prioridade} />
                        <ChipStatus status={s.status} visao="setor">
                            {s.status === 'em_andamento' && s.pessoa ? `Fazendo: ${s.pessoa.nome}` : undefined}
                        </ChipStatus>
                        <h2><TituloQueAbre onClick={() => setVendo('pedido')}>{s.tipo ?? 'Pedido'}</TituloQueAbre></h2>
                        <span className="font-mono text-xs" style={{ color: p.MUTED }}>{s.codigoLegivel}</span>
                        <SeloDasLojas lojas={s.lojas} />
                    </div>
                    <SeloDaDemora criadaEm={s.criadaEm} status={s.status} agora={agora} />
                </div>

                <div>
                    <p className={`whitespace-pre-wrap break-words text-sm ${doErp ? 'font-mono tabular-nums' : ''} ${longo && !inteiro ? 'line-clamp-5' : ''}`} style={{ color: p.TEXT }}>{s.descricao}</p>
                    {longo && (
                        <button type="button" onClick={() => setInteiro(v => !v)} className="mt-1 text-xs font-medium" style={{ color: p.ACCENT }}>
                            {inteiro ? 'Mostrar menos' : 'Ler tudo'}
                        </button>
                    )}
                </div>

                <p className="text-xs" style={{ color: p.MUTED }}>
                    Pedido por <strong className="font-medium" style={{ color: p.TEXT }}>{s.solicitante}</strong>
                    {s.daConta && ' (conta do sistema)'}
                    {s.paraQuem && <> para <strong className="font-medium" style={{ color: p.TEXT }}>{s.paraQuem}</strong></>}
                    {' '}· {dataHora(s.criadaEm)}
                </p>

                {s.resposta && (s.status === 'resolvida' || s.status === 'recusada') && (
                    <div className="rounded-lg px-3 py-2 text-sm" style={{ background: p.BG, color: p.TEXT }}>
                        <span className="block text-xs font-medium" style={{ color: p.MUTED }}>{s.status === 'recusada' ? 'Motivo enviado a quem pediu' : 'Resposta enviada a quem pediu'}</span>
                        <span className="whitespace-pre-wrap">{s.resposta}</span>
                    </div>
                )}

                {erro && <Aviso>{erro}</Aviso>}

                <div className="flex flex-wrap items-center gap-2">
                    {s.status === 'aberta' && (
                        <>
                            <Botao primario disabled={enviando} onClick={() => comecar('assumir')} aria-expanded={escolhendo === 'assumir'}>Estou fazendo</Botao>
                            <Botao disabled={enviando} onClick={() => setDialogo('recusar')}>Recusar</Botao>
                        </>
                    )}
                    {s.status === 'em_andamento' && (
                        <>
                            <Botao primario disabled={enviando} onClick={() => setDialogo('resolver')}>Resolvido</Botao>
                            {pessoas.length > 0 && <Botao disabled={enviando} onClick={() => comecar('pessoa')} aria-expanded={escolhendo === 'pessoa'}>Trocar quem faz</Botao>}
                            <Botao disabled={enviando} onClick={() => fazer('devolver')}>Devolver para a fila</Botao>
                            <Botao disabled={enviando} onClick={() => setDialogo('recusar')}>Recusar</Botao>
                        </>
                    )}
                    {(s.status === 'resolvida' || s.status === 'recusada') && (
                        <Botao disabled={enviando} onClick={() => fazer('reabrir')}>Reabrir</Botao>
                    )}
                    <span className="ml-auto flex flex-wrap items-center gap-3">
                        <BotaoDaConversa resumo={s.conversa} lado="setor" onClick={() => setVendo('conversa')} />
                        <button type="button" onClick={() => setHistorico(v => !v)} aria-expanded={historico}
                            className="text-xs font-medium" style={{ color: p.MUTED }}>
                            {historico ? 'Esconder histórico' : 'Histórico'}
                        </button>
                    </span>
                </div>

                {escolhendo && (
                    <fieldset className="rounded-lg p-3" style={{ background: p.BG, border: `1px solid ${p.BORDER}` }}>
                        <legend className="px-1 text-xs font-medium" style={{ color: p.MUTED }}>
                            {escolhendo === 'assumir' ? 'Quem vai fazer?' : 'Quem passa a fazer?'}
                        </legend>
                        <div className="flex flex-wrap gap-2">
                            {ordem.filter(x => escolhendo === 'assumir' || x.id !== s.pessoa?.id).map(x => (
                                <button key={x.id} type="button" disabled={enviando}
                                    onClick={() => fazer(escolhendo, { pessoa_id: x.id })}
                                    className="rounded-full px-3 py-1.5 text-sm font-medium transition hover:opacity-85 disabled:opacity-50"
                                    style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${x.id === destaque ? p.ACCENT : p.BORDER}` }}>
                                    {x.nome}{x.id === s.paraPessoaId && <span className="ml-1 text-xs" style={{ color: p.MUTED }}>(escolhida por quem pediu)</span>}
                                </button>
                            ))}
                            <button type="button" onClick={() => setEscolhendo(null)} className="px-2 text-sm" style={{ color: p.MUTED }}>Cancelar</button>
                        </div>
                    </fieldset>
                )}

                {historico && <Historico s={s} />}
            </div>

            {vendo && (
                <DetalhesDoPedido s={s} visao="setor" doErp={doErp} aoFechar={() => setVendo(false)}
                    conversa={{ tipo: 'setor', id: s.id }} focarConversa={vendo === 'conversa'} />
            )}

            {dialogo && (
                <DialogoDeConclusao modo={dialogo} s={s} aoFechar={() => setDialogo(null)}
                    aoConfirmar={async resposta => { if (await fazer(dialogo, { resposta })) setDialogo(null); }} enviando={enviando} />
            )}
        </li>
    );
}

function Historico({ s }: { s: SolicitacaoDoSetor }) {
    const { p } = usePaletas();
    return (
        <ol className="space-y-1.5 border-l pl-4 text-xs" style={{ borderColor: p.BORDER }}>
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
    );
}

function DialogoDeConclusao({ modo, s, aoFechar, aoConfirmar, enviando }: {
    modo: 'resolver' | 'recusar'; s: SolicitacaoDoSetor; aoFechar: () => void; aoConfirmar: (resposta: string) => void; enviando: boolean;
}) {
    const { p } = usePaletas();
    const [resposta, setResposta] = useState('');
    const recusar = modo === 'recusar';
    const enviar = (e: FormEvent) => { e.preventDefault(); aoConfirmar(resposta); };

    return (
        <Dialogo titulo={recusar ? 'Recusar o pedido' : 'Marcar como resolvido'} aoFechar={aoFechar} travado={enviando}
            subtitulo={`${s.tipo ?? 'Pedido'} de ${s.solicitante} · ${s.codigoLegivel}`}>
            <form onSubmit={enviar} className="space-y-4">
                <Campo rotulo={recusar ? 'Por que não vai ser feito? (quem pediu vê)' : 'Recado para quem pediu (opcional)'}>
                    <textarea value={resposta} onChange={e => setResposta(e.target.value)} rows={4} maxLength={1000} autoFocus
                        required={recusar} placeholder={recusar ? 'Ex.: o produto não é deste setor; peça ao Comercial.' : 'Ex.: estoque acertado na loja 02.'}
                        className={classeEntrada} style={estiloEntrada(p)} />
                    <Contador atual={resposta.length} maximo={1000} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <Botao onClick={aoFechar} disabled={enviando}>Voltar</Botao>
                    <button type="submit" disabled={enviando || (recusar && !resposta.trim())}
                        className="rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                        style={{ background: recusar ? p.RED : p.GREEN }}>
                        {enviando ? 'Salvando…' : recusar ? 'Recusar pedido' : 'Marcar como resolvido'}
                    </button>
                </div>
            </form>
        </Dialogo>
    );
}
