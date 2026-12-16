import { Fragment, ReactNode, memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Palette } from '@/lib/tema';
import { Folha, Linha, lerNumero, mostrar } from '@/lib/cotacao';

// ─── Passo 5 da cotação: Considerações finais ──────────────────────────────────
//
// O resumo e os fornecedores comprados saem das folhas que a tela já tem ao
// vivo — o que o comprador escreve no passo 4 aparece aqui na hora. Do servidor
// vem só o que depende do banco: os itens designados para Padaria / Sushi /
// Restaurante / Açougue… (as opções vêm de Configurações › Destinos da
// cotação), o vínculo de cada nome com o cadastro e a situação das notas.

interface Opcao { id: string; nome: string }
/** Uma opção do passo 5. `id` é o slug gravado no item; a desativada não vira botão. */
export interface OpcaoDestino extends Opcao { icone: string; ativo: boolean }
interface Cadastro { id: number; nome: string }
interface Resolucao { fornecedor: Cadastro | null; sugestao: Cadastro | null; ignorado?: boolean }

interface Destino { id: number; destino: string; loja: string; chave: string }
interface Situacao {
    loja: string; fornecedor: string; cadastro: Cadastro | null;
    estado: 'recebido' | 'nota_chegou' | 'aguardando' | 'atrasado'; recebido_em: string | null; notas: string[];
}
export interface EstadoConsideracoes {
    destinos: Destino[]; situacoes: Situacao[]; chegada: string; chegadaPadrao: boolean;
}
interface Varios { texto: string; opcoes: { k: string; desc: string; gtin: string; produto: string; lojas: string[] }[] }

interface Props {
    p: Palette;
    cotacaoId: number;
    compras: Folha[];
    lojas: Opcao[];
    setores: Opcao[];
    destinosInternos: OpcaoDestino[];
    inicial: EstadoConsideracoes;
}

/** O mesmo que PlanilhaDaCotacao::norm: sem acento, minúsculo, espaços simples. */
export const norm = (t: unknown) => String(t ?? '').normalize('NFD').replace(/\p{Mn}+/gu, '').toLowerCase().replace(/\s+/g, ' ').trim();

const comprada = (l: Linha) => String(l.v.fornecedor ?? '').trim() !== '';

/**
 * A identidade da linha — espelho de AvisosDeSetor::chaveDaLinha. A linha
 * digitada à mão na planilha de compra não tem `k`; vale o id dela.
 */
const chaveDaLinha = (l: Linha): string | null => {
    if (l.k) return l.k;
    if (String(l.v.desc ?? '').trim() === '' && String(l.v.gtin ?? '').trim() === '') return null;
    return `l:${l.id}`;
};
const num = (v: unknown) => typeof v === 'number' ? v : typeof v === 'string' ? lerNumero(v) : null;

/** O preço que se pagou: o digitado em "Preço for", ou o da cotação do fornecedor escolhido. */
function precoPago(l: Linha): number | null {
    const digitado = num(l.v.preco_forn);
    if (digitado !== null) return digitado;
    const f = norm(l.v.fornecedor);
    if (f && f === norm(l.v.forn1)) return num(l.v.preco1);
    if (f && f === norm(l.v.forn2)) return num(l.v.preco2);
    return l.of?.find(o => norm(o.f) === f)?.p ?? null;
}

const pelaMenor = (l: Linha) => {
    const pago = precoPago(l), menor = num(l.v.preco1);
    return norm(l.v.fornecedor) === norm(l.v.forn1) || (pago !== null && menor !== null && pago <= menor);
};
const acimaDoCusto = (l: Linha) => {
    const pago = precoPago(l), custo = num(l.v.custo);
    return pago !== null && custo !== null && pago > custo;
};

const ESTADO: Record<Situacao['estado'], { rotulo: string; icone: string }> = {
    aguardando:  { rotulo: 'aguardando nota', icone: '⏳' },
    nota_chegou: { rotulo: 'nota chegou',     icone: '📄' },
    recebido:    { rotulo: 'recebido',        icone: '✅' },
    atrasado:    { rotulo: 'atrasado',        icone: '🔴' },
};

/** "Padaria, Sushi, Restaurante e Açougue". */
export const listaDeNomes = (nomes: string[]) =>
    nomes.length > 1 ? `${nomes.slice(0, -1).join(', ')} e ${nomes[nomes.length - 1]}` : (nomes[0] ?? '');

const dataCurta = (iso: string) => {
    const [a, m, d] = iso.slice(0, 10).split('-').map(Number);
    return new Date(a, m - 1, d).toLocaleDateString('pt-BR', { weekday: 'short', day: '2-digit', month: '2-digit' });
};

const mensagem = (e: any, padrao: string): string =>
    e?.response?.data?.message && e.response.status !== 500 ? e.response.data.message : padrao;

// memo: a página da cotação redesenha a cada célula digitada e a cada seta de
// um colega; este passo só precisa redesenhar quando a planilha de compra muda.
export default memo(ConsideracoesFinais);

