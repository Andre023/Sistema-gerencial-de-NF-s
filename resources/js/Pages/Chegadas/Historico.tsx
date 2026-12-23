import { FormEvent, ReactNode, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { format, parseISO, subDays } from 'date-fns';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useTheme } from '@/Contexts/ThemeContext';
import { Card, DARK, LIGHT, lojaNome, Palette } from '@/Components/estatisticas/Graficos';

/**
 * Caminhões › Histórico (pedido de 23/12/2026), só o administrador: cada ação
 * feita na aba Caminhões, com quem fez e quando, da mais nova para a mais
 * antiga. Só mostra: ninguém mexe no histórico.
 *
 * Linha "de antes": montada depois, com o que já estava gravado antes de o
 * histórico existir (desfazer o início e reabrir de antes não deixaram marca).
 */

interface LinhaDoHistorico {
    id: number; em: string; acao: string; rotulo: string; dia: string;
    fornecedor: string | null; lojas: number[]; notas: string[];
    detalhe: string | null; autor: string | null; reconstituido: boolean;
}

interface Filtros { de: string; ate: string; acao: string | null; pessoa: number | null; loja: number | null; busca: string }

interface Props {
    filtros: Filtros;
    hoje: string;
    acoes: { acao: string; rotulo: string }[];
    lojas: number[];
    pessoas: { id: number; nome: string }[];
    linhas: LinhaDoHistorico[];
    paginacao: { pagina: number; paginas: number; total: number; anterior: string | null; proxima: string | null };
}

/** A cor de cada ação: verde termina, laranja começa, vermelho desfaz ou recusa, azul o resto. */
function corDaAcao(acao: string, p: Palette, laranja: string): string {
    if (acao === 'recebido') return p.GREEN;
    if (acao === 'iniciado') return laranja;
    if (['inicio_desfeito', 'excluido', 'recusado', 'comentario_apagado'].includes(acao)) return p.RED;
    if (['comecou_do_zero', 'mostrou_tudo'].includes(acao)) return p.PURPLE;
    return p.ACCENT;
}

const lojasTexto = (lojas: number[]) => lojas.map(l => `L${String(l).padStart(2, '0')}`).join(' · ');

