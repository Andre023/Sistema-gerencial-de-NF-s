import { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import CardBadge from '@/Components/painel/CardBadge';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, PAPEL_LABEL, Palette } from '@/lib/tema';
import { ConfigTipoCard } from '@/types';

interface Tipo extends ConfigTipoCard { id: number; usos: number }

interface Props { tipos: Tipo[]; papeis: string[] }

type Rascunho = Pick<ConfigTipoCard, 'nome' | 'cor' | 'caminho' | 'abrem' | 'resolvem' | 'avisa' | 'so_ceasa' | 'ativo'>;

const VAZIO: Rascunho = {
    nome: '', cor: '#0ea5e9', caminho: 'compras', abrem: ['pre_lote'], resolvem: ['compras'], avisa: true, so_ceasa: false, ativo: true,
};

const CAMINHOS: { id: 'compras' | 'direto'; titulo: string; texto: string }[] = [
    { id: 'compras', titulo: 'Compras corrige', texto: 'Como Custo e Quantidade: quem resolve arruma no ERP e marca "Corrigido ✓", e a nota vai para Reconferir no pré-lote.' },
    { id: 'direto', titulo: 'Resolve direto', texto: 'Como Regra e Recusa: quem resolve marca como feito, sem passar por compras.' },
];

/**
 * Configurações › Tipos de card — só o admin.
 *
 * Cada tipo diz quem abre, quem resolve e por qual caminho. O pré-lote
 * continua resolvendo, reabrindo e excluindo qualquer card (é quem confere),
 * e o admin pode tudo — isso não muda por tipo.
 */
export default function TiposCard({ tipos, papeis }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { errors } = usePage().props as { errors: Record<string, string> };

    const [editando, setEditando] = useState<number | 'novo' | null>(null);

    const mover = (i: number, d: -1 | 1) => {
        const ids = tipos.map(t => t.id);
        const j = i + d;
        if (j < 0 || j >= ids.length) return;
        [ids[i], ids[j]] = [ids[j], ids[i]];
        router.post(route('configuracoes.tipos-card.ordenar'), { ids }, { preserveScroll: true });
    };

    return (
        <Secoes atual="tipos-card">
            <Head title="Configurações — Tipos de card" />

            <div className="space-y-5">
                <Cartao titulo="Tipos de card"
                    descricao="Os cards de divergência que se abrem nas notas. O pré-lote resolve, reabre e exclui qualquer um, e o administrador pode tudo; o resto vem daqui. Tipo que já foi usado em nota não se apaga, só se desativa: o histórico continua com o nome dele."
                    p={p}>

                    {errors?.tipo && <p className="text-sm mb-3" style={{ color: p.RED }}>{errors.tipo}</p>}

                    <div className="space-y-2">
                        {tipos.map((t, i) => editando === t.id ? (
                            <Editor key={t.id} p={p} papeis={papeis} tipo={t} onFechar={() => setEditando(null)} />
                        ) : (
                            <div key={t.id} className="rounded-lg px-3 py-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5"
                                style={{ border: `1px solid ${p.BORDER}`, opacity: t.ativo ? 1 : 0.55 }}>
                                <div className="flex flex-col -my-1">
                                    <button onClick={() => mover(i, -1)} disabled={i === 0} className="text-xs leading-none px-1 disabled:opacity-20" style={{ color: p.MUTED }} aria-label="Subir">▲</button>
                                    <button onClick={() => mover(i, 1)} disabled={i === tipos.length - 1} className="text-xs leading-none px-1 disabled:opacity-20" style={{ color: p.MUTED }} aria-label="Descer">▼</button>
                                </div>
                                <CardBadge card={{ id: t.id, tipo: t.slug, status: 'aberto', detalhe: null, reaberturas: 0 } as any} isDark={isDark} />
                                <span className="text-xs flex-1 min-w-[220px]" style={{ color: p.MUTED }}>
                                    {resumo(t)}
                                </span>
                                <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>{t.usos} {t.usos === 1 ? 'card' : 'cards'}</span>
                                {!t.ativo && <span className="text-xs px-1.5 rounded" style={{ color: p.AMBER, border: `1px solid ${p.AMBER}55` }}>desativado</span>}
                                <button onClick={() => setEditando(t.id)} className="text-xs px-2.5 py-1 rounded-md"
                                    style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Editar</button>
                            </div>
                        ))}
                    </div>

                    <div className="mt-3">
                        {editando === 'novo'
                            ? <Editor p={p} papeis={papeis} onFechar={() => setEditando(null)} />
                            : <button onClick={() => setEditando('novo')} className="text-sm font-medium px-3.5 py-2 rounded-lg"
                                style={{ background: p.ACCENT, color: '#fff' }}>+ Novo tipo de card</button>}
                    </div>
                </Cartao>
            </div>
        </Secoes>
    );
}

