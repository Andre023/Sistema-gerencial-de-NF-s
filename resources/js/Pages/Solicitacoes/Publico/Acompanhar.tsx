import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Cartao, usePaletas } from '@/Components/padaria/ui';
import { BotaoCopiar, ChipPrioridade, ChipStatus, SeloDasLojas, useQuemEsta } from '@/Components/solicitacoes/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import DesfazerPedido from '@/Components/solicitacoes/DesfazerPedido';
import { ConversaDoPedido } from '@/Components/solicitacoes/Conversa';
import { somLigado } from '@/Components/solicitacoes/AvisosDoSetor';
import { biparSolicitacao } from '@/lib/som';

import {
    AVISO_DA_MUDANCA, Comentario, dataHora, guardarCodigo, MudancaDoPedido, SolicitacaoPublica, StatusSolicitacao, textoDasLojas, VozDaConversa,
} from '@/lib/solicitacoes';

/**
 * A página do pedido, aberta pelo link que a pessoa recebeu. Mostra em que pé
 * está, nunca quem está fazendo. A página se atualiza sozinha (devagar depois
 * que o pedido termina, para ver se foi reaberto).
 *
 * Ficou pronto (resolvido): a página ganha o quadro verde "Pedido pronto".
 * Qualquer mudança com a página aberta (alguém começou a fazer, ficou pronto,
 * foi recusado, voltou para a fila, foi corrigido) toca o som e avisa no
 * Windows. Com a conta do sistema aberta quem avisa é o aviso da conta
 * (NovidadesDoPedido), em qualquer tela; aqui é para quem pediu sem conta.
 *
 * Embaixo, os comentários: quem pediu conversa com o setor pelo próprio
 * pedido. Comentário novo do setor com a página aberta também toca o som e
 * avisa no Windows (sem conta). O aviso de comentário abre a página já na
 * conversa (`?comentar=1`).
 */

const ATUALIZAR = 30_000;
/** Pedido terminado: confere de vez em quando, só para ver se foi reaberto. */
const ATUALIZAR_TERMINADO = 120_000;

/** O que mudou entre duas atualizações da página (a página não sabe quem fez nem vê a troca de pessoa). */
function aMudanca(antes: StatusSolicitacao, agora: StatusSolicitacao): MudancaDoPedido {
    if (antes === agora) return 'editada';
    if (agora === 'aberta') return antes === 'em_andamento' ? 'devolvida' : 'reaberta';
    return agora === 'em_andamento' ? 'assumida' : agora;
}

