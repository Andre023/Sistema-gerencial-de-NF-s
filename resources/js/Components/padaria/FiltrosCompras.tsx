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
            {/*
              * Grade que se reorganiza pela largura, em vez de "quebra quando não
              * cabe" (pedido de 17/12/2026: os botões caíam soltos na linha de baixo):
              *   celular: uma coluna, botões lado a lado na largura toda;
              *   tablet: duas colunas;
              *   notebook (lg): busca + fornecedor em cima; datas, loja, tipo e botões embaixo;
              *   tela larga (2xl): tudo numa linha.
              */}
            <form onSubmit={aplicar}
                className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-12 2xl:grid-cols-[minmax(0,2fr)_minmax(0,1.3fr)_repeat(4,minmax(0,1fr))_auto]">
                <Campo rotulo="Pesquisar" className="sm:col-span-2 lg:col-span-8 2xl:col-span-1">
                    <input value={rascunho.q || ''} onChange={e => mudar('q', e.target.value)} placeholder="NF-e, fornecedor, produto ou GTIN" maxLength={160} {...entrada} />
                </Campo>
                <Campo rotulo="Fornecedor" className="sm:col-span-2 lg:col-span-4 2xl:col-span-1">
                    <input value={rascunho.fornecedor || ''} onChange={e => mudar('fornecedor', e.target.value)} placeholder="Nome do fornecedor" maxLength={160} {...entrada} />
                </Campo>
                <Campo rotulo="De" className="lg:col-span-2 2xl:col-span-1"><input type="date" value={rascunho.inicio || ''} onChange={e => mudar('inicio', e.target.value)} {...entrada} /></Campo>
                <Campo rotulo="Até" className="lg:col-span-2 2xl:col-span-1"><input type="date" value={rascunho.fim || ''} onChange={e => mudar('fim', e.target.value)} {...entrada} /></Campo>
                <Campo rotulo="Loja" className="lg:col-span-2 2xl:col-span-1">
                    <select value={rascunho.loja || ''} onChange={e => mudar('loja', e.target.value)} {...entrada}>
                        <option value="">Todas as lojas</option>
                        {lojas.map(l => <option key={l.id} value={l.id}>{l.nome}</option>)}
                    </select>
                </Campo>
                <Campo rotulo="Tipo" className="lg:col-span-2 2xl:col-span-1">
                    <select value={rascunho.tipo || ''} onChange={e => mudar('tipo', e.target.value)} {...entrada}>
                        <option value="">Todos os tipos</option>
                        {tipos.map(t => <option key={t}>{t}</option>)}
                    </select>
                </Campo>
                <div className="grid grid-cols-2 gap-2 sm:col-span-2 sm:flex sm:justify-end lg:col-span-4 2xl:col-span-1">
                    <Botao disabled={carregando} className="whitespace-nowrap" onClick={() => { setRascunho({}); setErro(''); aoAplicar({}); }}>Todo o período</Botao>
                    <button type="submit" disabled={carregando}
                        className="whitespace-nowrap rounded-md px-3 py-2 text-sm font-medium text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                        style={{ background: p.ACCENT, outlineColor: p.ACCENT }}>
                        {carregando ? 'Consultando…' : 'Aplicar filtros'}
                    </button>
                </div>
            </form>
            <p className="text-xs" role="status" style={{ color: pendente ? p.AMBER : p.MUTED }}>
                {pendente ? 'Há alterações pendentes. Clique em Aplicar filtros para atualizar os dados.' : `Consulta atual: ${descreverFiltros(valor)}`}
            </p>
            {erro && <Aviso>{erro}</Aviso>}
        </div>
    );
}
