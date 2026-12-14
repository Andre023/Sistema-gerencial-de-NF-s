import { FormEvent, ReactNode, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Aviso, Botao, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import ContasParecidas, { ContaSugerida, useContasParecidas } from '@/Components/solicitacoes/ContasParecidas';

/**
 * As listas de um setor das Solicitações (pessoas e tipos de pedido): pôr,
 * renomear, tirar e voltar. Nada se apaga: quem sai da lista fica guardado,
 * para o histórico continuar dizendo quem fez cada pedido.
 *
 * A lista de pessoas aparece em dois lugares, os dois só do administrador e
 * com as mesmas rotas e regras no servidor (ListaDoSetor): os Ajustes de um
 * setor e Configurações › Pessoas dos setores (todos os setores). Os endereços
 * vêm de fora (`RotasDePessoas`).
 */

export interface Item { id: number; nome: string; ativo: boolean }
export interface PessoaDaLista extends Item { conta: ContaSugerida | null }

/** Para onde cada ação da lista de pessoas vai. */
export interface RotasDePessoas {
    criar: string;
    atualizar: (id: number) => string;
    ligar: (id: number) => string;
    soltar: (id: number) => string;
    /** Onde procurar as contas com nome parecido. */
    contas: string;
}

export const EXPLICACAO_PESSOAS = 'A lista para escolher quem está fazendo cada pedido, e para quem pede escolher quem precisa atender (os nomes aparecem no formulário de pedido). Ao digitar o nome, aparecem as contas do sistema com nome parecido: com a conta ligada, a pessoa recebe na tela os pedidos para ela. Conta que já está em algum setor não aparece.';

export type Enviar = (metodo: 'patch' | 'put' | 'delete', rota: string, dados?: Record<string, string | number | boolean>, depois?: () => void) => void;

const BOTAO_DA_LINHA = 'rounded-md px-2 py-1 text-xs font-medium';

/**
 * Quem trabalha no setor. Ao digitar o nome, as contas do sistema com nome
 * parecido aparecem para ligar a pessoa à conta dela (ou depois, em "Ligar à
 * conta"). Conta que já está em algum setor não aparece: uma conta, um setor.
 */
export function ListaDePessoas({ pessoas, rotas, titulo = 'Pessoas do setor', explicacao = EXPLICACAO_PESSOAS }: {
    pessoas: PessoaDaLista[]; rotas: RotasDePessoas; titulo?: string; explicacao?: string;
}) {
    const { p } = usePaletas();
    const [ligando, setLigando] = useState<{ id: number; busca: string } | null>(null);
    const daPessoa = useContasParecidas(ligando?.busca ?? '', rotas.contas);

    return (
        <Lista
            titulo={titulo}
            explicacao={explicacao}
            itens={pessoas}
            formulario={<NovaPessoa rotas={rotas} />}
            vazio="Ninguém na lista ainda. Sem a lista, os pedidos andam sem dizer quem está fazendo."
            rotaAtualizar={rotas.atualizar}
            sair="Tirar da lista"
            voltar="Voltar para a lista"
            tituloInativos="Fora da lista"
            detalhe={i => i.conta && (
                <span className="block truncate text-xs" style={{ color: p.MUTED }}>Conta: {i.conta.nome} · {i.conta.email}</span>
            )}
            acoes={(i, enviar) => i.conta ? (
                <button type="button" onClick={() => enviar('delete', rotas.soltar(i.id))}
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
                        onEscolher={conta => enviar('put', rotas.ligar(i.id), { user_id: conta.id }, () => setLigando(l => (l?.id === i.id ? null : l)))} />
                    {daPessoa.pronto && daPessoa.contas.length === 0 && (
                        <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Nenhuma conta livre com nome parecido. Contas que já estão em algum setor não aparecem.</p>
                    )}
                </div>
            )}
        />
    );
}

/** Pôr alguém na lista; se o nome lembra uma conta livre, dá para já ligar a pessoa a ela. */
function NovaPessoa({ rotas }: { rotas: RotasDePessoas }) {
    const { p } = usePaletas();
    const form = useForm<{ pessoa: string; user_id?: number }>({ pessoa: '' });
    const [escolhida, setEscolhida] = useState<ContaSugerida | null>(null);
    const novas = useContasParecidas(escolhida ? '' : form.data.pessoa, rotas.contas);

    const escolher = (conta: ContaSugerida) => {
        setEscolhida(conta);
        form.setData('pessoa', conta.nome);
    };
    const criar = () => {
        form.transform(dados => ({ ...dados, user_id: escolhida?.id ?? null }));
        form.post(rotas.criar, { preserveScroll: true, onSuccess: () => { form.reset(); setEscolhida(null); } });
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

/** O campo de pôr um item novo na lista, com o botão Adicionar. `children` vem logo abaixo (as contas parecidas). */
export function NovoItem({ valor, onChange, rotulo, erro, ocupado, onEnviar, children }: {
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
export function Lista<T extends Item>({ titulo, explicacao, itens, formulario, vazio, rotaAtualizar, sair, voltar, tituloInativos, detalhe, acoes, painel }: {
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
