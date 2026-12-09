import { FormEvent, useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Aviso, Botao, Campo, Cartao, classeEntrada, estiloEntrada, Pagina, Paginacao, usePaletas, Vazio } from '@/Components/padaria/ui';

/**
 * O histórico de ações do Hiper Compras, trazido pela importação: quem fez o
 * quê, e quando. Só consulta (admin); nada aqui muda.
 */

interface Linha { id: number; acao: string; entidade: string; entidadeId: string | null; detalhes: Record<string, unknown> | null; usuario: string; email: string; quando: string | null }

/** "REGISTRAR_PAGAMENTO_EXTERNO" → "Registrar pagamento externo". */
const legivel = (acao: string) => {
    const t = acao.replace(/_/g, ' ').toLowerCase().trim();
    return t ? t[0].toUpperCase() + t.slice(1) : '—';
};
const ENTIDADES: Record<string, string> = {
    Purchase: 'Nota', SupplierReceivable: 'Acordo', FichaCadastro: 'Ficha', Loja: 'Loja', Transferencia: 'Transferência',
    User: 'Usuário', ResponsavelFornecedor: 'Responsável por fornecedor', SupplierCatalog: 'Catálogo de fornecedores', FichaFormulario: 'Formulário da ficha',
};
const quando = (iso: string | null) => (iso ? new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '—');
const resumo = (d: Record<string, unknown> | null) => (d ? Object.entries(d).filter(([, v]) => v !== null && v !== '' && typeof v !== 'object')
    .slice(0, 6).map(([k, v]) => `${k}: ${String(v)}`).join(' · ') : '');

export default function Historico({ total, acoes }: { total: number; acoes: string[] }) {
    const { p } = usePaletas();
    const [rascunho, setRascunho] = useState({ q: '', acao: '', inicio: '', fim: '' });
    const [filtros, setFiltros] = useState(rascunho);
    const [pagina, setPagina] = useState(1);
    const [dados, setDados] = useState<{ total: number; paginas: number; linhas: Linha[] } | null>(null);
    const [erro, setErro] = useState('');
    const [aberta, setAberta] = useState<number | null>(null);

    const carregar = useCallback(async () => {
        try {
            const params = Object.fromEntries(Object.entries({ ...filtros, page: pagina }).filter(([, v]) => v !== ''));
            setDados((await axios.get(route('hiper.historico.lista'), { params })).data); setErro('');
        } catch { setErro('Não foi possível consultar o histórico.'); }
    }, [filtros, pagina]);
    useEffect(() => { carregar(); }, [carregar]);

    const aplicar = (e: FormEvent) => { e.preventDefault(); setFiltros(rascunho); setPagina(1); };
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    return (
        <AuthenticatedLayout>
            <Head title="Histórico do Hiper Compras" />
            <Pagina>
                <header>
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Histórico do Hiper Compras</h1>
                    <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                        As ações registradas no sistema antigo, trazidas na importação: quem criou, editou, pagou ou estornou o quê, e quando. Só para consulta.
                    </p>
                </header>
                {!total ? <Vazio>O histórico ainda não foi importado (ele vem com o comando hiper:importar).</Vazio> : (
                    <>
                        <Cartao>
                            <form onSubmit={aplicar} className="flex flex-wrap items-end gap-3">
                                <Campo rotulo="Buscar" className="min-w-[14rem] flex-1"><input value={rascunho.q} placeholder="Pessoa, e-mail, fornecedor, número…" onChange={e => setRascunho(r => ({ ...r, q: e.target.value }))} {...entrada} /></Campo>
                                <Campo rotulo="Ação">
                                    <select value={rascunho.acao} onChange={e => setRascunho(r => ({ ...r, acao: e.target.value }))} {...entrada}>
                                        <option value="">Todas</option>
                                        {acoes.map(a => <option key={a} value={a}>{legivel(a)}</option>)}
                                    </select>
                                </Campo>
                                <Campo rotulo="De"><input type="date" value={rascunho.inicio} onChange={e => setRascunho(r => ({ ...r, inicio: e.target.value }))} {...entrada} /></Campo>
                                <Campo rotulo="Até"><input type="date" value={rascunho.fim} onChange={e => setRascunho(r => ({ ...r, fim: e.target.value }))} {...entrada} /></Campo>
                                <button type="submit" className="rounded-md px-3 py-2 text-sm font-medium text-white" style={{ background: p.ACCENT }}>Aplicar</button>
                                <Botao onClick={() => { const v = { q: '', acao: '', inicio: '', fim: '' }; setRascunho(v); setFiltros(v); setPagina(1); }}>Limpar</Botao>
                            </form>
                        </Cartao>
                        {erro && <Aviso>{erro}</Aviso>}
                        <Cartao titulo={dados ? `${dados.total.toLocaleString('pt-BR')} ações` : 'Consultando…'} detalhe={`${total.toLocaleString('pt-BR')} no arquivo`} semPadding>
                            {!dados?.linhas.length ? <Vazio>{dados ? 'Nenhuma ação encontrada com esses filtros.' : 'Carregando…'}</Vazio> : (
                                <ul>
                                    {dados.linhas.map((l, i) => (
                                        <li key={l.id} className="px-4 py-3 text-sm" style={{ borderTop: i ? `1px solid ${p.BORDER}` : undefined, color: p.TEXT }}>
                                            <div className="flex flex-wrap items-baseline justify-between gap-2">
                                                <span><strong className="font-medium">{legivel(l.acao)}</strong>
                                                    <span style={{ color: p.MUTED }}> · {ENTIDADES[l.entidade] ?? l.entidade}{l.entidadeId ? ` ${l.entidadeId.length > 12 ? `#${l.entidadeId.slice(0, 8)}` : `#${l.entidadeId}`}` : ''}</span></span>
                                                <span className="text-xs tabular-nums" style={{ color: p.MUTED }}>{quando(l.quando)} · {l.usuario || 'sem usuário'}</span>
                                            </div>
                                            {l.detalhes && Object.keys(l.detalhes).length > 0 && (
                                                <button type="button" onClick={() => setAberta(aberta === l.id ? null : l.id)} aria-expanded={aberta === l.id}
                                                    className="mt-1 block w-full truncate text-left text-xs" style={{ color: p.MUTED }}>
                                                    {aberta === l.id ? 'Esconder detalhes' : resumo(l.detalhes) || 'Ver detalhes'}
                                                </button>
                                            )}
                                            {aberta === l.id && <pre className="mt-2 overflow-x-auto rounded-md p-2 text-xs" style={{ background: p.BG, color: p.TEXT }}>{JSON.stringify(l.detalhes, null, 2)}</pre>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Paginacao pagina={pagina} totalPaginas={dados?.paginas ?? 1} onPagina={setPagina} texto="50 ações por página" />
                        </Cartao>
                    </>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
