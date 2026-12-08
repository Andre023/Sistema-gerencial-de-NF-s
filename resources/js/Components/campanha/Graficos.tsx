import { ReactNode, useState } from 'react';
import { Palette } from '@/Components/estatisticas/Graficos';
import { dinheiro } from '@/lib/campanha/acordos';

/**
 * Os gráficos do painel dos acordos que o sistema ainda não tinha (agenda
 * empilhada, previsto × pago, calendário, mapa dos acordos). Seguem a paleta
 * dos gráficos de Estatísticas. Vieram do Hiper Compras (InsightCharts.jsx),
 * redesenhados com SVG e CSS simples.
 */

export interface Serie { chave: string; rotulo: string; cor: string }

const compacto = (v: number) => (Math.abs(v) >= 1e6 ? `${(v / 1e6).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mi`
    : Math.abs(v) >= 1e3 ? `${(v / 1e3).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil` : v.toLocaleString('pt-BR', { maximumFractionDigits: 0 }));

export function Legenda({ series, g }: { series: Serie[]; g: Palette }) {
    return (
        <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs" style={{ color: g.MUTED }}>
            {series.map(s => <span key={s.chave} className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm" style={{ background: s.cor }} />{s.rotulo}</span>)}
        </div>
    );
}

/** Colunas empilhadas (agenda de recebimentos por mês). */
export function ColunasEmpilhadas({ colunas, series, destaque, g }: {
    colunas: { chave: string; rotulo: string; valores: Record<string, number> }[]; series: Serie[]; destaque?: string; g: Palette;
}) {
    const max = Math.max(1, ...colunas.map(c => series.reduce((s, x) => s + (c.valores[x.chave] || 0), 0)));
    if (!colunas.length) return <p className="py-6 text-center text-sm" style={{ color: g.MUTED }}>Sem datas combinadas.</p>;
    return (
        <div className="space-y-3">
            <div className="flex h-48 items-end gap-1.5 overflow-x-auto pb-1">
                {colunas.map(c => {
                    const total = series.reduce((s, x) => s + (c.valores[x.chave] || 0), 0);
                    return (
                        <div key={c.chave} className="flex h-full min-w-[34px] flex-1 flex-col items-center justify-end gap-1"
                            title={`${c.rotulo}: ${series.map(s => `${s.rotulo} ${dinheiro(c.valores[s.chave] || 0)}`).join(' · ')}`}>
                            <span className="text-[10px] tabular-nums" style={{ color: g.MUTED }}>{total ? compacto(total) : ''}</span>
                            <div className="flex w-full flex-col-reverse overflow-hidden rounded-t" style={{ height: `${(total / max) * 100}%`, minHeight: total ? 3 : 0 }}>
                                {series.map(s => <div key={s.chave} style={{ height: `${total ? ((c.valores[s.chave] || 0) / total) * 100 : 0}%`, background: s.cor }} />)}
                            </div>
                            <span className="text-[10px] whitespace-nowrap" style={{ color: c.chave === destaque ? g.TEXT : g.MUTED, fontWeight: c.chave === destaque ? 600 : 400 }}>{c.rotulo}</span>
                        </div>
                    );
                })}
            </div>
            <Legenda series={series} g={g} />
        </div>
    );
}

/** Duas linhas acumuladas: o previsto (tracejado) e o pago (com área). */
export function PrevistoPago({ pontos, referencia, marca, g }: {
    pontos: { chave: string; rotulo: string; previsto: number; pago: number | null }[]; referencia?: number; marca?: string; g: Palette;
}) {
    const w = 800; const h = 220; const pad = { t: 14, r: 14, b: 26, l: 56 };
    const iw = w - pad.l - pad.r; const ih = h - pad.t - pad.b;
    const max = Math.max(1, referencia ?? 0, ...pontos.map(x => Math.max(x.previsto, x.pago ?? 0)));
    const x = (i: number) => pad.l + (pontos.length > 1 ? (i / (pontos.length - 1)) * iw : iw / 2);
    const y = (v: number) => pad.t + ih - (v / max) * ih;
    const linha = (f: (pt: typeof pontos[number]) => number | null) => pontos.map((pt, i) => [i, f(pt)] as const).filter(([, v]) => v !== null)
        .map(([i, v], k) => `${k ? 'L' : 'M'}${x(i)},${y(v as number)}`).join(' ');
    const pagos = pontos.map((pt, i) => [i, pt.pago] as const).filter(([, v]) => v !== null);
    const area = pagos.length ? `${linha(pt => pt.pago)} L${x(pagos[pagos.length - 1][0])},${pad.t + ih} L${x(pagos[0][0])},${pad.t + ih} Z` : '';
    const passos = [0, 0.25, 0.5, 0.75, 1].map(f => f * max);
    const iMarca = pontos.findIndex(pt => pt.chave === marca);
    const cada = Math.max(1, Math.ceil(pontos.length / 8));

    return (
        <div className="space-y-2">
            <div className="overflow-x-auto">
                <svg viewBox={`0 0 ${w} ${h}`} className="w-full min-w-[560px]" role="img" aria-label="Previsto e pago, acumulados">
                    {passos.map(v => (
                        <g key={v}>
                            <line x1={pad.l} x2={w - pad.r} y1={y(v)} y2={y(v)} stroke={g.BORDER} strokeDasharray="4 4" />
                            <text x={pad.l - 6} y={y(v) + 4} textAnchor="end" fontSize="10" fill={g.MUTED}>{compacto(v)}</text>
                        </g>
                    ))}
                    {referencia ? <line x1={pad.l} x2={w - pad.r} y1={y(referencia)} y2={y(referencia)} stroke={g.MUTED} strokeWidth="1" /> : null}
                    {iMarca >= 0 && <line x1={x(iMarca)} x2={x(iMarca)} y1={pad.t} y2={pad.t + ih} stroke={g.AMBER} strokeDasharray="2 3" />}
                    {area && <path d={area} fill={g.GREEN} opacity={0.12} />}
                    <path d={linha(pt => pt.previsto)} fill="none" stroke={g.ACCENT} strokeWidth="2" strokeDasharray="6 5" />
                    <path d={linha(pt => pt.pago)} fill="none" stroke={g.GREEN} strokeWidth="2.5" />
                    {pontos.map((pt, i) => (i % cada === 0 || i === pontos.length - 1) && (
                        <text key={pt.chave} x={x(i)} y={h - 8} textAnchor="middle" fontSize="10" fill={g.MUTED}>{pt.rotulo}</text>
                    ))}
                </svg>
            </div>
            <Legenda g={g} series={[{ chave: 'p', rotulo: 'Previsto pelas datas combinadas', cor: g.ACCENT }, { chave: 'r', rotulo: 'Pago (notas e pagamentos)', cor: g.GREEN },
                ...(referencia ? [{ chave: 't', rotulo: `Total acordado ${compacto(referencia)}`, cor: g.MUTED }] : [])]} />
        </div>
    );
}

/** Calendário das próximas semanas: cada dia mostra o que vence. */
export function Calendario({ semanas, g, descrever }: {
    semanas: { date: string; past: boolean; today: boolean; value: number; items: { fornecedor: string; amount: number }[] }[][];
    g: Palette; descrever: (dia: { date: string; past: boolean; value: number; items: { fornecedor: string; amount: number }[] }) => ReactNode;
}) {
    const [dia, setDia] = useState<typeof semanas[number][number] | null>(null);
    const max = Math.max(1, ...semanas.flat().map(d => d.value));
    const DIAS = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
    return (
        <div className="space-y-2">
            <div className="overflow-x-auto">
                <table className="border-separate" style={{ borderSpacing: 3 }}>
                    <thead><tr><th />{semanas.map(s => <th key={s[0].date} className="px-0.5 text-[10px] font-normal" style={{ color: g.MUTED }}>{s[0].date.slice(5).split('-').reverse().join('/')}</th>)}</tr></thead>
                    <tbody>
                        {DIAS.map((rotulo, d) => (
                            <tr key={rotulo}>
                                <th className="pr-1 text-left text-[10px] font-normal" style={{ color: g.MUTED }}>{rotulo}</th>
                                {semanas.map(s => {
                                    const x = s[d];
                                    const forca = x.value ? 0.2 + 0.8 * (x.value / max) : 0;
                                    return (
                                        <td key={x.date}>
                                            <button type="button" onMouseEnter={() => setDia(x)} onFocus={() => setDia(x)} onClick={() => setDia(x)}
                                                aria-label={`${x.date.split('-').reverse().join('/')}: ${x.value ? dinheiro(x.value) : 'nada vence'}`}
                                                className="block h-7 w-7 rounded" style={{
                                                    background: x.past ? 'transparent' : x.value ? g.ACCENT : g.BAR_BG, opacity: x.past ? 1 : x.value ? forca : 1,
                                                    border: x.today ? `2px solid ${g.AMBER}` : x.past ? `1px dashed ${g.BORDER}` : 'none',
                                                }} />
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <p className="min-h-[2.5rem] text-xs" style={{ color: g.MUTED }} aria-live="polite">{dia ? descrever(dia) : 'Passe o mouse ou toque num dia para ver quem paga e quanto. Cada coluna é uma semana.'}</p>
        </div>
    );
}

/** Barras horizontais empilhadas (situação por comprador). */
export function BarrasEmpilhadas({ linhas, series, g }: { linhas: { chave: string; rotulo: string; detalhe?: string; valores: Record<string, number> }[]; series: Serie[]; g: Palette }) {
    const max = Math.max(1, ...linhas.map(l => series.reduce((s, x) => s + (l.valores[x.chave] || 0), 0)));
    return (
        <div className="space-y-3">
            {linhas.map(l => {
                const total = series.reduce((s, x) => s + (l.valores[x.chave] || 0), 0);
                return (
                    <div key={l.chave}>
                        <div className="mb-1 flex justify-between gap-2 text-xs"><span style={{ color: g.TEXT }}>{l.rotulo}{l.detalhe ? <span style={{ color: g.MUTED }}> · {l.detalhe}</span> : null}</span><span className="tabular-nums" style={{ color: g.MUTED }}>{dinheiro(total)}</span></div>
                        <div className="flex h-3 overflow-hidden rounded" style={{ background: g.BAR_BG }} title={series.map(s => `${s.rotulo} ${dinheiro(l.valores[s.chave] || 0)}`).join(' · ')}>
                            {series.map(s => <div key={s.chave} style={{ width: `${((l.valores[s.chave] || 0) / max) * 100}%`, background: s.cor }} />)}
                        </div>
                    </div>
                );
            })}
            <Legenda series={series} g={g} />
        </div>
    );
}

/** Cada ponto é um acordo: valor × quanto já foi pago. */
export function MapaDosAcordos({ pontos, g }: { pontos: { chave: string; valor: number; pct: number; cor: string; titulo: string; linhas: string[] }[]; g: Palette }) {
    const [ativo, setAtivo] = useState<typeof pontos[number] | null>(null);
    const w = 800; const h = 260; const pad = { t: 12, r: 16, b: 30, l: 48 };
    const max = Math.max(1, ...pontos.map(x => x.valor));
    const x = (v: number) => pad.l + (v / max) * (w - pad.l - pad.r);
    const y = (v: number) => pad.t + (1 - v / 100) * (h - pad.t - pad.b);
    return (
        <div className="space-y-2">
            <div className="overflow-x-auto">
                <svg viewBox={`0 0 ${w} ${h}`} className="w-full min-w-[520px]" role="img" aria-label="Cada ponto é um acordo: valor do acordo e percentual já pago">
                    <rect x={x(max / 2)} y={y(50)} width={x(max) - x(max / 2)} height={y(0) - y(50)} fill={g.RED} opacity={0.06} />
                    <text x={x(max) - 4} y={y(0) - 6} textAnchor="end" fontSize="10" fill={g.RED}>Atenção: valor alto e pouco pago</text>
                    {[0, 25, 50, 75, 100].map(v => (
                        <g key={v}><line x1={pad.l} x2={w - pad.r} y1={y(v)} y2={y(v)} stroke={g.BORDER} strokeDasharray="4 4" /><text x={pad.l - 6} y={y(v) + 4} textAnchor="end" fontSize="10" fill={g.MUTED}>{v}%</text></g>
                    ))}
                    {[0, 0.5, 1].map(f => <text key={f} x={x(f * max)} y={h - 10} textAnchor="middle" fontSize="10" fill={g.MUTED}>{compacto(f * max)}</text>)}
                    {pontos.map(pt => (
                        <circle key={pt.chave} cx={x(pt.valor)} cy={y(pt.pct)} r={ativo?.chave === pt.chave ? 8 : 6} fill={pt.cor} opacity={0.85} stroke={g.SURFACE} strokeWidth="1.5"
                            tabIndex={0} onMouseEnter={() => setAtivo(pt)} onFocus={() => setAtivo(pt)} onClick={() => setAtivo(pt)} style={{ cursor: 'pointer' }}>
                            <title>{pt.titulo}</title>
                        </circle>
                    ))}
                </svg>
            </div>
            <p className="min-h-[2.5rem] text-xs" style={{ color: g.MUTED }} aria-live="polite">
                {ativo ? <><strong style={{ color: g.TEXT }}>{ativo.titulo}</strong> · {ativo.linhas.join(' · ')}</> : 'Passe o mouse ou toque num ponto para ver o acordo.'}
            </p>
        </div>
    );
}

/** Acordos com maior saldo: quanto já foi pago de cada um. */
export function Andamento({ itens, g }: { itens: { chave: string; rotulo: string; detalhe: string; pago: number; meta: number; falta: number }[]; g: Palette }) {
    return (
        <ul className="space-y-3">
            {itens.map(i => (
                <li key={i.chave}>
                    <div className="mb-1 flex justify-between gap-2 text-xs">
                        <span className="min-w-0 truncate" style={{ color: g.TEXT }}>{i.rotulo}<span style={{ color: g.MUTED }}> · {i.detalhe}</span></span>
                        <span className="shrink-0 tabular-nums" style={{ color: g.MUTED }}>falta {dinheiro(i.falta)}</span>
                    </div>
                    <div className="h-2.5 overflow-hidden rounded" style={{ background: g.BAR_BG }} role="img" aria-label={`${i.rotulo}: pago ${dinheiro(i.pago)} de ${dinheiro(i.meta)}`}>
                        <div className="h-full rounded" style={{ width: `${Math.min(100, i.meta ? (i.pago / i.meta) * 100 : 0)}%`, background: g.GREEN }} />
                    </div>
                </li>
            ))}
        </ul>
    );
}
