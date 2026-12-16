import { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';

interface Conferente {
    id: number;
    nome: string;
    ativo: boolean;
    /** Quantos recebimentos já foram iniciados com ele. */
    usos: number;
}

interface Props { conferentes: Conferente[] }

/**
 * Configurações › Conferentes — só o admin.
 *
 * Quem recebe os caminhões na doca. O "Iniciar recebimento" da tela de
 * Chegadas mostra os ativos como botões. Cada recebimento guarda o nome do
 * momento: renomear, desativar ou apagar não muda o que já foi recebido.
 */
export default function Conferentes({ conferentes }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { errors } = usePage().props as { errors: Record<string, string> };

    const [novo, setNovo] = useState('');
    const [salvandoNovo, setSalvandoNovo] = useState(false);
    const [editando, setEditando] = useState<number | null>(null);
    const [excluindo, setExcluindo] = useState<number | null>(null);

    const cadastrar = () => {
        if (!novo.trim()) return;
        setSalvandoNovo(true);
        router.post(route('configuracoes.conferentes.store'), { nome: novo }, {
            preserveScroll: true,
            onSuccess: () => setNovo(''),
            onFinish: () => setSalvandoNovo(false),
        });
    };

    const excluir = (c: Conferente) =>
        router.delete(route('configuracoes.conferentes.destroy', c.id), { preserveScroll: true, onFinish: () => setExcluindo(null) });

    const alternarAtivo = (c: Conferente) =>
        router.patch(route('configuracoes.conferentes.update', c.id), { nome: c.nome, ativo: !c.ativo }, { preserveScroll: true });

    const ativos = conferentes.filter(c => c.ativo);
    const campo = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };

    return (
        <Secoes atual="conferentes">
            <Head title="Configurações — Conferentes" />

            <div className="space-y-5">
                <Cartao titulo="Conferentes"
                    descricao={'Quem recebe os caminhões na doca. Na tela de Chegadas, o "Iniciar recebimento" mostra os conferentes ativos como botões para escolher. Cada recebimento guarda o nome daquele momento: renomear, desativar ou excluir daqui não muda o que já foi recebido.'}
                    p={p}>

                    <form className="flex flex-wrap items-start gap-2 mb-4" onSubmit={e => { e.preventDefault(); cadastrar(); }}>
                        <div className="flex flex-col gap-1">
                            <label htmlFor="novo-conferente" className="sr-only">Nome do conferente</label>
                            <input id="novo-conferente" value={novo} onChange={e => setNovo(e.target.value)} maxLength={60}
                                placeholder="Nome do conferente" className="text-sm rounded-md px-3 py-2 w-64 max-w-full" style={campo} />
                            {errors?.nome && editando === null && <p className="text-xs" style={{ color: p.RED }}>{errors.nome}</p>}
                        </div>
                        <button type="submit" disabled={salvandoNovo || !novo.trim()}
                            className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-40"
                            style={{ background: p.ACCENT, color: '#fff' }}>
                            {salvandoNovo ? 'Cadastrando…' : '+ Cadastrar'}
                        </button>
                    </form>

                    <div className="space-y-2">
                        {conferentes.map(c => editando === c.id ? (
                            <Editor key={c.id} p={p} conferente={c} erro={errors?.nome} onFechar={() => setEditando(null)} />
                        ) : (
                            <div key={c.id} className="rounded-lg px-3 py-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5"
                                style={{ border: `1px solid ${p.BORDER}`, opacity: c.ativo ? 1 : 0.55 }}>
                                <span className="text-sm font-medium flex-1 min-w-[160px]" style={{ color: p.TEXT }}>{c.nome}</span>
                                <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>
                                    {c.usos ? `${c.usos} ${c.usos === 1 ? 'recebimento' : 'recebimentos'}` : 'ainda não recebeu'}
                                </span>
                                {!c.ativo && <span className="text-xs px-1.5 rounded" style={{ color: p.AMBER, border: `1px solid ${p.AMBER}55` }}>desativado</span>}
                                <button type="button" onClick={() => alternarAtivo(c)} className="text-xs px-2.5 py-1 rounded-md"
                                    style={{ color: p.MUTED, border: `1px solid ${p.BORDER}` }}>{c.ativo ? 'Desativar' : 'Ativar'}</button>
                                <button type="button" onClick={() => setEditando(c.id)} className="text-xs px-2.5 py-1 rounded-md"
                                    style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Editar</button>
                                {excluindo === c.id ? (
                                    <span className="basis-full sm:basis-auto flex flex-wrap items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                                        Excluir {c.nome}?{c.usos > 0 && ' Os recebimentos antigos continuam com o nome.'}
                                        <button type="button" onClick={() => excluir(c)} className="px-2 py-1 rounded-md font-medium"
                                            style={{ color: '#fff', background: p.RED, border: `1px solid ${p.RED}` }}>Sim, excluir</button>
                                        <button type="button" onClick={() => setExcluindo(null)} className="px-2 py-1 rounded-md"
                                            style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Não</button>
                                    </span>
                                ) : (
                                    <button type="button" onClick={() => setExcluindo(c.id)} className="text-xs px-2.5 py-1 rounded-md"
                                        aria-label={`Excluir ${c.nome}`}
                                        style={{ color: p.RED, border: `1px solid ${p.RED}55` }}>Excluir</button>
                                )}
                            </div>
                        ))}
                        {!conferentes.length && (
                            <p className="text-sm" style={{ color: p.MUTED }}>
                                Ninguém cadastrado ainda. Sem conferentes, o "Iniciar recebimento" funciona do mesmo jeito, só sem o nome de quem conferiu.
                            </p>
                        )}
                    </div>
                </Cartao>

                <Cartao titulo={'Como aparece no "Iniciar recebimento"'} descricao="Os botões que o recebimento vê, em ordem alfabética. Os desativados não aparecem." p={p}>
                    <div className="flex flex-wrap items-center gap-1.5 text-sm">
                        {ativos.map(c => (
                            <span key={c.id} className="px-3 py-1.5 rounded-lg font-medium" style={{ border: `1px solid ${p.BORDER}`, color: p.TEXT }}>
                                {c.nome}
                            </span>
                        ))}
                        {!ativos.length && <span className="text-sm" style={{ color: p.AMBER }}>Nenhum conferente ativo.</span>}
                    </div>
                </Cartao>
            </div>
        </Secoes>
    );
}

