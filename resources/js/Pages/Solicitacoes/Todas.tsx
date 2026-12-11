import { FormEvent, ReactNode, useEffect, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import { CaminhoDaPagina } from '@/Components/solicitacoes/Caminho';
import { ChipPrioridade, ChipStatus, Contador, Dialogo, EscolhaDePrioridade } from '@/Components/solicitacoes/ui';
import { dataHora, haQuanto, Pessoa, Prioridade, SolicitacaoDoSetor } from '@/lib/solicitacoes';

/**
 * Solicitações › Todas as solicitações (só o administrador): os pedidos de
 * todos os setores, para corrigir (tipo, descrição, quem pediu, prioridade e
 * para quem) ou excluir. A situação continua sendo do setor. A correção fica
 * no histórico do pedido; a exclusão não tem volta.
 */

type Aba = 'abertas' | 'resolvidas' | 'recusadas' | 'todas';

interface SetorDaLista { id: number; nome: string; ativo: boolean; pessoas: Pessoa[]; tipos: { id: number; nome: string }[] }
interface Pedido extends SolicitacaoDoSetor { setorId: number; tipoId: number | null }

interface Props {
    setores: SetorDaLista[];
    filtros: { aba: Aba; setor: number | null; busca: string };
    solicitacoes: { dados: Pedido[]; pagina: number; paginas: number; total: number };
}

const ABAS: { id: Aba; rotulo: string }[] = [
    { id: 'todas', rotulo: 'Todas' },
    { id: 'abertas', rotulo: 'Em aberto' },
    { id: 'resolvidas', rotulo: 'Resolvidas' },
    { id: 'recusadas', rotulo: 'Recusadas' },
];

const EVENTO: Record<string, string> = {
    criada: 'Pedido feito', assumida: 'Começou a fazer', trocou: 'Passou a fazer', devolvida: 'Voltou para a fila',
    resolvida: 'Resolvido', recusada: 'Recusado', reaberta: 'Reaberto', editada: 'Corrigido pelo administrador',
};

export default function Todas({ setores, filtros, solicitacoes }: Props) {
    const { p } = usePaletas();
    const [termo, setTermo] = useState(filtros.busca);
    const [editando, setEditando] = useState<Pedido | null>(null);
    const [excluindo, setExcluindo] = useState<Pedido | null>(null);
    const primeira = useRef(true);

    const irPara = (params: Partial<{ aba: Aba; setor: number | null; busca: string; page: number }>) => {
        const dados = { aba: filtros.aba, setor: filtros.setor, busca: termo, ...params };
        router.get(route('solicitacoes.todas.index'), {
            aba: dados.aba, setor: dados.setor || undefined, busca: dados.busca || undefined, page: dados.page,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };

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
            <Pagina>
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

                {solicitacoes.dados.length === 0 ? (
                    <div className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        <Vazio>{filtros.busca ? 'Nenhum pedido encontrado com essa busca.' : 'Nenhum pedido aqui.'}</Vazio>
                    </div>
                ) : (
                    <ul className="space-y-3">
                        {solicitacoes.dados.map(s => (
                            <CartaoDoPedido key={s.id} s={s} setorNome={setorDe(s.setorId)?.nome ?? s.setor ?? ''}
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

            {editando && <DialogoEditar s={editando} setor={setorDe(editando.setorId)} aoFechar={() => setEditando(null)} />}
            {excluindo && <DialogoExcluir s={excluindo} aoFechar={() => setExcluindo(null)} />}
        </AuthenticatedLayout>
    );
}

function CartaoDoPedido({ s, setorNome, aoEditar, aoExcluir }: { s: Pedido; setorNome: string; aoEditar: () => void; aoExcluir: () => void }) {
    const { p } = usePaletas();
    const [historico, setHistorico] = useState(false);

    return (
        <li className="rounded-xl" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="space-y-2.5 p-4 sm:p-5">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <ChipPrioridade prioridade={s.prioridade} />
                        <ChipStatus status={s.status} visao="setor">{s.status === 'em_andamento' && s.pessoa ? `Fazendo: ${s.pessoa.nome}` : undefined}</ChipStatus>
                        <span className="text-sm font-semibold" style={{ color: p.TEXT }}>{setorNome}</span>
                        <span className="text-sm" style={{ color: p.MUTED }}>· {s.tipo ?? 'Pedido'}</span>
                        <span className="font-mono text-xs" style={{ color: p.MUTED }}>{s.codigoLegivel}</span>
                    </div>
                    <span className="text-xs" style={{ color: p.MUTED }} title={dataHora(s.criadaEm)}>{haQuanto(s.criadaEm)}</span>
                </div>
                <p className="whitespace-pre-wrap break-words text-sm line-clamp-4" style={{ color: p.TEXT }}>{s.descricao}</p>
                <p className="text-xs" style={{ color: p.MUTED }}>
                    Pedido por <strong className="font-medium" style={{ color: p.TEXT }}>{s.solicitante}</strong>
                    {s.paraQuem && <> para <strong className="font-medium" style={{ color: p.TEXT }}>{s.paraQuem}</strong></>}
                    {' '}· {dataHora(s.criadaEm)}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <Botao onClick={aoEditar}>Editar</Botao>
                    <Botao perigo onClick={aoExcluir}>Excluir</Botao>
                    <button type="button" onClick={() => setHistorico(v => !v)} aria-expanded={historico}
                        className="ml-auto text-xs font-medium" style={{ color: p.MUTED }}>
                        {historico ? 'Esconder histórico' : 'Histórico'}
                    </button>
                </div>
                {historico && (
                    <ol className="space-y-1.5 border-l pl-4 text-xs" style={{ borderColor: p.BORDER }}>
                        {s.eventos.map((e, i) => (
                            <li key={i} style={{ color: p.MUTED }}>
                                <span className="tabular-nums">{dataHora(e.em)}</span> ·{' '}
                                <span style={{ color: p.TEXT }}>{EVENTO[e.tipo] ?? e.tipo}{e.tipo === 'criada' ? `, por ${s.solicitante}` : e.pessoa ? `: ${e.pessoa}` : ''}</span>
                                {e.texto && <span className="block whitespace-pre-wrap pl-2">{e.texto}</span>}
                            </li>
                        ))}
                    </ol>
                )}
            </div>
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

function DialogoEditar({ s, setor, aoFechar }: { s: Pedido; setor?: SetorDaLista; aoFechar: () => void }) {
    const { p } = usePaletas();
    const [enviando, setEnviando] = useState(false);
    const [erros, setErros] = useState<Record<string, string>>({});

    // O que o pedido já tinha continua na lista, mesmo que tenha saído do setor depois.
    const tipos = [...(setor?.tipos ?? [])];
    if (s.tipoId && !tipos.some(t => t.id === s.tipoId)) tipos.push({ id: s.tipoId, nome: `${s.tipo} (fora do formulário)` });
    const pessoas = [...(setor?.pessoas ?? [])];
    if (s.paraPessoaId && !pessoas.some(x => x.id === s.paraPessoaId)) pessoas.push({ id: s.paraPessoaId, nome: `${s.paraQuem} (fora da lista)` });

    const [dados, setDados] = useState({
        tipo: s.tipoId ? String(s.tipoId) : (tipos.length ? 'outro' : ''),
        solicitante: s.solicitante,
        pessoa_id: s.paraPessoaId ? String(s.paraPessoaId) : '',
        prioridade: s.prioridade as Prioridade,
        descricao: s.descricao,
    });
    const mudar = <K extends keyof typeof dados>(campo: K, valor: (typeof dados)[K]) => setDados(d => ({ ...d, [campo]: valor }));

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
                <Grupo rotulo="Prioridade" erro={erros.prioridade}>
                    <EscolhaDePrioridade valor={dados.prioridade} onChange={v => mudar('prioridade', v)} />
                </Grupo>
                <Campo rotulo="Descrição" erro={erros.descricao}>
                    <textarea value={dados.descricao} onChange={e => mudar('descricao', e.target.value)} rows={5} maxLength={2000}
                        className={classeEntrada} style={estiloEntrada(p, !!erros.descricao)} />
                    <Contador atual={dados.descricao.length} maximo={2000} />
                </Campo>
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