export default function Historico({ filtros, hoje, acoes, lojas, pessoas, linhas, paginacao }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const laranja = isDark ? '#e3954a' : '#c2410c';
    const [busca, setBusca] = useState(filtros.busca);

    const irPara = (mudar: Partial<Filtros>) => {
        const f = { ...filtros, ...mudar };
        router.get(route('chegadas.historico'), {
            de: f.de, ate: f.ate,
            acao: f.acao ?? undefined, pessoa: f.pessoa ?? undefined, loja: f.loja ?? undefined,
            busca: f.busca || undefined,
        }, { preserveScroll: true, preserveState: true });
    };
    const buscar = (e: FormEvent) => { e.preventDefault(); irPara({ busca: busca.trim() }); };
    const atalho = (dias: number) => irPara({ de: format(subDays(parseISO(hoje), dias - 1), 'yyyy-MM-dd'), ate: hoje });

    const estilo = { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, colorScheme: isDark ? 'dark' : 'light' } as const;
    const temFiltro = filtros.acao || filtros.pessoa || filtros.loja || filtros.busca;

    return (
        <AuthenticatedLayout header={null}>
            <Head title="Caminhões · Histórico" />

            <div className="mx-auto w-full flex-1 space-y-5 px-4 py-8 sm:px-6 lg:px-8" style={{ background: p.BG }}>
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-xs font-medium" style={{ color: p.MUTED }}>
                            <Link href={route('chegadas.index')} className="hover:underline">Caminhões</Link> › Histórico · só o administrador vê
                        </p>
                        <h1 className="text-xl font-bold tracking-tight" style={{ color: p.TEXT }}>Histórico dos Caminhões</h1>
                        <p className="mt-0.5 text-sm" style={{ color: p.MUTED }}>Cada ação feita na aba Caminhões: quem fez, o quê e quando</p>
                    </div>
                    <Link href={route('estatisticas.caminhoes')} className="text-sm font-medium underline-offset-2 hover:underline" style={{ color: p.ACCENT }}>
                        Ver as estatísticas
                    </Link>
                </div>

                {/* ── Filtros ───────────────────────────────────────────────── */}
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex items-center gap-1.5 rounded-lg px-2.5 py-1.5" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                        <label className="text-xs" style={{ color: p.MUTED }} htmlFor="hist-de">De</label>
                        <input id="hist-de" type="date" value={filtros.de} max={hoje} onChange={e => e.target.value && irPara({ de: e.target.value })}
                            className="border-none bg-transparent p-0 text-sm focus:ring-0" style={{ color: p.TEXT, colorScheme: isDark ? 'dark' : 'light' }} />
                        <label className="text-xs" style={{ color: p.MUTED }} htmlFor="hist-ate">até</label>
                        <input id="hist-ate" type="date" value={filtros.ate} max={hoje} onChange={e => e.target.value && irPara({ ate: e.target.value })}
                            className="border-none bg-transparent p-0 text-sm focus:ring-0" style={{ color: p.TEXT, colorScheme: isDark ? 'dark' : 'light' }} />
                    </div>
                    <div className="flex items-center gap-1 rounded-lg p-1" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }} role="group" aria-label="Atalhos de período">
                        {[[1, 'Hoje'], [7, '7 dias'], [30, '30 dias']].map(([d, r]) => (
                            <button key={d} type="button" onClick={() => atalho(d as number)} className="rounded-md px-2.5 py-1 text-sm font-medium" style={{ color: p.MUTED }}>{r}</button>
                        ))}
                    </div>
                    <select value={filtros.acao ?? ''} onChange={e => irPara({ acao: e.target.value || null })} aria-label="Ação" className="rounded-lg px-3 py-1.5 text-sm outline-none" style={estilo}>
                        <option value="">Todas as ações</option>
                        {acoes.map(a => <option key={a.acao} value={a.acao}>{a.rotulo}</option>)}
                    </select>
                    <select value={filtros.pessoa ?? ''} onChange={e => irPara({ pessoa: e.target.value ? Number(e.target.value) : null })} aria-label="Pessoa" className="rounded-lg px-3 py-1.5 text-sm outline-none" style={estilo}>
                        <option value="">Todas as pessoas</option>
                        {pessoas.map(x => <option key={x.id} value={x.id}>{x.nome}</option>)}
                    </select>
                    <select value={filtros.loja ?? ''} onChange={e => irPara({ loja: e.target.value ? Number(e.target.value) : null })} aria-label="Loja" className="rounded-lg px-3 py-1.5 text-sm outline-none" style={estilo}>
                        <option value="">Todas as lojas</option>
                        {lojas.map(l => <option key={l} value={l}>{lojaNome(l)}</option>)}
                    </select>
                    <form onSubmit={buscar} className="flex w-full min-w-0 items-center gap-2 sm:w-auto">
                        <input type="search" value={busca} onChange={e => setBusca(e.target.value)} placeholder="Fornecedor, pessoa, motivo…"
                            aria-label="Buscar" className="w-full min-w-0 rounded-lg px-3 py-1.5 text-sm outline-none sm:w-64" style={estilo} />
                        <button type="submit" className="shrink-0 rounded-lg px-3 py-1.5 text-sm font-medium text-white" style={{ background: p.ACCENT }}>Buscar</button>
                    </form>
                    {temFiltro && (
                        <button type="button" onClick={() => { setBusca(''); irPara({ acao: null, pessoa: null, loja: null, busca: '' }); }}
                            className="text-sm underline-offset-2 hover:underline" style={{ color: p.MUTED }}>
                            Limpar filtros
                        </button>
                    )}
                </div>

                <Card p={p} title={`${paginacao.total} ${paginacao.total === 1 ? 'ação' : 'ações'} de ${dia(filtros.de)} a ${dia(filtros.ate)}`}>
                    {linhas.length === 0 ? (
                        <p className="py-8 text-center text-sm" style={{ color: p.MUTED }}>Nenhuma ação neste período{temFiltro ? ' com estes filtros' : ''}.</p>
                    ) : (
                        <>
                        {/* No celular, um cartão por ação (a tabela não cabe em 390px). */}
                        <ul className="-mx-4 divide-y md:hidden" style={{ borderColor: p.BORDER }}>
                            {linhas.map(x => {
                                const cor = corDaAcao(x.acao, p, laranja);
                                return (
                                    <li key={x.id} className="space-y-1 px-4 py-3" style={{ borderColor: p.BORDER }}>
                                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <span className="rounded-full px-2 py-0.5 text-xs font-semibold" style={{ background: cor + '22', color: cor }}>{x.rotulo}</span>
                                            <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>
                                                {format(parseISO(x.em), 'dd/MM HH:mm')}{x.reconstituido ? ' · de antes' : ''}
                                            </span>
                                        </div>
                                        <p className="text-sm" style={{ color: p.TEXT }}>
                                            <span className="font-medium">{x.autor ?? '—'}</span>
                                            {x.fornecedor && <> · {x.fornecedor}</>}
                                        </p>
                                        {(x.lojas.length > 0 || x.notas.length > 0) && (
                                            <p className="text-xs" style={{ color: p.MUTED }}>
                                                {[lojasTexto(x.lojas), x.notas.length ? `NF ${x.notas.join(', ')}` : null].filter(Boolean).join(' · ')}
                                                {' · '}
                                                <Link href={route('chegadas.index', { data: x.dia })} style={{ color: p.ACCENT }}>chegou em {dia(x.dia)}</Link>
                                            </p>
                                        )}
                                        {x.detalhe && <p className="break-words text-sm" style={{ color: p.TEXT }}>{x.detalhe}</p>}
                                    </li>
                                );
                            })}
                        </ul>
                        <div className="-mx-4 hidden overflow-x-auto sm:-mx-5 md:block">
                            <table className="w-full min-w-[52rem] text-sm">
                                <thead>
                                    <tr>
                                        {['Quando', 'Quem', 'O que', 'Caminhão', 'Detalhe'].map(c => (
                                            <th key={c} scope="col" className="px-4 pb-2 text-left text-xs font-medium sm:px-5" style={{ color: p.MUTED }}>{c}</th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody style={{ color: p.TEXT }}>
                                    {linhas.map(x => {
                                        const cor = corDaAcao(x.acao, p, laranja);
                                        return (
                                            <tr key={x.id} style={{ borderTop: `1px solid ${p.BORDER}` }} className="align-top">
                                                <Td>
                                                    <span className="whitespace-nowrap tabular-nums">{format(parseISO(x.em), 'dd/MM HH:mm')}</span>
                                                    {x.reconstituido && (
                                                        <span className="mt-0.5 block text-[11px]" style={{ color: p.MUTED }} title="Montada depois, com o que já estava gravado antes de o histórico existir">de antes</span>
                                                    )}
                                                </Td>
                                                <Td>{x.autor ? <span className="font-medium">{x.autor}</span> : <span style={{ color: p.MUTED }}>—</span>}</Td>
                                                <Td>
                                                    <span className="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold" style={{ background: cor + '22', color: cor }}>{x.rotulo}</span>
                                                </Td>
                                                <Td>
                                                    {x.fornecedor || x.lojas.length ? (
                                                        <>
                                                            <span className="font-medium">{x.fornecedor ?? '—'}</span>
                                                            <span className="block text-xs" style={{ color: p.MUTED }}>
                                                                {[lojasTexto(x.lojas), x.notas.length ? `NF ${x.notas.join(', ')}` : null].filter(Boolean).join(' · ')}
                                                                {' · '}
                                                                <Link href={route('chegadas.index', { data: x.dia })} className="underline-offset-2 hover:underline" style={{ color: p.ACCENT }}
                                                                    title="Abrir este dia na aba Caminhões">
                                                                    chegou em {dia(x.dia)}
                                                                </Link>
                                                            </span>
                                                        </>
                                                    ) : <span style={{ color: p.MUTED }}>{['comecou_do_zero', 'mostrou_tudo'].includes(x.acao) ? 'A aba toda' : 'Caminhão não encontrado'}</span>}
                                                </Td>
                                                <Td><span className="break-words" style={{ color: x.detalhe ? p.TEXT : p.MUTED }}>{x.detalhe ?? '—'}</span></Td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                        </>
                    )}

                    {paginacao.paginas > 1 && (
                        <div className="mt-4 flex items-center justify-between gap-3 text-sm" style={{ color: p.MUTED }}>
                            <span>Página {paginacao.pagina} de {paginacao.paginas}</span>
                            <div className="flex gap-2">
                                <Pagina p={p} href={paginacao.anterior}>‹ Mais novas</Pagina>
                                <Pagina p={p} href={paginacao.proxima}>Mais antigas ›</Pagina>
                            </div>
                        </div>
                    )}
                </Card>

                <p className="text-xs" style={{ color: p.MUTED }}>
                    Cada linha guarda o caminhão como ele estava na hora: se depois ele mudar ou for desfeito, a linha continua igual. “De antes”: montada com o que já
                    estava gravado antes de o histórico existir; nessa parte, “Desfez o início” e “Reabriu” não aparecem, porque não deixaram marca.
                </p>
            </div>
        </AuthenticatedLayout>
    );
}

const dia = (iso: string) => iso.split('-').reverse().slice(0, 2).join('/');

function Td({ children }: { children: ReactNode }) {
    return <td className="px-4 py-2.5 sm:px-5">{children}</td>;
}

function Pagina({ p, href, children }: { p: Palette; href: string | null; children: ReactNode }) {
    if (!href) return <span className="rounded-lg px-3 py-1.5 opacity-40" style={{ border: `1px solid ${p.BORDER}` }}>{children}</span>;
    return (
        <Link href={href} preserveScroll className="rounded-lg px-3 py-1.5 font-medium" style={{ border: `1px solid ${p.BORDER}`, color: p.TEXT }}>
            {children}
        </Link>
    );
}
