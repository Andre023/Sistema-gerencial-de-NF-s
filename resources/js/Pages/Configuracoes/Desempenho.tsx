import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import Secoes from '@/Components/configuracoes/Secoes';
import { Head } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';

/**
 * Configurações › Desempenho (só admin): o sistema está rápido?
 *
 * Em cima, o semáforo (tudo bem / atenção / lento) com os motivos em palavras
 * simples; depois os números da última hora, o gráfico do tempo de resposta,
 * o servidor, as telas mais lentas, as consultas lentas ao banco e as maiores
 * tabelas. Atualiza sozinho a cada minuto. Os limites do semáforo moram em
 * config/desempenho.php; quando fica vermelho, o Hipermon avisa os admins.
 */

type Nivel = 'bom' | 'atencao' | 'lento';
type Periodo = '1h' | '24h' | '7d' | '30d';

interface Ponto { t: string; acessos: number; erros: number; tipico_ms: number | null; p95_ms: number | null }
interface PontoServidor { t: string; memoria_pct: number | null; carga: number | null }
interface Tela {
    rota: string; metodo: string; area: string; acessos: number; erros: number;
    tipico_ms: number | null; p95_ms: number | null; max_ms: number;
    consultas_por_acesso: number; banco_ms_por_acesso: number; memoria_max_mb: number;
}
interface Consulta { sql: string; rota: string; area: string; vezes: number; max_ms: number; media_ms: number; ultima: string }
interface Dados {
    periodo: Periodo;
    situacao: { nivel: Nivel; motivos: { chave: string; nivel: Nivel; texto: string }[] };
    agora: {
        acessos: number; erros: number; tipico_ms: number | null; p95_ms: number | null;
        servidor: null | {
            medido_em: string; carga: number | null; cpus: number | null;
            memoria: { usada: number; total: number } | null; swap: { usada: number; total: number } | null;
            disco: { usado: number; total: number } | null; banco_mb: number | null;
            fila: { pendentes: number | null; mais_antiga_min: number | null; falhas: number | null };
        };
    };
    serie: Ponto[];
    servidor: PontoServidor[];
    telas: Tela[];
    consultas: Consulta[];
    tabelas: { nome: string; linhas: number; mb: number }[];
    limites: Record<string, number>;
    medidoEm: string;
}

const PERIODOS: { id: Periodo; rotulo: string }[] = [
    { id: '1h', rotulo: 'Última hora' },
    { id: '24h', rotulo: '24 horas' },
    { id: '7d', rotulo: '7 dias' },
    { id: '30d', rotulo: '30 dias' },
];

const NIVEL: Record<Nivel, { titulo: string; icone: string }> = {
    bom: { titulo: 'Tudo bem', icone: 'M5 13l4 4L19 7' },
    atencao: { titulo: 'Atenção', icone: 'M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z' },
    lento: { titulo: 'Lento', icone: 'M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z' },
};

const corDoNivel = (n: Nivel, p: Palette) => (n === 'lento' ? p.RED : n === 'atencao' ? p.AMBER : p.GREEN);

const tempo = (ms: number | null | undefined) =>
    ms == null ? '—' : ms >= 1000 ? `${(ms / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} s` : `${Math.round(ms)} ms`;
const numero = (n: number | null | undefined) => (n == null ? '—' : n.toLocaleString('pt-BR'));
const hora = (iso: string, periodo: Periodo) => {
    const d = new Date(iso);
    return periodo === '7d' || periodo === '30d'
        ? d.toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
        : d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
};

/** A largura real do elemento, para o SVG desenhar em pixels de verdade (texto nítido). */
function useLargura<T extends HTMLElement>() {
    const ref = useRef<T>(null);
    const [largura, setLargura] = useState(600);
    useLayoutEffect(() => {
        if (!ref.current) return;
        const obs = new ResizeObserver(([e]) => setLargura(Math.max(280, Math.floor(e.contentRect.width))));
        obs.observe(ref.current);
        return () => obs.disconnect();
    }, []);
    return [ref, largura] as const;
}

// ─── Peças ────────────────────────────────────────────────────────────────────

function Cartao({ titulo, subtitulo, children, p }: { titulo: string; subtitulo?: string; children: React.ReactNode; p: Palette }) {
    return (
        <section className="rounded-xl p-4" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
            {subtitulo && <p className="text-xs mt-0.5 mb-3" style={{ color: p.MUTED }}>{subtitulo}</p>}
            {!subtitulo && <div className="mb-3" />}
            {children}
        </section>
    );
}

