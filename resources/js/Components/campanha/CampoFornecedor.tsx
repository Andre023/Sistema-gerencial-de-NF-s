import { useEffect, useState } from 'react';
import axios from 'axios';
import { classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { dinheiro } from '@/lib/campanha/acordos';

/** O fornecedor do acordo: sugestões do cadastro do sistema e da base de faturamento da carta. */
export interface SugestaoDeFornecedor { fornecedor: string; cnpj: string; fornecedorId: number | null; faturamento: number | null }

export default function CampoFornecedor({ id, valor, aoDigitar, aoEscolher, desabilitado }: {
    id: string; valor: string; aoDigitar: (v: string) => void; aoEscolher: (s: SugestaoDeFornecedor) => void; desabilitado?: boolean;
}) {
    const { p } = usePaletas();
    const [lista, setLista] = useState<SugestaoDeFornecedor[]>([]);
    const [aberta, setAberta] = useState(false);

    useEffect(() => {
        if (!aberta || valor.trim().length < 2) { setLista([]); return; }
        const controle = new AbortController();
        const t = window.setTimeout(async () => {
            try {
                const { data } = await axios.get(route('campanha.acordos.fornecedores'), { params: { q: valor }, signal: controle.signal });
                if (!controle.signal.aborted) setLista(Array.isArray(data) ? data : []);
            } catch { /* digitar à mão continua valendo */ }
        }, 250);
        return () => { clearTimeout(t); controle.abort(); };
    }, [valor, aberta]);

    return (
        <div className="relative">
            <input id={id} required minLength={2} maxLength={160} autoComplete="off" disabled={desabilitado} value={valor}
                placeholder="Digite o nome ou o CNPJ" className={classeEntrada} style={estiloEntrada(p)}
                onChange={e => { aoDigitar(e.target.value); setAberta(true); }} onFocus={() => setAberta(true)}
                onBlur={() => setTimeout(() => setAberta(false), 150)} onKeyDown={e => { if (e.key === 'Escape') setAberta(false); }}
                role="combobox" aria-expanded={aberta && lista.length > 0} aria-controls={`${id}-lista`} />
            {aberta && lista.length > 0 && (
                <ul id={`${id}-lista`} role="listbox" className="absolute z-20 mt-1 max-h-72 w-full overflow-y-auto rounded-md py-1 shadow-lg" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    {lista.map((s, i) => (
                        <li key={i}>
                            <button type="button" role="option" aria-selected="false" onMouseDown={e => e.preventDefault()}
                                onClick={() => { aoEscolher(s); setAberta(false); }}
                                className="block w-full px-3 py-2 text-left text-sm" style={{ color: p.TEXT }}>
                                <strong className="block font-medium">{s.fornecedor}</strong>
                                <span className="text-xs" style={{ color: p.MUTED }}>
                                    {s.cnpj ? `CNPJ/CPF ${s.cnpj}` : 'Sem documento no cadastro'}{s.faturamento ? ` · faturamento ${dinheiro(s.faturamento)}` : ''}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
