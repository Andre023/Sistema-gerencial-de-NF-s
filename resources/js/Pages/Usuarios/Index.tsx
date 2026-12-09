import React, { useState } from 'react';
import Secoes from '@/Components/configuracoes/Secoes';
import { Head, router, usePage } from '@inertiajs/react';
import { Papel, TelaDoPerfil } from '@/types';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import Modal from '@/Components/painel/Modal';
import ThOrdenavel from '@/Components/painel/ThOrdenavel';
import { useOrdenacao } from '@/lib/ordenacao';

interface Usuario {
    id: number;
    name: string;
    email: string;
    role: Papel;
    /** Faz recebimento e pré-lote: o que lança avisa o pré-lote (loja 12) */
    acumula_recebimento: boolean;
    created_at: string;
    /** Áreas vindas do Hiper Compras */
    acesso_padaria: boolean;
    acesso_cadastro: boolean;
    perfil_cadastro: PerfilCadastro | null;
    /** Perfil de acesso (quais telas vê); null = as telas seguem o papel */
    perfil_acesso_id: number | null;
}

/** Um perfil de acesso, como a tela de Usuários precisa (Configurações › Perfis de acesso). */
interface PerfilAcesso { id: number; nome: string; telas: string[] }

type PerfilCadastro = 'comprador' | 'auxiliar';

const PERFIL_CADASTRO_LABEL: Record<PerfilCadastro, string> = {
    comprador: 'Comprador — dá o parecer',
    auxiliar: 'Auxiliar — cadastra no ERP',
};

interface Props {
    usuarios: Usuario[];
    papeis: Papel[];
    perfis: PerfilAcesso[];
    telas: TelaDoPerfil[];
}

const PAPEL_LABEL: Record<Papel, string> = {
    recebimento: 'Recebimento',
    pre_lote: 'Pré-lote',
    compras: 'Compras',
    visitante: 'Visitante',
    admin: 'Admin',
};

function papelCor(papel: Papel, p: Palette): string {
    if (papel === 'admin') return p.GREEN;
    if (papel === 'pre_lote') return p.PURPLE;
    if (papel === 'compras') return p.AMBER;
    if (papel === 'visitante') return p.MUTED;
    return p.ACCENT;
}

// ─── Formulário ───────────────────────────────────────────────────────────────

interface DadosForm {
    name: string; email: string; password: string; password_confirmation: string; role: Papel;
    acumula_recebimento: boolean;
    acesso_padaria: boolean; acesso_cadastro: boolean; perfil_cadastro: PerfilCadastro;
    perfil_acesso_id: number | null;
}

/** Admin tem as duas áreas sempre; visitante é só leitura e não entra nelas. */
const usaAreasNovas = (papel: Papel) => papel !== 'admin' && papel !== 'visitante';

/** O perfil escolhido no formulário (ou null: as telas seguem o papel). Admin não tem perfil. */
const perfilDe = (dados: { role: Papel; perfil_acesso_id: number | null }, perfis: PerfilAcesso[]) =>
    dados.role === 'admin' ? null : perfis.find(pf => pf.id === dados.perfil_acesso_id) ?? null;

/** Com perfil, o Cadastro abre pelo perfil; sem perfil, pela caixinha da pessoa. */
const abreCadastro = (dados: DadosForm, perfis: PerfilAcesso[]) => {
    if (!usaAreasNovas(dados.role)) return false;
    const perfil = perfilDe(dados, perfis);
    return perfil ? perfil.telas.includes('cadastro') : dados.acesso_cadastro;
};

