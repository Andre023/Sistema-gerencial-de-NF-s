import { Head, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Cartao, LinkBotao, Pagina, usePaletas, usePermissoes } from '@/Components/padaria/ui';
import { ChipStatus } from '@/Components/solicitacoes/ui';
import { haQuanto, SolicitacaoPublica } from '@/lib/solicitacoes';

/**
 * Solicitações, dentro do sistema: pedir algo a um setor e acompanhar os
 * pedidos feitos com a conta. Quem atende entra com a senha do setor.
 */
export default function Index({ setores, meus, setorLogado }: {
    setores: { nome: string; slug: string }[];
    meus: SolicitacaoPublica[];
    setorLogado: { id: number; nome: string; abertas: number } | null;
}) {
    const { p } = usePaletas();
    const can = usePermissoes();

    return (
        <AuthenticatedLayout>
            <Head title="Solicitações" />
            <Pagina>
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Solicitações</h1>
                        <p className="mt-1 max-w-2xl text-sm" style={{ color: p.MUTED }}>
                            Peça algo a outro setor e acompanhe até ficar pronto. Quem atende vê o pedido na hora, com aviso.
                        </p>
                    </div>
                    {can.gerenciarSolicitacoes && <LinkBotao href={route('solicitacoes.setores.index')}>Setores e senhas</LinkBotao>}
                </header>

                <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="space-y-5">
                        <Cartao titulo="Fazer um pedido">
                            {setores.length === 0 ? (
                                <p className="text-sm" style={{ color: p.MUTED }}>
                                    Nenhum setor recebe pedidos ainda.{can.gerenciarSolicitacoes && ' Crie o primeiro em “Setores e senhas”.'}
                                </p>
                            ) : (
                                <ul className="grid gap-2 sm:grid-cols-2">
                                    {setores.map(s => (
                                        <li key={s.slug}>
                                            <Link href={route('solicitacoes.publico.formulario', s.slug)}
                                                className="flex items-center justify-between gap-3 rounded-lg px-3 py-3 text-sm font-medium transition-opacity hover:opacity-85"
                                                style={{ background: p.BG, border: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                {s.nome}
                                                <span aria-hidden style={{ color: p.MUTED }}>›</span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Cartao>

                        <Cartao titulo="Meus pedidos" detalhe={meus.length ? `${meus.length}` : undefined} semPadding>
                            {meus.length === 0 ? (
                                <p className="px-4 py-6 text-sm sm:px-5" style={{ color: p.MUTED }}>Os pedidos que você fizer com a sua conta aparecem aqui.</p>
                            ) : (
                                <ul>
                                    {meus.map((s, i) => (
                                        <li key={s.codigo} style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined }}>
                                            <Link href={route('solicitacoes.publico.acompanhar', s.codigo)} className="block px-4 py-3 transition-opacity hover:opacity-85 sm:px-5">
                                                <span className="flex flex-wrap items-center gap-2">
                                                    <ChipStatus status={s.status} visao="publica" />
                                                    <span className="text-sm font-medium" style={{ color: p.TEXT }}>{s.setor}{s.tipo ? ` · ${s.tipo}` : ''}</span>
                                                    <span className="ml-auto text-xs" style={{ color: p.MUTED }}>{haQuanto(s.criadaEm)}</span>
                                                </span>
                                                <span className="mt-1 block truncate text-sm" style={{ color: p.MUTED }}>{s.descricao}</span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Cartao>
                    </div>

                    <Cartao titulo="Para quem atende">
                        {setorLogado ? (
                            <>
                                <p className="text-sm" style={{ color: p.TEXT }}>Este navegador está conectado como o setor <strong>{setorLogado.nome}</strong>.</p>
                                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>
                                    {setorLogado.abertas === 0 ? 'Nenhum pedido na fila.' : setorLogado.abertas === 1 ? '1 pedido na fila.' : `${setorLogado.abertas} pedidos na fila.`}
                                </p>
                                <div className="mt-3"><LinkBotao href={route('solicitacoes.setor.painel')} primario>Abrir a fila do setor</LinkBotao></div>
                            </>
                        ) : (
                            <>
                                <p className="text-sm" style={{ color: p.MUTED }}>
                                    Trabalha num setor que atende pedidos? Entre com a senha do setor. Os avisos de pedido novo passam a chegar também aqui, em qualquer tela do sistema.
                                </p>
                                <div className="mt-3"><LinkBotao href={route('solicitacoes.setor.entrar')}>Entrar como setor</LinkBotao></div>
                            </>
                        )}
                    </Cartao>
                </div>
            </Pagina>
        </AuthenticatedLayout>
    );
}