function Editor({ p, conferente, erro, onFechar }: { p: Palette; conferente: Conferente; erro?: string; onFechar: () => void }) {
    const [nome, setNome] = useState(conferente.nome);
    const [ativo, setAtivo] = useState(conferente.ativo);
    const [salvando, setSalvando] = useState(false);
    const [confirmandoApagar, setConfirmandoApagar] = useState(false);

    const salvar = () => {
        setSalvando(true);
        router.patch(route('configuracoes.conferentes.update', conferente.id), { nome, ativo }, {
            preserveScroll: true,
            onSuccess: onFechar,
            onFinish: () => setSalvando(false),
        });
    };

    const apagar = () => router.delete(route('configuracoes.conferentes.destroy', conferente.id), { preserveScroll: true, onSuccess: onFechar });

    const campo = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };

    return (
        <div className="rounded-lg p-3 sm:p-4 space-y-3" style={{ border: `1px solid ${p.ACCENT}`, background: p.BG }}>
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-xs" style={{ color: p.MUTED }}>
                    Nome
                    <input value={nome} onChange={e => setNome(e.target.value)} maxLength={60} autoFocus
                        onKeyDown={e => { if (e.key === 'Enter' && nome.trim()) salvar(); if (e.key === 'Escape') onFechar(); }}
                        className="text-sm rounded-md px-2.5 py-1.5 w-64 max-w-full" style={campo} />
                </label>
                <label className="inline-flex items-center gap-1.5 text-sm cursor-pointer pb-1.5" style={{ color: p.TEXT }}>
                    <input type="checkbox" checked={ativo} onChange={() => setAtivo(a => !a)} className="rounded" />
                    Ativo (aparece no "Iniciar recebimento")
                </label>
            </div>
            {erro && <p className="text-xs" style={{ color: p.RED }}>{erro}</p>}

            <div className="flex flex-wrap items-center gap-2 pt-1">
                <button type="button" onClick={salvar} disabled={salvando || !nome.trim()}
                    className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-40"
                    style={{ background: p.ACCENT, color: '#fff' }}>{salvando ? 'Salvando…' : 'Salvar'}</button>
                <button type="button" onClick={onFechar} className="text-sm px-3 py-2" style={{ color: p.MUTED }}>Cancelar</button>
                {confirmandoApagar ? (
                    <span className="ml-auto flex flex-wrap items-center gap-2 text-xs" style={{ color: p.MUTED }}>
                        Excluir {conferente.nome}? {conferente.usos > 0 && 'Os recebimentos antigos continuam com o nome.'}
                        <button type="button" onClick={apagar} className="px-2 py-1 rounded-md" style={{ color: p.RED, border: `1px solid ${p.RED}55` }}>Sim, excluir</button>
                        <button type="button" onClick={() => setConfirmandoApagar(false)} className="px-2 py-1 rounded-md" style={{ border: `1px solid ${p.BORDER}` }}>Não</button>
                    </span>
                ) : (
                    <button type="button" onClick={() => setConfirmandoApagar(true)} className="ml-auto text-xs px-2.5 py-1.5 rounded-md"
                        style={{ color: p.RED, border: `1px solid ${p.RED}44` }}>Excluir</button>
                )}
            </div>
        </div>
    );
}
