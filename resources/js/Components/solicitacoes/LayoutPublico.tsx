import { ReactNode } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Icone from '@/Components/painel/Icone';
import { usePaletas } from '@/Components/padaria/ui';
import { INBOX } from '@/lib/solicitacoes';
import Caminho, { Passo } from './Caminho';
import { BotaoTema, MarcaSolicitacoes, useQuemEsta } from './ui';

/**
 * As páginas de pedir, acompanhar e entrar como setor. Abrem sem login, por
 * isso são duas molduras:
 *
 *   • com conta no sistema: a barra do sistema inteira (Notas, Compras,
 *     Solicitações…), para ir a qualquer tela, e o caminho logo abaixo dela;
 *   • sem conta: o cabeçalho das Solicitações, com o caminho ao lado da marca.
 *
 * Nas duas, o caminho tem o botão Voltar e cada parte leva àquela tela.
 */
export default function LayoutPublico({ titulo, caminho, children, largura = 'max-w-none' }: {
    titulo: string; caminho: Passo[]; children: ReactNode; largura?: string;
}) {
    const { p } = usePaletas();
    const { temConta, setor } = useQuemEsta();
    // Sem conta, a barra do sistema (que mostra os avisos) não aparece: o recado vem aqui em cima.
    const sucesso = (usePage().props as { flash?: { sucesso?: string | null } }).flash?.sucesso ?? null;
    const acompanhar = (
        <Link href={route('solicitacoes.publico.buscar')} className="shrink-0 rounded-md px-2.5 py-1.5 text-sm font-medium hover:opacity-80" style={{ color: p.ACCENT }}>
            Acompanhar um pedido
        </Link>
    );

    if (temConta) {
        return (
            <AuthenticatedLayout header={
                <div className={`mx-auto flex ${largura} flex-wrap items-center justify-between gap-2`}>
                    <Caminho passos={caminho} />
                    {acompanhar}
                </div>
            }>
                <Head title={titulo} />
                <div className="flex-1 px-4 py-6 sm:px-6 lg:px-8" style={{ background: p.BG }}>
                    <div className={`mx-auto ${largura} space-y-5`}>{children}</div>
                </div>
            </AuthenticatedLayout>
        );
    }

    return (
        <main className="min-h-screen px-4 pb-12 pt-4 sm:px-6 sm:pt-6 lg:px-8" style={{ background: p.BG }}>
            <Head title={titulo} />
            <div className={`mx-auto ${largura} space-y-5`}>
                <header className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 pb-1" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                    <div className="flex min-w-0 items-center gap-2.5 pb-2">
                        <MarcaSolicitacoes />
                        <Caminho passos={caminho} />
                    </div>
                    <nav className="flex shrink-0 items-center gap-1 pb-2" aria-label="Solicitações">
                        {/* O computador do setor (sem conta) volta para a fila por aqui. */}
                        {setor && (
                            <Link href={route('solicitacoes.setor.painel')}
                                className="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1.5 text-sm font-medium hover:opacity-80"
                                style={{ color: p.MUTED }}>
                                <Icone path={INBOX} className="h-4 w-4 shrink-0" />
                                <span className="max-w-[10rem] truncate">Fila do setor {setor.nome}</span>
                            </Link>
                        )}
                        {acompanhar}
                        <BotaoTema />
                    </nav>
                </header>
                {sucesso && (
                    <div role="status" className="rounded-lg px-4 py-3 text-sm" style={{ background: p.GREEN + '14', color: p.TEXT, border: `1px solid ${p.GREEN}55` }}>
                        {sucesso}
                    </div>
                )}
                {children}
            </div>
        </main>
    );
}
