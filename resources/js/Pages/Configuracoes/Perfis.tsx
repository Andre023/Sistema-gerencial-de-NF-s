import React, { useState } from 'react';
import Secoes from '@/Components/configuracoes/Secoes';
import { Head, router } from '@inertiajs/react';
import { TelaDoPerfil } from '@/types';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import Modal from '@/Components/painel/Modal';

/**
 * Configurações › Perfis de acesso.
 *
 * Cada perfil é um setor (Compras, Recebimento, Padaria...) com as telas que
 * ele vê. Quem recebe o perfil é escolhido em Usuários. O papel da conta segue
 * mandando no que a pessoa faz na fila de notas; o perfil, nas telas que vê.
 * Conta sem perfil só vê as Solicitações.
 */

interface Perfil {
    id: number;
    nome: string;
    telas: string[];
    pessoas: string[];
}

interface Props {
    perfis: Perfil[];
    telas: TelaDoPerfil[];
}

interface DadosForm { nome: string; telas: string[] }

function FormPerfil({ telas, inicial, onSubmit, onCancelar, carregando, erros, labelSubmit, p }: {
    telas: TelaDoPerfil[]; inicial?: Perfil; onSubmit: (d: DadosForm) => void; onCancelar: () => void;
    carregando: boolean; erros: Record<string, string>; labelSubmit: string; p: Palette;
}) {
    const [form, setForm] = useState<DadosForm>({ nome: inicial?.nome ?? '', telas: inicial?.telas ?? [] });

    const marcada = (chave: string) => form.telas.includes(chave);

    /** Desmarcar a tela de cima leva junto as que moram nela (Devoluções, com a fila). */
    const alternar = (chave: string) => setForm(f => {
        if (f.telas.includes(chave)) {
            const dependentes = telas.filter(t => t.dependeDe === chave).map(t => t.chave);
            return { ...f, telas: f.telas.filter(t => t !== chave && !dependentes.includes(t)) };
        }
        return { ...f, telas: [...f.telas, chave] };
    });

    return (
        <form onSubmit={e => { e.preventDefault(); onSubmit(form); }} className="space-y-4">
            <div>
                <label className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                    Nome do perfil<span style={{ color: p.RED }} className="ml-0.5">*</span>
                </label>
                <input type="text" value={form.nome} onChange={e => setForm(f => ({ ...f, nome: e.target.value }))}
                    placeholder="Ex.: Compras, Recebimento, Padaria"
                    maxLength={60}
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${erros.nome ? p.RED : p.INPUT_BORDER}` }} />
                {erros.nome && <p className="text-xs mt-1" style={{ color: p.RED }}>{erros.nome}</p>}
            </div>

            <fieldset className="rounded-lg px-3 py-2.5 space-y-2.5"
                style={{ background: p.INPUT_BG, border: `1px solid ${erros.telas ? p.RED : p.INPUT_BORDER}` }}>
                <legend className="px-1 text-sm font-medium" style={{ color: p.MUTED }}>Telas que este perfil vê</legend>
                {telas.map(t => {
                    const bloqueada = !!t.dependeDe && !marcada(t.dependeDe);
                    return (
                        <label key={t.chave}
                            className={`flex items-start gap-2.5 ${t.dependeDe ? 'ml-6' : ''} ${bloqueada ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}`}>
                            <input type="checkbox" checked={marcada(t.chave)} disabled={bloqueada}
                                onChange={() => alternar(t.chave)}
                                className="mt-0.5 rounded" style={{ accentColor: p.ACCENT }} />
                            <span className="text-sm" style={{ color: p.TEXT }}>
                                {t.rotulo}
                                <span className="block text-xs mt-0.5" style={{ color: p.MUTED }}>{t.descricao}</span>
                            </span>
                        </label>
                    );
                })}
                {erros.telas && <p className="text-xs" style={{ color: p.RED }}>{erros.telas}</p>}
            </fieldset>

            <p className="text-xs" style={{ color: p.MUTED }}>
                Conversas, o sino e o Perfil da conta ficam abertos para todos. O administrador vê tudo, e o
                Solicitante só vê as Solicitações: os dois não usam perfil.
            </p>

            <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 sm:gap-3 pt-3 mt-1" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                <button type="button" onClick={onCancelar} className="px-4 py-2.5 text-sm rounded-lg" style={{ color: p.MUTED }}>
                    Cancelar
                </button>
                <button type="submit" disabled={carregando}
                    className="px-5 py-2.5 text-sm font-medium text-white rounded-lg transition disabled:opacity-50"
                    style={{ background: p.ACCENT }}>
                    {carregando ? 'Salvando...' : labelSubmit}
                </button>
            </div>
        </form>
    );
}

export default function Perfis({ perfis, telas }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;

    const [modalNovo, setModalNovo] = useState(false);
    const [editando, setEditando] = useState<Perfil | null>(null);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [erroGeral, setErroGeral] = useState<string | null>(null);
    const [submetendo, setSubmetendo] = useState(false);

    const rotulo = (chave: string) => telas.find(t => t.chave === chave)?.rotulo ?? chave;

    const fechar = () => { setModalNovo(false); setEditando(null); setErros({}); };

    const criar = (dados: DadosForm) => {
        setSubmetendo(true);
        router.post(route('perfis.store'), dados as any, {
            preserveScroll: true,
            onSuccess: fechar,
            onError: e => setErros(e),
            onFinish: () => setSubmetendo(false),
        });
    };

    const salvar = (dados: DadosForm) => {
        if (!editando) return;
        setSubmetendo(true);
        router.patch(route('perfis.update', editando.id), dados as any, {
            preserveScroll: true,
            onSuccess: fechar,
            onError: e => setErros(e),
            onFinish: () => setSubmetendo(false),
        });
    };

    const excluir = (perfil: Perfil) => {
        if (!confirm(`Excluir o perfil "${perfil.nome}"?`)) return;
        setErroGeral(null);
        router.delete(route('perfis.destroy', perfil.id), {
            preserveScroll: true,
            onError: e => setErroGeral(e.perfil ?? 'Não foi possível excluir.'),
        });
    };

    return (
        <Secoes atual="perfis">
            <Head title="Configurações — Perfis de acesso" />

            <Modal aberto={modalNovo} onFechar={fechar} titulo="Novo perfil" p={p}>
                <FormPerfil telas={telas} onSubmit={criar} onCancelar={fechar}
                    carregando={submetendo} erros={erros} labelSubmit="Criar perfil" p={p} />
            </Modal>

            <Modal aberto={!!editando} onFechar={fechar} titulo="Editar perfil" p={p}>
                {editando && (
                    <FormPerfil telas={telas} inicial={editando} onSubmit={salvar} onCancelar={fechar}
                        carregando={submetendo} erros={erros} labelSubmit="Salvar alterações" p={p} />
                )}
            </Modal>

            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-semibold" style={{ color: p.TEXT }}>Perfis de acesso</h1>
                        <p className="text-sm mt-0.5 max-w-2xl" style={{ color: p.MUTED }}>
                            Cada perfil diz quais telas um setor vê. Quem recebe o perfil é escolhido em Usuários.
                            Conta sem perfil só vê as Solicitações.
                        </p>
                    </div>
                    <button onClick={() => { setErros({}); setModalNovo(true); }}
                        className="w-full sm:w-auto flex items-center justify-center gap-1.5 px-4 py-2.5 text-sm font-medium text-white rounded-lg transition"
                        style={{ background: p.ACCENT }}
                        onMouseEnter={e => (e.currentTarget.style.filter = 'brightness(1.1)')}
                        onMouseLeave={e => (e.currentTarget.style.filter = 'none')}>
                        <Icone path="M12 4v16m8-8H4" /> Novo perfil
                    </button>
                </div>

                {erroGeral && (
                    <p className="rounded-lg px-3 py-2 text-sm" style={{ background: p.RED + '14', color: p.RED, border: `1px solid ${p.RED}40` }}>
                        {erroGeral}
                    </p>
                )}

                {perfis.length === 0 ? (
                    <div className="rounded-xl px-4 py-8 text-center text-sm" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}`, color: p.MUTED }}>
                        Nenhum perfil ainda. Crie um para cada setor, como Compras ou Recebimento.
                    </div>
                ) : (
                    <ul className="grid gap-3 md:grid-cols-2">
                        {perfis.map(perfil => (
                            <li key={perfil.id} className="rounded-xl p-4 flex flex-col gap-3"
                                style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <h2 className="text-sm font-semibold truncate" style={{ color: p.TEXT }}>{perfil.nome}</h2>
                                        <p className="text-xs mt-0.5" style={{ color: p.MUTED }}>
                                            {perfil.pessoas.length === 0
                                                ? 'Ninguém usa ainda'
                                                : `${perfil.pessoas.length} ${perfil.pessoas.length === 1 ? 'pessoa' : 'pessoas'}: ${perfil.pessoas.join(', ')}`}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-0.5 shrink-0">
                                        <button onClick={() => { setErros({}); setEditando(perfil); }} title="Editar" aria-label={`Editar o perfil ${perfil.nome}`}
                                            className="p-1.5 rounded-lg transition" style={{ color: p.ACCENT }}
                                            onMouseEnter={e => (e.currentTarget.style.background = p.ACCENT + '1a')}
                                            onMouseLeave={e => (e.currentTarget.style.background = 'transparent')}>
                                            <Icone path="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                        </button>
                                        <button onClick={() => excluir(perfil)} title="Excluir" aria-label={`Excluir o perfil ${perfil.nome}`}
                                            className="p-1.5 rounded-lg transition" style={{ color: p.RED }}
                                            onMouseEnter={e => (e.currentTarget.style.background = p.RED + '1a')}
                                            onMouseLeave={e => (e.currentTarget.style.background = 'transparent')}>
                                            <Icone path="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </button>
                                    </div>
                                </div>
                                <div className="flex flex-wrap gap-1.5">
                                    {perfil.telas.map(t => (
                                        <span key={t} className="inline-flex items-center rounded px-2 py-0.5 text-xs font-medium"
                                            style={{ background: p.ACCENT + '14', color: p.ACCENT, border: `1px solid ${p.ACCENT}33` }}>
                                            {rotulo(t)}
                                        </span>
                                    ))}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Secoes>
    );
}