function Numero({ rotulo, valor, dica, p }: { rotulo: string; valor: string; dica: string; p: Palette }) {
    return (
        <div className="rounded-xl p-4" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <p className="text-xs" style={{ color: p.MUTED }}>{rotulo}</p>
            <p className="text-2xl font-semibold mt-1" style={{ color: p.TEXT }}>{valor}</p>
            <p className="text-xs mt-1" style={{ color: p.MUTED }}>{dica}</p>
        </div>
    );
}

/** Uma razão contra um limite: o preenchimento leva a gravidade; o trilho é o mesmo tom, mais claro. */
function Medidor({ rotulo, valor, pct, nivel, p }: { rotulo: string; valor: string; pct: number | null; nivel: Nivel; p: Palette }) {
    const cor = nivel === 'bom' ? p.ACCENT : corDoNivel(nivel, p);
    return (
        <div>
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-sm" style={{ color: p.TEXT }}>{rotulo}</span>
                <span className="text-sm tabular-nums" style={{ color: p.TEXT }}>
                    {valor}
                    {nivel !== 'bom' && <span className="ml-1.5 text-xs" style={{ color: p.MUTED }}>({NIVEL[nivel].titulo.toLowerCase()})</span>}
                </span>
            </div>
            <div className="mt-1.5 h-2 rounded-full overflow-hidden" style={{ background: cor + '26' }} role="meter"
                aria-label={rotulo} aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct ?? 0}>
                <div className="h-full rounded-full" style={{ width: `${Math.min(100, Math.max(0, pct ?? 0))}%`, background: cor }} />
            </div>
        </div>
    );
}

interface SerieDoGrafico { nome: string; cor: string; valores: (number | null)[]; destaque?: boolean }

/**
 * Gráfico de linha, com a cruz que segue o mouse (o tooltip lista todas as
 * séries naquele instante) e uma linha de referência opcional (o limite).
 */
