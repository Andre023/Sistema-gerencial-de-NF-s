import { FormEvent, useEffect, useState } from 'react';
import { Aviso, Botao, Campo, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';

/**
 * Filtros das notas da Padaria (busca, período, loja, tipo, fornecedor).
 * Veio do Hiper Compras (PurchaseFilters.jsx): os dados só mudam ao aplicar.
 */

export interface Filtros { inicio?: string; fim?: string; loja?: string; tipo?: string; fornecedor?: string; q?: string; lojaNome?: string }
export interface LojaOpcao { id: number; nome: string; ativa: boolean }

const CHAVES: (keyof Filtros)[] = ['inicio', 'fim', 'loja', 'tipo', 'fornecedor', 'q'];
const iguais = (a: Filtros, b: Filtros) => CHAVES.every(k => (a[k] || '') === (b[k] || ''));
const br = (d: string) => d.split('-').reverse().join('/');

export const descreverFiltros = (f: Filtros) => [
    f.inicio ? `De ${br(f.inicio)}` : 'Desde o início',
    f.fim ? `até ${br(f.fim)}` : 'até hoje',
    f.lojaNome && `Loja: ${f.lojaNome}`, f.tipo, f.fornecedor && `Fornecedor: ${f.fornecedor}`, f.q && `Busca: ${f.q}`,
].filter(Boolean).join(' · ');

/** Os filtros prontos para a URL da consulta (sem vazios). */
export const paraConsulta = (f: Filtros) => Object.fromEntries(CHAVES.filter(k => f[k]).map(k => [k, f[k] as string]));

export default function FiltrosCompras({ valor, aoAplicar, carregando, lojas, tipos }: {
    valor: Filtros; aoAplicar: (f: Filtros) => void; carregando: boolean; lojas: LojaOpcao[]; tipos: string[];
}) {
    const { p } = usePaletas();
    const [rascunho, setRascunho] = useState<Filtros>(valor);
    const [erro, setErro] = useState('');
    useEffect(() => setRascunho(valor), [valor]);
    const pendente = !iguais(rascunho, valor);
    const mudar = (k: keyof Filtros, v: string) => setRascunho(a => ({ ...a, [k]: v }));

    const aplicar = (e: FormEvent) => {
        e.preventDefault();
        if (rascunho.inicio && rascunho.fim && rascunho.inicio > rascunho.fim) { setErro('A data final não pode ser anterior à inicial.'); return; }
        setErro('');
        aoAplicar({ ...rascunho, lojaNome: lojas.find(l => String(l.id) === rascunho.loja)?.nome || '' });
    };

    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    return (
        <div className="space-y-2">
            <form onSubmit={aplicar} className="flex flex-wrap items-end gap-3">
                <Campo rotulo="Pesquisar" className="min-w-[14rem] flex-1">
                    <input value={rascunho.q || ''} onChange={e => mudar('q', e.target.value)} placeholder="NF-e, fornecedor, produto ou GTIN" maxLength={160} {...entrada} />
                </Campo>
                <Campo rotulo="De"><input type="date" value={rascunho.inicio || ''} onChange={e => mudar('inicio', e.target.value)} {...entrada} /></Campo>
                <Campo rotulo="Até"><input type="date" value={rascunho.fim || ''} onChange={e => mudar('fim', e.target.value)} {...entrada} /></Campo>
                <Campo rotulo="Loja">
                    <select value={rascunho.loja || ''} onChange={e => mudar('loja', e.target.value)} {...entrada}>
                        <option value="">Todas as lojas</option>
                        {lojas.map(l => <option key={l.id} value={l.id}>{l.nome}</option>)}
                    </select>
                </Campo>
                <Campo rotulo="Tipo">
                    <select value={rascunho.tipo || ''} onChange={e => mudar('tipo', e.target.value)} {...entrada}>
                        <option value="">Todos os tipos</option>
                        {tipos.map(t => <option key={t}>{t}</option>)}
                    </select>
                </Campo>
                <Campo rotulo="Fornecedor"><input value={rascunho.fornecedor || ''} onChange={e => mudar('fornecedor', e.target.value)} placeholder="Nome do fornecedor" maxLength={160} {...entrada} /></Campo>
                <button type="submit" disabled={carregando} className="rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                    {carregando ? 'Consultando…' : 'Aplicar filtros'}
                </button>
                <Botao disabled={carregando} onClick={() => { setRascunho({}); setErro(''); aoAplicar({}); }}>Todo o período</Botao>
            </form>
            <p className="text-xs" role="status" style={{ color: pendente ? p.AMBER : p.MUTED }}>
                {pendente ? 'Há alterações pendentes. Clique em Aplicar filtros para atualizar os dados.' : `Consulta atual: ${descreverFiltros(valor)}`}
            </p>
            {erro && <Aviso>{erro}</Aviso>}
        </div>
    );
}
