import { FormEvent, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, Pagina, Paginacao, paginar, usePaletas, Vazio } from '@/Components/padaria/ui';
import Icone from '@/Components/painel/Icone';

/**
 * Lojas da Padaria. Veio do Hiper Compras (Lojas.jsx). O CNPJ liga a DANFE à
 * loja (o destinatário da nota escolhe a loja sozinho). Loja com compra ou
 * transferência não é apagada: é desativada.
 */

interface Loja { id: number; codigo: number; nome: string; cnpj: string; ativa: boolean }
const vazia = { nome: '', codigo: '', cnpj: '' };

export default function Lojas({ lojas: iniciais }: { lojas: Loja[] }) {
    const { p } = usePaletas();
    const [lojas, setLojas] = useState(iniciais);
    const [form, setForm] = useState(vazia);
    const [editando, setEditando] = useState<number | null>(null);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [erro, setErro] = useState('');
    const [pagina, setPagina] = useState(1);
    const pag = paginar(lojas, pagina, 10);
    const entrada = (e?: string) => ({ className: classeEntrada, style: estiloEntrada(p, !!e) });

    const ordenar = (l: Loja[]) => [...l].sort((a, b) => a.codigo - b.codigo);

    async function salvar(e: FormEvent) {
        e.preventDefault();
        setErros({}); setErro('');
        try {
            const corpo = { nome: form.nome.trim(), codigo: Number(form.codigo), cnpj: form.cnpj };
            if (editando) {
                const { data } = await axios.put(route('padaria.lojas.update', editando), corpo);
                setLojas(a => ordenar(a.map(l => (l.id === editando ? data : l))));
            } else {
                const { data } = await axios.post(route('padaria.lojas.store'), corpo);
                setLojas(a => ordenar([...a, data]));
            }
            setForm(vazia); setEditando(null);
        } catch (falha: any) {
            const r = falha?.response;
            if (r?.status === 422 && r.data?.errors) setErros(Object.fromEntries(Object.entries(r.data.errors).map(([k, v]) => [k, (v as string[])[0]])));
            else setErro(r?.data?.message || 'Não foi possível salvar a loja.');
        }
    }

    async function alternar(l: Loja) {
        try {
            const { data } = await axios.patch(route('padaria.lojas.alternar', l.id));
            setLojas(a => a.map(x => (x.id === l.id ? data : x)));
        } catch { setErro('Não foi possível mudar a situação da loja.'); }
    }

    async function excluir(l: Loja) {
        if (!window.confirm(`Apagar a loja ${l.nome}?`)) return;
        try {
            await axios.delete(route('padaria.lojas.destroy', l.id));
            setLojas(a => a.filter(x => x.id !== l.id));
        } catch (falha: any) { setErro(falha?.response?.data?.message || 'Não foi possível apagar a loja.'); }
    }

    return (
        <AuthenticatedLayout>
            <Head title="Lojas da Padaria" />
            <Pagina>
                <CabecalhoPadaria titulo="Lojas" descricao="As lojas que recebem as compras da Padaria. O CNPJ escolhe a loja sozinho na importação da DANFE." />
                {erro && <Aviso>{erro}</Aviso>}
                <Cartao titulo={editando ? 'Editar loja' : 'Nova loja'}>
                    <form onSubmit={salvar} className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1.2fr)_auto]">
                        <Campo rotulo="Nome" className="sm:col-span-2 lg:col-span-1" erro={erros.nome}><input required maxLength={80} value={form.nome} onChange={e => setForm(f => ({ ...f, nome: e.target.value }))} {...entrada(erros.nome)} /></Campo>
                        <Campo rotulo="Código" erro={erros.codigo}><input required inputMode="numeric" value={form.codigo} onChange={e => setForm(f => ({ ...f, codigo: e.target.value }))} {...entrada(erros.codigo)} /></Campo>
                        <Campo rotulo="CNPJ" erro={erros.cnpj}><input inputMode="numeric" value={form.cnpj} onChange={e => setForm(f => ({ ...f, cnpj: e.target.value }))} placeholder="14 dígitos" {...entrada(erros.cnpj)} /></Campo>
                        <div className="flex gap-2 sm:col-span-2 sm:justify-end lg:col-span-1">
                            {editando && <Botao onClick={() => { setEditando(null); setForm(vazia); setErros({}); }} className="flex-1 whitespace-nowrap sm:flex-none">Cancelar</Botao>}
                            <button type="submit" className="flex-1 whitespace-nowrap rounded-md px-4 py-2 text-sm font-medium text-white transition hover:opacity-90 sm:flex-none" style={{ background: p.ACCENT }}>{editando ? 'Salvar' : 'Adicionar loja'}</button>
                        </div>
                    </form>
                </Cartao>
                <Cartao titulo="Lojas cadastradas" detalhe={`${lojas.length} loja(s)`} semPadding>
                    {!lojas.length ? <Vazio>Nenhuma loja cadastrada ainda.</Vazio> : (
                        <table className="w-full text-sm">
                            <thead><tr className="text-left text-xs" style={{ color: p.MUTED, background: p.BG }}><th className="px-4 py-2">Código</th><th className="px-4 py-2">Nome</th><th className="px-4 py-2">CNPJ</th><th className="px-4 py-2">Situação</th><th className="px-4 py-2 text-right">Ações</th></tr></thead>
                            <tbody>
                                {pag.itens.map(l => (
                                    <tr key={l.id} style={{ borderTop: `1px solid ${p.BORDER}`, color: p.TEXT, opacity: l.ativa ? 1 : 0.6 }}>
                                        <td className="px-4 py-2 tabular-nums">{l.codigo}</td>
                                        <td className="px-4 py-2">{l.nome}</td>
                                        <td className="px-4 py-2 tabular-nums">{l.cnpj || '—'}</td>
                                        <td className="px-4 py-2">
                                            <button type="button" onClick={() => alternar(l)} className="rounded px-2 py-0.5 text-xs font-medium"
                                                style={{ background: (l.ativa ? p.GREEN : p.MUTED) + '1f', color: l.ativa ? p.GREEN : p.MUTED }} title="Clique para mudar">
                                                {l.ativa ? 'Ativa' : 'Inativa'}
                                            </button>
                                        </td>
                                        <td className="px-4 py-2">
                                            <div className="flex justify-end gap-1">
                                                <button type="button" onClick={() => { setEditando(l.id); setForm({ nome: l.nome, codigo: String(l.codigo), cnpj: l.cnpj }); setErros({}); }} aria-label={`Editar ${l.nome}`} className="rounded p-1.5" style={{ color: p.ACCENT }}><Icone path={ICONES.lapis} className="h-4 w-4" /></button>
                                                <button type="button" onClick={() => excluir(l)} aria-label={`Apagar ${l.nome}`} className="rounded p-1.5" style={{ color: p.RED }}><Icone path={ICONES.lixeira} className="h-4 w-4" /></button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                    <Paginacao pagina={pag.atual} totalPaginas={pag.totalPaginas} onPagina={setPagina} />
                </Cartao>
            </Pagina>
        </AuthenticatedLayout>
    );
}
