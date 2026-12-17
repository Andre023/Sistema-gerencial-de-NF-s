import { FormEvent, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AbasCadastro from '@/Components/cadastro/AbasCadastro';
import { usePaleta } from '@/lib/tema';
import { CampoFicha, ConfigFicha, ehDadoDaEmpresa } from '@/lib/fichaCadastro';

/**
 * Editor da ficha pública (só admin). Veio do Hiper Compras
 * (FichaFormularioAdmin.jsx). As fichas já recebidas guardam os campos com que
 * foram enviadas: a mudança vale para as próximas.
 */

const TIPOS_EXTRA: [string, string][] = [['text', 'Texto curto'], ['textarea', 'Texto longo'], ['number', 'Número'], ['date', 'Data'], ['select', 'Lista de opções']];
const ACEITAM_TEXTAREA = ['razao', 'descricao', 'marca', 'peso', 'codforn', 'gestor'];
const OPCOES_COMPRA = ['Caixa', 'Unidade', 'Quilo'];
const ROTULO_TIPO: Record<string, string> = { text: 'Texto curto', textarea: 'Texto longo', number: 'Número', select: 'Lista de opções', money: 'Valor monetário', date: 'Data' };

export default function Formulario({ config: inicial, camposPadrao }: { config: ConfigFicha; camposPadrao: CampoFicha[] }) {
    const { p } = usePaleta();
    const [config, setConfig] = useState<ConfigFicha>(inicial);
    const [erro, setErro] = useState('');
    const [aviso, setAviso] = useState('');
    const [salvando, setSalvando] = useState(false);

    const mudar = (i: number, patch: Partial<CampoFicha>) => setConfig(a => ({ ...a, campos: a.campos.map((c, j) => (j === i ? { ...c, ...patch } : c)) }));
    const mover = (i: number, destino: number) => setConfig(a => {
        if (destino < 0 || destino >= a.campos.length) return a;
        const campos = [...a.campos];
        [campos[i], campos[destino]] = [campos[destino], campos[i]];
        return { ...a, campos };
    });
    const adicionar = () => setConfig(a => ({
        ...a,
        campos: [...a.campos, { id: `extra_${crypto.randomUUID().replaceAll('-', '').slice(0, 20)}`, label: 'Novo campo', type: 'text', required: false, important: false, empresa: false, options: [] }],
    }));
    const removidos = camposPadrao.filter(o => !config.campos.some(c => c.id === o.id));
    const restaurar = (id: string) => {
        const original = camposPadrao.find(c => c.id === id);
        if (original) setConfig(a => ({ ...a, campos: [...a.campos, { ...original, empresa: ehDadoDaEmpresa(original) }] }));
    };

    async function salvar(e: FormEvent) {
        e.preventDefault();
        setErro(''); setAviso(''); setSalvando(true);
        try {
            const { data } = await axios.put(route('cadastro.formulario.salvar'), config);
            setConfig(data);
            setAviso('Formulário atualizado. As novas fichas já usam esta versão.');
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível salvar o formulário.');
        } finally {
            setSalvando(false);
        }
    }

    const entrada = 'block w-full rounded-md px-2.5 py-1.5 text-sm outline-none';
    const estiloEntrada = { background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` };
    const cartao = { background: p.SURFACE, border: `1px solid ${p.BORDER}` };
    const Rotulo = ({ children }: { children: React.ReactNode }) => <span className="mb-1 block text-xs font-medium" style={{ color: p.MUTED }}>{children}</span>;
    const Marca = ({ checked, onChange, children, title }: { checked: boolean; onChange: (v: boolean) => void; children: React.ReactNode; title?: string }) => (
        <label className="flex items-center gap-1.5 text-sm" style={{ color: p.TEXT }} title={title}>
            <input type="checkbox" checked={checked} onChange={e => onChange(e.target.checked)} className="rounded" style={{ accentColor: p.ACCENT }} /> {children}
        </label>
    );

    return (
        <AuthenticatedLayout>
            <Head title="Formulário da ficha" />
            <form onSubmit={salvar} className="mx-auto w-full space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <header className="space-y-3">
                    <AbasCadastro atual="formulario" p={p} />
                    <div>
                        <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Formulário da ficha pública</h1>
                        <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Ajuste textos e campos da ficha que os fornecedores preenchem. As fichas já recebidas mantêm a estrutura com que foram enviadas.</p>
                    </div>
                </header>

                {erro && <p role="alert" className="rounded-lg px-4 py-3 text-sm" style={{ background: p.RED + '14', color: p.RED, border: `1px solid ${p.RED}40` }}>{erro}</p>}
                {aviso && <p role="status" className="rounded-lg px-4 py-3 text-sm" style={{ background: p.GREEN + '14', color: p.GREEN, border: `1px solid ${p.GREEN}40` }}>{aviso}</p>}

                <section className="grid gap-4 rounded-xl p-5 sm:grid-cols-2" style={cartao}>
                    <label className="block sm:col-span-2"><Rotulo>Título</Rotulo>
                        <input required maxLength={100} value={config.titulo} onChange={e => setConfig({ ...config, titulo: e.target.value })} className={entrada} style={estiloEntrada} />
                    </label>
                    <label className="block"><Rotulo>Texto de apresentação</Rotulo>
                        <textarea maxLength={300} rows={2} value={config.introducao} onChange={e => setConfig({ ...config, introducao: e.target.value })} className={entrada} style={estiloEntrada} />
                    </label>
                    <label className="block"><Rotulo>Aviso antes dos campos</Rotulo>
                        <textarea maxLength={600} rows={2} value={config.aviso} onChange={e => setConfig({ ...config, aviso: e.target.value })} className={entrada} style={estiloEntrada} />
                    </label>
                    <div className="space-y-2">
                        {/* Foto é obrigatória para todo fornecedor (09/12/2026): não há mais como desligar. */}
                        <p className="text-sm" style={{ color: p.TEXT }}>Fotos: <strong>obrigatórias</strong> (1 ou 2 por produto)</p>
                        <label className="block"><Rotulo>Orientação sobre fotos</Rotulo>
                            <textarea maxLength={300} rows={2} value={config.fotoHint ?? ''} onChange={e => setConfig({ ...config, fotoHint: e.target.value })} className={entrada} style={estiloEntrada} />
                        </label>
                    </div>
                    <div className="space-y-2">
                        <Marca checked={config.observacaoAtiva !== false} onChange={v => setConfig({ ...config, observacaoAtiva: v })}>Mostrar observações</Marca>
                        {config.observacaoAtiva !== false && (
                            <>
                                <label className="block"><Rotulo>Título das observações</Rotulo>
                                    <input maxLength={100} value={config.observacaoTitulo ?? ''} onChange={e => setConfig({ ...config, observacaoTitulo: e.target.value })} className={entrada} style={estiloEntrada} />
                                </label>
                                <label className="block"><Rotulo>Orientação sobre observações</Rotulo>
                                    <textarea maxLength={500} rows={2} value={config.observacaoHint ?? ''} onChange={e => setConfig({ ...config, observacaoHint: e.target.value })} className={entrada} style={estiloEntrada} />
                                </label>
                            </>
                        )}
                    </div>
                    <p className="text-xs sm:col-span-2" style={{ color: p.MUTED }}>
                        Cada campo pode ser renomeado, destacado, movido, ocupar a linha inteira ou sair do formulário ("Restaurar campo original" traz de volta). CNPJ, EAN e NCM, quando preenchidos, continuam validados. Campos marcados como <strong>Dado da empresa</strong> (como Razão Social, CNPJ e comprador) continuam preenchidos quando o fornecedor passa para o próximo produto. Um campo personalizado cujo nome fale em <strong>comprador</strong> ou <strong>gestor</strong> vira a lista de compradores do Cadastro.
                    </p>
                </section>

                <section className="rounded-xl" style={cartao}>
                    <div className="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between" style={{ borderBottom: `1px solid ${p.BORDER}` }}>
                        <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>Campos do formulário</h2>
                        <div className="flex gap-2">
                            {removidos.length > 0 && (
                                <select aria-label="Restaurar campo original" value="" onChange={e => restaurar(e.target.value)} className="min-w-0 flex-1 rounded-md px-2.5 py-1.5 text-sm sm:flex-none" style={estiloEntrada}>
                                    <option value="">Restaurar campo original…</option>
                                    {removidos.map(c => <option key={c.id} value={c.id}>{c.label}</option>)}
                                </select>
                            )}
                            <button type="button" onClick={adicionar} disabled={config.campos.length >= 32} className="shrink-0 whitespace-nowrap rounded-md px-3 py-1.5 text-sm disabled:opacity-50" style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                                Adicionar campo
                            </button>
                        </div>
                    </div>
                    <ul>
                        {config.campos.map((c, i) => {
                            const extra = c.id.startsWith('extra_');
                            const tipos: [string, string][] = extra ? TIPOS_EXTRA
                                : ACEITAM_TEXTAREA.includes(c.id) ? [['text', 'Texto curto'], ['textarea', 'Texto longo']] : [[c.type ?? 'text', ROTULO_TIPO[c.type ?? 'text']]];
                            return (
                                <li key={c.id} className="grid gap-3 px-5 py-4 md:grid-cols-[auto_1fr_10rem] md:items-start" style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined }}>
                                    <div className="flex gap-1 md:flex-col">
                                        <button type="button" onClick={() => mover(i, i - 1)} disabled={!i} aria-label={`Mover ${c.label} para cima`} className="rounded px-2 py-0.5 text-sm disabled:opacity-30" style={{ color: p.MUTED, border: `1px solid ${p.BORDER}` }}>↑</button>
                                        <button type="button" onClick={() => mover(i, i + 1)} disabled={i === config.campos.length - 1} aria-label={`Mover ${c.label} para baixo`} className="rounded px-2 py-0.5 text-sm disabled:opacity-30" style={{ color: p.MUTED, border: `1px solid ${p.BORDER}` }}>↓</button>
                                    </div>
                                    <div className="space-y-2">
                                        <label className="block"><Rotulo>Nome do campo</Rotulo>
                                            <input required maxLength={80} value={c.label} onChange={e => mudar(i, { label: e.target.value })} className={entrada} style={estiloEntrada} />
                                        </label>
                                        <div className="grid grid-cols-2 gap-x-4 gap-y-1.5 xl:flex xl:flex-wrap">
                                            <Marca checked={!!c.required} onChange={v => mudar(i, { required: v })}>Obrigatório</Marca>
                                            <Marca checked={!!c.important} onChange={v => mudar(i, { important: v })}>Destaque</Marca>
                                            <Marca checked={!!c.fullRow} onChange={v => mudar(i, { fullRow: v })}>Linha inteira</Marca>
                                            <Marca checked={ehDadoDaEmpresa(c)} onChange={v => mudar(i, { empresa: v })} title="Continua preenchido quando o fornecedor passa para o próximo produto">Dado da empresa</Marca>
                                        </div>
                                        {c.id === 'compra' && (
                                            <fieldset className="flex flex-wrap gap-4">
                                                <legend className="mb-1 text-xs font-medium" style={{ color: p.MUTED }}>Opções de faturamento</legend>
                                                {OPCOES_COMPRA.map(o => (
                                                    <Marca key={o} checked={(c.options ?? []).includes(o)}
                                                        onChange={v => mudar(i, { options: v ? [...(c.options ?? []), o] : (c.options ?? []).filter(x => x !== o) })}>{o}</Marca>
                                                ))}
                                            </fieldset>
                                        )}
                                        {extra && c.type === 'select' && (
                                            <label className="block"><Rotulo>Opções (uma por linha)</Rotulo>
                                                <textarea rows={3} value={(c.options ?? []).join('\n')} onChange={e => mudar(i, { options: e.target.value.split('\n') })} className={entrada} style={estiloEntrada} />
                                            </label>
                                        )}
                                    </div>
                                    <div className="space-y-2">
                                        <label className="block"><Rotulo>Tipo</Rotulo>
                                            <select value={c.type ?? 'text'} disabled={tipos.length < 2}
                                                onChange={e => mudar(i, { type: e.target.value as CampoFicha['type'], options: e.target.value === 'select' ? ['Opção 1', 'Opção 2'] : extra ? [] : c.options })}
                                                className={entrada} style={estiloEntrada}>
                                                {tipos.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                                            </select>
                                        </label>
                                        <button type="button" onClick={() => setConfig(a => ({ ...a, campos: a.campos.filter(x => x.id !== c.id) }))}
                                            aria-label={`Remover ${c.label} do formulário`} className="w-full rounded-md px-3 py-1.5 text-sm" style={{ color: p.RED, border: `1px solid ${p.BORDER}` }}>
                                            Remover
                                        </button>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </section>

                <div className="flex flex-wrap gap-2">
                    <button type="submit" disabled={salvando} className="rounded-md px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                        {salvando ? 'Salvando…' : 'Salvar formulário'}
                    </button>
                    <a href={route('ficha-publica.mostrar')} target="_blank" rel="noopener noreferrer" className="rounded-md px-4 py-2.5 text-sm" style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>
                        Abrir ficha pública
                    </a>
                </div>
            </form>
        </AuthenticatedLayout>
    );
}