const papel = (id: string) => (PAPEL_LABEL[id] ?? id).toLowerCase();
const lista = (ids: string[]) => ids.length ? ids.map(papel).join(', ') : 'ninguém';

function resumo(t: ConfigTipoCard): string {
    if (t.caminho === 'reconferir') {
        return `Pedido de reconferência${t.so_ceasa ? ' (só CEASA)' : ''}: a nota vai para Reconferir. Pedem: ${lista(t.abrem)}.`;
    }
    return `Abrem: ${lista(t.abrem)} · Resolvem: ${lista(t.resolvem)} · ${t.caminho === 'compras' ? 'compras corrige' : 'resolve direto'}`
        + `${t.avisa ? ' · avisa quem resolve' : ' · sem aviso no sino'}${t.so_ceasa ? ' · só CEASA' : ''}`;
}

function Editor({ p, papeis, tipo, onFechar }: { p: Palette; papeis: string[]; tipo?: Tipo; onFechar: () => void }) {
    const [d, setD] = useState<Rascunho>(tipo ? {
        nome: tipo.nome, cor: tipo.cor, caminho: tipo.caminho, abrem: tipo.abrem, resolvem: tipo.resolvem,
        avisa: tipo.avisa, so_ceasa: tipo.so_ceasa, ativo: tipo.ativo,
    } : VAZIO);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [salvando, setSalvando] = useState(false);
    const [confirmandoApagar, setConfirmandoApagar] = useState(false);

    const reconferir = tipo?.caminho === 'reconferir';
    const set = <K extends keyof Rascunho>(k: K, v: Rascunho[K]) => setD(x => ({ ...x, [k]: v }));
    const alternar = (k: 'abrem' | 'resolvem', id: string) =>
        set(k, d[k].includes(id) ? d[k].filter(x => x !== id) : [...d[k], id]);

    const salvar = () => {
        setSalvando(true);
        const opcoes = {
            preserveScroll: true,
            onSuccess: () => onFechar(),
            onError: (e: Record<string, string>) => setErros(e),
            onFinish: () => setSalvando(false),
        };
        tipo
            ? router.patch(route('configuracoes.tipos-card.update', tipo.id), d as any, opcoes)
            : router.post(route('configuracoes.tipos-card.store'), d as any, opcoes);
    };

    const apagar = () => tipo && router.delete(route('configuracoes.tipos-card.destroy', tipo.id), { preserveScroll: true, onSuccess: onFechar });

    const caixa = (marcada: boolean, rotulo: string, onClick: () => void) => (
        <label className="inline-flex items-center gap-1.5 text-sm cursor-pointer" style={{ color: p.TEXT }}>
            <input type="checkbox" checked={marcada} onChange={onClick} className="rounded" />
            {rotulo}
        </label>
    );

    const campo = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };

    return (
        <div className="rounded-lg p-3 sm:p-4 space-y-4" style={{ border: `1px solid ${p.ACCENT}`, background: p.BG }}>
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-xs" style={{ color: p.MUTED }}>
                    Nome
                    <input value={d.nome} onChange={e => set('nome', e.target.value)} maxLength={60} autoFocus={!tipo}
                        className="text-sm rounded-md px-2.5 py-1.5 w-56" style={campo} />
                </label>
                <label className="flex flex-col gap-1 text-xs" style={{ color: p.MUTED }}>
                    Cor
                    <span className="flex items-center gap-2">
                        <input type="color" value={d.cor ?? '#64748b'} onChange={e => set('cor', e.target.value)}
                            className="h-8 w-12 rounded cursor-pointer" style={{ border: `1px solid ${p.INPUT_BORDER}` }} />
                        {tipo?.sistema && d.cor && (
                            <button type="button" className="text-xs underline" onClick={() => set('cor', null)}>usar a cor original</button>
                        )}
                        {tipo?.sistema && !d.cor && <span className="text-xs">cor original</span>}
                    </span>
                </label>
                {caixa(d.ativo, 'Ativo (aparece para abrir)', () => set('ativo', !d.ativo))}
            </div>
            {erros.nome && <p className="text-xs" style={{ color: p.RED }}>{erros.nome}</p>}

            {!reconferir && (
                <div>
                    <p className="text-xs mb-1.5" style={{ color: p.MUTED }}>Caminho</p>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {CAMINHOS.map(c => (
                            <button type="button" key={c.id} onClick={() => set('caminho', c.id)}
                                className="text-left rounded-lg px-3 py-2"
                                style={{ border: `1px solid ${d.caminho === c.id ? p.ACCENT : p.BORDER}`, background: d.caminho === c.id ? p.ACCENT + '14' : 'transparent' }}>
                                <span className="block text-sm font-medium" style={{ color: p.TEXT }}>{d.caminho === c.id ? '◉' : '○'} {c.titulo}</span>
                                <span className="block text-xs mt-0.5" style={{ color: p.MUTED }}>{c.texto}</span>
                            </button>
                        ))}
                    </div>
                </div>
            )}

            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <p className="text-xs mb-1.5" style={{ color: p.MUTED }}>{reconferir ? 'Quem pede a reconferência' : 'Quem abre'}</p>
                    <div className="flex flex-wrap gap-x-4 gap-y-1.5">
                        {papeis.map(r => <span key={r}>{caixa(d.abrem.includes(r), PAPEL_LABEL[r] ?? r, () => alternar('abrem', r))}</span>)}
                    </div>
                    <p className="text-xs mt-1" style={{ color: p.MUTED }}>Em nota de CEASA, compras abre qualquer tipo.</p>
                </div>
                {!reconferir && (
                    <div>
                        <p className="text-xs mb-1.5" style={{ color: p.MUTED }}>Quem resolve ("Corrigido ✓")</p>
                        <div className="flex flex-wrap gap-x-4 gap-y-1.5">
                            {papeis.map(r => <span key={r}>{caixa(d.resolvem.includes(r), PAPEL_LABEL[r] ?? r, () => alternar('resolvem', r))}</span>)}
                        </div>
                        {erros.resolvem && <p className="text-xs mt-1" style={{ color: p.RED }}>{erros.resolvem}</p>}
                    </div>
                )}
            </div>

            <div className="flex flex-wrap gap-x-5 gap-y-1.5">
                {!reconferir && caixa(d.avisa, 'Avisar no sino quem resolve', () => set('avisa', !d.avisa))}
                {!reconferir && caixa(d.so_ceasa, 'Só em nota de CEASA', () => set('so_ceasa', !d.so_ceasa))}
            </div>

            <div className="flex flex-wrap items-center gap-2 pt-1">
                <button onClick={salvar} disabled={salvando || !d.nome.trim()} className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-40"
                    style={{ background: p.ACCENT, color: '#fff' }}>{salvando ? 'Salvando…' : tipo ? 'Salvar' : 'Criar tipo'}</button>
                <button onClick={onFechar} className="text-sm px-3 py-2" style={{ color: p.MUTED }}>Cancelar</button>
                {tipo && !tipo.sistema && tipo.usos === 0 && (
                    confirmandoApagar
                        ? <span className="ml-auto flex items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                            Apagar o tipo {tipo.nome}?
                            <button onClick={apagar} className="px-2 py-1 rounded-md" style={{ color: p.RED, border: `1px solid ${p.RED}55` }}>Sim, apagar</button>
                            <button onClick={() => setConfirmandoApagar(false)} className="px-2 py-1 rounded-md" style={{ border: `1px solid ${p.BORDER}` }}>Não</button>
                        </span>
                        : <button onClick={() => setConfirmandoApagar(true)} className="ml-auto text-xs px-2.5 py-1.5 rounded-md"
                            style={{ color: p.RED, border: `1px solid ${p.RED}44` }}>Apagar</button>
                )}
            </div>
        </div>
    );
}
