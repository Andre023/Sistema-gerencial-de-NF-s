import { FormEvent, ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import { CaminhoDaPagina } from '@/Components/solicitacoes/Caminho';
import DetalhesDoPedido, { CARTAO_CLICAVEL, cliqueNoCartao, TituloQueAbre } from '@/Components/solicitacoes/DetalhesDoPedido';
import { BotaoDaConversa, codigoParaAbrir } from '@/Components/solicitacoes/Conversa';
import { BarraDoErp, PreviaDoErp } from '@/Components/solicitacoes/Erp';
import { FiltroDeTipos, ValorDoTipo } from '@/Components/solicitacoes/FiltroDeTipos';
import { FiltroDeLojas } from '@/Components/solicitacoes/FiltroDeLojas';
import { ChipPrioridade, ChipStatus, Contador, Dialogo, EscolhaDeLojas, EscolhaDePrioridade, estiloDoCartao, SeloDaDemora, SeloDasLojas, useRelogio } from '@/Components/solicitacoes/ui';
import { dataHora, formatarParaErp, haQuanto, Loja, LojaDoFiltro, MAX_TEXTO_ERP, numeroDaLoja, Pessoa, Prioridade, ResumoDoErp, ROTULO_DO_EVENTO, SolicitacaoDoSetor, TipoDoFiltro } from '@/lib/solicitacoes';

/**
 * Solicitações › Todas as solicitações (só o administrador): os pedidos de
 * todos os setores, para corrigir (tipo, descrição, quem pediu, prioridade,
 * para quem e lojas) ou excluir. A situação continua sendo do setor. A correção fica
 * no histórico do pedido; a exclusão não tem volta.
 *
 * Filtros: setor, situação, tipo (os mais pedidos primeiro) e busca. Com um
 * tipo do ERP no filtro, a lista baixa o .txt para o ERP.
 */

type Aba = 'abertas' | 'resolvidas' | 'recusadas' | 'todas';

interface SetorDaLista { id: number; nome: string; ativo: boolean; pessoas: Pessoa[]; tipos: { id: number; nome: string; erp?: boolean }[] }
interface Pedido extends SolicitacaoDoSetor { setorId: number }

interface Props {
    setores: SetorDaLista[];
    /** As lojas ativas do cadastro, para a correção. */
    lojas: Loja[];
    filtros: { aba: Aba; setor: number | null; busca: string; tipo: ValorDoTipo; loja?: number | null };
    tipos: TipoDoFiltro[];
    erp: ResumoDoErp | null;
    /** No tipo do ERP: as lojas do filtro (o .txt sai de uma loja só). */
    lojasDoFiltro?: LojaDoFiltro[] | null;
    solicitacoes: { dados: Pedido[]; pagina: number; paginas: number; total: number };
}

const ABAS: { id: Aba; rotulo: string }[] = [
    { id: 'todas', rotulo: 'Todas' },
    { id: 'abertas', rotulo: 'Em aberto' },
    { id: 'resolvidas', rotulo: 'Resolvidas' },
    { id: 'recusadas', rotulo: 'Recusadas' },
];

export default function Todas({ setores, lojas, filtros, tipos, erp, lojasDoFiltro, solicitacoes }: Props) {
    const { p } = usePaletas();
    const [termo, setTermo] = useState(filtros.busca);
    const [editando, setEditando] = useState<Pedido | null>(null);
    const [excluindo, setExcluindo] = useState<Pedido | null>(null);
    const primeira = useRef(true);

    const irPara = (params: Partial<{ aba: Aba; setor: number | null; busca: string; tipo: ValorDoTipo; loja: number | null; page: number }>) => {
        // Outro setor: os tipos são outros, o filtro de tipo (e o de loja) começa do zero.
        const outroSetor = 'setor' in params && params.setor !== filtros.setor;
        const tipo = outroSetor ? null : filtros.tipo;
        const dados = { aba: filtros.aba, setor: filtros.setor, busca: termo, tipo, loja: outroSetor ? null : filtros.loja ?? null, ...params };
        router.get(route('solicitacoes.todas.index'), {
            aba: dados.aba, setor: dados.setor || undefined, busca: dados.busca || undefined, tipo: dados.tipo ?? undefined,
            loja: dados.loja ?? undefined, page: dados.page,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const tiposDoErp = new Set(tipos.filter(t => t.erp).map(t => t.id));

    // Busca enquanto digita, com uma pausa.
    useEffect(() => {
        if (primeira.current) { primeira.current = false; return; }
        const t = window.setTimeout(() => irPara({ busca: termo, page: 1 }), 350);
        return () => window.clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [termo]);

    const setorDe = (id: number) => setores.find(s => s.id === id);

    return (
        <AuthenticatedLayout header={
            <CaminhoDaPagina passos={[{ rotulo: 'Solicitações', href: route('solicitacoes.index') }, { rotulo: 'Todas as solicitações' }]} />
        }>
            <Head title="Todas as solicitações" />
            <Pagina largo>
                <header>
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Todas as solicitações</h1>
                    <p className="mt-1 max-w-2xl text-sm" style={{ color: p.MUTED }}>
                        Os pedidos de todos os setores. Corrija um pedido feito errado ou exclua o que não deveria existir. A situação (na fila, fazendo, resolvida) continua sendo do setor.
                    </p>
                </header>

                <div className="flex flex-wrap items-center gap-3">
                    <select value={filtros.setor ?? ''} onChange={e => irPara({ setor: e.target.value ? Number(e.target.value) : null, page: 1 })}
                        aria-label="Setor" className={`${classeEntrada} sm:max-w-[16rem]`} style={estiloEntrada(p)}>
                        <option value="">Todos os setores</option>
                        {setores.map(s => <option key={s.id} value={s.id}>{s.nome}{s.ativo ? '' : ' (desativado)'}</option>)}
                    </select>
                    <div className="flex flex-wrap gap-1 rounded-lg p-1" role="tablist" aria-label="Situação" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        {ABAS.map(a => {
                            const ativa = a.id === filtros.aba;
                            return (
                                <button key={a.id} type="button" role="tab" aria-selected={ativa} onClick={() => irPara({ aba: a.id, page: 1 })}
                                    className="rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                                    style={ativa ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED }}>
                                    {a.rotulo}
                                </button>
                            );
                        })}
                    </div>
                    <input type="search" value={termo} onChange={e => setTermo(e.target.value)} placeholder="Buscar por nome, texto ou código"
                        aria-label="Buscar pedido" className={`${classeEntrada} sm:ml-auto sm:max-w-xs`} style={estiloEntrada(p)} />
                </div>

                {/* Trocar o tipo tira a loja: o filtro por loja é do tipo do ERP. */}
                <FiltroDeTipos tipos={tipos} valor={filtros.tipo} onChange={v => irPara({ tipo: v, loja: null, page: 1 })} />

                {erp && lojasDoFiltro && <FiltroDeLojas lojas={lojasDoFiltro} valor={filtros.loja ?? null} onChange={v => irPara({ loja: v, page: 1 })} />}

                {erp && (
                    <BarraDoErp erp={erp} href={route('solicitacoes.todas.erp', {
                        aba: filtros.aba, setor: filtros.setor || undefined, tipo: filtros.tipo ?? undefined, loja: filtros.loja ?? undefined, busca: filtros.busca || undefined,
                    })} />
                )}

                {solicitacoes.dados.length === 0 ? (
                    <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        <Vazio>{filtros.busca ? 'Nenhum pedido encontrado com essa busca.' : filtros.tipo !== null ? 'Nenhum pedido desse tipo aqui.' : 'Nenhum pedido aqui.'}</Vazio>
                    </div>
                ) : (
                    <ul className="space-y-3">
                        {solicitacoes.dados.map(s => (
                            <CartaoDoPedido key={s.id} s={s} setorNome={setorDe(s.setorId)?.nome ?? s.setor ?? ''} doErp={s.tipoId !== null && tiposDoErp.has(s.tipoId)}
                                aoEditar={() => setEditando(s)} aoExcluir={() => setExcluindo(s)} />
                        ))}
                    </ul>
                )}

                {solicitacoes.paginas > 1 && (
                    <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        <Paginacao pagina={solicitacoes.pagina} totalPaginas={solicitacoes.paginas} onPagina={n => irPara({ page: n })} texto={`${solicitacoes.total} pedidos`} />
                    </div>
                )}
            </Pagina>

            {editando && <DialogoEditar s={editando} setor={setorDe(editando.setorId)} lojasAtivas={lojas} aoFechar={() => setEditando(null)} />}
            {excluindo && <DialogoExcluir s={excluindo} aoFechar={() => setExcluindo(null)} />}
        </AuthenticatedLayout>
    );
}

function CartaoDoPedido({ s, setorNome, doErp, aoEditar, aoExcluir }: { s: Pedido; setorNome: string; doErp: boolean; aoEditar: () => void; aoExcluir: () => void }) {
    const { p } = usePaletas();
    const [historico, setHistorico] = useState(false);
    const [vendo, setVendo] = useState<false | 'pedido' | 'conversa'>(() => (codigoParaAbrir() === s.codigo ? 'conversa' : false));
    const agora = useRelogio();

    return (
        <li className={`rounded-xl ${CARTAO_CLICAVEL}`} style={estiloDoCartao(s, p, agora)} onClick={cliqueNoCartao(() => setVendo('pedido'))}>
            <div className="space-y-2.5 p-4 sm:p-5">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <ChipPrioridade prioridade={s.prioridade} />
                        <ChipStatus status={s.status} visao="setor">{s.status === 'em_andamento' && s.pessoa ? `Fazendo: ${s.pessoa.nome}` : undefined}</ChipStatus>
                        <TituloQueAbre onClick={() => setVendo('pedido')}>{setorNome}</TituloQueAbre>
                        <span className="text-sm" style={{ color: p.MUTED }}>· {s.tipo ?? 'Pedido'}</span>
                        <span className="font-mono text-xs" style={{ color: p.MUTED }}>{s.codigoLegivel}</span>
                        <SeloDasLojas lojas={s.lojas} />
                    </div>
                    <SeloDaDemora criadaEm={s.criadaEm} status={s.status} agora={agora} />
                </div>
                <p className={`whitespace-pre-wrap break-words text-sm line-clamp-4 ${doErp ? 'font-mono tabular-nums' : ''}`} style={{ color: p.TEXT }}>{s.descricao}</p>
                <p className="text-xs" style={{ color: p.MUTED }}>
                    Pedido por <strong className="font-medium" style={{ color: p.TEXT }}>{s.solicitante}</strong>
                    {s.paraQuem && <> para <strong className="font-medium" style={{ color: p.TEXT }}>{s.paraQuem}</strong></>}
                    {' '}· {dataHora(s.criadaEm)}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <Botao onClick={aoEditar}>Editar</Botao>
                    <Botao perigo onClick={aoExcluir}>Excluir</Botao>
                    <span className="ml-auto flex flex-wrap items-center gap-3">
                        <BotaoDaConversa resumo={s.conversa} lado="admin" onClick={() => setVendo('conversa')} />
                        <button type="button" onClick={() => setHistorico(v => !v)} aria-expanded={historico}
                            className="text-xs font-medium" style={{ color: p.MUTED }}>
                            {historico ? 'Esconder histórico' : 'Histórico'}
                        </button>
                    </span>
                </div>
                {historico && (
                    <ol className="space-y-1.5 border-l pl-4 text-xs" style={{ borderColor: p.BORDER }}>
                        {s.eventos.map((e, i) => (
                            <li key={i} style={{ color: p.MUTED }}>
                                <span className="tabular-nums">{dataHora(e.em)}</span> ·{' '}
                                <span style={{ color: p.TEXT }}>{ROTULO_DO_EVENTO[e.tipo] ?? e.tipo}{e.tipo === 'criada' ? `, por ${s.solicitante}` : e.pessoa ? `: ${e.pessoa}` : ''}</span>
                                {e.texto && <span className="block whitespace-pre-wrap pl-2">{e.texto}</span>}
                            </li>
                        ))}
                    </ol>
                )}
            </div>
            {vendo && (
                <DetalhesDoPedido s={{ ...s, setor: setorNome || s.setor }} visao="setor" doErp={doErp} aoFechar={() => setVendo(false)}
                    conversa={{ tipo: 'admin', id: s.id }} focarConversa={vendo === 'conversa'}
                    rodape={<Botao onClick={() => { setVendo(false); aoEditar(); }}>Editar</Botao>} />
            )}
        </li>
    );
}

/** Um grupo de botões com título (fieldset, e não label: o clique no espaço vazio não marca nada). */
function Grupo({ rotulo, erro, children }: { rotulo: string; erro?: string; children: ReactNode }) {
    const { p } = usePaletas();
    return (
        <fieldset className="block text-sm">
            <legend className="mb-1 block text-xs font-medium" style={{ color: p.MUTED }}>{rotulo}</legend>
            {children}
            {erro && <span className="mt-1 block text-xs" style={{ color: p.RED }}>{erro}</span>}
        </fieldset>
    );
}

function DialogoEditar({ s, setor, lojasAtivas, aoFechar }: { s: Pedido; setor?: SetorDaLista; lojasAtivas: Loja[]; aoFechar: () => void }) {
    const { p } = usePaletas();
    const [enviando, setEnviando] = useState(false);
    const [erros, setErros] = useState<Record<string, string>>({});

    // O que o pedido já tinha continua na lista, mesmo que tenha saído do setor depois.
    const tipos = [...(setor?.tipos ?? [])];
    if (s.tipoId && !tipos.some(t => t.id === s.tipoId)) tipos.push({ id: s.tipoId, nome: `${s.tipo} (fora do formulário)`, erp: false });
    const pessoas = [...(setor?.pessoas ?? [])];
    if (s.paraPessoaId && !pessoas.some(x => x.id === s.paraPessoaId)) pessoas.push({ id: s.paraPessoaId, nome: `${s.paraQuem} (fora da lista)` });
    // As lojas: as do cadastro e a loja do pedido que saiu do cadastro depois. "Todas as lojas"
    // continua marcado como todas as lojas de hoje.
    const lojas = [...lojasAtivas];
    if (s.lojas && !s.lojas.todas) {
        s.lojas.lojas.filter(l => !lojas.some(x => x.id === l.id)).forEach(l => lojas.push({ ...l, rotulo: `${numeroDaLoja(l)} (fora do cadastro)` }));
    }

    const [dados, setDados] = useState({
        tipo: s.tipoId ? String(s.tipoId) : (tipos.length ? 'outro' : ''),
        solicitante: s.solicitante,
        pessoa_id: s.paraPessoaId ? String(s.paraPessoaId) : '',
        lojas_numeros: s.lojas?.todas ? lojasAtivas.map(l => l.id) : (s.lojas?.lojas.map(l => l.id) ?? []),
        prioridade: s.prioridade as Prioridade,
        descricao: s.descricao,
    });
    const mudar = <K extends keyof typeof dados>(campo: K, valor: (typeof dados)[K]) => setDados(d => ({ ...d, [campo]: valor }));
    // Tipo do ERP: a descrição é a lista código;quantidade, completada com zeros ao salvar.
    const doErp = !!tipos.find(t => String(t.id) === dados.tipo)?.erp;
    const previa = useMemo(() => (doErp ? formatarParaErp(dados.descricao) : null), [doErp, dados.descricao]);
    const maximo = doErp ? MAX_TEXTO_ERP : 2000;

    const salvar = (e: FormEvent) => {
        e.preventDefault();
        setEnviando(true);
        router.put(route('solicitacoes.todas.update', s.id), dados, {
            preserveScroll: true,
            onSuccess: () => aoFechar(),
            onError: e2 => setErros(e2 as Record<string, string>),
            onFinish: () => setEnviando(false),
        });
    };

    return (
        <Dialogo titulo="Editar o pedido" aoFechar={aoFechar} travado={enviando}
            subtitulo={`${setor?.nome ?? s.setor} · ${s.codigoLegivel} · feito ${haQuanto(s.criadaEm)}`}>
            <form onSubmit={salvar} className="space-y-4" noValidate>
                {tipos.length > 0 && (
                    <Campo rotulo="O que é" erro={erros.tipo}>
                        <select value={dados.tipo} onChange={e => mudar('tipo', e.target.value)} className={classeEntrada} style={estiloEntrada(p, !!erros.tipo)}>
                            {tipos.map(t => <option key={t.id} value={t.id}>{t.nome}</option>)}
                            <option value="outro">Outro assunto</option>
                        </select>
                    </Campo>
                )}
                <Campo rotulo="Quem pediu" erro={erros.solicitante}>
                    <input value={dados.solicitante} onChange={e => mudar('solicitante', e.target.value)} maxLength={80}
                        className={classeEntrada} style={estiloEntrada(p, !!erros.solicitante)} />
                </Campo>
                {lojas.length > 0 && (
                    <Grupo rotulo="Lojas" erro={erros.lojas_numeros}>
                        <EscolhaDeLojas lojas={lojas} valor={dados.lojas_numeros} onChange={ids => mudar('lojas_numeros', ids)} />
                    </Grupo>
                )}
                {pessoas.length > 0 && (
                    <Grupo rotulo="Quem precisa atender" erro={erros.pessoa_id}>
                        <div role="radiogroup" aria-label="Quem precisa atender" className="flex flex-wrap gap-2">
                            {[{ id: '', nome: 'Qualquer pessoa do setor' }, ...pessoas.map(x => ({ id: String(x.id), nome: x.nome }))].map(x => {
                                const marcada = dados.pessoa_id === x.id;
                                return (
                                    <button key={x.id || 'qualquer'} type="button" role="radio" aria-checked={marcada} onClick={() => mudar('pessoa_id', x.id)}
                                        className="rounded-full px-3 py-1.5 text-sm font-medium transition-colors"
                                        style={marcada ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}` } : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                        {x.nome}
                                    </button>
                                );
                            })}
                        </div>
                    </Grupo>
                )}
                {doErp ? (
                    <p className="text-sm" style={{ color: p.MUTED }}>Prioridade: <ChipPrioridade prioridade="urgente" compacto /> sempre, no {tipos.find(t => String(t.id) === dados.tipo)?.nome ?? 'tipo do ERP'}.</p>
                ) : (
                    <Grupo rotulo="Prioridade" erro={erros.prioridade}>
                        <EscolhaDePrioridade valor={dados.prioridade} onChange={v => mudar('prioridade', v)} />
                    </Grupo>
                )}
                <Campo rotulo={doErp ? 'Itens: um por linha, código;quantidade' : 'Descrição'} erro={erros.descricao}>
                    <textarea value={dados.descricao} onChange={e => mudar('descricao', e.target.value)} rows={5} maxLength={maximo} spellCheck={!doErp}
                        className={`${classeEntrada} ${doErp ? 'font-mono' : ''}`} style={estiloEntrada(p, !!erros.descricao)} />
                    <Contador atual={dados.descricao.length} maximo={maximo} />
                </Campo>
                {previa && previa.erros.length > 0 && <PreviaDoErp linhas={[]} erros={previa.erros} />}
                <p className="text-xs" style={{ color: p.MUTED }}>A correção fica no histórico do pedido, com o seu nome e o que mudou.</p>
                <div className="flex justify-end gap-2">
                    <Botao onClick={aoFechar} disabled={enviando}>Cancelar</Botao>
                    <Botao primario type="submit" disabled={enviando || !dados.descricao.trim() || !dados.solicitante.trim()}>
                        {enviando ? 'Salvando…' : 'Salvar correção'}
                    </Botao>
                </div>
            </form>
        </Dialogo>
    );
}

function DialogoExcluir({ s, aoFechar }: { s: Pedido; aoFechar: () => void }) {
    const { p } = usePaletas();
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState('');

    const excluir = () => {
        setEnviando(true);
        router.delete(route('solicitacoes.todas.destroy', s.id), {
            preserveScroll: true,
            onSuccess: () => aoFechar(),
            onError: () => setErro('Não foi possível excluir. Tente de novo.'),
            onFinish: () => setEnviando(false),
        });
    };

    return (
        <Dialogo titulo={`Excluir o pedido ${s.codigoLegivel}?`} aoFechar={aoFechar} travado={enviando}
            subtitulo={`${s.setor} · ${s.tipo ?? 'Pedido'} de ${s.solicitante}`}>
            <p className="text-sm" style={{ color: p.TEXT }}>
                O pedido e o histórico dele somem para quem pediu e para o setor. <strong>Não tem volta.</strong>
            </p>
            <p className="line-clamp-3 rounded-lg px-3 py-2 text-sm" style={{ background: p.BG, color: p.MUTED }}>{s.descricao}</p>
            {erro && <Aviso>{erro}</Aviso>}
            <div className="flex justify-end gap-2">
                <Botao onClick={aoFechar} disabled={enviando}>Cancelar</Botao>
                <button type="button" onClick={excluir} disabled={enviando}
                    className="rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.RED }}>
                    {enviando ? 'Excluindo…' : 'Excluir pedido'}
                </button>
            </div>
        </Dialogo>
    );
}
