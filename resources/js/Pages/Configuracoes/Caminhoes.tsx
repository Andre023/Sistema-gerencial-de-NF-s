import { ReactNode, useEffect, useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, PAPEL_LABEL, Palette } from '@/lib/tema';

type Nivel = 'nenhum' | 'ver' | 'mexer';

/** Uma conta na lista "Quem usa a aba Caminhões" (os admins ficam de fora: veem e mexem sempre). */
interface Pessoa { id: number; nome: string; email: string; papel: string; nivel: Nivel; podeMexer: boolean }

const NIVEIS: { valor: Nivel; rotulo: string }[] = [
    { valor: 'nenhum', rotulo: 'Não vê' },
    { valor: 'ver', rotulo: 'Só vê' },
    { valor: 'mexer', rotulo: 'Pode mexer' },
];

/** Uma tag das notas (selo) e se ela entra na aba Caminhões. */
interface Tag { chave: string; selo: string; descricao: string; entra: boolean }

/** Um fornecedor tirado dos Caminhões (as filiais dele saem junto). */
interface FornecedorFora { id: number; nome: string; filiais: string[] }

/** Um resultado da busca de fornecedores (a mesma de Configurações › Fornecedores). */
interface Achado { id: number; nome: string; notas: number | null; filial_de: string | null }

/** Quantos resultados da busca a tela mostra: quem procura escreve mais do nome. */
const MOSTRAR = 8;

/** A cor de cada selo, a mesma da tela de Notas (CEASA roxo; marcas do fornecedor nas cores delas). */
const COR_DA_TAG: Record<string, keyof Pick<Palette, 'PURPLE' | 'ORANGE' | 'TEAL' | 'PINK'>> = {
    ceasa: 'PURPLE', ceasa1: 'PURPLE', ceasa2: 'PURPLE', consignado: 'ORANGE', feira: 'TEAL', uso_consumo: 'PINK',
};

/** Busca sem acento e sem diferença de maiúscula. */
const normalizar = (t: string) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

interface Opcoes {
    notasNoInicio: boolean;
    esconderNumeros: boolean;
    /** "Começar do zero": a tela só mostra o que chegou a partir daqui. */
    comecaEm: string | null;
}

/** Interruptor de verdade (o mesmo da Campanha): o estado se lê de longe, sem depender da cor. */
function Interruptor({ ligado, onMudar, p, desabilitado, rotulo }: {
    ligado: boolean; onMudar: (v: boolean) => void; p: Palette; desabilitado?: boolean; rotulo: string;
}) {
    return (
        <button type="button" role="switch" aria-checked={ligado} aria-label={rotulo} disabled={desabilitado}
            onClick={() => onMudar(!ligado)}
            className="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition disabled:opacity-50"
            style={{ background: ligado ? p.GREEN : p.INPUT_BORDER }}>
            <span className="inline-block h-4 w-4 rounded-full bg-white transition-transform"
                style={{ transform: `translateX(${ligado ? 24 : 4}px)` }} />
        </button>
    );
}

/**
 * Configurações › Caminhões — só o admin.
 *
 * Quem usa a aba, pessoa por pessoa (17/12/2026): não vê, só vê (e baixa a
 * planilha) ou pode mexer (lançar caminhão, iniciar e terminar o recebimento,
 * comentar). E as opções da tela de Caminhões (Chegadas do dia): mostrar as notas no
 * "Iniciar recebimento", não mostrar o número das notas e "começar do zero".
 * Cada mudança vale na hora para todas as telas abertas.
 */
