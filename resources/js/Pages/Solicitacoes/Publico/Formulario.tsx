import { FormEvent, useEffect } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { Campo, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { Contador, LayoutPublico } from '@/Components/solicitacoes/ui';
import { lembrarNome, nomeLembrado } from '@/lib/solicitacoes';

/**
 * O pedido a um setor. Sem login: o nome e o que precisa. Depois de enviar, a
 * pessoa vai para a página do pedido, com o link para acompanhar.
 */
export default function Formulario({ setor, tipos, conta }: {
    setor: { nome: string; slug: string };
    tipos: { id: number; nome: string }[];
    conta: { nome: string } | null;
}) {
    const { p } = usePaletas();
    const form = useForm({ nome: conta?.nome ?? '', tipo: '', descricao: '', website: '' });

    useEffect(() => {
        if (!conta && !form.data.nome) form.setData('nome', nomeLembrado());
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        lembrarNome(form.data.nome);
        form.post(route('solicitacoes.publico.enviar', setor.slug));
    };

    return (
        <LayoutPublico titulo={`Pedido para ${setor.nome}`}>
            <Link href={route('solicitacoes.publico.setores')} className="inline-block text-sm" style={{ color: p.MUTED }}>‹ Outros setores</Link>
            <Cartao>
                <p className="text-xs font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>Pedido para</p>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>{setor.nome}</h1>

                <form onSubmit={enviar} className="mt-5 space-y-4" noValidate>
                    <Campo rotulo="Seu nome" erro={form.errors.nome}
                        dica={conta ? 'Você está conectado no sistema: o pedido também fica em “Meus pedidos”.' : undefined}>
                        <input value={form.data.nome} onChange={e => form.setData('nome', e.target.value)} autoComplete="name" maxLength={80}
                            className={classeEntrada} style={estiloEntrada(p, !!form.errors.nome)} />
                    </Campo>

                    {tipos.length > 0 && (
                        <Campo rotulo="O que é?" erro={form.errors.tipo}>
                            <select value={form.data.tipo} onChange={e => form.setData('tipo', e.target.value)}
                                className={classeEntrada} style={estiloEntrada(p, !!form.errors.tipo)}>
                                <option value="">Escolha</option>
                                {tipos.map(t => <option key={t.id} value={t.id}>{t.nome}</option>)}
                                <option value="outro">Outro assunto</option>
                            </select>
                        </Campo>
                    )}

                    <Campo rotulo="O que você precisa?" erro={form.errors.descricao}>
                        <textarea value={form.data.descricao} onChange={e => form.setData('descricao', e.target.value)} rows={6} maxLength={2000}
                            placeholder="Conte com detalhes: produto, código, loja, quantidade… o que ajudar o setor a resolver sem precisar te procurar."
                            className={classeEntrada} style={estiloEntrada(p, !!form.errors.descricao)} />
                        <Contador atual={form.data.descricao.length} maximo={2000} />
                    </Campo>

                    {/* Campo-isca: escondido de pessoas; robô costuma preencher. */}
                    <div aria-hidden className="absolute -left-[9999px] h-0 w-0 overflow-hidden">
                        <label>Site <input tabIndex={-1} autoComplete="off" value={form.data.website} onChange={e => form.setData('website', e.target.value)} /></label>
                    </div>

                    <button type="submit" disabled={form.processing}
                        className="w-full rounded-md px-3 py-2.5 text-sm font-semibold text-white disabled:opacity-60 sm:w-auto sm:px-6"
                        style={{ background: p.ACCENT }}>
                        {form.processing ? 'Enviando…' : 'Enviar pedido'}
                    </button>
                    <p className="text-xs" style={{ color: p.MUTED }}>Depois de enviar, você recebe um link para ver se o pedido já foi feito.</p>
                </form>
            </Cartao>
        </LayoutPublico>
    );
}
