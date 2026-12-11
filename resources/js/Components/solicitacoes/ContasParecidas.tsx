import { useEffect, useState } from 'react';
import axios from 'axios';
import { usePaletas } from '@/Components/padaria/ui';

/**
 * As contas do sistema com nome parecido com o que está sendo digitado, para
 * ligar a pessoa da lista do setor à conta dela. O servidor só devolve contas
 * que não estão em setor nenhum: uma conta fica em um setor só.
 */

export interface ContaSugerida { id: number; nome: string; email: string }

/**
 * Procura enquanto se digita (com uma pausa curta); texto vazio não procura.
 * `pronto` diz se a lista já é a do texto atual. `endereco`: onde procurar (a
 * tela do setor e a do administrador têm cada uma o seu).
 */
export function useContasParecidas(nome: string, endereco: string): { contas: ContaSugerida[]; pronto: boolean } {
    const busca = nome.trim();
    const [achado, setAchado] = useState<{ busca: string; contas: ContaSugerida[] }>({ busca: '', contas: [] });

    useEffect(() => {
        if (busca.length < 2) return;
        let valido = true;
        const espera = window.setTimeout(() => {
            axios.get(endereco, { params: { nome: busca } })
                .then(({ data }) => { if (valido) setAchado({ busca, contas: data.contas ?? [] }); })
                .catch(() => { if (valido) setAchado({ busca, contas: [] }); });
        }, 250);

        return () => { valido = false; window.clearTimeout(espera); };
    }, [busca, endereco]);

    const pronto = busca.length >= 2 && achado.busca === busca;

    return { contas: pronto ? achado.contas : [], pronto };
}

export default function ContasParecidas({ contas, titulo, acao, onEscolher }: {
    contas: ContaSugerida[]; titulo: string; acao: string; onEscolher: (conta: ContaSugerida) => void;
}) {
    const { p } = usePaletas();
    if (contas.length === 0) return null;

    return (
        <div className="mt-2 rounded-md p-2" style={{ background: p.BG, border: `1px solid ${p.BORDER}` }}>
            <p className="px-2 pb-1 text-xs" style={{ color: p.MUTED }}>{titulo}</p>
            <ul>
                {contas.map(c => (
                    <li key={c.id}>
                        <button type="button" onClick={() => onEscolher(c)}
                            className="flex w-full items-center justify-between gap-3 rounded px-2 py-1.5 text-left text-sm transition hover:bg-black/5 focus-visible:outline focus-visible:outline-2"
                            style={{ outlineColor: p.ACCENT }}>
                            <span className="min-w-0 truncate">
                                <span style={{ color: p.TEXT }}>{c.nome}</span>
                                <span className="ml-2 text-xs" style={{ color: p.MUTED }}>{c.email}</span>
                            </span>
                            <span className="shrink-0 text-xs font-medium" style={{ color: p.ACCENT }}>{acao}</span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}
