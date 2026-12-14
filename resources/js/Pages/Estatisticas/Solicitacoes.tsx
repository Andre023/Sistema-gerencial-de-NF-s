import { ReactNode } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useTheme } from '@/Contexts/ThemeContext';
import { BarrasH, Card, DARK, fmtDia, fmtHoras, KpiCard, LIGHT, Linha, Palette } from '@/Components/estatisticas/Graficos';
import { dataHora, haQuanto, Prioridade, ROTULO_PRIORIDADE, STATUS_SETOR, StatusSolicitacao } from '@/lib/solicitacoes';

/**
 * Estatísticas › Solicitações (só o administrador): quanto os pedidos demoram,
 * a média de atendimento e quem tem feito. As contas são do servidor
 * (EstatisticasDasSolicitacoesController); aqui só se mostra.
 *
 * Os três tempos: espera (até alguém pegar), fazendo (de pegar até resolver)
 * e total (do pedido até resolvido). "Agora" usa as mesmas cores dos cartões
 * da fila: amarelo, laranja e vermelho conforme os dias passam.
 */

interface Kpis {
    feitos: number; resolvidos: number; recusados: number; emAberto: number;
    esperaMedia: number | null; fazendoMedia: number | null; totalMedio: number | null; totalMediana: number | null;
    resolvidosEm24h: number | null;
}
interface PedidoAntigo {
    codigo: string; codigoLegivel: string; setor: string | null; tipo: string; status: StatusSolicitacao; prioridade: Prioridade;
    paraQuem: string | null; fazendo: string | null; criadaEm: string | null; horas: number;
}
interface Agora { naFila: number; fazendo: number; amarelo: number; laranja: number; vermelho: number; maisAntigos: PedidoAntigo[] }
interface PorPessoa { nome: string; setor: string; resolvidos: number; fazendoAgora: number; fazendoMedia: number | null; totalMedio: number | null }
interface PorSetor { nome: string; feitos: number; resolvidos: number; recusados: number; emAberto: number; esperaMedia: number | null; totalMedio: number | null }
interface PorTipo { tipo: string; setor: string; feitos: number; resolvidos: number; esperaMedia: number | null; totalMedio: number | null }
interface PorPrioridade { prioridade: Prioridade; feitos: number; esperaMedia: number | null; totalMedio: number | null }

interface Props {
    filtros: { periodo: number; setor: number | null };
    periodos: number[];
    setores: { id: number; nome: string }[];
    desde: string;
    limites: { laranja: number; vermelho: number };
    kpis: Kpis;
    agora: Agora;
    porPessoa: PorPessoa[];
    porSetor: PorSetor[];
    porTipo: PorTipo[];
    porPrioridade: PorPrioridade[];
    evolucao: { dia: string; feitos: number; resolvidos: number }[];
}

const ORANGE = { dark: '#e3954a', light: '#c2410c' };
const rotuloDoPeriodo = (d: number) => (d === 365 ? '1 ano' : `${d} dias`);

