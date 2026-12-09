import { useCallback, useEffect, useMemo, useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CabecalhoCampanha } from '@/Components/campanha/CabecalhoCampanha';
import { BarrasEmpilhadas, Calendario, ColunasEmpilhadas, MapaDosAcordos, PrevistoPago, Serie } from '@/Components/campanha/Graficos';
import { Aviso, Botao, Cartao, Metrica, Pagina, usePaletas, Vazio } from '@/Components/padaria/ui';
import { BarrasH, Donut } from '@/Components/estatisticas/Graficos';
import { Acordo, dataBR, dinheiro } from '@/lib/campanha/acordos';
import { agreementInsights, brazilToday, buyerOptions } from '@/lib/campanha/insights';

/**
 * Painel dos acordos (admin). Veio do Hiper Compras (CampaignDashboard.jsx):
 * quanto já entrou, o que vence nas próximas semanas, o que está atrasado e
 * onde concentrar a cobrança.
 */

const MESES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const rotuloMes = (k: string) => `${MESES[Number(k.slice(5, 7)) - 1]}/${k.slice(2, 4)}`;
const DIAS = ['segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado', 'domingo'];
const plural = (n: number, um: string, varios: string) => `${n} ${n === 1 ? um : varios}`;

export default function Painel() {
    const { p, g } = usePaletas();
    const { auth } = usePage().props as unknown as { auth: { user: { id: number } } };
    const [acordos, setAcordos] = useState<Acordo[] | null>(null);
    const [erro, setErro] = useState('');
    const [escolha, setEscolha] = useState<string | null>(null);
    const [hoje] = useState(brazilToday);

    const carregar = useCallback(async () => {
        setAcordos(null); setErro('');
        try { setAcordos((await axios.get(route('campanha.acordos.lista'))).data); }
        catch { setErro('Não foi possível carregar os acordos.'); setAcordos([]); }
    }, []);
    useEffect(() => { carregar(); }, [carregar]);

    const linhas = acordos ?? [];
    const opcoes = useMemo(() => buyerOptions(linhas), [linhas]);
    const meu = String(auth.user.id);
    const comprador = escolha ?? (opcoes.some((o: any) => o.key === meu) ? meu : 'all');
    const ins = useMemo(() => agreementInsights(linhas, { buyer: comprador, today: hoje }), [linhas, comprador, hoje]);
    const t = ins.totals;
    const pago = t.pagoNotas + t.pagoFora;
    const pagoPct = t.acordado > 0 ? Math.min(100, (pago / t.acordado) * 100) : 0;
    const SERIES: Serie[] = [{ chave: 'recebido', rotulo: 'Pago', cor: g.GREEN }, { chave: 'aReceber', rotulo: 'A receber', cor: g.ACCENT }, { chave: 'atrasado', rotulo: 'Atrasado', cor: g.RED }];
    const agenda = [...ins.agenda.map((m: any) => ({ chave: m.key, rotulo: rotuloMes(m.key), valores: { recebido: m.recebido, aReceber: m.aReceber, atrasado: m.atrasado } })),
        ...(ins.undated.recebido + ins.undated.aberto > 0 ? [{ chave: 'sem-data', rotulo: 'Sem data', valores: { recebido: ins.undated.recebido, aReceber: ins.undated.aberto, atrasado: 0 } }] : [])];
    const STATUS: Record<string, { rotulo: string; cor: string }> = { quitado: { rotulo: 'Pago integralmente', cor: g.GREEN }, emDia: { rotulo: 'Em dia', cor: g.ACCENT }, atrasado: { rotulo: 'Com atraso', cor: g.RED } };

    return (
        <AuthenticatedLayout>
            <Head title="Painel dos acordos" />
            <Pagina>
                <CabecalhoCampanha titulo="Painel dos acordos" descricao="Quanto já entrou, o que vence nas próximas semanas e o que está atrasado em cada acordo da campanha."
                    acoes={<Botao onClick={carregar} disabled={!acordos}>Atualizar dados</Botao>} />
                {opcoes.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1" role="group" aria-label="Comprador">
                        <span className="mr-1 text-xs font-medium" style={{ color: p.MUTED }}>Comprador</span>
                        {[{ key: 'all', label: 'Todos' }, ...opcoes].map((o: any) => (
                            <button key={o.key} type="button" aria-pressed={comprador === o.key} onClick={() => setEscolha(o.key)} className="rounded-md px-2.5 py-1 text-xs font-medium"
                                style={comprador === o.key ? { background: p.ACCENT, color: '#fff' } : { color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                {o.key === meu ? `${o.label} (você)` : o.label}
                            </button>
                        ))}
                    </div>
                )}
                {erro && <Aviso>{erro}</Aviso>}
                {!acordos ? <Vazio>Carregando acordos…</Vazio> : !t.count ? (
                    <Cartao>
                        <div className="space-y-3 py-6 text-center">
                            <p className="text-sm font-medium" style={{ color: p.TEXT }}>Nenhum acordo ativo {comprador === 'all' ? 'na campanha' : 'para este comprador'}.</p>
                            <Link href={route('campanha.acordos')} className="text-sm font-medium underline" style={{ color: p.ACCENT }}>Cadastrar ou consultar acordos</Link>
                        </div>
                    </Cartao>
                ) : (
                    <>
                        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                            <Metrica rotulo="Valor acordado" valor={dinheiro(t.acordado)} detalhe={`${plural(t.count, 'acordo ativo', 'acordos ativos')} · ${t.quitados} quitado(s)`} />
                            <Metrica rotulo="Já pago" valor={dinheiro(pago)} detalhe={`${pagoPct.toLocaleString('pt-BR', { maximumFractionDigits: 0 })}% do valor acordado`} />
                            <Metrica rotulo="Falta pagar" valor={dinheiro(t.falta)} detalhe={t.emBreveCount ? `${dinheiro(t.emBreve)} vencem nos próximos 7 dias` : 'Nada vence nos próximos 7 dias'} />
                            <Metrica rotulo="Atrasado" valor={dinheiro(t.atrasado)} detalhe={t.atrasadoCount ? plural(t.atrasadoCount, 'pagamento vencido', 'pagamentos vencidos') : 'Nenhum pagamento vencido'} />
                        </div>

                        <div className="grid gap-5 lg:grid-cols-[1fr_1.4fr]">
                            <Cartao titulo="Composição do valor acordado">
                                <Donut p={g} itens={[
                                    { label: 'Pago em notas', valor: Math.round(ins.composition[0].value), cor: g.GREEN },
                                    { label: 'Pago fora da nota e bonificações', valor: Math.round(ins.composition[1].value), cor: g.PURPLE },
                                    { label: 'A receber no prazo', valor: Math.round(ins.composition[2].value), cor: g.ACCENT },
                                    { label: 'Atrasado', valor: Math.round(ins.composition[3].value), cor: g.RED },
                                ]} />
                            </Cartao>
                            <Cartao titulo="Agenda de recebimentos" detalhe="Por mês de vencimento">
                                <ColunasEmpilhadas colunas={agenda} series={SERIES} destaque={hoje.slice(0, 7)} g={g} />
                                <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Parcelas e pagamentos integrais com data. “Sem data” reúne valores ainda sem vencimento.</p>
                            </Cartao>
                        </div>

                        {ins.timeline.available && ins.timeline.points.length > 1 && (
                            <Cartao titulo="Previsto × pago ao longo do tempo" detalhe="Valores acumulados">
                                <PrevistoPago g={g} referencia={t.acordado} marca={(ins.timeline as { todayKey?: string }).todayKey}
                                    pontos={ins.timeline.points.map((x: any) => ({ chave: x.key, rotulo: dataBR(x.key).slice(0, 5), previsto: x.values.previsto, pago: x.values.realizado }))} />
                                <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Quando a linha do pago fica abaixo da tracejada, o fornecedor está pagando depois do combinado.</p>
                            </Cartao>
                        )}

                        <div className="grid gap-5 lg:grid-cols-2">
                            <Cartao titulo="Próximos vencimentos" detalhe={`Próximas ${ins.calendar.length} semanas`}>
                                <Calendario semanas={ins.calendar} g={g} descrever={d => (d.past ? `${dataBR(d.date)} já passou. O que venceu aparece em “Atrasos”.`
                                    : d.value > 0 ? <><strong style={{ color: p.TEXT }}>{DIAS[(new Date(`${d.date}T00:00:00Z`).getUTCDay() + 6) % 7]}, {dataBR(d.date)}: {dinheiro(d.value)}</strong> · {d.items.slice(0, 3).map(i => `${i.fornecedor} (${dinheiro(i.amount)})`).join(', ')}{d.items.length > 3 ? ` e mais ${d.items.length - 3}` : ''}</>
                                        : `${dataBR(d.date)}: nada vence.`)} />
                                {ins.laterDue > 0 && <p className="mt-1 text-xs" style={{ color: p.MUTED }}>Depois deste período ainda vencem {dinheiro(ins.laterDue)}.</p>}
                            </Cartao>
                            <Cartao titulo="Atrasos" detalhe="Há quanto tempo venceu">
                                {ins.aging.some((b: any) => b.value > 0) ? (
                                    <div className="space-y-4">
                                        <BarrasH p={g} cor={g.RED} items={ins.aging.filter((b: any) => b.value > 0).map((b: any) => ({ label: b.label, valor: Math.round(b.value) }))} />
                                        <ol className="space-y-2 text-sm">
                                            {ins.overdue.slice(0, 6).map((o: any) => (
                                                <li key={o.id} className="flex justify-between gap-2" style={{ color: p.TEXT }}>
                                                    <span className="min-w-0"><strong className="font-medium">{o.fornecedor}</strong><span className="block text-xs" style={{ color: p.MUTED }}>{o.label} · venceu em {dataBR(o.due)} · {o.comprador}</span></span>
                                                    <span className="shrink-0 text-right tabular-nums">{dinheiro(o.amount)}<span className="block text-xs" style={{ color: p.RED }}>{plural(o.days, 'dia', 'dias')}</span></span>
                                                </li>
                                            ))}
                                        </ol>
                                    </div>
                                ) : <Vazio>Nenhum pagamento vencido.</Vazio>}
                            </Cartao>
                        </div>

                        <div className={comprador === 'all' && ins.buyers.length > 1 ? 'grid gap-5 lg:grid-cols-2' : 'space-y-5'}>
                            {comprador === 'all' && ins.buyers.length > 1 && (
                                <Cartao titulo="Situação por comprador" detalhe="Valor de todos os acordos">
                                    <BarrasEmpilhadas series={SERIES} g={g} linhas={ins.buyers.map((b: any) => ({ chave: b.key, rotulo: b.label, detalhe: plural(b.acordos, 'acordo', 'acordos'),
                                        valores: { recebido: b.pago, aReceber: b.emDia, atrasado: b.atrasado } }))} />
                                </Cartao>
                            )}
                            <Cartao titulo="Mapa dos acordos" detalhe="Valor × quanto já foi pago">
                                <MapaDosAcordos g={g} pontos={ins.scatter.map((x: any) => ({ chave: x.key, valor: x.valor, pct: x.pct, cor: STATUS[x.status].cor, titulo: x.fornecedor,
                                    linhas: [x.comprador, `acordo de ${dinheiro(x.valor)}, ${x.pct.toLocaleString('pt-BR', { maximumFractionDigits: 0 })}% pago`,
                                        x.falta > 0 ? `falta ${dinheiro(x.falta)}${x.atrasado > 0 ? `, ${dinheiro(x.atrasado)} atrasado` : ''}` : 'pago integralmente'] }))} />
                                <p className="mt-2 text-xs" style={{ color: p.MUTED }}>No canto de baixo à direita ficam os acordos maiores e com menos pagamento: priorize a cobrança deles.</p>
                            </Cartao>
                        </div>
                    </>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
