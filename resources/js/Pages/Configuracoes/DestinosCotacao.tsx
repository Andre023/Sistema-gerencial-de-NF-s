import { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';

interface Opcao {
    /** O id do registro (para editar, apagar e ordenar). */
    chave: number;
    /** O slug: o que fica gravado no item designado. Não muda. */
    id: string;
    nome: string;
    icone: string;
    ativo: boolean;
    /** Quantos itens de cotação já foram designados para ela. */
    usos: number;
}

interface Props { opcoes: Opcao[] }

interface Rascunho { nome: string; icone: string; ativo: boolean }

const VAZIO: Rascunho = { nome: '', icone: '', ativo: true };

/** Sugestões de ícone: um clique em vez de procurar o emoji. */
const SUGESTOES = ['🥖', '🍣', '🍽️', '🥩', '🐟', '🍗', '🥬', '🍎', '🧀', '🥛', '🍰', '☕', '🍕', '🍷', '🧴', '🧹', '📦'];

/**
 * Configurações › Destinos da cotação — só o admin.
 *
 * As opções do passo 5 da cotação (Padaria, Sushi, Restaurante, Açougue…).
 * Cada uma vira um botão no passo 5 e um aviso na tela de Notas até a
 * mercadoria chegar. A que já tem item designado não se apaga, só se desativa.
 */
export default function DestinosCotacao({ opcoes }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { errors } = usePage().props as { errors: Record<string, string> };

    const [editando, setEditando] = useState<number | 'nova' | null>(null);

    const mover = (i: number, d: -1 | 1) => {
        const ids = opcoes.map(o => o.chave);
        const j = i + d;
        if (j < 0 || j >= ids.length) return;
        [ids[i], ids[j]] = [ids[j], ids[i]];
        router.post(route('configuracoes.destinos-cotacao.ordenar'), { ids }, { preserveScroll: true });
    };

    const alternarAtivo = (o: Opcao) =>
        router.patch(route('configuracoes.destinos-cotacao.update', o.chave), { nome: o.nome, icone: o.icone, ativo: !o.ativo }, { preserveScroll: true });

    const ativas = opcoes.filter(o => o.ativo);

    return (
        <Secoes atual="destinos-cotacao">
            <Head title="Configurações — Destinos da cotação" />

            <div className="space-y-5">
                <Cartao titulo="Destinos da cotação"
                    descricao="As opções do passo 5 da cotação (Considerações finais). O comprador diz quais itens vão para cada uma, e a tela de Notas mostra o aviso para o pré-lote e o recebimento até a mercadoria chegar. Opção que já tem item designado não se apaga, só se desativa: ela some dos botões e os itens antigos continuam com o nome dela."
                    p={p}>

                    {errors?.opcao && <p className="text-sm mb-3" style={{ color: p.RED }}>{errors.opcao}</p>}

                    <div className="space-y-2">
                        {opcoes.map((o, i) => editando === o.chave ? (
                            <Editor key={o.chave} p={p} opcao={o} onFechar={() => setEditando(null)} />
                        ) : (
                            <div key={o.chave} className="rounded-lg px-3 py-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5"
                                style={{ border: `1px solid ${p.BORDER}`, opacity: o.ativo ? 1 : 0.55 }}>
                                <div className="flex flex-col -my-1">
                                    <button onClick={() => mover(i, -1)} disabled={i === 0} className="text-xs leading-none px-1 disabled:opacity-20" style={{ color: p.MUTED }} aria-label={`Subir ${o.nome}`}>▲</button>
                                    <button onClick={() => mover(i, 1)} disabled={i === opcoes.length - 1} className="text-xs leading-none px-1 disabled:opacity-20" style={{ color: p.MUTED }} aria-label={`Descer ${o.nome}`}>▼</button>
                                </div>
                                <span className="text-sm font-medium flex-1 min-w-[160px]" style={{ color: p.TEXT }}>
                                    <span className="mr-1.5">{o.icone}</span>{o.nome}
                                </span>
                                <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>
                                    {o.usos ? `${o.usos} ${o.usos === 1 ? 'item designado' : 'itens designados'}` : 'nunca usado'}
                                </span>
                                {!o.ativo && <span className="text-xs px-1.5 rounded" style={{ color: p.AMBER, border: `1px solid ${p.AMBER}55` }}>desativado</span>}
                                <button onClick={() => alternarAtivo(o)} className="text-xs px-2.5 py-1 rounded-md"
                                    style={{ color: p.MUTED, border: `1px solid ${p.BORDER}` }}>{o.ativo ? 'Desativar' : 'Ativar'}</button>
                                <button onClick={() => setEditando(o.chave)} className="text-xs px-2.5 py-1 rounded-md"
                                    style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Editar</button>
                            </div>
                        ))}
                        {!opcoes.length && <p className="text-sm" style={{ color: p.MUTED }}>Nenhuma opção cadastrada: o passo 5 fica sem botões.</p>}
                    </div>

                    <div className="mt-3">
                        {editando === 'nova'
                            ? <Editor p={p} onFechar={() => setEditando(null)} />
                            : <button onClick={() => setEditando('nova')} className="text-sm font-medium px-3.5 py-2 rounded-lg"
                                style={{ background: p.ACCENT, color: '#fff' }}>+ Nova opção</button>}
                    </div>
                </Cartao>

                <Cartao titulo="Como fica no passo 5" descricao="Os botões que o comprador vê, nesta ordem. As desativadas não aparecem." p={p}>
                    <div className="flex flex-wrap items-center gap-1.5 text-sm">
                        {ativas.map(o => (
                            <span key={o.chave} className="px-3 py-1.5 rounded-lg font-medium" style={{ border: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                {o.icone} {o.nome}
                            </span>
                        ))}
                        {!ativas.length && <span className="text-sm" style={{ color: p.AMBER }}>Nenhuma opção ativa.</span>}
                    </div>
                </Cartao>
            </div>
        </Secoes>
    );
}

function Editor({ p, opcao, onFechar }: { p: Palette; opcao?: Opcao; onFechar: () => void }) {
    const [d, setD] = useState<Rascunho>(opcao ? { nome: opcao.nome, icone: opcao.icone, ativo: opcao.ativo } : VAZIO);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [salvando, setSalvando] = useState(false);
    const [confirmandoApagar, setConfirmandoApagar] = useState(false);

    const set = <K extends keyof Rascunho>(k: K, v: Rascunho[K]) => setD(x => ({ ...x, [k]: v }));

    const salvar = () => {
        setSalvando(true);
        const opcoes = {
            preserveScroll: true,
            onSuccess: () => onFechar(),
            onError: (e: Record<string, string>) => setErros(e),
            onFinish: () => setSalvando(false),
        };
        opcao
            ? router.patch(route('configuracoes.destinos-cotacao.update', opcao.chave), { ...d }, opcoes)
            : router.post(route('configuracoes.destinos-cotacao.store'), { ...d }, opcoes);
    };

    const apagar = () => opcao && router.delete(route('configuracoes.destinos-cotacao.destroy', opcao.chave), {
        preserveScroll: true,
        onSuccess: onFechar,
        onError: (e: Record<string, string>) => { setErros(e); setConfirmandoApagar(false); },
    });

    const campo = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };

    return (
        <div className="rounded-lg p-3 sm:p-4 space-y-4" style={{ border: `1px solid ${p.ACCENT}`, background: p.BG }}>
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-xs" style={{ color: p.MUTED }}>
                    Nome
                    <input value={d.nome} onChange={e => set('nome', e.target.value)} maxLength={40} autoFocus={!opcao}
                        onKeyDown={e => { if (e.key === 'Enter' && d.nome.trim()) salvar(); if (e.key === 'Escape') onFechar(); }}
                        placeholder="Ex.: Açougue" className="text-sm rounded-md px-2.5 py-1.5 w-56" style={campo} />
                </label>
                <label className="flex flex-col gap-1 text-xs" style={{ color: p.MUTED }}>
                    Ícone
                    <input value={d.icone} onChange={e => set('icone', e.target.value)} maxLength={16} placeholder="📦"
                        aria-label="Ícone (um emoji)" className="text-base text-center rounded-md px-2 py-1 w-16" style={campo} />
                </label>
                <label className="inline-flex items-center gap-1.5 text-sm cursor-pointer pb-1.5" style={{ color: p.TEXT }}>
                    <input type="checkbox" checked={d.ativo} onChange={() => set('ativo', !d.ativo)} className="rounded" />
                    Ativo (aparece no passo 5)
                </label>
            </div>
            {erros.nome && <p className="text-xs" style={{ color: p.RED }}>{erros.nome}</p>}
            {erros.icone && <p className="text-xs" style={{ color: p.RED }}>{erros.icone}</p>}
            {erros.opcao && <p className="text-xs" style={{ color: p.RED }}>{erros.opcao}</p>}

            <div>
                <p className="text-xs mb-1.5" style={{ color: p.MUTED }}>Escolha um ícone ou digite outro emoji:</p>
                <div className="flex flex-wrap gap-1">
                    {SUGESTOES.map(s => (
                        <button type="button" key={s} onClick={() => set('icone', s)} aria-label={`Usar o ícone ${s}`}
                            className="w-9 h-9 rounded-md text-lg"
                            style={{ border: `1px solid ${d.icone === s ? p.ACCENT : p.BORDER}`, background: d.icone === s ? p.ACCENT + '1a' : 'transparent' }}>
                            {s}
                        </button>
                    ))}
                </div>
            </div>

            <div className="text-xs flex items-center gap-2" style={{ color: p.MUTED }}>
                Fica assim no passo 5:
                <span className="text-sm px-3 py-1.5 rounded-lg font-medium" style={{ border: `1px solid ${p.ACCENT}`, color: p.ACCENT, background: p.ACCENT + '22' }}>
                    {d.icone.trim() || '📦'} {d.nome.trim() || 'Nome'}
                </span>
            </div>

            <div className="flex flex-wrap items-center gap-2 pt-1">
                <button onClick={salvar} disabled={salvando || !d.nome.trim()} className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-40"
                    style={{ background: p.ACCENT, color: '#fff' }}>{salvando ? 'Salvando…' : opcao ? 'Salvar' : 'Cadastrar'}</button>
                <button onClick={onFechar} className="text-sm px-3 py-2" style={{ color: p.MUTED }}>Cancelar</button>
                {opcao && (opcao.usos === 0 ? (
                    confirmandoApagar
                        ? <span className="ml-auto flex items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                            Apagar {opcao.nome}?
                            <button onClick={apagar} className="px-2 py-1 rounded-md" style={{ color: p.RED, border: `1px solid ${p.RED}55` }}>Sim, apagar</button>
                            <button onClick={() => setConfirmandoApagar(false)} className="px-2 py-1 rounded-md" style={{ border: `1px solid ${p.BORDER}` }}>Não</button>
                        </span>
                        : <button onClick={() => setConfirmandoApagar(true)} className="ml-auto text-xs px-2.5 py-1.5 rounded-md"
                            style={{ color: p.RED, border: `1px solid ${p.RED}44` }}>Apagar</button>
                ) : (
                    <span className="ml-auto text-xs" style={{ color: p.MUTED }}>
                        Tem {opcao.usos} {opcao.usos === 1 ? 'item designado' : 'itens designados'}: para tirar dos botões, desmarque "Ativo".
                    </span>
                ))}
            </div>
        </div>
    );
}
