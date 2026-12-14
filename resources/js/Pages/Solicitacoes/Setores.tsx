import { FormEvent, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CaminhoDaPagina } from '@/Components/solicitacoes/Caminho';
import { Botao, Campo, Cartao, classeEntrada, estiloEntrada, LinkBotao, Pagina, usePaletas, Vazio } from '@/Components/padaria/ui';
import { BotaoCopiar, Dialogo } from '@/Components/solicitacoes/ui';

/**
 * Os setores do balcão de solicitações (só o administrador). Cada setor tem uma
 * senha, dividida por quem trabalha nele. Setor não se apaga: desativado, sai
 * do formulário e do login, e os pedidos dele ficam guardados.
 *
 * Os ajustes de cada setor (quem trabalha nele e os tipos de pedido) também
 * são só do administrador: o botão "Ajustes" de cada setor ativo.
 */

interface Setor { id: number; nome: string; slug: string; link: string; ativo: boolean; pessoas: number; abertas: number; emAndamento: number; resolvidas: number }

export default function Setores({ setores, linkGeral, linkLogin }: { setores: Setor[]; linkGeral: string; linkLogin: string }) {
    const { p } = usePaletas();
    const form = useForm({ nome: '', senha: '' });
    const [verSenha, setVerSenha] = useState(false);
    const [trocandoSenha, setTrocandoSenha] = useState<Setor | null>(null);
    const [renomeando, setRenomeando] = useState<{ id: number; nome: string } | null>(null);
    const [erroLinha, setErroLinha] = useState<{ id: number; texto: string } | null>(null);

    const criar = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('solicitacoes.setores.store'), { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const atualizar = (s: Setor, dados: { nome?: string; ativo?: boolean }, depois?: () => void) => {
        setErroLinha(null);
        router.patch(route('solicitacoes.setores.update', s.id), dados, {
            preserveScroll: true,
            onSuccess: () => depois?.(),
            onError: erros => setErroLinha({ id: s.id, texto: String(Object.values(erros)[0]) }),
        });
    };

    return (
        <AuthenticatedLayout header={
            <CaminhoDaPagina passos={[{ rotulo: 'Solicitações', href: route('solicitacoes.index') }, { rotulo: 'Setores e senhas' }]} />
        }>
            <Head title="Setores das solicitações" />
            <Pagina largo>
                <header>
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Setores das solicitações</h1>
                    <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                        Cada setor recebe pedidos pelo próprio link e entra com uma senha só, dividida por quem trabalha nele. Trocar a senha tira todo mundo que estava conectado com a antiga. Em “Ajustes” ficam as pessoas e os tipos de pedido de cada setor: só o administrador vê.
                    </p>
                </header>

                <div className="grid gap-5 lg:grid-cols-2">
                    <Cartao titulo="Novo setor">
                        <form onSubmit={criar} className="space-y-3">
                            <Campo rotulo="Nome do setor" erro={form.errors.nome}>
                                <input value={form.data.nome} onChange={e => form.setData('nome', e.target.value)} maxLength={80} placeholder="Ex.: Eficiência Operacional"
                                    className={classeEntrada} style={estiloEntrada(p, !!form.errors.nome)} />
                            </Campo>
                            <Campo rotulo="Senha do setor" erro={form.errors.senha} dica="Pelo menos 6 caracteres. Passe para quem trabalha no setor.">
                                <div className="flex gap-2">
                                    <input type={verSenha ? 'text' : 'password'} value={form.data.senha} onChange={e => form.setData('senha', e.target.value)}
                                        autoComplete="new-password" className={classeEntrada} style={estiloEntrada(p, !!form.errors.senha)} />
                                    <Botao onClick={() => setVerSenha(v => !v)} aria-pressed={verSenha}>{verSenha ? 'Esconder' : 'Mostrar'}</Botao>
                                </div>
                            </Campo>
                            <Botao primario type="submit" disabled={form.processing || !form.data.nome.trim() || form.data.senha.length < 6}>Criar setor</Botao>
                        </form>
                    </Cartao>

                    <Cartao titulo="Links para passar adiante">
                        <dl className="space-y-4 text-sm">
                            <div>
                                <dt className="font-medium" style={{ color: p.TEXT }}>Fazer um pedido (todos os setores)</dt>
                                <dd className="mt-1 flex flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 truncate rounded-md px-2.5 py-1.5 text-xs" style={{ background: p.BG, color: p.TEXT }}>{linkGeral}</code>
                                    <BotaoCopiar texto={linkGeral} />
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium" style={{ color: p.TEXT }}>Entrar como setor</dt>
                                <dd className="mt-1 flex flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 truncate rounded-md px-2.5 py-1.5 text-xs" style={{ background: p.BG, color: p.TEXT }}>{linkLogin}</code>
                                    <BotaoCopiar texto={linkLogin} />
                                </dd>
                            </div>
                        </dl>
                    </Cartao>
                </div>

                <Cartao titulo="Setores" detalhe={setores.length ? `${setores.filter(s => s.ativo).length} ativos` : undefined} semPadding>
                    {setores.length === 0 ? <Vazio>Nenhum setor ainda. Crie o primeiro acima.</Vazio> : (
                        <ul>
                            {setores.map((s, i) => (
                                <li key={s.id} className="space-y-2 px-4 py-4 sm:px-5" style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined, opacity: s.ativo ? 1 : 0.7 }}>
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        {renomeando?.id === s.id ? (
                                            <form className="flex flex-1 flex-wrap gap-2" onSubmit={e => { e.preventDefault(); atualizar(s, { nome: renomeando.nome }, () => setRenomeando(null)); }}>
                                                <input value={renomeando.nome} onChange={e => setRenomeando({ id: s.id, nome: e.target.value })} autoFocus maxLength={80}
                                                    aria-label={`Novo nome para ${s.nome}`} className={`${classeEntrada} max-w-sm`} style={estiloEntrada(p)} />
                                                <Botao primario type="submit" disabled={!renomeando.nome.trim()}>Salvar</Botao>
                                                <Botao onClick={() => setRenomeando(null)}>Cancelar</Botao>
                                            </form>
                                        ) : (
                                            <h3 className="flex items-center gap-2 text-sm font-semibold" style={{ color: p.TEXT }}>
                                                {s.nome}
                                                {!s.ativo && <span className="rounded px-1.5 py-px text-[11px] font-medium" style={{ background: p.BORDER, color: p.MUTED }}>desativado</span>}
                                            </h3>
                                        )}
                                        <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>
                                            {s.abertas} na fila · {s.emAndamento} sendo feitos · {s.resolvidas} resolvidos · {s.pessoas} {s.pessoas === 1 ? 'pessoa' : 'pessoas'} na lista
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <code className="min-w-0 flex-1 truncate rounded-md px-2.5 py-1.5 text-xs" style={{ background: p.BG, color: p.MUTED }}>{s.link}</code>
                                        <BotaoCopiar texto={s.link} />
                                        {s.ativo && <LinkBotao href={route('solicitacoes.setores.ajustes', s.id)}>Ajustes</LinkBotao>}
                                        <Botao onClick={() => setRenomeando({ id: s.id, nome: s.nome })}>Renomear</Botao>
                                        <Botao onClick={() => setTrocandoSenha(s)}>Trocar senha</Botao>
                                        <Botao perigo={s.ativo} onClick={() => atualizar(s, { ativo: !s.ativo })}>{s.ativo ? 'Desativar' : 'Reativar'}</Botao>
                                    </div>
                                    {erroLinha?.id === s.id && <p className="text-xs" style={{ color: p.RED }}>{erroLinha.texto}</p>}
                                </li>
                            ))}
                        </ul>
                    )}
                </Cartao>
            </Pagina>

            {trocandoSenha && <DialogoDeSenha setor={trocandoSenha} aoFechar={() => setTrocandoSenha(null)} />}
        </AuthenticatedLayout>
    );
}