function GraficoDeLinha({ pontos, series, formatar, referencia, rotuloX, extraNoTooltip, p, altura = 220 }: {
    pontos: string[]; series: SerieDoGrafico[]; formatar: (v: number) => string;
    referencia?: { valor: number; rotulo: string }; rotuloX: (i: number) => string;
    extraNoTooltip?: (i: number) => string | null; p: Palette; altura?: number;
}) {
    const [ref, largura] = useLargura<HTMLDivElement>();
    const [foco, setFoco] = useState<number | null>(null);
    const m = { top: 12, right: 16, bottom: 26, left: 56 };
    const w = largura - m.left - m.right;
    const h = altura - m.top - m.bottom;
    const todos = series.flatMap(s => s.valores.filter((v): v is number => v != null));
    const maximo = Math.max(1, ...todos, referencia?.valor ?? 0) * 1.1;
    const passo = maximo / 4;
    const ticks = [0, 1, 2, 3, 4].map(i => i * passo);
    const x = (i: number) => (pontos.length <= 1 ? w / 2 : (i / (pontos.length - 1)) * w);
    const y = (v: number) => h - (v / maximo) * h;

    const caminho = (valores: (number | null)[]) => {
        let d = '';
        let aberto = false;
        valores.forEach((v, i) => {
            if (v == null) { aberto = false; return; }
            d += `${aberto ? 'L' : 'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`;
            aberto = true;
        });
        return d;
    };

    const mover = (e: React.PointerEvent<SVGRectElement>) => {
        const caixa = e.currentTarget.getBoundingClientRect();
        const rel = (e.clientX - caixa.left) / caixa.width;
        setFoco(Math.max(0, Math.min(pontos.length - 1, Math.round(rel * (pontos.length - 1)))));
    };

    const marcasX = [0, Math.floor((pontos.length - 1) / 2), pontos.length - 1].filter((v, i, a) => a.indexOf(v) === i && v >= 0);
    const vazio = todos.length === 0;

    return (
        <div ref={ref} className="relative">
            <svg width={largura} height={altura} role="img"
                aria-label={`${series.map(s => s.nome).join(' e ')} ao longo do tempo`}>
                <g transform={`translate(${m.left},${m.top})`}>
                    {ticks.map(t => (
                        <g key={t}>
                            <line x1={0} x2={w} y1={y(t)} y2={y(t)} stroke={p.BORDER} strokeWidth={1} />
                            <text x={-8} y={y(t)} dy="0.32em" textAnchor="end" fontSize={11} fill={p.MUTED} style={{ fontVariantNumeric: 'tabular-nums' }}>
                                {formatar(t)}
                            </text>
                        </g>
                    ))}
                    {marcasX.map(i => (
                        <text key={i} x={x(i)} y={h + 18} textAnchor={i === 0 ? 'start' : i === pontos.length - 1 ? 'end' : 'middle'} fontSize={11} fill={p.MUTED}>
                            {rotuloX(i)}
                        </text>
                    ))}
                    {referencia && referencia.valor < maximo && (
                        <g>
                            <line x1={0} x2={w} y1={y(referencia.valor)} y2={y(referencia.valor)} stroke={p.AMBER} strokeWidth={1} />
                            <text x={w} y={y(referencia.valor) - 5} textAnchor="end" fontSize={11} fill={p.MUTED}>{referencia.rotulo}</text>
                        </g>
                    )}
                    {series.map(s => (
                        <path key={s.nome} d={caminho(s.valores)} fill="none" stroke={s.cor} strokeWidth={2}
                            strokeLinejoin="round" strokeLinecap="round" />
                    ))}
                    {foco != null && (
                        <g>
                            <line x1={x(foco)} x2={x(foco)} y1={0} y2={h} stroke={p.MUTED} strokeWidth={1} />
                            {series.map(s => s.valores[foco] != null && (
                                <circle key={s.nome} cx={x(foco)} cy={y(s.valores[foco] as number)} r={4} fill={s.cor} stroke={p.SURFACE} strokeWidth={2} />
                            ))}
                        </g>
                    )}
                    {vazio && (
                        <text x={w / 2} y={h / 2} textAnchor="middle" fontSize={13} fill={p.MUTED}>Ainda sem medidas neste período</text>
                    )}
                    <rect x={0} y={0} width={Math.max(0, w)} height={Math.max(0, h)} fill="transparent"
                        onPointerMove={mover} onPointerLeave={() => setFoco(null)} />
                </g>
            </svg>
            {foco != null && (
                <div className="pointer-events-none absolute z-10 rounded-lg px-3 py-2 text-xs shadow-lg"
                    style={{
                        background: p.TOOLTIP_BG, color: '#fff',
                        left: Math.min(largura - 190, Math.max(0, m.left + x(foco) + 12)), top: m.top,
                    }}>
                    <p className="opacity-80 mb-1">{rotuloX(foco)}</p>
                    {series.map(s => (
                        <p key={s.nome} className="flex items-center gap-2">
                            <span className="inline-block w-3 h-0.5 rounded" style={{ background: s.cor }} />
                            <strong className="tabular-nums">{s.valores[foco] == null ? '—' : formatar(s.valores[foco] as number)}</strong>
                            <span className="opacity-80">{s.nome}</span>
                        </p>
                    ))}
                    {extraNoTooltip?.(foco) && <p className="opacity-80 mt-1">{extraNoTooltip(foco)}</p>}
                </div>
            )}
        </div>
    );
}

function Legenda({ series, p }: { series: { nome: string; cor: string }[]; p: Palette }) {
    return (
        <div className="flex flex-wrap gap-x-4 gap-y-1 mb-2">
            {series.map(s => (
                <span key={s.nome} className="flex items-center gap-1.5 text-xs" style={{ color: p.MUTED }}>
                    <span className="inline-block w-4 h-0.5 rounded" style={{ background: s.cor }} />{s.nome}
                </span>
            ))}
        </div>
    );
}

