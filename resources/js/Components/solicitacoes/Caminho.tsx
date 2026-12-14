import { Fragment } from 'react';
import { Link, router } from '@inertiajs/react';
import Icone from '@/Components/painel/Icone';
import { usePaletas } from '@/Components/padaria/ui';

/**
 * O caminho das telas de Solicitações, no cabeçalho: "Solicitações › Fazer um
 * pedido › Eficiência Operacional". Cada parte leva de volta àquela tela, e o
 * botão Voltar volta à tela anterior (a de onde a pessoa veio; aberta direto
 * por um link, sem tela anterior, sobe um nível no caminho).
 */

export interface Passo { rotulo: string; href?: string }

const SETA = 'M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18';

/**
 * O começo do caminho. Com conta, "Solicitações" é a tela de Solicitações do
 * sistema (com "Fazer um pedido" no meio); sem conta, é a lista de setores.
 */
export function inicioDoCaminho(temConta: boolean, pedir = false): Passo[] {
    if (!temConta) return [{ rotulo: 'Solicitações', href: route('solicitacoes.publico.setores') }];
    return [
        { rotulo: 'Solicitações', href: route('solicitacoes.index') },
        ...(pedir ? [{ rotulo: 'Fazer um pedido', href: route('solicitacoes.publico.setores') }] : []),
    ];
}

export function BotaoVoltar({ para }: { para?: string }) {
    const { p } = usePaletas();
    const voltar = () => {
        if (window.history.length > 1) window.history.back();
        else if (para) router.visit(para);
    };

    return (
        <button type="button" onClick={voltar} title="Voltar à tela anterior"
            className="inline-flex shrink-0 items-center gap-1.5 rounded-md px-2 py-1.5 text-sm font-medium transition-opacity hover:opacity-75 focus-visible:outline focus-visible:outline-2"
            style={{ color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
            <Icone path={SETA} className="h-4 w-4" />
            <span className="hidden sm:inline">Voltar</span>
        </button>
    );
}

/** O último passo é a tela atual (sem link). */
export default function Caminho({ passos }: { passos: Passo[] }) {
    const { p } = usePaletas();
    const anterior = [...passos.slice(0, -1)].reverse().find(x => x.href)?.href;

    return (
        <nav aria-label="Caminho" className="flex min-w-0 items-center gap-2">
            <BotaoVoltar para={anterior} />
            <ol className="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-0.5 text-sm">
                {passos.map((x, i) => {
                    const atual = i === passos.length - 1;
                    return (
                        <Fragment key={`${i}-${x.rotulo}`}>
                            {i > 0 && <li aria-hidden className="select-none" style={{ color: p.MUTED }}>›</li>}
                            <li className="min-w-0">
                                {atual || !x.href ? (
                                    <span aria-current={atual ? 'page' : undefined} className="block truncate font-semibold" style={{ color: p.TEXT }}>{x.rotulo}</span>
                                ) : (
                                    <Link href={x.href} className="block truncate rounded font-medium hover:underline focus-visible:outline focus-visible:outline-2"
                                        style={{ color: p.ACCENT, outlineColor: p.ACCENT }}>
                                        {x.rotulo}
                                    </Link>
                                )}
                            </li>
                        </Fragment>
                    );
                })}
            </ol>
        </nav>
    );
}

/**
 * O caminho no cabeçalho do sistema, alinhado com o conteúdo das páginas de
 * Solicitações (a Pagina larga: largura e margens iguais às dela).
 */
export function CaminhoDaPagina({ passos }: { passos: Passo[] }) {
    return (
        <div className="-mx-4 sm:-mx-6 lg:-mx-8">
            <div className="mx-auto w-full max-w-screen-2xl px-4 sm:px-6 lg:px-8"><Caminho passos={passos} /></div>
        </div>
    );
}
