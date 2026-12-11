import { Head, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Cartao, LinkBotao, Pagina, usePaletas, usePermissoes } from '@/Components/padaria/ui';
import { ChipPrioridade, ChipStatus } from '@/Components/solicitacoes/ui';
import { haQuanto, SolicitacaoPublica } from '@/lib/solicitacoes';

interface PedidoParaVoce extends SolicitacaoPublica { paraVoce: boolean; fazendo: string | null }

/**
 * Solicitações, dentro do sistema: pedir algo a um setor e acompanhar os
 * pedidos feitos com a conta. Quem atende entra com a senha do setor.
 *
 * Quem está na lista de um setor, com a conta ligada, vê também os pedidos em
 * aberto para ela (ou para o setor, sem ninguém escolhido), urgente primeiro.
 */
export default function Index({ setores, meus, paraVoce, setorLogado }: {
    setores: { nome: string; slug: string }[];
    meus: SolicitacaoPublica[];
    paraVoce: { setor: string; pedidos: PedidoParaVoce[] } | null;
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
                    {can.gerenciarSolicitacoes && (
                        <div className="flex flex-wrap gap-2">
                            <LinkBotao href={route('solicitacoes.todas.index')}>Todas as solicitações</LinkBotao>
                            <LinkBotao href={route('solicitacoes.setores.index')}>Setores e senhas</LinkBotao>
                        </div>
                    )}
                </header>

                <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="space-y-5">
                        {paraVoce && <PedidosParaVoce setor={paraVoce.setor} pedidos={paraVoce.pedidos} setorLogado={setorLogado?.nome === paraVoce.setor} />}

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
                                                    <ChipPrioridade prioridade={s.prioridade} compacto />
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
                        ) : paraVoce ? (
                            <>
                                <p className="text-sm" style={{ color: p.TEXT }}>Você está na lista do setor <strong>{paraVoce.setor}</strong>.</p>
                                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>
                                    Os pedidos para você (e os do setor sem ninguém escolhido) chegam na tela, em qualquer página do sistema. Para assumir e resolver, entre na fila com a senha do setor.
                                </p>
                                <div className="mt-3"><LinkBotao href={route('solicitacoes.setor.entrar')}>Entrar como setor</LinkBotao></div>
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

/**
 * Os pedidos em aberto para quem está na lista do setor: os que escolheram esta
 * pessoa e os do setor sem ninguém escolhido. Para assumir e resolver, a fila
 * do setor (com a senha do setor).
 */
function PedidosParaVoce({ setor, pedidos, setorLogado }: { setor: string; pedidos: PedidoParaVoce[]; setorLogado: boolean }) {
    const { p } = usePaletas();

    return (
        <section id="para-voce" className="scroll-mt-20">
            <Cartao titulo={`Pedidos para você · ${setor}`} detalhe={pedidos.length ? `${pedidos.length}` : undefined} semPadding>
                {pedidos.length === 0 ? (
                    <p className="px-4 py-6 text-sm sm:px-5" style={{ color: p.MUTED }}>
                        Nenhum pedido em aberto para você agora. Quando alguém pedir ao setor {setor} e escolher você (ou não escolher ninguém), o aviso aparece na tela.
                    </p>
                ) : (
                    <ul>
                        {pedidos.map((s, i) => (
                            <li key={s.codigo} className="px-4 py-3 sm:px-5"
                                style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined }}>
                                <span className="flex flex-wrap items-center gap-2">
                                    <ChipPrioridade prioridade={s.prioridade} compacto />
                                    <ChipStatus status={s.status} visao="setor">{s.status === 'em_andamento' && s.fazendo ? `Fazendo: ${s.fazendo}` : undefined}</ChipStatus>
                                    <span className="text-sm font-medium" style={{ color: p.TEXT }}>{s.tipo ?? 'Pedido'}</span>
                                    <span className="text-xs font-medium" style={{ color: s.paraVoce ? p.ACCENT : p.MUTED }}>{s.paraVoce ? 'Para você' : 'Para o setor'}</span>
                                    <span className="ml-auto text-xs" style={{ color: p.MUTED }}>{haQuanto(s.criadaEm)}</span>
                                </span>
                                <span className="mt-1 block whitespace-pre-wrap break-words text-sm line-clamp-3" style={{ color: p.TEXT }}>{s.descricao}</span>
                                <span className="mt-0.5 block text-xs" style={{ color: p.MUTED }}>Pedido por {s.solicitante} · <span className="font-mono">{s.codigoLegivel}</span></span>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="px-4 py-3 sm:px-5" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                    <LinkBotao href={route('solicitacoes.setor.painel')} primario={pedidos.length > 0}>
                        {setorLogado ? 'Abrir a fila do setor' : 'Abrir a fila do setor (pede a senha do setor)'}
                    </LinkBotao>
                </div>
            </Cartao>
        </section>
    );
}