function VerEmTabela({ cabecalho, linhas, p }: { cabecalho: string[]; linhas: (string | number)[][]; p: Palette }) {
    return (
        <details className="mt-2">
            <summary className="text-xs cursor-pointer select-none" style={{ color: p.ACCENT }}>Ver em tabela</summary>
            <div className="mt-2 max-h-64 overflow-auto rolagem-x">
                <table className="min-w-full text-xs">
                    <thead>
                        <tr>{cabecalho.map(c => <th key={c} className="text-left font-medium px-2 py-1" style={{ color: p.MUTED }}>{c}</th>)}</tr>
                    </thead>
                    <tbody>
                        {linhas.map((l, i) => (
                            <tr key={i} style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                {l.map((c, j) => <td key={j} className="px-2 py-1 tabular-nums" style={{ color: p.TEXT }}>{c}</td>)}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </details>
    );
}

// ─── Página ───────────────────────────────────────────────────────────────────

export default function Desempenho({ dados: iniciais }: { dados: Dados }) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const [dados, setDados] = useState<Dados>(iniciais);
    const [periodo, setPeriodo] = useState<Periodo>(iniciais.periodo);
    const [carregando, setCarregando] = useState(false);

    const buscar = useCallback(async (qual: Periodo) => {
        setCarregando(true);
        try {
            const { data } = await window.axios.get(route('configuracoes.desempenho.dados'), { params: { periodo: qual } });
            setDados(data);
        } catch { /* fica o que está na tela */ } finally {
            setCarregando(false);
        }
    }, []);

    // Troca de período e atualização a cada minuto (o gráfico segura o desenho anterior)
    useEffect(() => {
        if (periodo !== dados.periodo) buscar(periodo);
        const id = window.setInterval(() => buscar(periodo), 60_000);
        return () => window.clearInterval(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [periodo]);

    const l = dados.limites;
    const srv = dados.agora.servidor;
    const nivelPct = (pct: number | null, atencao: number, lento: number): Nivel =>
        pct == null ? 'bom' : pct >= lento ? 'lento' : pct >= atencao ? 'atencao' : 'bom';
    const pctMem = srv?.memoria ? (100 * srv.memoria.usada) / srv.memoria.total : null;
    const pctSwap = srv?.swap && srv.swap.total > 0 ? (100 * srv.swap.usada) / srv.swap.total : null;
    const pctDisco = srv?.disco ? (100 * srv.disco.usado) / srv.disco.total : null;
    const cargaPct = srv?.carga != null && srv.cpus ? (100 * srv.carga) / srv.cpus : null;
    const cor = corDoNivel(dados.situacao.nivel, p);
    const rotuloX = (i: number) => hora(dados.serie[i]?.t ?? dados.medidoEm, dados.periodo);
    const maiorTabela = Math.max(1, ...dados.tabelas.map(t => t.mb));

    const seriesTempo: SerieDoGrafico[] = [
        { nome: '5% mais lentos', cor: p.ACCENT, valores: dados.serie.map(s => s.p95_ms) },
        { nome: 'Típico', cor: p.MUTED, valores: dados.serie.map(s => s.tipico_ms) },
    ];

    return (
        <Secoes atual="desempenho">
            <Head title="Configurações — Desempenho" />

            <div className="space-y-4">
                {/* Título e período (o filtro vale para tudo abaixo) */}
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-semibold" style={{ color: p.TEXT }}>Desempenho</h1>
                        <p className="text-sm mt-0.5" style={{ color: p.MUTED }}>
                            Medido às {new Date(dados.medidoEm).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}. Atualiza sozinho a cada minuto.
                        </p>
                    </div>
                    <div className="flex rounded-lg p-0.5" role="radiogroup" aria-label="Período"
                        style={{ background: p.INPUT_BG, border: `1px solid ${p.INPUT_BORDER}` }}>
                        {PERIODOS.map(op => {
                            const ativo = op.id === periodo;
                            return (
                                <button key={op.id} type="button" role="radio" aria-checked={ativo} onClick={() => setPeriodo(op.id)}
                                    className="px-3 py-1.5 text-sm rounded-md transition-colors"
                                    style={{ background: ativo ? p.SURFACE : 'transparent', color: ativo ? p.TEXT : p.MUTED, fontWeight: ativo ? 600 : 400,
                                        boxShadow: ativo ? '0 1px 2px rgba(0,0,0,.12)' : 'none' }}>
                                    {op.rotulo}
                                </button>
                            );
                        })}
                    </div>
                </div>

                <div className="space-y-4 transition-opacity" style={{ opacity: carregando ? 0.6 : 1 }}>
                    {/* O semáforo */}
                    <section className="rounded-xl p-4 flex gap-3 items-start" role="status"
                        style={{ background: cor + '14', border: `1px solid ${cor}55` }}>
                        <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full" style={{ background: cor, color: '#fff' }}>
                            <Icone path={NIVEL[dados.situacao.nivel].icone} className="w-5 h-5" />
                        </span>
                        <div className="min-w-0">
                            <p className="text-base font-semibold" style={{ color: p.TEXT }}>{NIVEL[dados.situacao.nivel].titulo}</p>
                            {dados.situacao.motivos.length === 0 ? (
                                <p className="text-sm mt-0.5" style={{ color: p.MUTED }}>Nenhum problema na última hora: telas respondendo rápido e servidor folgado.</p>
                            ) : (
                                <ul className="mt-1 space-y-0.5">
                                    {dados.situacao.motivos.map(mo => (
                                        <li key={mo.chave} className="text-sm" style={{ color: p.TEXT }}>
                                            <span className="font-medium">{mo.nivel === 'lento' ? 'Lento' : 'Atenção'}:</span> {mo.texto}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {dados.situacao.nivel === 'lento' && (
                                <p className="text-xs mt-2" style={{ color: p.MUTED }}>O Hipermon avisa os administradores no chat quando fica vermelho.</p>
                            )}
                        </div>
                    </section>

                    {/* A última hora em quatro números */}
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                        <Numero p={p} rotulo="Tempo típico" valor={tempo(dados.agora.tipico_ms)} dica="metade dos acessos da última hora foi mais rápida que isto" />
                        <Numero p={p} rotulo="Os 5% mais lentos" valor={tempo(dados.agora.p95_ms)} dica={`atenção a partir de ${tempo(l.p95_atencao_ms)}; lento a partir de ${tempo(l.p95_lento_ms)}`} />
                        <Numero p={p} rotulo="Acessos na última hora" valor={numero(dados.agora.acessos)} dica="telas abertas e ações feitas" />
                        <Numero p={p} rotulo="Erros do servidor" valor={numero(dados.agora.erros)} dica="na última hora (páginas que falharam)" />
                    </div>

                    {/* Tempo de resposta ao longo do período */}
                    <Cartao p={p} titulo="Tempo de resposta" subtitulo="Quanto as telas levaram para responder. A linha azul são os 5% acessos mais lentos; a cinza, o tempo típico.">
                        <Legenda p={p} series={seriesTempo} />
                        <GraficoDeLinha p={p} pontos={dados.serie.map(s => s.t)} series={seriesTempo} formatar={tempo} rotuloX={rotuloX}
                            referencia={{ valor: l.p95_atencao_ms, rotulo: `atenção (${tempo(l.p95_atencao_ms)})` }}
                            extraNoTooltip={i => `${numero(dados.serie[i]?.acessos)} acessos${dados.serie[i]?.erros ? `, ${dados.serie[i].erros} com erro` : ''}`} />
                        <VerEmTabela p={p} cabecalho={['Quando', 'Acessos', 'Erros', 'Típico', '5% mais lentos']}
                            linhas={dados.serie.filter(s => s.acessos > 0).map((s, i) => [hora(s.t, dados.periodo), numero(s.acessos), numero(s.erros), tempo(s.tipico_ms), tempo(s.p95_ms)])} />
                    </Cartao>

                    {/* O servidor */}
                    <Cartao p={p} titulo="Servidor" subtitulo={srv ? `Medido a cada 5 minutos (última: ${new Date(srv.medido_em).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}).` : 'Ainda sem medida: o agendador mede a cada 5 minutos.'}>
                        {srv && (
                            <div className="grid sm:grid-cols-2 gap-x-6 gap-y-4">
                                <Medidor p={p} rotulo="Memória" pct={pctMem} nivel={nivelPct(pctMem, l.memoria_atencao_pct, l.memoria_lento_pct)}
                                    valor={srv.memoria ? `${numero(srv.memoria.usada)} de ${numero(srv.memoria.total)} MB` : '—'} />
                                <Medidor p={p} rotulo="Disco" pct={pctDisco} nivel={nivelPct(pctDisco, l.disco_atencao_pct, l.disco_lento_pct)}
                                    valor={srv.disco ? `${srv.disco.usado.toLocaleString('pt-BR')} de ${srv.disco.total.toLocaleString('pt-BR')} GB` : '—'} />
                                <Medidor p={p} rotulo="Memória de reserva (swap)" pct={pctSwap} nivel={nivelPct(pctSwap, 50, 80)}
                                    valor={srv.swap ? `${numero(srv.swap.usada)} de ${numero(srv.swap.total)} MB` : 'não há'} />
                                <Medidor p={p} rotulo="Processador (carga)" pct={cargaPct} nivel={nivelPct(cargaPct, 100, 200)}
                                    valor={srv.carga != null ? `${srv.carga.toLocaleString('pt-BR')}${srv.cpus ? ` para ${srv.cpus} núcleo${srv.cpus > 1 ? 's' : ''}` : ''}` : '—'} />
                                <p className="text-sm" style={{ color: p.TEXT }}>
                                    Banco de dados: <strong className="tabular-nums">{srv.banco_mb != null ? `${srv.banco_mb.toLocaleString('pt-BR')} MB` : '—'}</strong>
                                </p>
                                <p className="text-sm" style={{ color: p.TEXT }}>
                                    Fila de tarefas: <strong className="tabular-nums">{numero(srv.fila.pendentes)}</strong> esperando
                                    {(srv.fila.pendentes ?? 0) > 0 && <> (a mais antiga há {numero(srv.fila.mais_antiga_min)} min)</>}
                                    {(srv.fila.falhas ?? 0) > 0 && <>, <strong>{numero(srv.fila.falhas)}</strong> com falha</>}
                                </p>
                            </div>
                        )}
                        {dados.servidor.some(s => s.memoria_pct != null) && (
                            <div className="mt-4">
                                <p className="text-xs mb-1" style={{ color: p.MUTED }}>Memória usada no período (%)</p>
                                <GraficoDeLinha p={p} altura={150} pontos={dados.servidor.map(s => s.t)} rotuloX={i => hora(dados.servidor[i]?.t ?? dados.medidoEm, dados.periodo)}
                                    series={[{ nome: 'Memória usada', cor: p.ACCENT, valores: dados.servidor.map(s => s.memoria_pct) }]}
                                    formatar={v => `${Math.round(v)}%`} referencia={{ valor: l.memoria_atencao_pct, rotulo: `atenção (${l.memoria_atencao_pct}%)` }} />
                            </div>
                        )}
                    </Cartao>

                    {/* As telas mais lentas */}
                    <Cartao p={p} titulo="Telas mais lentas" subtitulo="No período escolhido, da mais lenta para a mais rápida (pelos 5% acessos mais lentos). É por aqui que começa a otimização.">
                        {dados.telas.length === 0 ? (
                            <p className="text-sm" style={{ color: p.MUTED }}>Ainda sem acessos medidos neste período.</p>
                        ) : (
                            <div className="rolagem-x">
                                <table className="min-w-full text-sm">
                                    <thead>
                                        <tr style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                                            {['Tela', 'Acessos', 'Típico', '5% mais lentos', 'Mais lento', 'Consultas ao banco por acesso'].map((c, i) => (
                                                <th key={c} className={`px-2 py-2 text-xs font-semibold ${i ? 'text-right' : 'text-left'}`} style={{ color: p.MUTED }}>{c}</th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {dados.telas.map(t => {
                                            const nivel: Nivel = (t.p95_ms ?? 0) >= l.p95_lento_ms ? 'lento' : (t.p95_ms ?? 0) >= l.p95_atencao_ms ? 'atencao' : 'bom';
                                            return (
                                                <tr key={`${t.metodo} ${t.rota}`} style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                                                    <td className="px-2 py-2">
                                                        <span className="block" style={{ color: p.TEXT }}>{t.area}</span>
                                                        <span className="block text-xs font-mono" style={{ color: p.MUTED }}>{t.metodo} {t.rota}</span>
                                                    </td>
                                                    <td className="px-2 py-2 text-right tabular-nums" style={{ color: p.TEXT }}>{numero(t.acessos)}</td>
                                                    <td className="px-2 py-2 text-right tabular-nums" style={{ color: p.TEXT }}>{tempo(t.tipico_ms)}</td>
                                                    <td className="px-2 py-2 text-right tabular-nums whitespace-nowrap" style={{ color: p.TEXT }}>
                                                        {nivel !== 'bom' && (
                                                            <span className="inline-flex items-center mr-1 align-[-2px]" style={{ color: corDoNivel(nivel, p) }} title={NIVEL[nivel].titulo}>
                                                                <Icone path={NIVEL[nivel].icone} className="w-3.5 h-3.5" />
                                                            </span>
                                                        )}
                                                        <strong>{tempo(t.p95_ms)}</strong>
                                                    </td>
                                                    <td className="px-2 py-2 text-right tabular-nums" style={{ color: p.TEXT }}>{tempo(t.max_ms)}</td>
                                                    <td className="px-2 py-2 text-right tabular-nums" style={{ color: p.TEXT }}>
                                                        {t.consultas_por_acesso.toLocaleString('pt-BR')}
                                                        <span className="block text-xs" style={{ color: p.MUTED }}>{tempo(t.banco_ms_por_acesso)} no banco</span>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Cartao>

                    {/* Consultas lentas ao banco */}
                    <Cartao p={p} titulo="Consultas lentas ao banco" subtitulo={`Consultas que levaram ${tempo(300)} ou mais. Só o formato da consulta é guardado, nunca os dados.`}>
                        {dados.consultas.length === 0 ? (
                            <p className="text-sm" style={{ color: p.MUTED }}>Nenhuma consulta lenta no período.</p>
                        ) : (
                            <ul className="space-y-3">
                                {dados.consultas.map((c, i) => (
                                    <li key={i} className="text-sm">
                                        <p style={{ color: p.TEXT }}>
                                            <strong className="tabular-nums">{tempo(c.media_ms)}</strong> em média (máx. {tempo(c.max_ms)}), {numero(c.vezes)} vez{c.vezes > 1 ? 'es' : ''}
                                            <span style={{ color: p.MUTED }}> · {c.area} · última às {new Date(c.ultima).toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}</span>
                                        </p>
                                        <code className="mt-1 block text-xs rounded-md px-2 py-1.5 break-all" style={{ background: p.INPUT_BG, color: p.MUTED, border: `1px solid ${p.BORDER}` }}>
                                            {c.sql.length > 400 ? `${c.sql.slice(0, 400)}…` : c.sql}
                                        </code>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Cartao>

                    {/* Maiores tabelas */}
                    {dados.tabelas.length > 0 && (
                        <Cartao p={p} titulo="Maiores tabelas do banco" subtitulo="Tabela que cresce sem parar deixa as telas mais lentas com o tempo.">
                            <ul className="space-y-2">
                                {dados.tabelas.map(t => (
                                    <li key={t.nome} className="grid grid-cols-[minmax(0,10rem)_1fr_auto] items-center gap-3 text-sm"
                                        title={`${t.nome}: ${t.mb.toLocaleString('pt-BR')} MB, cerca de ${numero(t.linhas)} linhas`}>
                                        <span className="truncate font-mono text-xs" style={{ color: p.TEXT }}>{t.nome}</span>
                                        <span className="h-3 rounded-r" style={{ width: `${Math.max(2, (100 * t.mb) / maiorTabela)}%`, background: p.ACCENT, borderRadius: '0 4px 4px 0' }} />
                                        <span className="tabular-nums text-xs" style={{ color: p.TEXT }}>{t.mb.toLocaleString('pt-BR')} MB</span>
                                    </li>
                                ))}
                            </ul>
                        </Cartao>
                    )}

                    {/* Como ler */}
                    <Cartao p={p} titulo="Como ler e o que fazer">
                        <ul className="text-sm space-y-1.5 list-disc pl-5" style={{ color: p.TEXT }}>
                            <li><strong>Típico</strong> é o tempo que a maioria dos acessos leva. <strong>Os 5% mais lentos</strong> mostram o pior que alguém sentiu: é o primeiro número a subir quando o sistema começa a pesar.</li>
                            <li>Tela com <strong>muitas consultas ao banco por acesso</strong> (dezenas) costuma ter uma consulta repetida por linha da lista: dá para juntar numa só.</li>
                            <li><strong>Consulta lenta</strong> que se repete geralmente precisa de um índice no banco, ou de buscar menos linhas.</li>
                            <li><strong>Memória</strong> perto do limite deixa tudo lento (o servidor tem 1 GB). Se ficar alta por dias, é hora de olhar o que está rodando ou aumentar a máquina.</li>
                            <li>Os limites do semáforo ficam em <code className="text-xs">config/desempenho.php</code>.</li>
                        </ul>
                    </Cartao>
                </div>
            </div>
        </Secoes>
    );
}
