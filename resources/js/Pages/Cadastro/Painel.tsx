import { useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AbasCadastro from '@/Components/cadastro/AbasCadastro';
import { BarrasH, BarrasV, Card, DARK, Donut, KpiCard, LIGHT, Linha } from '@/Components/estatisticas/Graficos';
import { useTheme } from '@/Contexts/ThemeContext';

/**
 * Painel das fichas (só admin). Veio do Hiper Compras (FichasPainel.jsx), com
 * os gráficos do próprio sistema de NFs (Components/estatisticas/Graficos).
 */

interface Faixa { key: string; label: string; total: number }
interface Dados {
    kpis: {
        total: number; pendentes: number; emEspera: number; cadastradas: number; rejeitadas: number; tratadas: number;
        fornecedores: number; tempoMedioMs: number | null; tempoMedianoMs: number | null;
        maisAntigaPendenteMs: number | null; maisAntigaPendenteRazao: string;
    };
    porDia: { data: string; recebidas: number; tratadas: number }[];
    porHora: { diaSemana: number; hora: number; total: number }[];
    tempoFaixas: Faixa[];
    esperaFaixas: Faixa[];
    porFornecedor: { chave: string; razao: string; total: number; pendentes: number; cadastradas: number; rejeitadas: number; tempoMedioMs: number | null }[];
    porResponsavel: { nome: string; tratadas: number; cadastradas: number; rejeitadas: number; tempoMedioMs: number | null }[];
    truncado: boolean;
    fotos: { bytes: number; limiteBytes: number; fichasAbertasComFotos: number; fichasSemEspaco: number | null; esperaMaisAntigaDias: number | null; prazoDias: number };
}

const MIN = 60000;
const HORA = 60 * MIN;
const DIA = 24 * HORA;

function duracao(ms: number | null): string {
    if (ms === null || !Number.isFinite(ms)) return '—';
    if (ms < MIN) return 'menos de 1 min';
    if (ms < HORA) return `${Math.round(ms / MIN)} min`;
    if (ms < DIA) {
        const h = Math.floor(ms / HORA);
        const m = Math.round((ms - h * HORA) / MIN);
        return m && m < 60 ? `${h} h ${m} min` : `${h + (m === 60 ? 1 : 0)} h`;
    }
    const d = Math.floor(ms / DIA);
    const h = Math.round((ms - d * DIA) / HORA);
    return h && h < 24 ? `${d} d ${h} h` : `${d + (h === 24 ? 1 : 0)} d`;
}

const mb = (bytes: number) => `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`;
const DIAS_SEMANA = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
const ROTULO_PERIODO: Record<string, string> = { '7': '7 dias', '30': '30 dias', '90': '90 dias', '365': '12 meses', '0': 'Tudo' };

export default function Painel({ periodos }: { periodos: number[] }) {
    // A paleta dos gráficos (a mesma da tela de Estatísticas e do Dossiê)
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const [dias, setDias] = useState(30);
    const [dados, setDados] = useState<Dados | null>(null);
    const [erro, setErro] = useState('');
    const [carregando, setCarregando] = useState(true);

    useEffect(() => {
        const controle = new AbortController();
        setCarregando(true);
        axios.get(route('cadastro.painel.dados'), { params: { dias }, signal: controle.signal })
            .then(r => { setDados(r.data); setErro(''); })
            .catch(e => { if (!axios.isCancel(e)) setErro('Não foi possível calcular as estatísticas.'); })
            .finally(() => setCarregando(false));
        return () => controle.abort();
    }, [dias]);

    const k = dados?.kpis;
    const usoFotos = dados ? dados.fotos.bytes / Math.max(1, dados.fotos.limiteBytes) : 0;

    // Dias da semana × hora: o horário em que as fichas chegam, somado por dia.
    const porDiaSemana = DIAS_SEMANA.map((label, i) => ({
        label, valor: (dados?.porHora ?? []).filter(h => h.diaSemana === i + 1).reduce((s, h) => s + h.total, 0),
    }));

    return (
        <AuthenticatedLayout>
            <Head title="Painel das fichas" />
            <div className="mx-auto w-full space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <header className="space-y-3">
                    <AbasCadastro atual="painel" p={p} />
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Painel das fichas</h1>
                            <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Como o cadastro de produtos está andando: quantas fichas chegam, quanto demoram para ser tratadas e quem trata.</p>
                        </div>
                        <div className="flex max-w-full gap-1 overflow-x-auto scrollbar-oculta" role="group" aria-label="Período">
                            {[...periodos, 0].map(d => (
                                <button key={d} type="button" aria-pressed={dias === d} onClick={() => setDias(d)}
                                    className="shrink-0 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium"
                                    style={dias === d ? { background: p.ACCENT, color: '#fff' } : { color: p.MUTED, border: `1px solid ${p.BORDER}` }}>
                                    {ROTULO_PERIODO[String(d)]}
                                </button>
                            ))}
                        </div>
                    </div>
                </header>

                {erro && <p role="alert" className="text-sm" style={{ color: p.RED }}>{erro}</p>}
                {!dados && carregando && <p className="py-10 text-center text-sm" style={{ color: p.MUTED }}>Calculando…</p>}

                {dados && k && (
                    <div className={`space-y-5 transition-opacity ${carregando ? 'opacity-60' : ''}`}>
                        {dados.truncado && <p className="text-xs" style={{ color: p.AMBER }}>O período tem fichas demais: os números contam as 20 mil primeiras.</p>}

                        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                            <KpiCard p={p} label="Recebidas" valor={k.total} sub={`${k.fornecedores} fornecedor(es)`} />
                            <KpiCard p={p} label="Pendentes" valor={k.pendentes} sub={k.emEspera ? `${k.emEspera} em espera` : undefined} />
                            <KpiCard p={p} label="Tratadas" valor={k.tratadas} sub={`${k.cadastradas} cadastradas · ${k.rejeitadas} rejeitadas`} />
                            <KpiCard p={p} label="Tempo até tratar" valor={duracao(k.tempoMedianoMs)} sub={`mediana · média ${duracao(k.tempoMedioMs)}`} />
                        </div>

                        {k.maisAntigaPendenteMs !== null && (
                            <p className="rounded-lg px-4 py-3 text-sm" style={{ background: p.AMBER + '14', color: p.TEXT, border: `1px solid ${p.AMBER}40` }}>
                                A pendente mais antiga está esperando há <strong>{duracao(k.maisAntigaPendenteMs)}</strong>
                                {k.maisAntigaPendenteRazao ? <> ({k.maisAntigaPendenteRazao})</> : null}.
                            </p>
                        )}

                        <Card p={p} title="Recebidas por dia">
                            <Linha p={p} cor={p.ACCENT} dados={dados.porDia.map(d => ({ label: d.data.slice(5).split('-').reverse().join('/'), valor: d.recebidas }))} />
                        </Card>

                        <div className="grid gap-5 lg:grid-cols-2">
                            <Card p={p} title="Tempo até tratar">
                                <BarrasH p={p} cor={p.GREEN} items={dados.tempoFaixas.map(f => ({ label: f.label, valor: f.total }))} />
                            </Card>
                            <Card p={p} title="Há quanto tempo as pendentes esperam">
                                <BarrasH p={p} cor={p.AMBER} items={dados.esperaFaixas.map(f => ({ label: f.label, valor: f.total }))} />
                            </Card>
                            <Card p={p} title="Situação">
                                <div className="flex justify-center">
                                    <Donut p={p} size={160} itens={[
                                        { label: 'Pendentes', valor: k.pendentes, cor: p.ACCENT },
                                        { label: 'Em espera', valor: k.emEspera, cor: p.AMBER },
                                        { label: 'Cadastradas', valor: k.cadastradas, cor: p.GREEN },
                                        { label: 'Rejeitadas', valor: k.rejeitadas, cor: p.RED },
                                    ]} />
                                </div>
                            </Card>
                            <Card p={p} title="Dia da semana em que chegam">
                                <BarrasV p={p} cor={p.PURPLE} items={porDiaSemana} />
                            </Card>
                        </div>

                        <div className="grid gap-5 lg:grid-cols-2">
                            <Card p={p} title="Fornecedores que mais enviam">
                                <BarrasH p={p} cor={p.ACCENT} items={dados.porFornecedor.slice(0, 10).map(f => ({ label: f.razao, valor: f.total }))} />
                            </Card>
                            <Card p={p} title="Quem trata as fichas">
                                {dados.porResponsavel.length === 0
                                    ? <p className="py-4 text-center text-sm" style={{ color: p.MUTED }}>Nenhuma ficha tratada no período.</p>
                                    : (
                                        <table className="w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-xs" style={{ color: p.MUTED }}>
                                                    <th className="py-1 font-medium">Pessoa</th>
                                                    <th className="py-1 text-right font-medium">Tratadas</th>
                                                    <th className="py-1 text-right font-medium">Tempo médio</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {dados.porResponsavel.map(r => (
                                                    <tr key={r.nome} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                                        <td className="py-2">{r.nome}</td>
                                                        <td className="py-2 text-right tabular-nums">{r.tratadas}</td>
                                                        <td className="py-2 text-right tabular-nums">{duracao(r.tempoMedioMs)}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    )}
                            </Card>
                        </div>

                        <Card p={p} title="Espaço das fotos">
                            <div className="space-y-2 text-sm" style={{ color: p.TEXT }}>
                                <div className="h-2.5 w-full overflow-hidden rounded-full" style={{ background: p.BORDER }}>
                                    <div className="h-full rounded-full" style={{ width: `${Math.min(100, usoFotos * 100)}%`, background: usoFotos >= 0.8 ? p.RED : p.GREEN }} />
                                </div>
                                <p>{mb(dados.fotos.bytes)} de {mb(dados.fotos.limiteBytes)} ({Math.round(usoFotos * 100)}%)</p>
                                {usoFotos >= 0.8 && <p style={{ color: p.RED }}>O espaço está quase cheio: as fotos das fichas resolvidas há mais tempo vão sair antes dos {dados.fotos.prazoDias} dias.</p>}
                                <p style={{ color: p.MUTED }}>
                                    {dados.fotos.fichasAbertasComFotos} ficha(s) em aberto com fotos guardadas
                                    {dados.fotos.esperaMaisAntigaDias !== null ? ` · a em espera mais antiga está há ${dados.fotos.esperaMaisAntigaDias} dia(s)` : ''}
                                    {dados.fotos.fichasSemEspaco ? ` · ${dados.fotos.fichasSemEspaco} chegaram sem fotos por falta de espaço` : ''}.
                                </p>
                            </div>
                        </Card>
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