export default function Acompanhar({ solicitacao: s, nova, conversa }: {
    solicitacao: SolicitacaoPublica; nova: boolean; conversa: { comentarios: Comentario[]; voz: VozDaConversa };
}) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    const link = route('solicitacoes.publico.acompanhar', s.codigo);
    const terminou = s.status === 'resolvida' || s.status === 'recusada';
    // Veio pelo aviso de comentário: a página abre já na conversa.
    const [focarConversa] = useState(() => { try { return new URLSearchParams(window.location.search).get('comentar') === '1'; } catch { return false; } });

    // Comentário novo do setor com a página aberta: som e aviso do Windows (só sem conta; com conta, avisa o aviso da conta).
    const chegouComentario = (novos: Comentario[]) => {
        if (temConta) return;
        if (somLigado()) biparSolicitacao();
        if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
        const ultimo = novos[novos.length - 1];
        try {
            const aviso = new Notification(`${AVISO_DA_MUDANCA.comentario.titulo} · ${s.setor ?? 'Solicitações'}`, {
                body: `${ultimo.nome}: ${ultimo.texto}${s.tipo ? `\n${s.tipo}` : ''}`,
                tag: `solicitacao-novidade-${s.codigo}`,
                icon: '/favicon-32.png',
            });
            aviso.onclick = () => { window.focus(); aviso.close(); };
        } catch { /* a conversa mostra o comentário do mesmo jeito */ }
    };

    useEffect(() => guardarCodigo(s.codigo), [s.codigo]);

    // Mudou com a página aberta: som e aviso do Windows (só sem conta).
    const assinatura = JSON.stringify([s.status, s.tipo, s.descricao, s.prioridade, s.paraQuem, textoDasLojas(s.lojas), s.resposta]);
    const antes = useRef({ codigo: s.codigo, status: s.status, assinatura });
    useEffect(() => {
        const anterior = antes.current;
        antes.current = { codigo: s.codigo, status: s.status, assinatura };
        // Abriu outro pedido na mesma página: não é mudança.
        if (anterior.codigo !== s.codigo || anterior.assinatura === assinatura || temConta) return;
        if (somLigado()) biparSolicitacao();
        if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
            const { titulo, frase } = AVISO_DA_MUDANCA[aMudanca(anterior.status, s.status)];
            const rotulo = s.status === 'recusada' ? 'Motivo' : 'Resposta';
            try {
                const aviso = new Notification(`${titulo} · ${s.setor ?? 'Solicitações'}`, {
                    body: `${frase}.${s.tipo ? `\n${s.tipo}` : ''}${s.resposta ? `\n${rotulo}: ${s.resposta}` : ''}`,
                    // O mesmo do aviso da conta: uma mudança nova no pedido troca o aviso dele.
                    tag: `solicitacao-novidade-${s.codigo}`,
                    icon: '/favicon-32.png',
                });
                aviso.onclick = () => { window.focus(); aviso.close(); };
            } catch { /* a página mostra a mudança do mesmo jeito */ }
        }
    }, [assinatura, s.status, s.setor, s.tipo, s.resposta, s.codigo, temConta]);

    useEffect(() => {
        const t = window.setInterval(() => {
            // A conversa vem junto: uma consulta só (ver ConversaDoPedido, conferirSozinha).
            if (document.visibilityState === 'visible') router.reload({ only: ['solicitacao', 'conversa'] });
        }, terminou ? ATUALIZAR_TERMINADO : ATUALIZAR);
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

            {s.status === 'resolvida' && (
                <section className="rounded-xl px-4 py-3 sm:px-5" role="status"
                    style={{ backgroundColor: p.SURFACE, backgroundImage: `linear-gradient(${p.GREEN}1f, ${p.GREEN}1f)`, border: `1px solid ${p.GREEN}`, borderLeft: `4px solid ${p.GREEN}` }}>
                    <h1 className="text-base font-semibold" style={{ color: p.GREEN }}>✓ Pedido pronto</h1>
                    <p className="mt-0.5 text-sm" style={{ color: p.TEXT }}>
                        {s.setor ? `O setor ${s.setor}` : 'O setor'} marcou este pedido como resolvido{s.concluidaEm ? ` em ${dataHora(s.concluidaEm)}` : ''}.
                    </p>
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

                {!terminou && (
                    <p className="mt-5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs" style={{ color: p.MUTED }}>
                        Esta página se atualiza sozinha enquanto estiver aberta.
                        {!temConta && <LigarAvisoDoWindows />}
                    </p>
                )}
            </Cartao>

            <Cartao titulo="Comentários" detalhe={`Converse com ${s.setor ? `o setor ${s.setor}` : 'o setor'} pelo próprio pedido`}>
                <ConversaDoPedido key={s.codigo} onde={{ tipo: 'publico', codigo: s.codigo }} inicial={conversa} conferirSozinha={false}
                    comTitulo={false} focar={focarConversa} aoChegar={chegouComentario} />
            </Cartao>

            <div className="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                {s.setorSlug && <Link href={route('solicitacoes.publico.formulario', s.setorSlug)} className="font-medium" style={{ color: p.ACCENT }}>Fazer outro pedido para {s.setor}</Link>}
                <Link href={route('solicitacoes.publico.buscar')} className="font-medium" style={{ color: p.ACCENT }}>Meus pedidos neste aparelho</Link>
            </div>
        </LayoutPublico>
    );
}

/**
 * Para quem pediu sem conta: o navegador avisa no Windows quando o pedido
 * mudar (com esta página aberta). Some quando já está ligado ou bloqueado.
 */
function LigarAvisoDoWindows() {
    const { p } = usePaletas();
    const suportado = typeof Notification !== 'undefined';
    const [permissao, setPermissao] = useState<NotificationPermission>(suportado ? Notification.permission : 'denied');
    if (!suportado || permissao !== 'default') return null;

    return (
        <button type="button" onClick={async () => { try { setPermissao(await Notification.requestPermission()); } catch { /* */ } }}
            className="font-semibold underline" style={{ color: p.ACCENT }}>
            Avisar no Windows quando o pedido mudar
        </button>
    );
}
