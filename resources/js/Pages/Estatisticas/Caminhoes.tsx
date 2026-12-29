import { ReactNode } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useTheme } from '@/Contexts/ThemeContext';
import { BarrasH, BarrasV, Card, DARK, KpiCard, LIGHT, Linha, lojaNome, Palette } from '@/Components/estatisticas/Graficos';
import { haQuanto } from '@/lib/solicitacoes';

/**
 * Estatísticas › Caminhões (pedido de 23/12/2026), de quem tem a aba
 * Caminhões: quanto o caminhão espera, quanto demora o recebimento, por
 * conferente, fornecedor, loja e hora. As contas são do servidor
 * (EstatisticasDosCaminhoes); aqui só se mostra. Os tempos vêm em minutos.
 */

type Estado = 'pendente' | 'cancelada' | 'aguardando' | 'iniciado' | 'recebida';

interface Kpis {
    caminhoes: number; recebidos: number; emRecebimento: number; recusados: number; lancadosAMao: number;
    liberacaoMedia: number | null; esperaMedia: number | null; recebimentoMedio: number | null;
    recebimentoMediana: number | null; totalMedio: number | null; noMesmoDia: number | null;
}
interface Antigo { chave: string; fornecedor: string; lojas: number[]; estado: Estado; chegouEm: string; conferente: string | null }
interface Agora { porEstado: Record<Estado, number>; deAntes: number; maisAntigos: Antigo[] }
interface Dia { dia: string; caminhoes: number; recusados: number; recebimento: number | null; espera: number | null }
interface PorConferente { nome: string; semNome: boolean; caminhoes: number; recebidos: number; emRecebimento: number; recebimento: number | null; mediana: number | null }
interface PorFornecedor { nome: string; caminhoes: number; recebidos: number; espera: number | null; recebimento: number | null; recusados: number }
interface PorLoja { loja: number; caminhoes: number; espera: number | null; recebimento: number | null; recusados: number }
interface Recusa { data: string; fornecedor: string; lojas: number[]; motivo: string; autor: string | null; em: string }

interface Props {
    filtros: { periodo: number; loja: number | null };
    periodos: number[];
    lojas: number[];
    desde: string;
    kpis: Kpis;
    agora: Agora;
    evolucao: Dia[];
    porConferente: PorConferente[];
    porFornecedor: PorFornecedor[];
    porLoja: PorLoja[];
    porHora: { hora: number; caminhoes: number }[];
    porDiaDaSemana: { dia: string; caminhoes: number }[];
    recusas: Recusa[];
}

const ORANGE = { dark: '#e3954a', light: '#c2410c' };
const rotuloDoPeriodo = (d: number) => (d === 365 ? '1 ano' : `${d} dias`);

const ROTULO: Record<Estado, string> = {
    pendente: 'Nota pendente',
    cancelada: 'Recusada ou recolhida',
    aguardando: 'Aguardando recebimento',
    iniciado: 'Recebimento iniciado',
    recebida: 'Recebida',
};

/** "45 min", "1 h 20", "2,5 dias". */
export function fmtMin(m: number | null): string {
    if (m === null || m === undefined) return '—';
    if (m < 60) return `${m} min`;
    if (m < 48 * 60) {
        const h = Math.floor(m / 60);
        const r = m % 60;
        return r ? `${h} h ${String(r).padStart(2, '0')}` : `${h} h`;
    }
    return `${(m / 1440).toFixed(1).replace('.', ',')} dias`;
}

/** "23/12": dia/mês, como se lê aqui. */
const fmtDia = (iso: string) => `${iso.slice(8, 10)}/${iso.slice(5, 7)}`;

const lojasTexto = (lojas: number[]) => (lojas.length ? lojas.map(l => `L${String(l).padStart(2, '0')}`).join(' · ') : '—');