function FormUsuario({ papeis, perfis, telas, inicial, onSubmit, onCancelar, carregando, erros, labelSubmit, edicao, p }: {
    papeis: Papel[]; perfis: PerfilAcesso[]; telas: TelaDoPerfil[]; inicial?: Usuario; onSubmit: (d: DadosForm) => void; onCancelar: () => void;
    carregando: boolean; erros: Record<string, string>; labelSubmit: string; edicao: boolean; p: Palette;
}) {
    const [form, setForm] = useState<DadosForm>({
        name: inicial?.name ?? '', email: inicial?.email ?? '',
        password: '', password_confirmation: '', role: inicial?.role ?? 'recebimento',
        acumula_recebimento: inicial?.acumula_recebimento ?? false,
        acesso_padaria: inicial?.acesso_padaria ?? false,
        acesso_cadastro: inicial?.acesso_cadastro ?? false,
        perfil_cadastro: inicial?.perfil_cadastro ?? 'auxiliar',
        perfil_acesso_id: inicial?.perfil_acesso_id ?? null,
    });

    const perfil = perfilDe(form, perfis);
    const rotuloTela = (chave: string) => telas.find(t => t.chave === chave)?.rotulo ?? chave;

    const set = <K extends keyof DadosForm>(k: K, v: DadosForm[K]) => setForm(prev => ({ ...prev, [k]: v }));

    const inputStyle = (hasErr?: boolean) => ({
        background: p.INPUT_BG, color: p.TEXT,
        border: `1px solid ${hasErr ? p.RED : p.INPUT_BORDER}`,
    });

    const campo = (label: string, obrigatorio: boolean, children: React.ReactNode, erro?: string) => (
        <div>
            <label className="block text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>
                {label}{obrigatorio && <span style={{ color: p.RED }} className="ml-0.5">*</span>}
            </label>
            {children}
            {erro && <p className="text-xs mt-1" style={{ color: p.RED }}>{erro}</p>}
        </div>
    );

    return (
        <form onSubmit={e => { e.preventDefault(); onSubmit(form); }} className="space-y-4">
            {campo('Nome', true,
                <input type="text" value={form.name} onChange={e => set('name', e.target.value)}
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle(!!erros.name)} />, erros.name
            )}
            {campo('E-mail', true,
                <input type="email" value={form.email} onChange={e => set('email', e.target.value)}
                    autoComplete="off"
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle(!!erros.email)} />, erros.email
            )}
            {campo(edicao ? 'Nova senha (deixe em branco para manter)' : 'Senha', !edicao,
                <input type="password" value={form.password} onChange={e => set('password', e.target.value)}
                    autoComplete="new-password"
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle(!!erros.password)} />, erros.password
            )}
            {(form.password !== '' || !edicao) && campo('Confirmar senha', !edicao,
                <input type="password" value={form.password_confirmation}
                    onChange={e => set('password_confirmation', e.target.value)}
                    autoComplete="new-password"
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle()} />
            )}
            {campo('Papel', true,
                <select value={form.role} onChange={e => set('role', e.target.value as Papel)}
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle(!!erros.role)}>
                    {papeis.map(r => <option key={r} value={r}>{PAPEL_LABEL[r]}</option>)}
                </select>, erros.role
            )}

            {/* Só aparece para o pré-lote: em qualquer outro papel a marca não
                faz nada (o aviso já sai por padrão), e uma caixa que não muda
                nada é convite para alguém marcar achando que mudou. */}
            {form.role === 'pre_lote' && (
                <label className="flex items-start gap-2.5 px-3 py-2.5 rounded-lg cursor-pointer"
                    style={{ background: p.INPUT_BG, border: `1px solid ${p.INPUT_BORDER}` }}>
                    <input type="checkbox" checked={form.acumula_recebimento}
                        onChange={e => set('acumula_recebimento', e.target.checked)}
                        className="mt-0.5 rounded"
                        style={{ accentColor: p.ACCENT }} />
                    <span className="text-sm" style={{ color: p.TEXT }}>
                        Também faz recebimento
                        <span className="block text-xs mt-0.5" style={{ color: p.MUTED }}>
                            Para quem recebe o caminhão e confere a nota (ex.: loja 12). As notas
                            que essa pessoa lançar passam a avisar o pré-lote. Sem isto, nota
                            lançada por alguém do pré-lote não gera aviso — o normal é quem lança
                            ser quem analisa.
                        </span>
                    </span>
                </label>
            )}
            {/* Perfil de acesso: quais telas a pessoa vê (Configurações › Perfis de
                acesso). O papel acima continua mandando no que ela faz na fila.
                Admin vê tudo e não tem perfil. */}
            {form.role !== 'admin' && campo('Perfil de acesso', false,
                <>
                    <select value={form.perfil_acesso_id ?? ''}
                        onChange={e => set('perfil_acesso_id', e.target.value === '' ? null : Number(e.target.value))}
                        className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                        style={inputStyle(!!erros.perfil_acesso_id)}>
                        <option value="">Sem perfil: as telas seguem o papel (como hoje)</option>
                        {perfis.map(pf => <option key={pf.id} value={pf.id}>{pf.nome}</option>)}
                    </select>
                    <p className="text-xs mt-1" style={{ color: p.MUTED }}>
                        {perfil
                            ? `Vê: ${perfil.telas.map(rotuloTela).join(', ')}.`
                            : perfis.length === 0
                                ? 'Nenhum perfil criado ainda. Crie em Configurações › Perfis de acesso.'
                                : 'O papel diz o que a pessoa faz na fila; o perfil, quais telas ela vê.'}
                    </p>
                </>, erros.perfil_acesso_id
            )}

            {/* Áreas que vieram do Hiper Compras. Ficam em tabela própria
                (usuario_acessos): o papel acima continua mandando na fila.
                Com perfil de acesso, quem abre as áreas é o perfil. */}
            {usaAreasNovas(form.role) && !perfil && (
                <fieldset className="rounded-lg px-3 py-2.5 space-y-2.5"
                    style={{ background: p.INPUT_BG, border: `1px solid ${p.INPUT_BORDER}` }}>
                    <legend className="px-1 text-sm font-medium" style={{ color: p.MUTED }}>Áreas do Hiper Compras</legend>
                    <label className="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" checked={form.acesso_padaria}
                            onChange={e => set('acesso_padaria', e.target.checked)}
                            className="mt-0.5 rounded" style={{ accentColor: p.ACCENT }} />
                        <span className="text-sm" style={{ color: p.TEXT }}>
                            Padaria
                            <span className="block text-xs mt-0.5" style={{ color: p.MUTED }}>
                                Compras da padaria, relatórios, produtos, curva ABC e transferências.
                            </span>
                        </span>
                    </label>
                    <label className="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" checked={form.acesso_cadastro}
                            onChange={e => set('acesso_cadastro', e.target.checked)}
                            className="mt-0.5 rounded" style={{ accentColor: p.ACCENT }} />
                        <span className="text-sm" style={{ color: p.TEXT }}>
                            Cadastro de produtos
                            <span className="block text-xs mt-0.5" style={{ color: p.MUTED }}>
                                As fichas que os fornecedores mandam pelo link público.
                            </span>
                        </span>
                    </label>
                </fieldset>
            )}
            {abreCadastro(form, perfis) && campo('Função no Cadastro', true,
                <select value={form.perfil_cadastro} onChange={e => set('perfil_cadastro', e.target.value as PerfilCadastro)}
                    className="block w-full rounded-lg text-sm px-3 py-2 outline-none"
                    style={inputStyle(!!erros.perfil_cadastro)}>
                    {(Object.keys(PERFIL_CADASTRO_LABEL) as PerfilCadastro[]).map(k => (
                        <option key={k} value={k}>{PERFIL_CADASTRO_LABEL[k]}</option>
                    ))}
                </select>, erros.perfil_cadastro
            )}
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

