import { FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { Campo, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import { useQuemEsta } from '@/Components/solicitacoes/ui';

/**
 * Entrar com o perfil do setor. A senha é do SETOR, não de uma pessoa: todo
 * mundo do setor usa a mesma, e quem está fazendo cada pedido se escolhe na fila.
 */
export default function Entrar({ setores, escolhido }: { setores: { id: number; nome: string; slug: string }[]; escolhido: string | null }) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    const inicial = setores.find(s => s.slug === escolhido)?.id ?? (setores.length === 1 ? setores[0].id : '');
    const form = useForm<{ setor: number | ''; senha: string; lembrar: boolean }>({ setor: inicial, senha: '', lembrar: true });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('solicitacoes.setor.autenticar'), { onFinish: () => form.reset('senha') });
    };

    return (
        <LayoutPublico titulo="Entrar como setor" largura="max-w-md" caminho={[...inicioDoCaminho(temConta), { rotulo: 'Entrar como setor' }]}>
            <Cartao>
                <h1 className="text-lg font-semibold" style={{ color: p.TEXT }}>Entrar como setor</h1>
                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>
                    Use a senha que o seu setor recebeu. Ela é do setor, e não de uma pessoa: na fila você escolhe quem está fazendo cada pedido.
                </p>

                {setores.length === 0 ? (
                    <p className="mt-5 text-sm" style={{ color: p.MUTED }}>Ainda não há setores cadastrados. Quem cria é o administrador do sistema.</p>
                ) : (
                    <form onSubmit={enviar} className="mt-5 space-y-4">
                        <Campo rotulo="Setor" erro={form.errors.setor}>
                            <select value={form.data.setor} onChange={e => form.setData('setor', e.target.value ? Number(e.target.value) : '')}
                                className={classeEntrada} style={estiloEntrada(p, !!form.errors.setor)} required>
                                <option value="">Escolha o setor</option>
                                {setores.map(s => <option key={s.id} value={s.id}>{s.nome}</option>)}
                            </select>
                        </Campo>
                        <Campo rotulo="Senha do setor" erro={form.errors.senha}>
                            <input type="password" value={form.data.senha} onChange={e => form.setData('senha', e.target.value)}
                                autoComplete="current-password" className={classeEntrada} style={estiloEntrada(p, !!form.errors.senha)} required />
                        </Campo>
                        <label className="flex items-center gap-2 text-sm" style={{ color: p.TEXT }}>
                            <input type="checkbox" checked={form.data.lembrar} onChange={e => form.setData('lembrar', e.target.checked)} className="rounded" />
                            Manter conectado neste computador
                        </label>
                        <button type="submit" disabled={form.processing}
                            className="w-full rounded-md px-3 py-2.5 text-sm font-semibold text-white disabled:opacity-60"
                            style={{ background: p.ACCENT }}>
                            {form.processing ? 'Entrando…' : 'Entrar'}
                        </button>
                    </form>
                )}
            </Cartao>
            <p className="text-center text-sm" style={{ color: p.MUTED }}>
                Quer só fazer um pedido? <Link href={route('solicitacoes.publico.setores')} className="font-medium" style={{ color: p.ACCENT }}>Não precisa entrar</Link>.
            </p>
        </LayoutPublico>
    );
}