export default function Solicitacoes({ filtros, periodos, setores, desde, limites, kpis, agora, porPessoa, porSetor, porTipo, porPrioridade, evolucao }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const laranja = isDark ? ORANGE.dark : ORANGE.light;
    const corDaIdade = (h: number) => (h >= limites.vermelho ? p.RED : h >= limites.laranja ? laranja : p.AMBER);

    const irPara = (mudar: Partial<{ periodo: number; setor: number | null }>) => {
        const f = { ...filtros, ...mudar };
        router.get(route('estatisticas.solicitacoes'), { periodo: f.periodo === 30 ? undefined : f.periodo, setor: f.setor ?? undefined }, { preserveScroll: true, preserveState: true });
    };

    const dias = (h: number) => `${h / 24} ${h / 24 === 1 ? 'dia' : 'dias'}`;
    const pctResolvidos = kpis.feitos ? Math.round((100 * kpis.resolvidos) / kpis.feitos) : null;

    return (
        <AuthenticatedLayout header={null}>
            <Head title="Estatísticas · Solicitações" />

            <div className="mx-auto w-full max-w-screen-2xl flex-1 space-y-6 px-4 py-8 sm:px-6 lg:px-8" style={{ background: p.BG }}>
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p className="text-xs font-medium" style={{ color: p.MUTED }}>Estatísticas</p>
                        <h1 className="text-xl font-bold tracking-tight" style={{ color: p.TEXT }}>Solicitações</h1>
                        <p className="mt-0.5 text-sm" style={{ color: p.MUTED }}>
                            Pedidos feitos desde {desde.split('-').reverse().join('/')} · quanto demora, a média de atendimento e quem tem feito
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <select value={filtros.setor ?? ''} onChange={e => irPara({ setor: e.target.value ? Number(e.target.value) : null })}
                            aria-label="Setor" className="rounded-lg px-3 py-1.5 text-sm outline-none"
                            style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, colorScheme: isDark ? 'dark' : 'light' }}>
                            <option value="">Todos os setores</option>
                            {setores.map(s => <option key={s.id} value={s.id}>{s.nome}</option>)}
                        </select>
                        <div className="flex items-center gap-1 rounded-lg p-1" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }} role="group" aria-label="Período">
                            {periodos.map(d => (
                                <button key={d} type="button" onClick={() => irPara({ periodo: d })} aria-pressed={d === filtros.periodo}
                                    className="shrink-0 rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                                    style={d === filtros.periodo ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED }}>
                                    {rotuloDoPeriodo(d)}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>

                {/* ── Os números do período ─────────────────────────────────── */}
                <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
                    <KpiCard p={p} label="Pedidos feitos" valor={kpis.feitos} sub={`${kpis.emAberto} ainda em aberto`} />
                    <KpiCard p={p} label="Resolvidos" valor={kpis.resolvidos} sub={pctResolvidos === null ? undefined : `${pctResolvidos}% dos pedidos · ${kpis.recusados} recusado${kpis.recusados === 1 ? '' : 's'}`} />
                    <KpiCard p={p} label="Espera até alguém pegar" valor={fmtHoras(kpis.esperaMedia)} sub="média, do pedido ao “Estou fazendo”" />
                    <KpiCard p={p} label="Tempo fazendo" valor={fmtHoras(kpis.fazendoMedia)} sub="média, de pegar até resolver" />
                    <KpiCard p={p} label="Tempo total até resolver" valor={fmtHoras(kpis.totalMedio)} sub={kpis.totalMediana === null ? 'média' : `média · metade sai em até ${fmtHoras(kpis.totalMediana)}`} />
                    <KpiCard p={p} label="Resolvidos em até 24 h" valor={kpis.resolvidosEm24h === null ? '—' : `${kpis.resolvidosEm24h}%`} sub="dos resolvidos no período" />
                </div>

                {/* ── Agora ─────────────────────────────────────────────────── */}
                <div className="grid gap-4 lg:grid-cols-3">
                    <Card p={p} title="Em aberto agora">
                        <p className="text-sm" style={{ color: p.MUTED }}>
                            <strong className="text-2xl tabular-nums" style={{ color: p.TEXT }}>{agora.naFila + agora.fazendo}</strong>
                            {' '}pedidos: {agora.naFila} na fila e {agora.fazendo} sendo feitos. De qualquer data.
                        </p>
                        <div className="mt-4">
                            <BarrasH p={p} cor={p.AMBER} items={[
                                { label: `menos de ${dias(limites.laranja)}`, valor: agora.amarelo, cor: p.AMBER },
                                { label: `${dias(limites.laranja)} a ${dias(limites.vermelho)}`, valor: agora.laranja, cor: laranja },
                                { label: `${dias(limites.vermelho)} ou mais`, valor: agora.vermelho, cor: p.RED },
                            ]} />
                        </div>
                        <p className="mt-3 text-xs" style={{ color: p.MUTED }}>As mesmas cores dos cartões na fila: amarelo, laranja e vermelho conforme os dias passam.</p>
                    </Card>

                    <Card p={p} title="Os que estão esperando há mais tempo" className="lg:col-span-2">
                        {agora.maisAntigos.length === 0 ? <Vazio p={p}>Nenhum pedido em aberto.</Vazio> : (
                            <Tabela p={p} colunas={['Há quanto', 'Pedido', 'Setor', 'Situação', 'Para quem']}>
                                {agora.maisAntigos.map(x => (
                                    <tr key={x.codigo} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td><span className="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold" style={{ background: corDaIdade(x.horas) + '22', color: corDaIdade(x.horas) }} title={dataHora(x.criadaEm)}>{haQuanto(x.criadaEm)}</span></Td>
                                        <Td><span style={{ color: p.TEXT }}>{x.tipo}</span> <span className="font-mono text-xs" style={{ color: p.MUTED }}>{x.codigoLegivel}</span> <span className="text-xs" style={{ color: p.MUTED }}>· {ROTULO_PRIORIDADE[x.prioridade] ?? 'Normal'}</span></Td>
                                        <Td>{x.setor ?? '—'}</Td>
                                        <Td>{x.status === 'em_andamento' && x.fazendo ? `Fazendo: ${x.fazendo}` : STATUS_SETOR[x.status]}</Td>
                                        <Td>{x.paraQuem ?? 'Qualquer pessoa'}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        )}
                    </Card>
                </div>

                {/* ── Por dia ───────────────────────────────────────────────── */}
                <div className="grid gap-4 lg:grid-cols-2">
                    <Card p={p} title="Pedidos feitos por dia">
                        <Linha p={p} cor={p.ACCENT} dados={evolucao.map(d => ({ label: fmtDia(d.dia), valor: d.feitos }))} />
                    </Card>
                    <Card p={p} title="Pedidos resolvidos por dia">
                        <Linha p={p} cor={p.GREEN} dados={evolucao.map(d => ({ label: fmtDia(d.dia), valor: d.resolvidos }))} />
                    </Card>
                </div>

                {/* ── Quem tem feito ────────────────────────────────────────── */}
                <Card p={p} title="Quem tem feito">
                    {porPessoa.length === 0 ? <Vazio p={p}>Ninguém resolveu pedido no período.</Vazio> : (
                        <Tabela p={p} colunas={['Pessoa', 'Setor', 'Resolvidos', 'Fazendo agora', 'Tempo fazendo (média)', 'Tempo total (média)']} numericas={[2, 3, 4, 5]}>
                            {porPessoa.map(x => (
                                <tr key={`${x.setor}-${x.nome}`} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <Td forte>{x.nome}</Td>
                                    <Td>{x.setor}</Td>
                                    <Td num>{x.resolvidos}</Td>
                                    <Td num>{x.fazendoAgora || '—'}</Td>
                                    <Td num>{fmtHoras(x.fazendoMedia)}</Td>
                                    <Td num>{fmtHoras(x.totalMedio)}</Td>
                                </tr>
                            ))}
                        </Tabela>
                    )}
                    <p className="mt-3 text-xs" style={{ color: p.MUTED }}>Resolvidos: pedidos do período que a pessoa resolveu. Fazendo agora: os que estão com ela neste momento.</p>
                </Card>

                {/* ── Por setor (todos os setores) ──────────────────────────── */}
                {porSetor.length > 0 && (
                    <Card p={p} title="Por setor">
                        <Tabela p={p} colunas={['Setor', 'Feitos', 'Resolvidos', 'Recusados', 'Em aberto agora', 'Espera (média)', 'Tempo total (média)']} numericas={[1, 2, 3, 4, 5, 6]}>
                            {porSetor.map(x => (
                                <tr key={x.nome} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <Td forte>{x.nome}</Td>
                                    <Td num>{x.feitos}</Td>
                                    <Td num>{x.resolvidos}</Td>
                                    <Td num>{x.recusados}</Td>
                                    <Td num>{x.emAberto}</Td>
                                    <Td num>{fmtHoras(x.esperaMedia)}</Td>
                                    <Td num>{fmtHoras(x.totalMedio)}</Td>
                                </tr>
                            ))}
                        </Tabela>
                    </Card>
                )}

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card p={p} title="Por tipo de pedido" className="xl:col-span-2">
                        {porTipo.length === 0 ? <Vazio p={p}>Nenhum pedido no período.</Vazio> : (
                            <Tabela p={p} colunas={['Tipo', 'Setor', 'Feitos', 'Resolvidos', 'Espera (média)', 'Tempo total (média)']} numericas={[2, 3, 4, 5]}>
                                {porTipo.map(x => (
                                    <tr key={`${x.setor}-${x.tipo}`} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td forte>{x.tipo}</Td>
                                        <Td>{x.setor}</Td>
                                        <Td num>{x.feitos}</Td>
                                        <Td num>{x.resolvidos}</Td>
                                        <Td num>{fmtHoras(x.esperaMedia)}</Td>
                                        <Td num>{fmtHoras(x.totalMedio)}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        )}
                    </Card>
                    <Card p={p} title="Por prioridade">
                        {porPrioridade.length === 0 ? <Vazio p={p}>Nenhum pedido no período.</Vazio> : (
                            <Tabela p={p} colunas={['Prioridade', 'Feitos', 'Espera', 'Total']} numericas={[1, 2, 3]} estreita>
                                {porPrioridade.map(x => (
                                    <tr key={x.prioridade} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td forte>{ROTULO_PRIORIDADE[x.prioridade]}</Td>
                                        <Td num>{x.feitos}</Td>
                                        <Td num>{fmtHoras(x.esperaMedia)}</Td>
                                        <Td num>{fmtHoras(x.totalMedio)}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        )}
                    </Card>
                </div>

                <p className="text-xs" style={{ color: p.MUTED }}>
                    Espera: do pedido até alguém do setor marcar “Estou fazendo” (a primeira vez). Tempo fazendo: de “Estou fazendo” até resolver.
                    Tempo total: do pedido até resolvido. Contam os pedidos feitos no período; “Em aberto agora” conta todos.
                    Pedido desfeito por quem pediu não entra. Para ver os pedidos: <Link href={route('solicitacoes.todas.index')} className="underline" style={{ color: p.ACCENT }}>Todas as solicitações</Link>.
                </p>
            </div>
        </AuthenticatedLayout>
    );
}

/** `estreita`: tabela de poucas colunas, que cabe num cartão pequeno sem rolar de lado. */
function Tabela({ p, colunas, numericas = [], estreita = false, children }: { p: Palette; colunas: string[]; numericas?: number[]; estreita?: boolean; children: ReactNode }) {
    return (
        <div className="-mx-4 overflow-x-auto sm:-mx-5">
            <table className={`w-full text-sm ${estreita ? '' : 'min-w-[36rem]'}`}>
                <thead>
                    <tr>
                        {colunas.map((c, i) => (
                            <th key={c} scope="col" className={`px-4 pb-2 text-xs font-medium sm:px-5 ${numericas.includes(i) ? 'text-right' : 'text-left'}`} style={{ color: p.MUTED }}>{c}</th>
                        ))}
                    </tr>
                </thead>
                <tbody style={{ color: p.TEXT }}>{children}</tbody>
            </table>
        </div>
    );
}

function Td({ children, num = false, forte = false }: { children: ReactNode; num?: boolean; forte?: boolean }) {
    return <td className={`px-4 py-2 sm:px-5 ${num ? 'text-right tabular-nums' : ''} ${forte ? 'font-medium' : ''}`}>{children}</td>;
}

function Vazio({ p, children }: { p: Palette; children: ReactNode }) {
    return <p className="py-6 text-center text-sm" style={{ color: p.MUTED }}>{children}</p>;
}