export default function Caminhoes({ opcoes, pessoas, admins, tags, fornecedoresFora }: {
    opcoes: Opcoes; pessoas: Pessoa[]; admins: string[]; tags: Tag[]; fornecedoresFora: FornecedorFora[];
}) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const [salvando, setSalvando] = useState(false);
    const [confirmandoZero, setConfirmandoZero] = useState(false);

    // ── Quem usa a aba ────────────────────────────────────────────────────────
    const [busca, setBusca] = useState('');
    const [soLiberadas, setSoLiberadas] = useState(false);
    const [mudando, setMudando] = useState<number | null>(null);

    const liberadas = pessoas.filter(x => x.nivel !== 'nenhum').length;
    const mexem = pessoas.filter(x => x.nivel === 'mexer').length;
    const lista = useMemo(() => {
        const termo = normalizar(busca.trim());
        return pessoas.filter(x => (!soLiberadas || x.nivel !== 'nenhum') && (!termo || normalizar(`${x.nome} ${x.email}`).includes(termo)));
    }, [pessoas, busca, soLiberadas]);

    const liberar = (pessoa: Pessoa, nivel: Nivel) => {
        if (nivel === pessoa.nivel || mudando !== null) return;
        setMudando(pessoa.id);
        router.post(route('configuracoes.caminhoes.acesso'), { user_id: pessoa.id, nivel }, {
            preserveScroll: true, preserveState: true, onFinish: () => setMudando(null),
        });
    };

    // ── Tags que entram na aba ────────────────────────────────────────────────
    const [mudandoTag, setMudandoTag] = useState<string | null>(null);
    const mudarTag = (tag: Tag, entra: boolean) => {
        setMudandoTag(tag.chave);
        router.post(route('configuracoes.caminhoes.tags'), { tag: tag.chave, entra }, {
            preserveScroll: true, preserveState: true, onFinish: () => setMudandoTag(null),
        });
    };
    const tagsFora = tags.filter(t => !t.entra);

    // ── Fornecedores fora da aba ──────────────────────────────────────────────
    const [buscaForn, setBuscaForn] = useState('');
    const [achados, setAchados] = useState<Achado[] | null>(null);
    const [buscandoForn, setBuscandoForn] = useState(false);
    const [mudandoForn, setMudandoForn] = useState<number | null>(null);

    useEffect(() => {
        const q = buscaForn.trim();
        if (q.length < 2) { setAchados(null); return; }
        let valendo = true;
        const espera = setTimeout(async () => {
            setBuscandoForn(true);
            try {
                const { data } = await window.axios.get(route('configuracoes.fornecedores.buscar'), { params: { q, tipo: 'notas' } });
                if (valendo) setAchados(data.fornecedores);
            } catch {
                if (valendo) setAchados([]);
            } finally {
                if (valendo) setBuscandoForn(false);
            }
        }, 300);
        return () => { valendo = false; clearTimeout(espera); };
    }, [buscaForn]);

    const idsFora = useMemo(() => new Set(fornecedoresFora.map(f => f.id)), [fornecedoresFora]);
    const nomesFora = useMemo(() => new Set(fornecedoresFora.map(f => f.nome)), [fornecedoresFora]);

    const mudarFornecedor = (id: number, fora: boolean) => {
        setMudandoForn(id);
        router.post(route('configuracoes.caminhoes.fornecedores'), { fornecedor_id: id, fora }, {
            preserveScroll: true, preserveState: true, onFinish: () => setMudandoForn(null),
        });
    };

    const corDoNivel = (n: Nivel) => (n === 'mexer' ? p.GREEN : n === 'ver' ? p.ACCENT : p.MUTED);

    const mudar = (campo: 'notasNoInicio' | 'esconderNumeros', valor: boolean) => {
        setSalvando(true);
        router.patch(route('configuracoes.caminhoes.update'),
            { notasNoInicio: opcoes.notasNoInicio, esconderNumeros: opcoes.esconderNumeros, [campo]: valor },
            { preserveScroll: true, onFinish: () => setSalvando(false) });
    };

    const comeco = (acao: 'agora' | 'tudo') => {
        setSalvando(true);
        router.post(route('configuracoes.caminhoes.comeco'), { acao }, {
            preserveScroll: true,
            onFinish: () => { setSalvando(false); setConfirmandoZero(false); },
        });
    };

    const linha = (titulo: string, explicacao: ReactNode, ligado: boolean, campo: 'notasNoInicio' | 'esconderNumeros') => (
        <div className="flex items-start gap-4 py-3" style={{ borderTop: `1px solid ${p.BORDER}` }}>
            <div className="flex-1 min-w-0">
                <div className="text-sm font-medium" style={{ color: p.TEXT }}>{titulo}</div>
                <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{explicacao}</div>
            </div>
            <Interruptor ligado={ligado} onMudar={v => mudar(campo, v)} p={p} desabilitado={salvando} rotulo={titulo} />
        </div>
    );

    const quando = opcoes.comecaEm ? format(parseISO(opcoes.comecaEm), "dd/MM/yyyy 'às' HH:mm") : null;

    return (
        <Secoes atual="caminhoes">
            <Head title="Configurações — Caminhões" />

            <div className="space-y-5">
                <Cartao titulo="Quem usa a aba Caminhões"
                    descricao="Libere pessoa por pessoa. Só vê: vê a aba e baixa a planilha. Pode mexer: também lança caminhão, inicia e termina o recebimento e comenta. Vale na próxima tela que a pessoa abrir."
                    p={p}>
                    <p className="text-xs mb-3" style={{ color: p.MUTED }}>
                        {admins.length > 0 && <>Administradores veem e mexem sempre ({admins.map(a => a.split(' ')[0]).join(', ')}). </>}
                        Liberadas agora: <strong style={{ color: p.TEXT }}>{liberadas}</strong> {liberadas === 1 ? 'pessoa' : 'pessoas'}, {mexem} {mexem === 1 ? 'pode' : 'podem'} mexer.
                    </p>
                    <div className="flex flex-wrap items-center gap-2 mb-2">
                        <input type="search" value={busca} onChange={e => setBusca(e.target.value)} placeholder="Buscar pessoa…"
                            aria-label="Buscar pessoa"
                            className="flex-1 min-w-[12rem] rounded-lg text-sm px-3 py-2 outline-none"
                            style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                        <label className="flex items-center gap-2 text-sm cursor-pointer select-none" style={{ color: p.MUTED }}>
                            <input type="checkbox" checked={soLiberadas} onChange={e => setSoLiberadas(e.target.checked)} style={{ accentColor: p.ACCENT }} />
                            Só as liberadas
                        </label>
                    </div>
                    <ul aria-label="Pessoas">
                        {lista.length === 0 && (
                            <li className="text-sm text-center py-6" style={{ color: p.MUTED }}>
                                {soLiberadas && !busca ? 'Ninguém liberado ainda.' : 'Ninguém com esse nome.'}
                            </li>
                        )}
                        {lista.map(pessoa => (
                            <li key={pessoa.id} className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4 py-2.5"
                                style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                <div className="flex-1 min-w-0">
                                    <div className="text-sm font-medium truncate" style={{ color: p.TEXT }}>{pessoa.nome}</div>
                                    <div className="text-xs truncate" style={{ color: p.MUTED }}>
                                        {PAPEL_LABEL[pessoa.papel] ?? pessoa.papel} · {pessoa.email}
                                    </div>
                                </div>
                                <div role="group" aria-label={`Aba Caminhões para ${pessoa.nome}`}
                                    className="inline-flex shrink-0 rounded-lg overflow-hidden self-start sm:self-auto"
                                    style={{ border: `1px solid ${p.BORDER}`, opacity: mudando === pessoa.id ? 0.6 : 1 }}>
                                    {NIVEIS.map((n, i) => {
                                        const on = pessoa.nivel === n.valor;
                                        const bloqueado = n.valor === 'mexer' && !pessoa.podeMexer;
                                        return (
                                            <button key={n.valor} type="button" aria-pressed={on}
                                                disabled={bloqueado || mudando !== null}
                                                title={bloqueado ? 'Visitante só olha: no máximo "Só vê".' : undefined}
                                                onClick={() => liberar(pessoa, n.valor)}
                                                className="px-3 py-1.5 text-[13px] font-medium whitespace-nowrap transition disabled:cursor-not-allowed"
                                                style={{
                                                    background: on ? corDoNivel(n.valor) : 'transparent',
                                                    color: on ? '#fff' : bloqueado ? p.MUTED : p.TEXT,
                                                    borderLeft: i ? `1px solid ${p.BORDER}` : undefined,
                                                    opacity: bloqueado ? 0.45 : 1,
                                                }}>
                                                {n.rotulo}
                                            </button>
                                        );
                                    })}
                                </div>
                            </li>
                        ))}
                    </ul>
                </Cartao>

                <Cartao titulo="Tags que entram nos Caminhões"
                    descricao="As tags são os selos das notas na tela de Notas. Nota com uma tag desligada não vira caminhão. O que já começou a ser recebido continua na tela. Vale na hora para todas as telas abertas."
                    p={p}>
                    <p className="text-xs mb-1" style={{ color: tagsFora.length ? p.AMBER : p.MUTED }}>
                        {tagsFora.length
                            ? `Fora dos Caminhões: ${tagsFora.map(t => t.selo).join(', ')}`
                            : 'Todas as tags entram nos Caminhões.'}
                    </p>
                    <ul aria-label="Tags das notas">
                        {tags.map(tag => {
                            const cor = p[COR_DA_TAG[tag.chave] ?? 'PURPLE'];
                            return (
                                <li key={tag.chave} className="flex items-center gap-4 py-3" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <span className="inline-flex w-24 shrink-0 justify-center rounded px-1.5 py-0.5 text-[11px] font-bold tracking-wide"
                                        style={{ background: cor + '22', color: cor, border: `1px solid ${cor}44` }}>
                                        {tag.selo}
                                    </span>
                                    <span className="min-w-0 flex-1 text-sm" style={{ color: p.TEXT }}>
                                        {tag.descricao}
                                        <span className="block text-xs" style={{ color: tag.entra ? p.MUTED : p.AMBER }}>
                                            {tag.entra ? 'Entra nos Caminhões' : 'Não entra nos Caminhões'}
                                        </span>
                                    </span>
                                    <Interruptor ligado={tag.entra} onMudar={v => mudarTag(tag, v)} p={p}
                                        desabilitado={mudandoTag !== null} rotulo={`Notas com ${tag.selo} entram nos Caminhões`} />
                                </li>
                            );
                        })}
                    </ul>
                </Cartao>

                <Cartao titulo="Fornecedores fora dos Caminhões"
                    descricao="Notas destes fornecedores, e das filiais deles, não viram caminhão. O que já começou a ser recebido continua na tela, e o caminhão lançado à mão continua possível. Vale na hora para todas as telas abertas."
                    p={p}>
                    <p className="text-xs mb-3" style={{ color: fornecedoresFora.length ? p.AMBER : p.MUTED }}>
                        {fornecedoresFora.length
                            ? `${fornecedoresFora.length} ${fornecedoresFora.length === 1 ? 'fornecedor fora' : 'fornecedores fora'} dos Caminhões.`
                            : 'Todos os fornecedores entram nos Caminhões.'}
                    </p>

                    {fornecedoresFora.length > 0 && (
                        <ul aria-label="Fornecedores fora dos Caminhões" className="mb-4">
                            {fornecedoresFora.map(f => (
                                <li key={f.id} className="flex items-center gap-4 py-2.5" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                    <div className="flex-1 min-w-0">
                                        <div className="text-sm font-medium truncate" style={{ color: p.TEXT }}>{f.nome}</div>
                                        <div className="text-xs truncate" style={{ color: p.MUTED }}
                                            title={f.filiais.length ? f.filiais.join(', ') : undefined}>
                                            {f.filiais.length
                                                ? `Com ${f.filiais.length === 1 ? 'a filial' : `as ${f.filiais.length} filiais`}: ${f.filiais.join(', ')}`
                                                : 'Não entra nos Caminhões'}
                                        </div>
                                    </div>
                                    <button type="button" onClick={() => mudarFornecedor(f.id, false)} disabled={mudandoForn !== null}
                                        className="shrink-0 whitespace-nowrap text-[13px] font-medium px-3 py-1.5 rounded-lg transition disabled:opacity-50"
                                        style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                        Voltar a entrar
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <input type="search" value={buscaForn} onChange={e => setBuscaForn(e.target.value)}
                        placeholder="Buscar fornecedor para tirar dos Caminhões…" aria-label="Buscar fornecedor para tirar dos Caminhões"
                        className="w-full rounded-lg text-sm px-3 py-2 outline-none"
                        style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />

                    {buscaForn.trim().length >= 2 && (
                        <ul aria-label="Fornecedores encontrados" aria-busy={buscandoForn} className="mt-1"
                            style={{ opacity: buscandoForn ? 0.6 : 1 }}>
                            {achados !== null && achados.length === 0 && !buscandoForn && (
                                <li className="text-sm text-center py-5" style={{ color: p.MUTED }}>Nenhum fornecedor com esse nome.</li>
                            )}
                            {(achados ?? []).slice(0, MOSTRAR).map(a => {
                                const fora = idsFora.has(a.id);
                                const pelaMatriz = !fora && a.filial_de !== null && nomesFora.has(a.filial_de);
                                return (
                                    <li key={a.id} className="flex items-center gap-4 py-2" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <div className="flex-1 min-w-0">
                                            <div className="text-sm truncate" style={{ color: p.TEXT }}>{a.nome}</div>
                                            <div className="text-xs truncate" style={{ color: p.MUTED }}>
                                                {a.filial_de ? `Filial de ${a.filial_de} · ` : ''}
                                                {a.notas === 1 ? '1 nota' : `${a.notas ?? 0} notas`}
                                            </div>
                                        </div>
                                        {fora || pelaMatriz ? (
                                            <span className="shrink-0 whitespace-nowrap text-xs font-medium" style={{ color: p.AMBER }}>
                                                {fora ? 'Já está fora' : 'Fora pela matriz'}
                                            </span>
                                        ) : (
                                            <button type="button" onClick={() => mudarFornecedor(a.id, true)} disabled={mudandoForn !== null}
                                                className="shrink-0 whitespace-nowrap text-[13px] font-medium px-3 py-1.5 rounded-lg transition disabled:opacity-50"
                                                style={{ background: p.ACCENT, color: '#fff' }}>
                                                Tirar dos Caminhões
                                            </button>
                                        )}
                                    </li>
                                );
                            })}
                            {(achados?.length ?? 0) > MOSTRAR && (
                                <li className="text-xs pt-2" style={{ color: p.MUTED, borderTop: `1px solid ${p.BORDER}` }}>
                                    Mostrando {MOSTRAR} de {achados!.length >= 60 ? 'mais de 60' : achados!.length}. Escreva mais do nome para achar o que procura.
                                </li>
                            )}
                        </ul>
                    )}
                </Cartao>

                <Cartao titulo="Números das notas"
                    descricao="Como as notas aparecem na tela de Caminhões. Vale na hora para todas as telas abertas."
                    p={p}>
                    {linha(
                        'Mostrar as notas do caminhão no "Iniciar recebimento"',
                        <>Quem está na doca vê as notas da linha com caixinhas: confirma as que vieram, tira as que não vieram (voltam a ser outra linha) e junta notas de outra linha azul, quando o mesmo caminhão traz mais de um fornecedor. Desligado, o caminhão é a linha que o sistema montou.</>,
                        opcoes.notasNoInicio, 'notasNoInicio',
                    )}
                    {linha(
                        'Não mostrar o número das notas do fornecedor',
                        <>Vem ligado: a tela e a planilha mostram só o caminhão, as lojas e a situação, sem o número da NF (o número nem sai do servidor).</>,
                        opcoes.esconderNumeros, 'esconderNumeros',
                    )}
                </Cartao>

                <Cartao titulo="Começar do zero"
                    descricao="Limpa a tela de Caminhões: ela passa a mostrar só o que chegar a partir de agora. Nada é apagado das notas: dá para voltar a mostrar tudo."
                    p={p}>
                    <p className="text-sm mb-3" style={{ color: p.TEXT }}>
                        {quando
                            ? <>A tela mostra o que chegou a partir de <strong>{quando}</strong>.</>
                            : 'A tela mostra tudo o que chegou.'}
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        {confirmandoZero ? (
                            <>
                                <span className="text-sm" style={{ color: p.TEXT }}>Os caminhões que estão na tela agora vão sumir. Continuar?</span>
                                <button type="button" onClick={() => comeco('agora')} disabled={salvando}
                                    className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-50"
                                    style={{ background: p.ACCENT, color: '#fff' }}>Sim, começar do zero</button>
                                <button type="button" onClick={() => setConfirmandoZero(false)} className="text-sm px-3 py-2" style={{ color: p.MUTED }}>Não</button>
                            </>
                        ) : (
                            <button type="button" onClick={() => setConfirmandoZero(true)} disabled={salvando}
                                className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-50"
                                style={{ background: p.ACCENT, color: '#fff' }}>Começar do zero agora</button>
                        )}
                        {quando && !confirmandoZero && (
                            <button type="button" onClick={() => comeco('tudo')} disabled={salvando}
                                className="text-sm px-3.5 py-2 rounded-lg disabled:opacity-50"
                                style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Mostrar tudo de novo</button>
                        )}
                    </div>
                </Cartao>
            </div>
        </Secoes>
    );
}
