import { Link, usePage } from '@inertiajs/react';
import { Palette } from '@/lib/tema';
import { Permissoes } from '@/types';

/**
 * As telas da área Cadastro de produtos. Fichas é de todos com a área; Painel
 * e Formulário só do admin. Mora no topo da página, e não na navbar: a barra
 * fica com as áreas, e a área cuida das telas dela.
 */
export default function AbasCadastro({ atual, p }: { atual: 'fichas' | 'painel' | 'formulario'; p: Pick<Palette, 'ACCENT' | 'MUTED'> }) {
    const can = (usePage().props as unknown as { auth: { can: Permissoes } }).auth.can;
    const abas = [
        { id: 'fichas', rotulo: 'Fichas recebidas', rota: 'cadastro.fichas', mostra: true },
        { id: 'painel', rotulo: 'Painel', rota: 'cadastro.painel', mostra: can.gerenciarCadastro },
        { id: 'formulario', rotulo: 'Formulário', rota: 'cadastro.formulario', mostra: can.gerenciarCadastro },
    ].filter(a => a.mostra);

    if (abas.length < 2) return null;

    return (
        <nav className="flex gap-1 overflow-x-auto scrollbar-oculta" aria-label="Telas do Cadastro de produtos">
            {abas.map(a => {
                const ativa = a.id === atual;
                return (
                    <Link key={a.id} href={route(a.rota)} aria-current={ativa ? 'page' : undefined}
                        className="shrink-0 rounded-md px-3 py-1.5 text-sm font-medium transition"
                        style={ativa ? { background: p.ACCENT + '1a', color: p.ACCENT } : { color: p.MUTED }}>
                        {a.rotulo}
                    </Link>
                );
            })}
        </nav>
    );
}