function ConsideracoesFinais({ p, cotacaoId, compras, lojas, setores, destinosInternos, inicial }: Props) {
    const [estado, setEstado] = useState<EstadoConsideracoes>(inicial);
    const [cadastros, setCadastros] = useState<Record<string, Resolucao>>({});
    const [erro, setErro] = useState('');

    const recarregar = useCallback(async () => {
        try {
            const { data } = await window.axios.get(route('cotacao.consideracoes', cotacaoId));
            setEstado(data);
        } catch { /* fica o que já está na tela */ }
    }, [cotacaoId]);

    // Outro comprador designou um item, ou a situação das notas mudou: busca
    // de novo. Ao voltar para a aba também — a nota pode ter chegado.
    useEffect(() => {
        const canal = window.Echo.join(`cotacao.${cotacaoId}`);
        const ouvir = () => recarregar();
        canal.listen('.AvisosDeSetorAlterados', ouvir);
        window.addEventListener('focus', ouvir);
        return () => {
            canal.stopListening('.AvisosDeSetorAlterados', ouvir);
            window.removeEventListener('focus', ouvir);
        };
    }, [cotacaoId, recarregar]);

    // ── As linhas da planilha de compra, por loja ──
    const porLoja = useMemo(() => {
        const mapa: Record<string, { linha: Linha; setor: string }[]> = {};
        for (const f of compras) {
            const loja = f.meta.loja ?? '';
            for (const l of f.linhas) if (chaveDaLinha(l)) (mapa[loja] ??= []).push({ linha: l, setor: f.meta.setor ?? '' });
        }
        return mapa;
    }, [compras]);

    const linhaDe = useCallback((loja: string, k: string) => porLoja[loja]?.find(x => chaveDaLinha(x.linha) === k)?.linha, [porLoja]);

    // ── Os nomes da coluna Fornecedor e o cadastro de cada um ──
    const nomes = useMemo(() => {
        const vistos = new Map<string, string>();
        for (const itens of Object.values(porLoja))
            for (const { linha } of itens) if (comprada(linha)) {
                const nome = String(linha.v.fornecedor).trim();
                if (!vistos.has(norm(nome))) vistos.set(norm(nome), nome);
            }
        return [...vistos.values()];
    }, [porLoja]);

    const chaveDosNomes = nomes.map(norm).sort().join('|');
    useEffect(() => {
        const faltam = nomes.filter(n => !(norm(n) in cadastros));
        if (!faltam.length) return;
        const t = setTimeout(async () => {
            try {
                const { data } = await window.axios.post(route('cotacao.fornecedores.resolver'), { nomes: faltam });
                setCadastros(c => ({ ...c, ...data.cadastros }));
            } catch { /* tenta de novo quando os nomes mudarem */ }
        }, 600);
        return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [chaveDosNomes]);

    const vincular = async (nome: string, fornecedorId: number) => {
        setErro('');
        try {
            const { data } = await window.axios.post(route('cotacao.fornecedores.vincular'), { nome, fornecedor_id: fornecedorId, cotacao: cotacaoId });
            setCadastros(c => ({ ...c, ...data.cadastros }));
            recarregar();
        } catch (e) { setErro(mensagem(e, 'Não consegui gravar o vínculo.')); }
    };

    const desvincular = async (nome: string) => {
        try {
            const { data } = await window.axios.delete(route('cotacao.fornecedores.desvincular'), { data: { nome, cotacao: cotacaoId } });
            setCadastros(c => ({ ...c, ...data.cadastros }));
            recarregar();
        } catch (e) { setErro(mensagem(e, 'Não consegui desfazer o vínculo.')); }
    };

    // ".", "Chega hoje": não é fornecedor. Sai da lista e não vira aviso.
    const ignorar = async (nome: string, sim: boolean) => {
        setErro('');
        try {
            const { data } = await window.axios.post(route('cotacao.fornecedores.ignorar'), { nome, ignorar: sim, cotacao: cotacaoId });
            setCadastros(c => ({ ...c, ...data.cadastros }));
            recarregar();
        } catch (e) { setErro(mensagem(e, 'Não consegui marcar o nome.')); }
    };

    const ehIgnorado = (nome: string) => !!cadastros[norm(nome)]?.ignorado;

    const situacao = (loja: string, fornecedor: string) =>
        estado.situacoes.find(s => s.loja === loja && norm(s.fornecedor) === norm(fornecedor));

    const semVinculo = nomes.filter(n => cadastros[norm(n)] && !cadastros[norm(n)].fornecedor && !cadastros[norm(n)].ignorado);

    const mudarChegada = async (chegada: string) => {
        try {
            const { data } = await window.axios.patch(route('cotacao.chegada', cotacaoId), { chegada: chegada || null });
            setEstado(data);
        } catch (e) { setErro(mensagem(e, 'Não consegui mudar a data.')); }
    };

    if (!compras.length) {
        return <p className="text-sm" style={{ color: p.MUTED }}>Gere a planilha de compra no passo 4 primeiro.</p>;
    }

    return (
        <div className="space-y-5">
            {erro && <p className="text-sm" style={{ color: p.RED }}>{erro}</p>}

            <label className="flex flex-wrap items-center gap-2 text-sm" style={{ color: p.MUTED }}>
                Chegada prevista da mercadoria:
                <input type="date" value={estado.chegada} onChange={e => mudarChegada(e.target.value)}
                    className="text-sm rounded-md px-2 py-1" style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                <span className="text-xs">
                    {estado.chegadaPadrao ? '(dois dias depois da cotação: lista na segunda, compra na terça, entrega na quarta)' : (
                        <button className="underline" onClick={() => mudarChegada('')}>voltar para dois dias depois da cotação</button>
                    )}
                </span>
            </label>

            {/* ── Resumo ── */}
            <Bloco p={p} id="resumo" titulo="Resumo">
                <div className="grid gap-3 md:grid-cols-3">
                    {[...lojas.filter(l => porLoja[l.id]?.length).map(l => ({ id: l.id, nome: l.nome, itens: porLoja[l.id] })),
                      ...(Object.keys(porLoja).length > 1 ? [{ id: 'total', nome: 'Total das duas lojas', itens: Object.values(porLoja).flat() }] : [])]
                        .map(g => <Resumo key={g.id} p={p} nome={g.nome} itens={g.itens} setores={setores} />)}
                </div>
            </Bloco>

            {/* ── Fornecedores comprados ── */}
            <Bloco p={p} id="fornecedores" titulo="Fornecedores comprados"
                extra={semVinculo.length > 0 && (
                    <span className="text-xs px-2 py-0.5 rounded-md" style={{ color: p.AMBER, border: `1px solid ${p.AMBER}66` }}>
                        {semVinculo.length} sem vínculo com o cadastro: o aviso desses não some sozinho
                    </span>
                )}>
                <div className="grid gap-4 xl:grid-cols-2">
                    {lojas.filter(l => porLoja[l.id]?.some(x => comprada(x.linha))).map(l => (
                        <FornecedoresDaLoja key={l.id} p={p} loja={l} itens={porLoja[l.id]} setores={setores}
                            cadastros={cadastros} situacao={situacao} chegada={estado.chegada}
                            onVincular={vincular} onDesvincular={desvincular} onIgnorar={ignorar} />
                    ))}
                    {!nomes.length && <p className="text-sm" style={{ color: p.MUTED }}>Nenhum item com a coluna Fornecedor preenchida ainda.</p>}
                </div>
            </Bloco>

            {/* ── Padaria / Sushi / Restaurante / Açougue… ── */}
            <Bloco p={p} id="setores" titulo={(() => {
                const ativos = destinosInternos.filter(d => d.ativo).map(d => d.nome);
                return ativos.length && ativos.length <= 5 ? `Itens para ${listaDeNomes(ativos)}` : 'Itens para os setores';
            })()}>
                <p className="text-sm max-w-[85ch]" style={{ color: p.MUTED }}>
                    Cole a descrição, o GTIN ou o código interno, um por linha. Eu acho de qual fornecedor cada item foi pedido, e a tela de Notas
                    mostra o aviso para o pré-lote e o recebimento até a mercadoria chegar.
                </p>
                <Designar p={p} cotacaoId={cotacaoId} lojas={lojas} destinos={destinosInternos} onEstado={setEstado} onErro={setErro} />
                <Designados p={p} cotacaoId={cotacaoId} estado={estado} lojas={lojas} destinos={destinosInternos}
                    linhaDe={linhaDe} situacao={situacao} ehIgnorado={ehIgnorado} onEstado={setEstado} onErro={setErro} />
            </Bloco>
        </div>
    );
}

// ─── Peças ─────────────────────────────────────────────────────────────────────

const CHAVE_BLOCOS = 'cotacao.consideracoes.recolhidos';

/** Um bloco do passo 5. Recolher fica lembrado neste navegador, como os passos. */
function Bloco({ p, id, titulo, extra, children }: { p: Palette; id: string; titulo: string; extra?: ReactNode; children: ReactNode }) {
    const [recolhido, setRecolhido] = useState<boolean>(() => {
        try { return !!JSON.parse(localStorage.getItem(CHAVE_BLOCOS) ?? '{}')?.[id]; } catch { return false; }
    });

    const alternar = () => {
        const novo = !recolhido;
        setRecolhido(novo);
        try {
            const todos = JSON.parse(localStorage.getItem(CHAVE_BLOCOS) ?? '{}') ?? {};
            localStorage.setItem(CHAVE_BLOCOS, JSON.stringify({ ...todos, [id]: novo }));
        } catch { /* aba anônima: só não lembra */ }
    };

    return (
        <div className="space-y-2.5">
            <div className="flex flex-wrap items-center gap-2">
                <button type="button" onClick={alternar} aria-expanded={!recolhido}
                    className="flex items-center gap-1.5 text-sm font-semibold" style={{ color: p.TEXT }}>
                    <span className="inline-block w-3 text-xs" style={{ color: p.MUTED }}>{recolhido ? '▸' : '▾'}</span>
                    {titulo}
                </button>
                {extra}
                <button type="button" onClick={alternar} className="ml-auto text-xs px-2 py-0.5 rounded-md"
                    style={{ color: p.MUTED, border: `1px solid ${p.BORDER}` }}>
                    {recolhido ? '▾ Mostrar' : '▴ Recolher'}
                </button>
            </div>
            {!recolhido && children}
        </div>
    );
}

function Resumo({ p, nome, itens, setores }: { p: Palette; nome: string; itens: { linha: Linha; setor: string }[]; setores: Opcao[] }) {
    const [aberto, setAberto] = useState<'' | 'acima' | 'fora'>('');
    const linhas = itens.map(x => x.linha);
    const compradas = linhas.filter(comprada);
    const naoCompradas = linhas.filter(l => !comprada(l));
    const semCotacao = naoCompradas.filter(l => l.v.forn1 === 'sem cotação').length;
    const menor = compradas.filter(pelaMenor).length;
    const acima = compradas.filter(acimaDoCusto);
    const pct = linhas.length ? Math.round(compradas.length / linhas.length * 100) : 0;

    const linha = (rotulo: ReactNode, valor: ReactNode, cor?: string) => (
        <div className="flex justify-between gap-3 text-sm py-0.5">
            <span style={{ color: p.MUTED }}>{rotulo}</span>
            <b className="tabular-nums" style={{ color: cor ?? p.TEXT }}>{valor}</b>
        </div>
    );

    return (
        <div className="rounded-lg px-3 py-2.5" style={{ border: `1px solid ${p.BORDER}`, background: p.BG }}>
            <div className="text-sm font-semibold mb-1.5" style={{ color: p.TEXT }}>{nome}</div>
            {linha('Itens na lista', linhas.length)}
            {linha('Comprados', `${compradas.length} (${pct}%)`, p.GREEN)}
            <div className="h-1.5 rounded-full overflow-hidden my-1" style={{ background: p.BORDER }}>
                <div className="h-full" style={{ width: `${pct}%`, background: p.GREEN }} />
            </div>
            {linha(<button className="underline decoration-dotted" onClick={() => setAberto(aberto === 'fora' ? '' : 'fora')}>Não comprados</button>,
                `${naoCompradas.length}${semCotacao ? ` · ${semCotacao} sem cotação` : ''}`)}
            {linha('Pelo menor preço', `${menor} de ${compradas.length}`)}
            {linha(<button className="underline decoration-dotted" onClick={() => setAberto(aberto === 'acima' ? '' : 'acima')}>Acima do custo atual</button>,
                acima.length, acima.length ? p.RED : undefined)}

            <div className="mt-1.5 pt-1.5 space-y-0.5" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                {setores.map(s => {
                    const doSetor = itens.filter(x => x.setor === s.id);
                    if (!doSetor.length) return null;
                    return <Fragment key={s.id}>{linha(s.nome, `${doSetor.filter(x => comprada(x.linha)).length} de ${doSetor.length}`)}</Fragment>;
                })}
            </div>

            {aberto && (
                <ul className="mt-2 max-h-56 overflow-auto text-xs space-y-0.5 pr-1" style={{ color: p.TEXT }}>
                    {(aberto === 'acima' ? acima : naoCompradas).map(l => (
                        <li key={l.id} className="flex justify-between gap-2">
                            <span className="truncate">{String(l.v.desc ?? '')}</span>
                            {aberto === 'acima'
                                ? <span className="tabular-nums shrink-0" style={{ color: p.RED }}>R$ {mostrar(precoPago(l) ?? undefined, 'moeda')} · custo {mostrar(num(l.v.custo) ?? undefined, 'moeda')}</span>
                                : <span className="shrink-0" style={{ color: p.MUTED }}>{String(l.v.forn1 ?? '')}</span>}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function FornecedoresDaLoja({ p, loja, itens, setores, cadastros, situacao, chegada, onVincular, onDesvincular, onIgnorar }: {
    p: Palette; loja: Opcao; itens: { linha: Linha; setor: string }[]; setores: Opcao[];
    cadastros: Record<string, Resolucao>; situacao: (loja: string, f: string) => Situacao | undefined; chegada: string;
    onVincular: (nome: string, id: number) => void; onDesvincular: (nome: string) => void; onIgnorar: (nome: string, sim: boolean) => void;
}) {
    const [aberto, setAberto] = useState<string | null>(null);

    const grupos = useMemo(() => {
        const mapa = new Map<string, { nome: string; itens: Linha[]; setores: Set<string> }>();
        for (const { linha, setor } of itens) {
            if (!comprada(linha)) continue;
            const nome = String(linha.v.fornecedor).trim();
            const g = mapa.get(norm(nome)) ?? { nome, itens: [], setores: new Set() };
            g.itens.push(linha);
            g.setores.add(setor);
            mapa.set(norm(nome), g);
        }
        return [...mapa.values()].sort((a, b) => b.itens.length - a.itens.length || a.nome.localeCompare(b.nome));
    }, [itens]);

    const ignorados = grupos.filter(g => cadastros[norm(g.nome)]?.ignorado);
    // Quem ainda pede resposta ("é este cadastro?") sobe para o topo.
    const visiveis = grupos.filter(g => !cadastros[norm(g.nome)]?.ignorado)
        .sort((a, b) => Number(!!cadastros[norm(a.nome)]?.fornecedor) - Number(!!cadastros[norm(b.nome)]?.fornecedor));

    const total = visiveis.reduce((s, g) => s + g.itens.length, 0);
    const nomeSetor = (id: string) => setores.find(s => s.id === id)?.nome ?? id;

    return (
        <div className="rounded-lg overflow-hidden" style={{ border: `1px solid ${p.BORDER}` }}>
            <div className="px-3 py-2 text-sm font-semibold flex justify-between" style={{ background: p.BG, color: p.TEXT, borderBottom: `1px solid ${p.BORDER}` }}>
                {loja.nome}
                <span className="font-normal text-xs" style={{ color: p.MUTED }}>{visiveis.length} {visiveis.length === 1 ? "fornecedor" : "fornecedores"} · {total} {total === 1 ? "item" : "itens"}</span>
            </div>
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-xs text-left" style={{ color: p.MUTED }}>
                            <th className="px-3 py-1.5 font-medium">Fornecedor</th>
                            <th className="px-3 py-1.5 font-medium">Cadastro</th>
                            <th className="px-3 py-1.5 font-medium text-right">Itens</th>
                            <th className="px-3 py-1.5 font-medium">Setores</th>
                            <th className="px-3 py-1.5 font-medium">Entrega</th>
                        </tr>
                    </thead>
                    <tbody>
                        {visiveis.map(g => {
                            const s = situacao(loja.id, g.nome);
                            const k = norm(g.nome);
                            return (
                                <Fragment key={k}>
                                    <tr className="cursor-pointer align-top" style={{ borderTop: `1px solid ${p.BORDER}` }}
                                        onClick={() => setAberto(aberto === k ? null : k)}>
                                        <td className="px-3 py-1.5 font-medium whitespace-nowrap" style={{ color: p.TEXT }}>
                                            <span className="inline-block w-3" style={{ color: p.MUTED }}>{aberto === k ? '▾' : '▸'}</span> {g.nome}
                                        </td>
                                        <td className="px-3 py-1.5" onClick={e => e.stopPropagation()}>
                                            <Vinculo p={p} nome={g.nome} resolucao={cadastros[k]} onVincular={onVincular} onDesvincular={onDesvincular}
                                                onIgnorar={() => onIgnorar(g.nome, true)} />
                                        </td>
                                        <td className="px-3 py-1.5 text-right tabular-nums" style={{ color: p.TEXT }}>
                                            {g.itens.length} <span className="text-xs" style={{ color: p.MUTED }}>({total ? Math.round(g.itens.length / total * 100) : 0}%)</span>
                                        </td>
                                        <td className="px-3 py-1.5 text-xs whitespace-nowrap" style={{ color: p.MUTED }}>{[...g.setores].map(nomeSetor).join(', ')}</td>
                                        <td className="px-3 py-1.5 text-xs whitespace-nowrap" style={{ color: s?.estado === 'atrasado' ? p.RED : s?.estado === 'recebido' ? p.GREEN : p.MUTED }}>
                                            {s ? <>{ESTADO[s.estado].icone} {ESTADO[s.estado].rotulo}{s.estado === 'atrasado' && ` (previsto ${dataCurta(chegada)})`}</> : '…'}
                                        </td>
                                    </tr>
                                    {aberto === k && (
                                        <tr>
                                            <td colSpan={5} className="px-3 pb-2">
                                                <ul className="text-xs space-y-0.5 pl-4" style={{ color: p.TEXT }}>
                                                    {g.itens.map(l => (
                                                        <li key={l.id} className="flex justify-between gap-3">
                                                            <span className="truncate">{String(l.v.desc ?? '')}</span>
                                                            <span className="tabular-nums shrink-0" style={{ color: p.MUTED }}>
                                                                {l.v.quantidade !== undefined ? `qtd. ${mostrar(l.v.quantidade, 'numero')}` : 'sem quantidade'}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </td>
                                        </tr>
                                    )}
                                </Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            {ignorados.length > 0 && (
                <div className="px-3 py-2 text-xs flex flex-wrap items-center gap-1.5" style={{ color: p.MUTED, borderTop: `1px solid ${p.BORDER}` }}>
                    Não são fornecedor:
                    {ignorados.map(g => (
                        <span key={g.nome} className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded" style={{ border: `1px solid ${p.BORDER}` }}>
                            "{g.nome}" <span className="tabular-nums">({g.itens.length})</span>
                            <button className="underline" title="Voltar para a lista de fornecedores" onClick={() => onIgnorar(g.nome, false)}>desfazer</button>
                        </span>
                    ))}
                </div>
            )}
        </div>
    );
}

/** "Oesa é OESA COMERCIO E VAREJO?" — ou a busca no cadastro. */
function Vinculo({ p, nome, resolucao, onVincular, onDesvincular, onIgnorar }: {
    p: Palette; nome: string; resolucao?: Resolucao; onVincular: (nome: string, id: number) => void; onDesvincular: (nome: string) => void;
    onIgnorar: () => void;
}) {
    const [buscando, setBuscando] = useState(false);

    if (!resolucao) return <span className="text-xs" style={{ color: p.MUTED }}>…</span>;

    if (resolucao.fornecedor && !buscando) {
        // Já resolvido: só o sinal, sem o nome — a lista fica limpa. O nome do
        // cadastro aparece ao passar o mouse; clicar troca.
        return (
            <button className="text-xs px-1.5 rounded" style={{ color: p.GREEN }} onClick={() => setBuscando(true)}
                title={`Vinculado a ${resolucao.fornecedor.nome} — clique para trocar`} aria-label={`Vinculado a ${resolucao.fornecedor.nome}`}>
                ✓
            </button>
        );
    }

    if (buscando || !resolucao.sugestao) {
        return <BuscaFornecedor p={p} nome={nome} onIgnorar={onIgnorar}
            onEscolher={id => { setBuscando(false); onVincular(nome, id); }}
            onCancelar={buscando ? () => setBuscando(false) : undefined}
            onDesvincular={resolucao.fornecedor ? () => { setBuscando(false); onDesvincular(nome); } : undefined} />;
    }

    return (
        <span className="text-xs flex flex-wrap items-center gap-1.5 rounded-md px-2 py-1" style={{ color: p.TEXT, background: p.AMBER + '18', border: `1px solid ${p.AMBER}55` }}>
            <span><b>{nome}</b> é <b>{resolucao.sugestao.nome}</b>?</span>
            <button className="px-1.5 py-0.5 rounded font-medium" style={{ background: p.GREEN, color: '#fff' }}
                onClick={() => onVincular(nome, resolucao.sugestao!.id)}>Sim</button>
            <button className="px-1.5 py-0.5 rounded" style={{ border: `1px solid ${p.BORDER}` }} onClick={() => setBuscando(true)}>Não, escolher outro</button>
            <button className="px-1.5 py-0.5 rounded" style={{ color: p.MUTED }} onClick={onIgnorar} title='Anotação, como "." ou "Chega hoje" — some da lista e não vira aviso'>Não é fornecedor</button>
        </span>
    );
}

function BuscaFornecedor({ p, nome, onEscolher, onCancelar, onDesvincular, onIgnorar }: {
    p: Palette; nome: string; onEscolher: (id: number) => void; onCancelar?: () => void; onDesvincular?: () => void; onIgnorar: () => void;
}) {
    const [q, setQ] = useState('');
    const [achados, setAchados] = useState<{ id: number; nome: string; cnpj: string | null }[]>([]);

    useEffect(() => {
        if (q.trim().length < 2) { setAchados([]); return; }
        const t = setTimeout(async () => {
            try {
                const { data } = await window.axios.get(route('cotacao.fornecedores.buscar'), { params: { q: q.trim() } });
                setAchados(data.fornecedores);
            } catch { setAchados([]); }
        }, 300);
        return () => clearTimeout(t);
    }, [q]);

    return (
        <div className="relative text-xs">
            <div className="flex items-center gap-1.5">
                <input autoFocus={!!onCancelar} value={q} onChange={e => setQ(e.target.value)} placeholder={`Qual cadastro é "${nome}"?`}
                    onKeyDown={e => e.key === 'Escape' && onCancelar?.()}
                    className="text-xs rounded-md px-2 py-1 w-52 outline-none"
                    style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.AMBER}` }} />
                <button className="underline shrink-0" style={{ color: p.MUTED }} onClick={onIgnorar} title='Anotação, como "." ou "Chega hoje"'>não é fornecedor</button>
                {onDesvincular && <button className="underline" style={{ color: p.RED }} onClick={onDesvincular}>desfazer vínculo</button>}
                {onCancelar && <button className="underline" style={{ color: p.MUTED }} onClick={onCancelar}>cancelar</button>}
            </div>
            {achados.length > 0 && (
                <ul className="absolute z-20 mt-1 w-80 max-h-60 overflow-auto rounded-md shadow-lg"
                    style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {achados.map(f => (
                        <li key={f.id}>
                            <button className="w-full text-left px-2.5 py-1.5" style={{ color: p.TEXT }}
                                onMouseEnter={e => (e.currentTarget.style.background = p.HOVER_ROW)}
                                onMouseLeave={e => (e.currentTarget.style.background = 'transparent')}
                                onClick={() => onEscolher(f.id)}>
                                {f.nome}{f.cnpj && <span className="ml-1.5" style={{ color: p.MUTED }}>{f.cnpj}</span>}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function Designar({ p, cotacaoId, lojas, destinos: todos, onEstado, onErro }: {
    p: Palette; cotacaoId: number; lojas: Opcao[]; destinos: OpcaoDestino[];
    onEstado: (e: EstadoConsideracoes) => void; onErro: (m: string) => void;
}) {
    const destinos = todos.filter(d => d.ativo);
    const [destino, setDestino] = useState(destinos[0]?.id ?? '');
    const [loja, setLoja] = useState('ambas');
    const [texto, setTexto] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [retorno, setRetorno] = useState<{ adicionados: number; naoAchados: { texto: string; outrasLojas: string[] }[]; varios: Varios[] } | null>(null);
    const campo = useRef<HTMLTextAreaElement>(null);

    const enviar = async (dados: { texto?: string; chaves?: string[] }) => {
        setEnviando(true);
        onErro('');
        try {
            const { data } = await window.axios.post(route('cotacao.destinos.designar', cotacaoId), { destino, loja, ...dados });
            onEstado(data);
            if (dados.texto !== undefined) {
                setRetorno({ adicionados: data.adicionados, naoAchados: data.naoAchados, varios: data.varios });
                setTexto('');
            } else {
                // Escolheu uma das opções: tira a pergunta respondida.
                setRetorno(r => r && { ...r, adicionados: r.adicionados + data.adicionados, varios: r.varios.filter(v => !v.opcoes.some(o => dados.chaves?.includes(o.k))) });
            }
        } catch (e) {
            onErro(mensagem(e, 'Não consegui designar os itens.'));
        } finally {
            setEnviando(false);
        }
    };

    const botao = (ativo: boolean) => ({
        background: ativo ? p.ACCENT + '22' : 'transparent',
        border: `1px solid ${ativo ? p.ACCENT : p.BORDER}`,
        color: ativo ? p.ACCENT : p.TEXT,
    });

    const nomeDestino = destinos.find(d => d.id === destino)?.nome ?? '';

    if (!destinos.length) {
        return <p className="text-sm" style={{ color: p.AMBER }}>Nenhuma opção ativa. O administrador cadastra em Configurações › Destinos da cotação.</p>;
    }

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-1.5 text-sm">
                {destinos.map(d => (
                    <button key={d.id} onClick={() => setDestino(d.id)} className="px-3 py-1.5 rounded-lg font-medium" style={botao(destino === d.id)}>
                        {d.icone} {d.nome}
                    </button>
                ))}
                <span className="mx-1.5 text-xs" style={{ color: p.MUTED }}>em</span>
                {[{ id: 'ambas', nome: 'As duas lojas' }, ...lojas].map(l => (
                    <button key={l.id} onClick={() => setLoja(l.id)} className="px-2.5 py-1.5 rounded-lg" style={botao(loja === l.id)}>{l.nome}</button>
                ))}
            </div>
            <div className="flex flex-wrap items-start gap-2">
                <textarea ref={campo} value={texto} onChange={e => setTexto(e.target.value)} rows={4}
                    placeholder={'Um produto por linha: a descrição, o GTIN ou o código interno, como estão na planilha de compra'}
                    className="flex-1 min-w-[260px] text-sm font-mono rounded-lg px-3 py-2 outline-none"
                    style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                <button disabled={enviando || !texto.trim() || !nomeDestino} onClick={() => enviar({ texto })}
                    className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-40" style={{ background: p.ACCENT, color: '#fff' }}>
                    {enviando ? 'Procurando…' : `Adicionar para ${nomeDestino || '…'}`}
                </button>
            </div>

            {retorno && (
                <div className="text-sm space-y-1.5 rounded-lg px-3 py-2" style={{ border: `1px solid ${p.BORDER}` }}>
                    <div className="flex justify-between gap-2">
                        <span style={{ color: retorno.adicionados ? p.GREEN : p.MUTED }}>
                            {retorno.adicionados ? `${retorno.adicionados} ${retorno.adicionados === 1 ? 'item adicionado' : 'itens adicionados'}.` : 'Nenhum item adicionado.'}
                        </span>
                        <button className="text-xs underline" style={{ color: p.MUTED }} onClick={() => setRetorno(null)}>fechar</button>
                    </div>
                    {retorno.naoAchados.map((n, i) => (
                        <div key={i} style={{ color: p.RED }}>
                            <b>{n.texto}</b>:{' '}
                            {n.outrasLojas.length
                                ? `não está na planilha de compra da ${lojas.find(l => l.id === loja)?.nome} — só na ${n.outrasLojas.join(' e ')}.`
                                : 'não achei na planilha de compra (procuro pela descrição, pelo GTIN e pelo código interno).'}
                        </div>
                    ))}
                    {retorno.varios.map(v => (
                        <div key={v.texto} style={{ color: p.TEXT }}>
                            <span style={{ color: p.AMBER }}>"{v.texto}" bate com {v.opcoes.length} produtos. Qual é?</span>
                            <div className="flex flex-wrap gap-1.5 mt-1">
                                {v.opcoes.map(o => (
                                    <button key={o.k} onClick={() => enviar({ chaves: [o.k] })} disabled={enviando}
                                        className="text-xs px-2 py-1 rounded-md text-left" style={{ border: `1px solid ${p.BORDER}` }}>
                                        {o.desc} <span style={{ color: p.MUTED }}>{o.gtin}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

function Designados({ p, cotacaoId, estado, lojas, destinos, linhaDe, situacao, ehIgnorado, onEstado, onErro }: {
    p: Palette; cotacaoId: number; estado: EstadoConsideracoes; lojas: Opcao[]; destinos: OpcaoDestino[];
    linhaDe: (loja: string, k: string) => Linha | undefined; situacao: (loja: string, f: string) => Situacao | undefined;
    ehIgnorado: (nome: string) => boolean;
    onEstado: (e: EstadoConsideracoes) => void; onErro: (m: string) => void;
}) {
    const remover = async (id: number) => {
        try {
            const { data } = await window.axios.delete(route('cotacao.destinos.remover', [cotacaoId, id]));
            onEstado(data);
        } catch (e) { onErro(mensagem(e, 'Não consegui tirar o item.')); }
    };

    if (!estado.destinos.length) return null;

    // Todas as opções, até as desativadas: o item já designado para uma delas
    // continua aqui. Item com destino sem opção (não deveria haver) aparece
    // com o próprio nome gravado.
    const comItens = [
        ...destinos,
        ...[...new Set(estado.destinos.map(x => x.destino))]
            .filter(id => !destinos.some(d => d.id === id))
            .map((id): OpcaoDestino => ({ id, nome: id, icone: '📦', ativo: false })),
    ];

    return (
        <div className="grid gap-3 lg:grid-cols-3">
            {comItens.map(d => {
                const doDestino = estado.destinos.filter(x => x.destino === d.id);
                if (!doDestino.length) return null;

                return (
                    <div key={d.id} className="rounded-lg overflow-hidden" style={{ border: `1px solid ${p.BORDER}` }}>
                        <div className="px-3 py-2 text-sm font-semibold" style={{ background: p.BG, color: p.TEXT, borderBottom: `1px solid ${p.BORDER}` }}>
                            {d.icone} {d.nome} <span className="font-normal text-xs" style={{ color: p.MUTED }}>· {doDestino.length} {doDestino.length === 1 ? "item" : "itens"}{!d.ativo && ' · desativado'}</span>
                        </div>
                        <div className="px-3 py-2 space-y-3">
                            {lojas.map(l => {
                                const daLoja = doDestino.filter(x => x.loja === l.id);
                                if (!daLoja.length) return null;

                                // Por fornecedor; o item ainda sem fornecedor fica num grupo à parte.
                                const grupos = new Map<string, { nome: string; itens: { destino: Destino; linha?: Linha }[] }>();
                                for (const x of daLoja) {
                                    const linha = linhaDe(l.id, x.chave);
                                    const escrito = linha && comprada(linha) ? String(linha.v.fornecedor).trim() : '';
                                    const nome = escrito && !ehIgnorado(escrito) ? escrito : '';
                                    const g = grupos.get(norm(nome)) ?? { nome, itens: [] };
                                    g.itens.push({ destino: x, linha });
                                    grupos.set(norm(nome), g);
                                }

                                return (
                                    <div key={l.id}>
                                        <div className="text-xs font-semibold uppercase tracking-wide mb-1" style={{ color: p.MUTED }}>{l.nome}</div>
                                        <div className="space-y-2">
                                            {[...grupos.values()].sort((a, b) => (a.nome === '' ? 1 : 0) - (b.nome === '' ? 1 : 0) || a.nome.localeCompare(b.nome)).map(g => {
                                                const s = g.nome ? situacao(l.id, g.nome) : undefined;
                                                return (
                                                    <div key={g.nome}>
                                                        <div className="text-sm font-medium flex justify-between gap-2" style={{ color: g.nome ? p.TEXT : p.AMBER }}>
                                                            {g.nome || 'Ainda não comprado'}
                                                            {s && <span className="text-xs font-normal" style={{ color: s.estado === 'atrasado' ? p.RED : s.estado === 'recebido' ? p.GREEN : p.MUTED }}>
                                                                {ESTADO[s.estado].icone} {ESTADO[s.estado].rotulo}
                                                            </span>}
                                                        </div>
                                                        <ul className="text-xs space-y-0.5 mt-0.5">
                                                            {g.itens.map(({ destino, linha }) => (
                                                                <li key={destino.id} className="flex items-center gap-2" style={{ color: p.TEXT }}>
                                                                    <span className="flex-1 truncate">{linha ? String(linha.v.desc ?? '') : <i style={{ color: p.MUTED }}>saiu da planilha de compra</i>}</span>
                                                                    {linha?.v.quantidade !== undefined && <span className="tabular-nums" style={{ color: p.MUTED }}>{mostrar(linha.v.quantidade, 'numero')}</span>}
                                                                    <button onClick={() => remover(destino.id)} title="Tirar este item" className="px-1" style={{ color: p.MUTED }}>×</button>
                                                                </li>
                                                            ))}
                                                        </ul>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
