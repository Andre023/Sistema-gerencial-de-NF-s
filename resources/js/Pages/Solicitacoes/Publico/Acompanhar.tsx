import { useEffect } from 'react';
import { Link, router } from '@inertiajs/react';
import { Cartao, usePaletas } from '@/Components/padaria/ui';
import { BotaoCopiar, ChipPrioridade, ChipStatus, SeloDasLojas, useQuemEsta } from '@/Components/solicitacoes/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import DesfazerPedido from '@/Components/solicitacoes/DesfazerPedido';

import { dataHora, guardarCodigo, SolicitacaoPublica } from '@/lib/solicitacoes';

/**
 * A página do pedido, aberta pelo link que a pessoa recebeu. Mostra em que pé
 * está, nunca quem está fazendo. Enquanto o pedido não termina, a página se
 * atualiza sozinha.
 */

const ATUALIZAR = 30_000;

export default function Acompanhar({ solicitacao: s, nova }: { solicitacao: SolicitacaoPublica; nova: boolean }) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    const link = route('solicitacoes.publico.acompanhar', s.codigo);
    const terminou = s.status === 'resolvida' || s.status === 'recusada';

    useEffect(() => guardarCodigo(s.codigo), [s.codigo]);

    useEffect(() => {
        if (terminou) return;
        const t = window.setInterval(() => {
            if (document.visibilityState === 'visible') router.reload({ only: ['solicitacao'] });
        }, ATUALIZAR);
        return () => window.clearInterval(t);
    }, [terminou]);

    // A linha do andamento: recebido → em andamento → resolvido (ou: não será feito).
    const passos = [
        { rotulo: 'Recebido', quando: s.criadaEm, feito: true },
        { rotulo: 'Em andamento', quando: s.assumidaEm, feito: s.status !== 'aberta' && !!s.assumidaEm },
        s.status === 'recusada'
            ? { rotulo: 'Não será feito', quando: s.concluidaEm, feito: true }
            : { rotulo: 'Resolvido', quando: s.concluidaEm, feito: s.status === 'resolvida' },
    ];

    return (
        <LayoutPublico titulo={`Pedido ${s.codigoLegivel}`}
            caminho={[...inicioDoCaminho(temConta), { rotulo: 'Acompanhar um pedido', href: route('solicitacoes.publico.buscar') }, { rotulo: `Pedido ${s.codigoLegivel}` }]}>
            {nova && (
                <section className="rounded-xl p-4 sm:p-5" style={{ background: p.GREEN + '14', border: `1px solid ${p.GREEN}55` }} role="status">
                    <h1 className="text-base font-semibold" style={{ color: p.TEXT }}>Pedido enviado para {s.setor}</h1>
                    <p className="mt-1 text-sm" style={{ color: p.TEXT }}>
                        Guarde este link: é por ele que você vê se o pedido já foi feito. Este aparelho também lembra dele em “Acompanhar um pedido”.
                    </p>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <code className="min-w-0 flex-1 truncate rounded-md px-3 py-2 text-sm" style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>{link}</code>
                        <BotaoCopiar texto={link} primario />
                    </div>
                </section>
            )}

            <Cartao>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <p className="text-xs font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>Pedido para {s.setor}</p>
                        <h2 className="text-lg font-semibold" style={{ color: p.TEXT }}>{s.tipo ?? 'Pedido'}</h2>
                        <p className="mt-0.5 text-xs" style={{ color: p.MUTED }}>
                            Código <span className="font-mono font-semibold" style={{ color: p.TEXT }}>{s.codigoLegivel}</span> · feito por {s.solicitante}
                            {s.paraQuem && <> · para {s.paraQuem}</>}
                        </p>
                        {s.lojas && <div className="mt-1.5 flex"><SeloDasLojas lojas={s.lojas} /></div>}
                    </div>
                    <span className="flex flex-wrap items-center gap-2">
                        <ChipPrioridade prioridade={s.prioridade} />
                        <ChipStatus status={s.status} visao="publica" />
                    </span>
                </div>

                <ol className="mt-5 grid gap-3 sm:grid-cols-3" aria-label="Andamento do pedido">
                    {passos.map((passo, i) => {
                        const cor = passo.feito ? (s.status === 'recusada' && i === 2 ? p.MUTED : p.GREEN) : p.BORDER;
                        return (
                            <li key={passo.rotulo} className="rounded-lg px-3 py-2.5" style={{ borderTop: `3px solid ${cor}`, background: p.BG }}>
                                <span className="block text-sm font-medium" style={{ color: passo.feito ? p.TEXT : p.MUTED }}>{passo.rotulo}</span>
                                <span className="block text-xs" style={{ color: p.MUTED }}>{passo.feito && passo.quando ? dataHora(passo.quando) : i === 1 && s.status === 'aberta' ? 'Esperando alguém do setor pegar' : '—'}</span>
                            </li>
                        );
                    })}
                </ol>

                {s.resposta && (
                    <div className="mt-5 rounded-lg px-4 py-3" style={{ background: (s.status === 'recusada' ? p.AMBER : p.GREEN) + '14', border: `1px solid ${(s.status === 'recusada' ? p.AMBER : p.GREEN)}40` }}>
                        <p className="text-xs font-medium" style={{ color: p.MUTED }}>Resposta do setor</p>
                        <p className="mt-0.5 whitespace-pre-wrap text-sm" style={{ color: p.TEXT }}>{s.resposta}</p>
                    </div>
                )}

                <div className="mt-5">
                    <p className="text-xs font-medium" style={{ color: p.MUTED }}>O que foi pedido</p>
                    <p className="mt-1 whitespace-pre-wrap break-words text-sm" style={{ color: p.TEXT }}>{s.descricao}</p>
                </div>

                {/* Ninguém do setor pegou ainda: quem pediu pode desfazer (não há editar). */}
                <DesfazerPedido codigo={s.codigo} codigoLegivel={s.codigoLegivel} setor={s.setor} pode={s.status === 'aberta'}
                    moldura={botao => (
                        <div className="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-lg px-4 py-3" style={{ background: p.BG, border: `1px solid ${p.BORDER}` }}>
                            <p className="text-sm" style={{ color: p.MUTED }}>Ninguém do setor começou ainda. Precisa mudar algo? Desfaça o pedido e faça outro.</p>
                            {botao}
                        </div>
                    )} />

                {!terminou && <p className="mt-5 text-xs" style={{ color: p.MUTED }}>Esta página se atualiza sozinha enquanto estiver aberta.</p>}
            </Cartao>

            <div className="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                {s.setorSlug && <Link href={route('solicitacoes.publico.formulario', s.setorSlug)} className="font-medium" style={{ color: p.ACCENT }}>Fazer outro pedido para {s.setor}</Link>}
                <Link href={route('solicitacoes.publico.buscar')} className="font-medium" style={{ color: p.ACCENT }}>Meus pedidos neste aparelho</Link>
            </div>
        </LayoutPublico>
    );
}
