import { ReactNode, useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import Icone from '@/Components/painel/Icone';
import { usePaletas } from '@/Components/padaria/ui';
import { biparSolicitacao } from '@/lib/som';
import { AvisosDoSetorProvider, ligarSom, somLigado, useSetorConectado } from './AvisosDoSetor';
import { BotaoTema, LinkTelaInicial, MarcaSolicitacoes, useQuemEsta } from './ui';
import Caminho, { inicioDoCaminho } from './Caminho';

/**
 * A moldura do painel do setor. Não é a barra do sistema: quem entra com a
 * senha do setor não tem conta e só vê a fila do próprio setor.
 * No cabeçalho, o caminho ("Solicitações › Setor X › Fila") com o Voltar; com
 * a conta também conectada, "Tela inicial" leva ao resto do sistema.
 *
 * As abas: "Fila" (o que o setor recebeu) e "Feitos pelo setor" (o que as
 * pessoas do setor pediram a outros setores). Os ajustes do setor (pessoas e
 * tipos de pedido) são só do administrador do sistema: a aba "Ajustes" aparece
 * só com a conta de administrador aberta no mesmo navegador, e leva à tela
 * dele em Solicitações › Setores e senhas.
 */

export type PaginaDoSetor = 'fila' | 'feitos';

export interface SetorDoPainel { id: number; nome: string; slug: string; link: string }

const TITULO_AJUSTES = 'Pessoas e tipos de pedido do setor (só o administrador do sistema vê)';
const SOM_LIGADO = 'M15.536 8.464a5 5 0 010 7.072M18.364 5.636a9 9 0 010 12.728M11 5L6 9H2v6h4l5 4V5z';
const SOM_DESLIGADO = 'M11 5L6 9H2v6h4l5 4V5zM17 9l4 4m0-4l-4 4';

export default function LayoutDoSetor({ setor, titulo, pagina = 'fila', ultimaId, aoMudar, children }: {
    setor: SetorDoPainel;
    titulo: string;
    pagina?: PaginaDoSetor;
    ultimaId?: number;
    aoMudar?: () => void;
    children: ReactNode;
}) {
    return (
        <AvisosDoSetorProvider setor={setor} ultimaId={ultimaId} aoMudar={aoMudar}
            aoEncerrar={() => router.visit(route('solicitacoes.setor.entrar'))}>
            <Moldura setor={setor} titulo={titulo} pagina={pagina}>{children}</Moldura>
        </AvisosDoSetorProvider>
    );
}

function Moldura({ setor, titulo, pagina, children }: { setor: SetorDoPainel; titulo: string; pagina: PaginaDoSetor; children: ReactNode }) {
    const { p } = usePaletas();
    const { abertas } = useSetorConectado();
    const { temConta, admin } = useQuemEsta();
    const aba = (ativa: boolean) => ({
        className: 'whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
        style: ativa ? { background: p.ACCENT + '1a', color: p.ACCENT } : { color: p.MUTED },
        ...(ativa ? { 'aria-current': 'page' as const } : {}),
    });
    const abas = (
        <>
            <Link href={route('solicitacoes.setor.painel')} {...aba(pagina === 'fila')}>Fila</Link>
            <Link href={route('solicitacoes.setor.feitos')} {...aba(pagina === 'feitos')}>Feitos pelo setor</Link>
            {admin && <Link href={route('solicitacoes.setores.ajustes', setor.id)} {...aba(false)} title={TITULO_AJUSTES}>Ajustes</Link>}
        </>
    );

    return (
        <div className="min-h-screen" style={{ background: p.BG }}>
            <Head title={`${abertas ? `(${abertas}) ` : ''}${titulo} · ${setor.nome}`} />
            <header className="sticky top-0 z-40" style={{ background: p.SURFACE, borderBottom: `1px solid ${p.BORDER}` }}>
                <div className="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
                    <div className="flex min-w-0 items-center gap-3">
                        <MarcaSolicitacoes />
                        <Caminho passos={[
                            ...inicioDoCaminho(temConta),
                            { rotulo: `Setor ${setor.nome}` },
                            { rotulo: titulo },
                        ]} />
                        <nav className="ml-2 hidden items-center gap-1 md:flex" aria-label="Painel do setor">{abas}</nav>
                    </div>
                    <div className="flex shrink-0 items-center gap-1">
                        {temConta && <LinkTelaInicial compacto />}
                        <AvisosDoWindows />
                        <BotaoSom />
                        <BotaoTema />
                        <Link href={route('solicitacoes.setor.sair')} method="post" as="button"
                            className="rounded-md px-2.5 py-2 text-sm font-medium hover:opacity-80" style={{ color: p.MUTED }}>
                            Sair
                        </Link>
                    </div>
                </div>
                <nav className="flex gap-1 overflow-x-auto px-4 pb-2 md:hidden" aria-label="Painel do setor">{abas}</nav>
            </header>
            <div className="mx-auto w-full max-w-screen-2xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">{children}</div>
        </div>
    );
}

/** Liga e desliga o som dos pedidos novos. Ao ligar, toca uma vez para conferir o volume. */
function BotaoSom() {
    const { p } = usePaletas();
    const [ligado, setLigado] = useState(true);
    useEffect(() => setLigado(somLigado()), []);
    const rotulo = ligado ? 'Som dos pedidos novos: ligado' : 'Som dos pedidos novos: desligado';

    return (
        <button type="button" aria-pressed={ligado} title={rotulo} aria-label={rotulo}
            onClick={() => { const novo = !ligado; ligarSom(novo); setLigado(novo); if (novo) biparSolicitacao(); }}
            className="flex h-9 w-9 items-center justify-center rounded-md transition-opacity hover:opacity-70 focus-visible:outline focus-visible:outline-2"
            style={{ color: ligado ? p.TEXT : p.MUTED, outlineColor: p.ACCENT }}>
            <Icone path={ligado ? SOM_LIGADO : SOM_DESLIGADO} className="h-[18px] w-[18px]" />
        </button>
    );
}

/**
 * O aviso do Windows (o balão no canto da tela, mesmo com o navegador
 * minimizado). O navegador só pergunta depois de um clique, por isso é um botão.
 */
function AvisosDoWindows() {
    const { p } = usePaletas();
    const [permissao, setPermissao] = useState<NotificationPermission | 'indisponivel'>('indisponivel');
    useEffect(() => setPermissao(typeof Notification === 'undefined' ? 'indisponivel' : Notification.permission), []);

    if (permissao === 'indisponivel' || permissao === 'granted') return null;
    if (permissao === 'denied') {
        return (
            <span className="hidden px-2 text-xs md:inline" style={{ color: p.MUTED }} title="Para ligar, permita as notificações deste site nas configurações do navegador.">
                Avisos do Windows bloqueados
            </span>
        );
    }

    return (
        <button type="button" onClick={async () => setPermissao(await Notification.requestPermission())}
            className="hidden rounded-md px-2.5 py-1.5 text-xs font-semibold md:inline-flex"
            style={{ color: p.ACCENT, border: `1px solid ${p.ACCENT}55` }}>
            Ligar avisos do Windows
        </button>
    );
}