export default function Caminhoes({ filtros, periodos, lojas, desde, kpis, agora, evolucao, porConferente, porFornecedor, porLoja, porHora, porDiaDaSemana, recusas }: Props) {
    const { isDark } = useTheme();
    const { can } = usePage().props.auth;
    const p = isDark ? DARK : LIGHT;
    const laranja = isDark ? ORANGE.dark : ORANGE.light;
    const corDoEstado: Record<Estado, string> = { pendente: p.AMBER, cancelada: p.RED, aguardando: p.ACCENT, iniciado: laranja, recebida: p.GREEN };

    const irPara = (mudar: Partial<{ periodo: number; loja: number | null }>) => {
        const f = { ...filtros, ...mudar };
        router.get(route('estatisticas.caminhoes'), { periodo: f.periodo === 30 ? undefined : f.periodo, loja: f.loja ?? undefined }, { preserveScroll: true, preserveState: true });
    };

    const pctRecebidos = kpis.caminhoes ? Math.round((100 * kpis.recebidos) / kpis.caminhoes) : null;
    const abertosAgora = agora.porEstado.pendente + agora.porEstado.aguardando + agora.porEstado.iniciado;
    const comTempo = evolucao.filter(d => d.recebimento !== null);

    return (
        <AuthenticatedLayout header={null}>
            <Head title="Estatísticas · Caminhões" />

            <div className="mx-auto w-full flex-1 space-y-6 px-4 py-8 sm:px-6 lg:px-8" style={{ background: p.BG }}>
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p className="text-xs font-medium" style={{ color: p.MUTED }}>Estatísticas</p>
                        <h1 className="text-xl font-bold tracking-tight" style={{ color: p.TEXT }}>Caminhões</h1>
                        <p className="mt-0.5 text-sm" style={{ color: p.MUTED }}>
                            Caminhões que chegaram desde {desde.split('-').reverse().join('/')} · quanto esperam, quanto demora o recebimento e quem tem recebido
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <select value={filtros.loja ?? ''} onChange={e => irPara({ loja: e.target.value ? Number(e.target.value) : null })}
                            aria-label="Loja" className="rounded-lg px-3 py-1.5 text-sm outline-none"
                            style={{ background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, colorScheme: isDark ? 'dark' : 'light' }}>
                            <option value="">Todas as lojas</option>
                            {lojas.map(l => <option key={l} value={l}>{lojaNome(l)}</option>)}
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
                    <KpiCard p={p} label="Caminhões recebidos" valor={kpis.recebidos}
                        sub={`de ${kpis.caminhoes} que começaram${pctRecebidos === null ? '' : ` (${pctRecebidos}%)`} · ${kpis.emRecebimento} sem o fim marcado`} />
                    <KpiCard p={p} label="Liberação pelo pré-lote" valor={fmtMin(kpis.liberacaoMedia)} sub="média, da chegada até a última nota liberada" />
                    <KpiCard p={p} label="Espera na doca" valor={fmtMin(kpis.esperaMedia)} sub="média, de liberado até iniciar o recebimento" />
                    <KpiCard p={p} label="Tempo de recebimento" valor={fmtMin(kpis.recebimentoMedio)}
                        sub={kpis.recebimentoMediana === null ? 'média, de iniciar até recebido' : `média · metade termina em até ${fmtMin(kpis.recebimentoMediana)}`} />
                    <KpiCard p={p} label="Da chegada ao fim" valor={fmtMin(kpis.totalMedio)}
                        sub={kpis.noMesmoDia === null ? 'média, dos recebidos' : `média · ${kpis.noMesmoDia}% recebidos no mesmo dia`} />
                    <KpiCard p={p} label="Recusados / recolhidos" valor={kpis.recusados}
                        sub={`marcados na aba · ${kpis.lancadosAMao} caminhão${kpis.lancadosAMao === 1 ? '' : 'ões'} lançado${kpis.lancadosAMao === 1 ? '' : 's'} à mão`} />
                </div>

                {/* ── Agora ─────────────────────────────────────────────────── */}
                <div className="grid gap-4 lg:grid-cols-3">
                    <Card p={p} title="Hoje, na aba Caminhões">
                        <p className="text-sm" style={{ color: p.MUTED }}>
                            <strong className="text-2xl tabular-nums" style={{ color: p.TEXT }}>{abertosAgora}</strong>
                            {' '}caminhões ainda não terminaram{agora.deAntes > 0 && <>, <strong style={{ color: p.RED }}>{agora.deAntes}</strong> deles de dias anteriores</>}.
                        </p>
                        <div className="mt-4">
                            <BarrasH p={p} cor={p.ACCENT} items={(Object.keys(ROTULO) as Estado[]).map(e => ({ label: ROTULO[e], valor: agora.porEstado[e] ?? 0, cor: corDoEstado[e] }))} />
                        </div>
                        <p className="mt-3 text-xs" style={{ color: p.MUTED }}>As mesmas cores da aba Caminhões. Conta a lista de hoje, com os que passaram de outros dias.</p>
                    </Card>

                    <Card p={p} title="Os que estão esperando há mais tempo" className="lg:col-span-2">
                        {agora.maisAntigos.length === 0 ? <Vazio p={p}>Nenhum caminhão esperando.</Vazio> : (
                            <Tabela p={p} colunas={['Chegou', 'Caminhão', 'Lojas', 'Situação']}>
                                {agora.maisAntigos.map(x => (
                                    <tr key={x.chave} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td>
                                            <span className="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold" style={{ background: corDoEstado[x.estado] + '22', color: corDoEstado[x.estado] }}
                                                title={format(parseISO(x.chegouEm), 'dd/MM HH:mm')}>
                                                {haQuanto(x.chegouEm)}
                                            </span>
                                        </Td>
                                        <Td forte>{x.fornecedor}</Td>
                                        <Td>{lojasTexto(x.lojas)}</Td>
                                        <Td>{x.estado === 'iniciado' && x.conferente ? `${ROTULO[x.estado]} · ${x.conferente}` : ROTULO[x.estado]}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        )}
                        <p className="mt-3 text-xs" style={{ color: p.MUTED }}>
                            Caminhão que não terminou continua na lista de hoje por até 7 dias. Para ver todos: <Link href={route('chegadas.index')} className="underline" style={{ color: p.ACCENT }}>aba Caminhões</Link>.
                        </p>
                    </Card>
                </div>

                {/* ── Por dia ───────────────────────────────────────────────── */}
                <div className="grid gap-4 lg:grid-cols-2">
                    <Card p={p} title="Caminhões recebidos por dia">
                        <Linha p={p} cor={p.GREEN} dados={evolucao.map(d => ({ label: fmtDia(d.dia), valor: d.caminhoes }))}
                            onPonto={i => router.get(route('chegadas.index'), { data: evolucao[i].dia })} />
                        <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Pelo dia em que o caminhão chegou. Clique num ponto para abrir aquele dia na aba Caminhões.</p>
                    </Card>
                    <Card p={p} title="Tempo de recebimento por dia (média, em minutos)">
                        {comTempo.length < 2 ? <Vazio p={p}>Ainda não há dias suficientes com recebimento terminado.</Vazio> : (
                            <Linha p={p} cor={laranja} dados={evolucao.map(d => ({ label: fmtDia(d.dia), valor: d.recebimento ?? 0 }))} />
                        )}
                    </Card>
                </div>

                {/* ── Quem tem recebido ─────────────────────────────────────── */}
                <Card p={p} title="Por conferente">
                    {porConferente.length === 0 ? <Vazio p={p}>Nenhum recebimento no período.</Vazio> : (
                        <Tabela p={p} colunas={['Conferente', 'Caminhões', 'Recebidos', 'Sem o fim marcado', 'Tempo de recebimento (média)', 'Metade termina em até']} numericas={[1, 2, 3, 4, 5]}>
                            {porConferente.map(x => (
                                <tr key={x.nome} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <Td forte>{x.semNome ? <span style={{ color: p.MUTED }}>{x.nome}</span> : x.nome}</Td>
                                    <Td num>{x.caminhoes}</Td>
                                    <Td num>{x.recebidos}</Td>
                                    <Td num>{x.emRecebimento || '—'}</Td>
                                    <Td num>{fmtMin(x.recebimento)}</Td>
                                    <Td num>{fmtMin(x.mediana)}</Td>
                                </tr>
                            ))}
                        </Tabela>
                    )}
                    <p className="mt-3 text-xs" style={{ color: p.MUTED }}>O conferente escolhido no “Iniciar recebimento”. Sem o fim marcado: começou e ninguém marcou como recebido ainda.</p>
                </Card>

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card p={p} title="Por fornecedor (os 20 com mais caminhões)" className="xl:col-span-2">
                        {porFornecedor.length === 0 ? <Vazio p={p}>Nenhum caminhão no período.</Vazio> : (
                            <Tabela p={p} colunas={['Fornecedor', 'Caminhões', 'Recebidos', 'Espera na doca', 'Recebimento', 'Recusados']} numericas={[1, 2, 3, 4, 5]}>
                                {porFornecedor.map(x => (
                                    <tr key={x.nome} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td forte>{x.nome}</Td>
                                        <Td num>{x.caminhoes}</Td>
                                        <Td num>{x.recebidos}</Td>
                                        <Td num>{fmtMin(x.espera)}</Td>
                                        <Td num>{fmtMin(x.recebimento)}</Td>
                                        <Td num>{x.recusados ? <span style={{ color: p.RED }}>{x.recusados}</span> : '—'}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        )}
                    </Card>
                    {porLoja.length > 0 ? (
                        <Card p={p} title="Por loja">
                            <Tabela p={p} colunas={['Loja', 'Caminhões', 'Espera', 'Receb.']} numericas={[1, 2, 3]} estreita>
                                {porLoja.map(x => (
                                    <tr key={x.loja} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <Td forte>
                                            <button type="button" onClick={() => irPara({ loja: x.loja })} className="underline-offset-2 hover:underline" title={`Ver só a ${lojaNome(x.loja)}`}>
                                                {lojaNome(x.loja)}
                                            </button>
                                        </Td>
                                        <Td num>{x.caminhoes}</Td>
                                        <Td num>{fmtMin(x.espera)}</Td>
                                        <Td num>{fmtMin(x.recebimento)}</Td>
                                    </tr>
                                ))}
                            </Tabela>
                        </Card>
                    ) : (
                        <Card p={p} title="Recusados / recolhidos por dia">
                            <BarrasV p={p} cor={p.RED} items={evolucao.slice(-14).map(d => ({ label: fmtDia(d.dia), valor: d.recusados }))} />
                        </Card>
                    )}
                </div>

                {/* ── Quando chegam ─────────────────────────────────────────── */}
                <div className="grid gap-4 lg:grid-cols-3">
                    <Card p={p} title="A que horas chegam" className="lg:col-span-2">
                        <BarrasV p={p} cor={p.ACCENT} items={porHora.map(h => ({ label: `${h.hora}h`, valor: h.caminhoes }))} />
                        <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Caminhões por hora da chegada, no período.</p>
                    </Card>
                    <Card p={p} title="Por dia da semana">
                        <BarrasV p={p} cor={p.PURPLE} items={porDiaDaSemana.map(d => ({ label: d.dia, valor: d.caminhoes }))} />
                    </Card>
                </div>

                {/* ── Recusados ─────────────────────────────────────────────── */}
                <Card p={p} title="Os últimos recusados / recolhidos">
                    {recusas.length === 0 ? <Vazio p={p}>Nenhum caminhão marcado como recusado / recolhido no período.</Vazio> : (
                        <Tabela p={p} colunas={['Dia', 'Caminhão', 'Lojas', 'Motivo', 'Quem marcou']}>
                            {recusas.map(x => (
                                <tr key={`${x.em}-${x.fornecedor}`} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <Td><span className="whitespace-nowrap">{format(parseISO(x.em), 'dd/MM HH:mm')}</span></Td>
                                    <Td forte>{x.fornecedor}</Td>
                                    <Td>{lojasTexto(x.lojas)}</Td>
                                    <Td>{x.motivo}</Td>
                                    <Td>{x.autor ?? '—'}</Td>
                                </tr>
                            ))}
                        </Tabela>
                    )}
                </Card>

                <p className="text-xs" style={{ color: p.MUTED }}>
                    Contam os caminhões que começaram a ser recebidos, pelo dia em que chegaram, a partir do “começar do zero”. Liberação: da chegada até a última nota
                    liberada pelo pré-lote (nota que já vinha liberada conta zero). Espera na doca: de liberado até iniciar o recebimento. Tempo de recebimento: de iniciar até
                    marcar como recebido. Caminhão que nunca começou a ser recebido não tem tempo a medir: ele aparece em “Hoje”, enquanto estiver na lista.
                    {can.verHistoricoCaminhoes && <> Quem fez cada coisa: <Link href={route('chegadas.historico')} className="underline" style={{ color: p.ACCENT }}>Histórico dos Caminhões</Link>.</>}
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
