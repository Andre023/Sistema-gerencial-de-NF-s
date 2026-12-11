import { FormEvent, ReactNode, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Aviso, Botao, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import LayoutDoSetor, { SetorDoPainel } from '@/Components/solicitacoes/LayoutDoSetor';
import { BotaoCopiar } from '@/Components/solicitacoes/ui';
import ContasParecidas, { ContaSugerida, useContasParecidas } from '@/Components/solicitacoes/ContasParecidas';

/**
 * O que o setor arruma sozinho: quem trabalha nele e os tipos de pedido do
 * formulário. Nada se apaga: quem sai da lista fica guardado, para o histórico
 * continuar dizendo quem fez cada pedido.
 *
 * Cada pessoa da lista pode ser ligada à conta dela no sistema: ao digitar o
 * nome aparecem as contas com nome parecido. Conta que já está em algum setor
 * não aparece, e quem sai da lista solta a conta.
 */

interface Item { id: number; nome: string; ativo: boolean }
interface Pessoa extends Item { conta: ContaSugerida | null }

export default function Ajustes({ setor, pessoas, tipos }: { setor: SetorDoPainel; pessoas: Pessoa[]; tipos: Item[] }) {
    const { p } = usePaletas();

    return (
        <LayoutDoSetor setor={setor} titulo="Ajustes">
            <header>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Ajustes do setor</h1>
                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Quem trabalha no setor e os tipos de pedido. A senha do setor é trocada pelo administrador do sistema.</p>
            </header>

            <Cartao titulo="Link para pedir ao setor">
                <p className="text-sm" style={{ color: p.MUTED }}>Quem tem este link faz um pedido sem login, informando só o nome, e recebe outro link para acompanhar.</p>
                <div className="mt-3 flex flex-wrap items-center gap-2">
                    <code className="min-w-0 flex-1 truncate rounded-md px-3 py-2 text-sm" style={{ background: p.BG, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>{setor.link}</code>
                    <BotaoCopiar texto={setor.link} primario />
                    <a href={setor.link} target="_blank" rel="noreferrer" className="rounded-md px-3 py-2 text-sm font-medium" style={{ color: p.ACCENT }}>Abrir</a>
                </div>
            </Cartao>

            <div className="grid gap-5 lg:grid-cols-2">
                <ListaDePessoas pessoas={pessoas} />
                <Lista
                    titulo="Tipos de pedido"
                    explicacao="Aparecem como opções no formulário de quem pede (sempre com a opção “Outro”). Sem tipos, a pessoa só descreve o que precisa."
                    itens={tipos}
                    formulario={<NovoTipo />}
                    vazio="Nenhum tipo cadastrado: o formulário pede só a descrição."
                    rotaAtualizar={id => route('solicitacoes.setor.tipos.update', id)}
                    sair="Tirar do formulário"
                    voltar="Voltar ao formulário"
                    tituloInativos="Fora do formulário"
                />
            </div>
        </LayoutDoSetor>
    );
}

type Enviar = (metodo: 'patch' | 'put' | 'delete', rota: string, dados?: Record<string, string | number | boolean>, depois?: () => void) => void;

const BOTAO_DA_LINHA = 'rounded-md px-2 py-1 text-xs font-medium';

/**
 * Quem trabalha no setor. Ao digitar o nome, as contas do sistema com nome
 * parecido aparecem para ligar a pessoa à conta dela (ou depois, em "Ligar à
 * conta"). Conta que já está em algum setor não aparece: uma conta, um setor.
 */
function ListaDePessoas({ pessoas }: { pessoas: Pessoa[] }) {
    const { p } = usePaletas();
    const [ligando, setLigando] = useState<{ id: number; busca: string } | null>(null);
    const daPessoa = useContasParecidas(ligando?.busca ?? '');

    return (
        <Lista
            titulo="Pessoas do setor"
            explicacao="A lista para escolher quem está fazendo cada pedido. Ao digitar o nome, aparecem as contas do sistema com nome parecido, para ligar a pessoa à conta dela. Conta que já está em algum setor não aparece. Só quem está logado como setor vê estes nomes."
            itens={pessoas}
            formulario={<NovaPessoa />}
            vazio="Ninguém na lista ainda. Sem a lista, os pedidos andam sem dizer quem está fazendo."
            rotaAtualizar={id => route('solicitacoes.setor.pessoas.update', id)}
            sair="Tirar da lista"
            voltar="Voltar para a lista"
            tituloInativos="Fora da lista"
            detalhe={i => i.conta && (
                <span className="block truncate text-xs" style={{ color: p.MUTED }}>Conta: {i.conta.nome} · {i.conta.email}</span>
            )}
            acoes={(i, enviar) => i.conta ? (
                <button type="button" onClick={() => enviar('delete', route('solicitacoes.setor.pessoas.conta.destroy', i.id))}
                    className={BOTAO_DA_LINHA} style={{ color: p.MUTED }}>Soltar a conta</button>
            ) : (
                <button type="button" onClick={() => setLigando(ligando?.id === i.id ? null : { id: i.id, busca: i.nome })}
                    aria-expanded={ligando?.id === i.id} className={BOTAO_DA_LINHA} style={{ color: p.ACCENT }}>Ligar à conta</button>
            )}
            painel={(i, enviar) => ligando?.id === i.id && (
                <div className="w-full pb-1">
                    <input value={ligando.busca} onChange={e => setLigando({ id: i.id, busca: e.target.value })} autoFocus maxLength={80} autoComplete="off"
                        aria-label={`Procurar a conta de ${i.nome}`} placeholder="Nome da conta" className={classeEntrada} style={estiloEntrada(p)} />
                    <ContasParecidas contas={daPessoa.contas} titulo="Contas com nome parecido:" acao="Ligar"
                        onEscolher={conta => enviar('put', route('solicitacoes.setor.pessoas.conta', i.id), { user_id: conta.id }, () => setLigando(null))} />
                    {daPessoa.pronto && daPessoa.contas.length === 0 && (
                        <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Nenhuma conta livre com nome parecido. Contas que já estão em algum setor não aparecem.</p>
                    )}
                </div>
            )}
        />
    );
}

/** Pôr alguém na lista; se o nome lembra uma conta livre, dá para já ligar a pessoa a ela. */
function NovaPessoa() {
    const { p } = usePaletas();
    const form = useForm<{ pessoa: string; user_id?: number }>({ pessoa: '' });
    const [escolhida, setEscolhida] = useState<ContaSugerida | null>(null);
    const novas = useContasParecidas(escolhida ? '' : form.data.pessoa);

    const escolher = (conta: ContaSugerida) => {
        setEscolhida(conta);
        form.setData('pessoa', conta.nome);
    };
    const criar = () => {
        form.transform(dados => ({ ...dados, user_id: escolhida?.id ?? null }));
        form.post(route('solicitacoes.setor.pessoas.store'), { preserveScroll: true, onSuccess: () => { form.reset(); setEscolhida(null); } });
    };

    return (
        <NovoItem valor={form.data.pessoa} onChange={v => form.setData('pessoa', v)} rotulo="Nome de quem trabalha no setor"
            erro={form.errors.pessoa || form.errors.user_id} ocupado={form.processing} onEnviar={criar}>
            {escolhida ? (
                <p className="mt-2 flex flex-wrap items-center gap-x-2 text-xs" style={{ color: p.MUTED }}>
                    <span>Vai ficar ligada à conta de <strong style={{ color: p.TEXT }}>{escolhida.nome}</strong> ({escolhida.email}).</span>
                    <button type="button" onClick={() => setEscolhida(null)} className="font-medium" style={{ color: p.ACCENT }}>Não ligar</button>
                </p>
            ) : (
                <ContasParecidas contas={novas.contas} titulo="Já tem conta no sistema? Escolha para ligar:" acao="Usar esta conta" onEscolher={escolher} />
            )}
        </NovoItem>
    );
}

function NovoTipo() {
    const form = useForm({ tipo: '' });

    return (
        <NovoItem valor={form.data.tipo} onChange={v => form.setData('tipo', v)} rotulo="Novo tipo, ex.: Acerto de estoque"
            erro={form.errors.tipo} ocupado={form.processing}
            onEnviar={() => form.post(route('solicitacoes.setor.tipos.store'), { preserveScroll: true, onSuccess: () => form.reset() })} />
    );
}

/** O campo de pôr um item novo na lista, com o botão Adicionar. `children` vem logo abaixo (as contas parecidas). */
function NovoItem({ valor, onChange, rotulo, erro, ocupado, onEnviar, children }: {
    valor: string; onChange: (valor: string) => void; rotulo: string; erro?: string; ocupado: boolean; onEnviar: () => void; children?: ReactNode;
}) {
    const { p } = usePaletas();
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        onEnviar();
    };

    return (
        <form onSubmit={enviar} className="mt-3">
            <div className="flex gap-2">
                <input value={valor} onChange={e => onChange(e.target.value)} placeholder={rotulo} aria-label={rotulo} maxLength={80} autoComplete="off"
                    className={classeEntrada} style={estiloEntrada(p, !!erro)} />
                <Botao primario type="submit" disabled={ocupado || !valor.trim()}>Adicionar</Botao>
            </div>
            {erro && <p className="mt-1 text-xs" style={{ color: p.RED }}>{erro}</p>}
            {children}
        </form>
    );
}

/**
 * Uma lista do setor (pessoas ou tipos de pedido): renomear, tirar e voltar.
 * Nada se apaga. `detalhe`, `acoes` e `painel` acrescentam numa linha o que é
 * só de uma das listas (a conta de cada pessoa).
 */
function Lista<T extends Item>({ titulo, explicacao, itens, formulario, vazio, rotaAtualizar, sair, voltar, tituloInativos, detalhe, acoes, painel }: {
    titulo: string; explicacao: string; itens: T[]; formulario: ReactNode; vazio: string;
    rotaAtualizar: (id: number) => string; sair: string; voltar: string; tituloInativos: string;
    detalhe?: (item: T) => ReactNode; acoes?: (item: T, enviar: Enviar) => ReactNode; painel?: (item: T, enviar: Enviar) => ReactNode;
}) {
    const { p } = usePaletas();
    const [editando, setEditando] = useState<{ id: number; nome: string } | null>(null);
    const [erro, setErro] = useState('');
    const ativos = itens.filter(i => i.ativo);
    const inativos = itens.filter(i => !i.ativo);

    const enviar: Enviar = (metodo, rota, dados = {}, depois) => {
        setErro('');
        router.visit(rota, {
            method: metodo,
            data: dados,
            preserveScroll: true,
            onSuccess: () => depois?.(),
            onError: erros => setErro(String(Object.values(erros)[0] ?? 'Não foi possível salvar.')),
        });
    };
    const atualizar = (id: number, dados: { nome?: string; ativo?: boolean }, depois?: () => void) => enviar('patch', rotaAtualizar(id), dados, depois);

    return (
        <Cartao titulo={titulo} detalhe={ativos.length ? String(ativos.length) : undefined}>
            <p className="text-sm" style={{ color: p.MUTED }}>{explicacao}</p>
            {formulario}
            {erro && <div className="mt-3"><Aviso>{erro}</Aviso></div>}

            {ativos.length === 0 ? (
                <p className="mt-4 text-sm" style={{ color: p.MUTED }}>{vazio}</p>
            ) : (
                <ul className="mt-4" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                    {ativos.map(i => (
                        <li key={i.id} className="flex flex-wrap items-center justify-between gap-2 py-2" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                            {editando?.id === i.id ? (
                                <form className="flex flex-1 gap-2" onSubmit={e => { e.preventDefault(); atualizar(i.id, { nome: editando.nome }, () => setEditando(null)); }}>
                                    <input value={editando.nome} onChange={e => setEditando({ id: i.id, nome: e.target.value })} autoFocus maxLength={80}
                                        aria-label={`Novo nome para ${i.nome}`} className={classeEntrada} style={estiloEntrada(p)} />
                                    <Botao primario type="submit" disabled={!editando.nome.trim()}>Salvar</Botao>
                                    <Botao onClick={() => setEditando(null)}>Cancelar</Botao>
                                </form>
                            ) : (
                                <>
                                    <span className="min-w-0">
                                        <span className="block truncate text-sm" style={{ color: p.TEXT }}>{i.nome}</span>
                                        {detalhe?.(i)}
                                    </span>
                                    <span className="flex flex-wrap gap-1">
                                        {acoes?.(i, enviar)}
                                        <button type="button" onClick={() => setEditando({ id: i.id, nome: i.nome })} className={BOTAO_DA_LINHA} style={{ color: p.ACCENT }}>Renomear</button>
                                        <button type="button" onClick={() => atualizar(i.id, { ativo: false })} className={BOTAO_DA_LINHA} style={{ color: p.MUTED }}>{sair}</button>
                                    </span>
                                    {painel?.(i, enviar)}
                                </>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {inativos.length > 0 && (
                <details className="mt-4">
                    <summary className="cursor-pointer text-xs font-medium" style={{ color: p.MUTED }}>{tituloInativos} ({inativos.length})</summary>
                    <ul className="mt-2 space-y-1">
                        {inativos.map(i => (
                            <li key={i.id} className="flex items-center justify-between gap-2 text-sm">
                                <span className="truncate" style={{ color: p.MUTED }}>{i.nome}</span>
                                <button type="button" onClick={() => atualizar(i.id, { ativo: true })} className={BOTAO_DA_LINHA} style={{ color: p.ACCENT }}>{voltar}</button>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </Cartao>
    );
}
