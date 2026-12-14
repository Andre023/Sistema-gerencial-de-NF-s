import { Link } from '@inertiajs/react';
import { usePaletas } from '@/Components/padaria/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import { useQuemEsta } from '@/Components/solicitacoes/ui';

/** Fazer um pedido: primeiro, a qual setor. */
export default function Setores({ setores }: { setores: { nome: string; slug: string }[] }) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();

    return (
        <LayoutPublico titulo="Fazer um pedido" caminho={temConta ? [...inicioDoCaminho(true), { rotulo: 'Fazer um pedido' }] : [{ rotulo: 'Solicitações' }]}>
            <header>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Fazer um pedido</h1>
                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Escolha o setor que vai atender. Você só precisa dizer o seu nome e o que precisa.</p>
            </header>

            {setores.length === 0 ? (
                <p className="rounded-xl px-4 py-10 text-center text-sm" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}`, color: p.MUTED }}>
                    Nenhum setor está recebendo pedidos por aqui ainda.
                </p>
            ) : (
                <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {setores.map(s => (
                        <li key={s.slug}>
                            <Link href={route('solicitacoes.publico.formulario', s.slug)}
                                className="flex h-full items-center justify-between gap-3 rounded-xl px-4 py-4 transition-colors hover:opacity-90 focus-visible:outline focus-visible:outline-2"
                                style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                                <span className="text-sm font-semibold" style={{ color: p.TEXT }}>{s.nome}</span>
                                <span aria-hidden className="text-lg" style={{ color: p.MUTED }}>›</span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}

            <p className="text-sm" style={{ color: p.MUTED }}>
                Trabalha num desses setores? <Link href={route('solicitacoes.setor.entrar')} className="font-medium" style={{ color: p.ACCENT }}>Entrar como setor</Link>
            </p>
        </LayoutPublico>
    );
}
