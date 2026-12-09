import { FormEvent, useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, CabecalhoPadaria, Campo, Cartao, classeEntrada, estiloEntrada, ICONES, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';
import Icone from '@/Components/painel/Icone';

/** Transferências de mercadoria entre lojas. Veio do Hiper Compras (Transferencias.jsx). */

interface Loja { id: number; nome: string; ativa: boolean }
interface Item { descricao: string; quantidade: string; gtin: string }
interface Transferencia { id: number; origem: number; origemNome: string; destino: number; destinoNome: string; dataTransferencia: string; observacao: string; itens: { descricao: string; quantidade: number; gtin: string }[] }

const hoje = () => new Date().toISOString().slice(0, 10);
const itemVazio = (): Item => ({ descricao: '', quantidade: '1', gtin: '' });
const vazio = () => ({ origem: '', destino: '', dataTransferencia: hoje(), observacao: '', itens: [itemVazio()] });

export default function Transferencias({ lojas }: { lojas: Loja[] }) {
    const { p } = usePaletas();
    const [lista, setLista] = useState<{ items: Transferencia[]; totalPages: number; total: number }>({ items: [], totalPages: 0, total: 0 });
    const [pagina, setPagina] = useState(1);
    const [carregando, setCarregando] = useState(true);
    const [form, setForm] = useState(vazio);
    const [editando, setEditando] = useState<number | null>(null);
    const [erros, setErros] = useState<Record<string, string>>({});
    const [erro, setErro] = useState('');
    const ativas = lojas.filter(l => l.ativa);
    const entrada = (e?: string) => ({ className: classeEntrada, style: estiloEntrada(p, !!e) });

    const carregar = useCallback(async () => {
        setCarregando(true);
        try { setLista((await axios.get(route('padaria.transferencias.lista'), { params: { page: pagina } })).data); }
        catch { setErro('Não foi possível carregar as transferências.'); }
        finally { setCarregando(false); }
    }, [pagina]);
    useEffect(() => { carregar(); }, [carregar]);

    async function salvar(e: FormEvent) {
        e.preventDefault();
        setErros({}); setErro('');
        const corpo = {
            origem: Number(form.origem), destino: Number(form.destino), dataTransferencia: form.dataTransferencia, observacao: form.observacao,
            itens: form.itens.map(i => ({ descricao: i.descricao.trim(), quantidade: Number(String(i.quantidade).replace(',', '.')), gtin: i.gtin.trim() })),
        };
        try {
            if (editando) await axios.put(route('padaria.transferencias.update', editando), corpo);
            else await axios.post(route('padaria.transferencias.store'), corpo);
            setForm(vazio()); setEditando(null);
            document.dispatchEvent(new CustomEvent('nfs:aviso', { detail: { sucesso: 'Transferência salva.' } }));
            carregar();
        } catch (falha: any) {
            const r = falha?.response;
            if (r?.status === 422 && r.data?.errors) setErros(Object.fromEntries(Object.entries(r.data.errors).map(([k, v]) => [k, (v as string[])[0]])));
            else setErro(r?.data?.message || 'Não foi possível salvar a transferência.');
        }
    }

    async function excluir(t: Transferencia) {
        if (!window.confirm(`Excluir a transferência de ${t.origemNome} para ${t.destinoNome}?`)) return;
        try { await axios.delete(route('padaria.transferencias.destroy', t.id)); carregar(); }
        catch { setErro('Não foi possível excluir a transferência.'); }
    }

    const editar = (t: Transferencia) => {
        setEditando(t.id); setErros({});
        setForm({ origem: String(t.origem), destino: String(t.destino), dataTransferencia: t.dataTransferencia, observacao: t.observacao,
            itens: t.itens.map(i => ({ descricao: i.descricao, quantidade: String(i.quantidade).replace('.', ','), gtin: i.gtin })) });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const mudarItem = (i: number, campo: keyof Item, v: string) => setForm(f => ({ ...f, itens: f.itens.map((it, j) => (j === i ? { ...it, [campo]: v } : it)) }));

    return (
        <AuthenticatedLayout>
            <Head title="Transferências da Padaria" />
            <Pagina>
                <CabecalhoPadaria titulo="Transferências" descricao="Mercadoria enviada de uma loja para outra." />
                {erro && <Aviso>{erro}</Aviso>}
                <Cartao titulo={editando ? 'Editar transferência' : 'Nova transferência'}>
                    <form onSubmit={salvar} className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Campo rotulo="Loja de origem" erro={erros.origem}>
                                <select required value={form.origem} onChange={e => setForm(f => ({ ...f, origem: e.target.value }))} {...entrada(erros.origem)}>
                                    <option value="">Selecione…</option>{ativas.map(l => <option key={l.id} value={l.id}>{l.nome}</option>)}
                                </select>
                            </Campo>
                            <Campo rotulo="Loja de destino" erro={erros.destino}>
                                <select required value={form.destino} onChange={e => setForm(f => ({ ...f, destino: e.target.value }))} {...entrada(erros.destino)}>
                                    <option value="">Selecione…</option>{ativas.map(l => <option key={l.id} value={l.id}>{l.nome}</option>)}
                                </select>
                            </Campo>
                            <Campo rotulo="Data" erro={erros.dataTransferencia}><input type="date" required value={form.dataTransferencia} onChange={e => setForm(f => ({ ...f, dataTransferencia: e.target.value }))} {...entrada(erros.dataTransferencia)} /></Campo>
                        </div>
                        <div className="space-y-2">
                            {form.itens.map((it, i) => (
                                <div key={i} className="grid gap-2 sm:grid-cols-12">
                                    <Campo rotulo={`Produto ${i + 1}`} className="sm:col-span-6" erro={erros[`itens.${i}.descricao`]}><input required value={it.descricao} onChange={e => mudarItem(i, 'descricao', e.target.value)} {...entrada()} /></Campo>
                                    <Campo rotulo="Quantidade" className="sm:col-span-2" erro={erros[`itens.${i}.quantidade`]}><input required inputMode="decimal" value={it.quantidade} onChange={e => mudarItem(i, 'quantidade', e.target.value)} {...entrada()} /></Campo>
                                    <Campo rotulo="GTIN" className="sm:col-span-3"><input inputMode="numeric" value={it.gtin} onChange={e => mudarItem(i, 'gtin', e.target.value)} {...entrada()} /></Campo>
                                    <div className="flex items-end sm:col-span-1">
                                        <button type="button" disabled={form.itens.length === 1} onClick={() => setForm(f => ({ ...f, itens: f.itens.filter((_, j) => j !== i) }))} aria-label={`Remover produto ${i + 1}`} className="rounded p-2 disabled:opacity-30" style={{ color: p.RED }}><Icone path={ICONES.lixeira} className="h-4 w-4" /></button>
                                    </div>
                                </div>
                            ))}
                            <Botao icone={ICONES.mais} onClick={() => setForm(f => ({ ...f, itens: [...f.itens, itemVazio()] }))}>Adicionar item</Botao>
                        </div>
                        <Campo rotulo="Observação"><textarea rows={2} maxLength={1000} value={form.observacao} onChange={e => setForm(f => ({ ...f, observacao: e.target.value }))} {...entrada()} /></Campo>
                        <div className="flex gap-2">
                            <button type="submit" className="rounded-md px-4 py-2 text-sm font-medium text-white" style={{ background: p.ACCENT }}>{editando ? 'Salvar alterações' : 'Registrar transferência'}</button>
                            {editando && <Botao onClick={() => { setEditando(null); setForm(vazio()); setErros({}); }}>Cancelar</Botao>}
                        </div>
                    </form>
                </Cartao>
                <Cartao titulo="Transferências registradas" detalhe={`${lista.total} no total`} semPadding>
                    {carregando && !lista.items.length ? <Vazio>Carregando…</Vazio> : !lista.items.length ? <Vazio>Nenhuma transferência registrada.</Vazio> : (
                        <ul>
                            {lista.items.map((t, k) => (
                                <li key={t.id} className="flex flex-wrap items-start gap-3 px-4 py-3" style={{ borderTop: k ? `1px solid ${p.BORDER}` : undefined, color: p.TEXT }}>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">{t.origemNome} → {t.destinoNome}<span className="ml-2 text-xs font-normal" style={{ color: p.MUTED }}>{t.dataTransferencia.split('-').reverse().join('/')}</span></p>
                                        <p className="mt-0.5 text-xs" style={{ color: p.MUTED }}>{t.itens.map(i => `${i.quantidade.toLocaleString('pt-BR')} × ${i.descricao}`).join(' · ')}</p>
                                        {t.observacao && <p className="mt-1 text-xs">{t.observacao}</p>}
                                    </div>
                                    <div className="flex gap-1">
                                        <button type="button" onClick={() => editar(t)} aria-label="Editar transferência" className="rounded p-1.5" style={{ color: p.ACCENT }}><Icone path={ICONES.lapis} className="h-4 w-4" /></button>
                                        <button type="button" onClick={() => excluir(t)} aria-label="Excluir transferência" className="rounded p-1.5" style={{ color: p.RED }}><Icone path={ICONES.lixeira} className="h-4 w-4" /></button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Paginacao pagina={pagina} totalPaginas={lista.totalPages} onPagina={setPagina} />
                </Cartao>
            </Pagina>
        </AuthenticatedLayout>
    );
}