// ─── Página ─────────────────────────────────────────────────────────────────────

export default function Index({ usuarios, papeis, perfis, telas }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const meuId = usePage().props.auth.user.id;

    const [modalNovo, setModalNovo] = useState(false);
    const [modalEditar, setModalEditar] = useState<Usuario | null>(null);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [submetendo, setSubmetendo] = useState(false);

    // Busca por nome (ou e-mail), aqui na tela: são poucas contas e todas já
    // vieram na página — ir ao servidor a cada tecla não traria nada.
    // Sem acento e sem caixa: "joao" acha "João".
    const [busca, setBusca] = useState('');
    const normalizar = (t: string) => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const termo = normalizar(busca.trim());
    const visiveis = termo === ''
        ? usuarios
        : usuarios.filter(u => normalizar(u.name).includes(termo) || normalizar(u.email).includes(termo));

    // Ordenar clicando no nome da coluna — sobre o que a busca deixou
    const ord = useOrdenacao(visiveis, {
        nome:  u => u.name,
        email: u => u.email,
        papel: u => PAPEL_LABEL[u.role],
    });

    /**
     * As áreas do Hiper Compras e o perfil de acesso como o servidor espera.
     * Com perfil, as caixinhas da pessoa ficam guardadas como estavam (voltam
     * se o perfil sair); a função no Cadastro vale se o Cadastro abre.
     */
    const areas = (dados: DadosForm) => {
        const usa = usaAreasNovas(dados.role);
        return {
            acesso_padaria: usa && dados.acesso_padaria,
            acesso_cadastro: usa && dados.acesso_cadastro,
            perfil_cadastro: abreCadastro(dados, perfis) ? dados.perfil_cadastro : null,
            perfil_acesso_id: perfilDe(dados, perfis)?.id ?? null,
        };
    };

    const criar = (dados: DadosForm) => {
        setSubmetendo(true);
        const payload = {
            ...dados,
            acumula_recebimento: dados.role === 'pre_lote' && dados.acumula_recebimento,
            ...areas(dados),
        };
        router.post(route('usuarios.store'), payload as any, {
            onSuccess: () => { setModalNovo(false); setErros({}); },
            onError: e => setErros(e),
            onFinish: () => setSubmetendo(false),
        });
    };

    const salvarEdicao = (dados: DadosForm) => {
        if (!modalEditar) return;
        setSubmetendo(true);
        const payload: Record<string, unknown> = {
            name: dados.name, email: dados.email, role: dados.role,
            // Só vale para o pré-lote; em outro papel a marca fica falsa, senão
            // ela sobreviveria escondida a uma troca de papel e voltaria sozinha.
            acumula_recebimento: dados.role === 'pre_lote' && dados.acumula_recebimento,
            ...areas(dados),
        };
        if (dados.password) { payload.password = dados.password; payload.password_confirmation = dados.password_confirmation; }
        router.patch(route('usuarios.update', modalEditar.id), payload as any, {
            onSuccess: () => { setModalEditar(null); setErros({}); },
            onError: e => setErros(e),
            onFinish: () => setSubmetendo(false),
        });
    };

    const excluir = (u: Usuario) => {
        if (!confirm(`Excluir o usuário "${u.name}"?`)) return;
        router.delete(route('usuarios.destroy', u.id));
    };

    // No celular a coluna de e-mail sai (ela sozinha fazia a tabela passar de
    // 550px) e o endereço aparece embaixo do nome.
    const COLS: { rotulo: string; chave?: string; cls?: string }[] = [
        { rotulo: 'Nome', chave: 'nome' },
        { rotulo: 'E-mail', chave: 'email', cls: 'hidden sm:table-cell' },
        { rotulo: 'Papel', chave: 'papel' },
        { rotulo: '' },
    ];

    return (
        <Secoes atual="usuarios">
            <Head title="Configurações — Usuários" />

            <Modal aberto={modalNovo} onFechar={() => { setModalNovo(false); setErros({}); }} titulo="Novo usuário" p={p}>
                <FormUsuario papeis={papeis} perfis={perfis} telas={telas} onSubmit={criar} onCancelar={() => { setModalNovo(false); setErros({}); }}
                    carregando={submetendo} erros={erros} labelSubmit="Criar usuário" edicao={false} p={p} />
            </Modal>

            <Modal aberto={!!modalEditar} onFechar={() => { setModalEditar(null); setErros({}); }} titulo="Editar usuário" p={p}>
                {modalEditar && (
                    <FormUsuario papeis={papeis} perfis={perfis} telas={telas} inicial={modalEditar} onSubmit={salvarEdicao}
                        onCancelar={() => { setModalEditar(null); setErros({}); }}
                        carregando={submetendo} erros={erros} labelSubmit="Salvar alterações" edicao p={p} />
                )}
            </Modal>

            {/* O respiro e a largura vêm da moldura de Configurações. */}
            <div className="space-y-4">

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-lg font-semibold" style={{ color: p.TEXT }}>Usuários</h1>
                    <button onClick={() => setModalNovo(true)}
                        className="w-full sm:w-auto flex items-center justify-center gap-1.5 px-4 py-2.5 text-sm font-medium text-white rounded-lg transition"
                        style={{ background: p.ACCENT }}
                        onMouseEnter={e => (e.currentTarget.style.filter = 'brightness(1.1)')}
                        onMouseLeave={e => (e.currentTarget.style.filter = 'none')}>
                        <Icone path="M12 4v16m8-8H4" /> Novo usuário
                    </button>
                </div>

                <div className="relative w-full sm:w-72">
                    <input type="search" value={busca} onChange={e => setBusca(e.target.value)}
                        placeholder="Buscar pelo nome..."
                        aria-label="Buscar usuário pelo nome"
                        className="w-full rounded-lg text-sm pl-8 pr-3 py-2 outline-none"
                        style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                    <span className="absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" style={{ color: p.MUTED }}>
                        <Icone path="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </span>
                </div>

                <div className="rounded-xl overflow-hidden" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <div className="rolagem-x">
                        <table className="min-w-full">
                            <thead>
                                <tr style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                                    {COLS.map(c => (
                                        <ThOrdenavel key={c.rotulo} rotulo={c.rotulo} chave={c.chave} ordenacao={ord} p={p}
                                            className={`px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-wide whitespace-nowrap ${c.cls ?? ''}`} />
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {visiveis.length === 0 && (
                                    <tr>
                                        <td colSpan={COLS.length} className="px-4 py-8 text-center text-sm" style={{ color: p.MUTED }}>
                                            Nenhum usuário com esse nome.
                                        </td>
                                    </tr>
                                )}
                                {ord.ordenados.map(u => (
                                    <tr key={u.id} className="group" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                                        <td className="px-3 sm:px-4 py-3 text-sm font-medium max-w-[40vw] sm:max-w-none" style={{ color: p.TEXT }}>
                                            <span className="block truncate">
                                                {u.name}
                                                {u.id === meuId && (
                                                    <span className="ml-2 text-xs font-normal" style={{ color: p.MUTED }}>(você)</span>
                                                )}
                                            </span>
                                            {/* O e-mail perde a coluna no celular e vem para cá */}
                                            <span className="sm:hidden block text-xs truncate font-normal mt-0.5" style={{ color: p.MUTED }}>
                                                {u.email}
                                            </span>
                                        </td>
                                        <td className="hidden sm:table-cell px-3 sm:px-4 py-3 text-sm max-w-[220px] truncate" style={{ color: p.MUTED }} title={u.email}>{u.email}</td>
                                        <td className="px-3 sm:px-4 py-3">
                                            <span className="inline-flex items-center rounded px-2 py-0.5 text-xs font-medium"
                                                style={{ background: papelCor(u.role, p) + '1a', color: papelCor(u.role, p), border: `1px solid ${papelCor(u.role, p)}40` }}>
                                                {PAPEL_LABEL[u.role]}
                                            </span>
                                            {/* Perfil de acesso, ao lado do papel */}
                                            {perfilDe(u, perfis) && (
                                                <span className="ml-1.5 inline-flex items-center rounded px-2 py-0.5 text-xs font-medium"
                                                    title="Perfil de acesso: as telas que a pessoa vê"
                                                    style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                                    {perfilDe(u, perfis)!.nome}
                                                </span>
                                            )}
                                            {/* Áreas do Hiper Compras, discretas ao lado do papel (sem perfil) */}
                                            {!perfilDe(u, perfis) && usaAreasNovas(u.role) && (u.acesso_padaria || u.acesso_cadastro) && (
                                                <span className="ml-1.5 text-xs" style={{ color: p.MUTED }}>
                                                    {[u.acesso_padaria && 'Padaria', u.acesso_cadastro && `Cadastro${u.perfil_cadastro === 'comprador' ? ' (comprador)' : ''}`].filter(Boolean).join(' · ')}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 sm:px-4 py-3 text-right">
                                            <div className="flex items-center justify-end gap-0.5 acoes-hover">
                                                <button onClick={() => { setErros({}); setModalEditar(u); }} title="Editar"
                                                    className="p-1.5 rounded-lg transition" style={{ color: p.ACCENT }}
                                                    onMouseEnter={e => (e.currentTarget.style.background = p.ACCENT + '1a')}
                                                    onMouseLeave={e => (e.currentTarget.style.background = 'transparent')}>
                                                    <Icone path="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                </button>
                                                {u.id !== meuId && (
                                                    <button onClick={() => excluir(u)} title="Excluir"
                                                        className="p-1.5 rounded-lg transition" style={{ color: p.RED }}
                                                        onMouseEnter={e => (e.currentTarget.style.background = p.RED + '1a')}
                                                        onMouseLeave={e => (e.currentTarget.style.background = 'transparent')}>
                                                        <Icone path="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </Secoes>
    );
}