function DialogoDeSenha({ setor, aoFechar }: { setor: Setor; aoFechar: () => void }) {
    const { p } = usePaletas();
    const form = useForm({ senha: '' });
    const [ver, setVer] = useState(false);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('solicitacoes.setores.senha', setor.id), { preserveScroll: true, onSuccess: aoFechar });
    };

    return (
        <Dialogo titulo={`Trocar a senha de ${setor.nome}`} subtitulo="Quem estava conectado com a senha antiga, em qualquer computador, precisa entrar de novo." aoFechar={aoFechar} travado={form.processing}>
            <form onSubmit={enviar} className="space-y-4">
                <Campo rotulo="Senha nova" erro={form.errors.senha} dica="Pelo menos 6 caracteres.">
                    <div className="flex gap-2">
                        <input type={ver ? 'text' : 'password'} value={form.data.senha} onChange={e => form.setData('senha', e.target.value)} autoFocus
                            autoComplete="new-password" className={classeEntrada} style={estiloEntrada(p, !!form.errors.senha)} />
                        <Botao onClick={() => setVer(v => !v)} aria-pressed={ver}>{ver ? 'Esconder' : 'Mostrar'}</Botao>
                    </div>
                </Campo>
                <div className="flex justify-end gap-2">
                    <Botao onClick={aoFechar} disabled={form.processing}>Voltar</Botao>
                    <Botao primario type="submit" disabled={form.processing || form.data.senha.length < 6}>Trocar senha</Botao>
                </div>
            </form>
        </Dialogo>
    );
}
