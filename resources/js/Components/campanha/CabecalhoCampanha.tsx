import { ReactNode, useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import { usePaletas, usePermissoes } from '@/Components/padaria/ui';
import { dataBR, dinheiro } from '@/lib/campanha/acordos';

/**
 * O topo das telas da Campanha de aniversário: a carta (do sistema), os
 * acordos, as notas e os relatórios (que vieram do Hiper Compras).
 */

const ABAS: { rota: string; rotulo: string; admin?: boolean; ativas?: string[] }[] = [
    { rota: 'campanha.index', rotulo: 'Carta' },
    { rota: 'campanha.acordos', rotulo: 'Acordos' },
    { rota: 'campanha.notas.nova', rotulo: 'Nova nota', ativas: ['campanha.notas.nova', 'campanha.notas.editar', 'campanha.notas.vincular.tela'] },
    { rota: 'campanha.notas.historico', rotulo: 'Histórico', admin: true },
    { rota: 'campanha.relatorios', rotulo: 'Relatórios' },
    { rota: 'campanha.painel', rotulo: 'Painel', admin: true },
];

export function AbasCampanha() {
    const { p } = usePaletas();
    const can = usePermissoes();

    return (
        <nav className="-mx-1 flex gap-1 overflow-x-auto scrollbar-oculta" aria-label="Telas da Campanha">
            {ABAS.filter(a => !a.admin || can.gerenciarCampanha).map(a => {
                const ativa = (a.ativas ?? [a.rota]).some(r => route().current(r));
                return (
                    <Link key={a.rota} href={route(a.rota)} aria-current={ativa ? 'page' : undefined}
                        className="shrink-0 rounded-md px-3 py-1.5 text-sm font-medium transition"
                        style={ativa ? { background: p.ACCENT + '1a', color: p.ACCENT } : { color: p.MUTED }}>
                        {a.rotulo}
                    </Link>
                );
            })}
        </nav>
    );
}

interface Aviso { id: string; acordoId: number; fornecedor: string; tipo: 'parcela' | 'integral'; vencimento: string; diasRestantes: number; valor: number }

/**
 * Pagamentos dos MEUS acordos que vencem nos próximos 7 dias ou já venceram.
 * Veio do Hiper Compras (DueAlerts.jsx). Atualiza ao voltar para a aba e a
 * cada 5 minutos.
 */
export function AvisosDeVencimento() {
    const { p } = usePaletas();
    const [avisos, setAvisos] = useState<Aviso[]>([]);

    useEffect(() => {
        const controle = new AbortController();
        let pendente = false;
        const atualizar = async () => {
            if (document.hidden || pendente) return;
            pendente = true;
            try {
                const { data } = await axios.get(route('campanha.acordos.alertas'), { signal: controle.signal });
                if (!controle.signal.aborted) setAvisos(Array.isArray(data) ? data : []);
            } catch { /* o aviso não pode atrapalhar o trabalho */ } finally { pendente = false; }
        };
        atualizar();
        const timer = window.setInterval(atualizar, 300000);
        document.addEventListener('visibilitychange', atualizar);
        window.addEventListener('campanha:acordo-mudou', atualizar);
        return () => {
            controle.abort(); clearInterval(timer);
            document.removeEventListener('visibilitychange', atualizar);
            window.removeEventListener('campanha:acordo-mudou', atualizar);
        };
    }, []);

    if (!avisos.length) return null;

    return (
        <aside className="rounded-xl px-4 py-3" role="status" aria-label="Avisos de vencimento" style={{ background: p.AMBER + '14', border: `1px solid ${p.AMBER}55` }}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <strong className="text-sm" style={{ color: p.TEXT }}>{avisos.length} pagamento(s) dos seus acordos vencendo ou atrasado(s)</strong>
                {!route().current('campanha.acordos') && <Link href={route('campanha.acordos')} className="text-xs font-medium underline" style={{ color: p.ACCENT }}>Ver acordos</Link>}
            </div>
            <ul className="mt-2 space-y-1 text-sm">
                {avisos.slice(0, 5).map(a => (
                    <li key={a.id} className="flex flex-wrap justify-between gap-2" style={{ color: p.TEXT }}>
                        <span><strong className="font-medium">{a.fornecedor}</strong> · {a.tipo === 'integral' ? 'pagamento integral' : 'parcela'} · {dinheiro(a.valor)}</span>
                        <span style={{ color: a.diasRestantes < 0 ? p.RED : p.MUTED }}>
                            {a.diasRestantes < 0 ? 'Atrasado' : a.diasRestantes === 0 ? 'Vence hoje' : `Vence em ${a.diasRestantes} dia(s)`} · {dataBR(a.vencimento)}
                        </span>
                    </li>
                ))}
            </ul>
            {avisos.length > 5 && <p className="mt-1 text-xs" style={{ color: p.MUTED }}>Mais {avisos.length - 5} aviso(s) na lista de acordos.</p>}
        </aside>
    );
}

/** O topo das telas novas da Campanha: abas, título, ações e os avisos de vencimento. */
export function CabecalhoCampanha({ titulo, descricao, acoes }: { titulo: string; descricao?: string; acoes?: ReactNode }) {
    const { p } = usePaletas();

    return (
        <header className="space-y-4">
            <AbasCampanha />
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>{titulo}</h1>
                    {descricao && <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>{descricao}</p>}
                </div>
                {acoes && <div className="flex flex-wrap gap-2">{acoes}</div>}
            </div>
            <AvisosDeVencimento />
        </header>
    );
}
