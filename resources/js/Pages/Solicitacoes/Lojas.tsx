import { FormEvent, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CaminhoDaPagina } from '@/Components/solicitacoes/Caminho';
import { Botao, Campo, Cartao, classeEntrada, estiloEntrada, Pagina, usePaletas, Vazio } from '@/Components/padaria/ui';
import Icone from '@/Components/painel/Icone';
import { LOJA } from '@/Components/solicitacoes/ui';

/**
 * Solicitações › Lojas (só o administrador): as lojas que o formulário de
 * pedido oferece, pelo número. É um cadastro só das Solicitações: as lojas da
 * Padaria não aparecem aqui, e mexer aqui não muda a Padaria.
 *
 * Desativar tira a loja do formulário (dá para voltar); apagar tira de vez.
 * Os pedidos já feitos não mudam: cada um guarda o número das lojas que
 * escolheu.
 */

interface LojaDaLista { id: number; numero: number; ativa: boolean }

export default function Lojas({ lojas }: { lojas: LojaDaLista[] }) {
    const { p } = usePaletas();
    const form = useForm({ numero: '' });
    const [mexendo, setMexendo] = useState<number | null>(null);
    const [apagando, setApagando] = useState<number | null>(null);
    const ativas = lojas.filter(l => l.ativa).length;

    const adicionar = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('solicitacoes.lojas.store'), { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const alternar = (l: LojaDaLista) => {
        setMexendo(l.id);
        router.patch(route('solicitacoes.lojas.update', l.id), { ativa: !l.ativa }, { preserveScroll: true, onFinish: () => setMexendo(null) });
    };
    const apagar = (l: LojaDaLista) => {
        setMexendo(l.id);
        router.delete(route('solicitacoes.lojas.destroy', l.id), { preserveScroll: true, onFinish: () => { setMexendo(null); setApagando(null); } });
    };

    return (
        <AuthenticatedLayout header={
            <CaminhoDaPagina passos={[{ rotulo: 'Solicitações', href: route('solicitacoes.index') }, { rotulo: 'Lojas' }]} />
        }>
            <Head title="Lojas das solicitações" />
            <Pagina largo>
                <header>
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Lojas das solicitações</h1>
                    <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                        As lojas que aparecem no pedido, em “Para qual loja?”. Esta lista é só das Solicitações: não mexe nas lojas da Padaria. Desativar tira a loja do formulário (dá para voltar depois); os pedidos já feitos continuam com as lojas que tinham.
                    </p>
                </header>

                <div className="grid gap-5 lg:grid-cols-[20rem_minmax(0,1fr)]">
                    <Cartao titulo="Cadastrar loja">
                        <form onSubmit={adicionar} className="space-y-3" noValidate>
                            <Campo rotulo="Número da loja" erro={form.errors.numero}>
                                <input value={form.data.numero} onChange={e => form.setData('numero', e.target.value.replace(/\D/g, '').slice(0, 4))}
                                    inputMode="numeric" placeholder="Ex.: 3" className={classeEntrada} style={estiloEntrada(p, !!form.errors.numero)} />
                            </Campo>
                            <Botao primario type="submit" disabled={form.processing || !form.data.numero}>
                                {form.processing ? 'Cadastrando…' : 'Cadastrar loja'}
                            </Botao>
                        </form>
                    </Cartao>

                    <Cartao titulo="Lojas cadastradas" detalhe={`${ativas} no formulário${lojas.length > ativas ? ` · ${lojas.length - ativas} desativada(s)` : ''}`} semPadding>
                        {lojas.length === 0 ? (
                            <Vazio>Nenhuma loja cadastrada: o formulário não pergunta a loja.</Vazio>
                        ) : (
                            <ul>
                                {lojas.map(l => (
                                    <li key={l.id} className="flex flex-wrap items-center gap-3 px-4 py-3" style={{ borderTop: `1px solid ${p.BORDER}` }}>
                                        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg" style={{ background: p.BG, color: l.ativa ? p.TEXT : p.MUTED }}>
                                            <Icone path={LOJA} className="h-[18px] w-[18px]" />
                                        </span>
                                        <span className="min-w-[5rem] text-sm font-semibold tabular-nums" style={{ color: l.ativa ? p.TEXT : p.MUTED }}>Loja {l.numero}</span>
                                        <span className="rounded-full px-2 py-0.5 text-xs font-medium"
                                            style={{ background: (l.ativa ? p.GREEN : p.MUTED) + '1f', color: l.ativa ? p.GREEN : p.MUTED }}>
                                            {l.ativa ? 'No formulário' : 'Desativada'}
                                        </span>
                                        <span className="ml-auto flex flex-wrap items-center gap-2">
                                            {apagando === l.id ? (
                                                <>
                                                    <span className="text-xs" style={{ color: p.MUTED }}>Apagar a loja {l.numero}?</span>
                                                    <Botao perigo disabled={mexendo === l.id} onClick={() => apagar(l)}>Apagar</Botao>
                                                    <Botao disabled={mexendo === l.id} onClick={() => setApagando(null)}>Cancelar</Botao>
                                                </>
                                            ) : (
                                                <>
                                                    <Botao disabled={mexendo === l.id} onClick={() => alternar(l)}>{l.ativa ? 'Desativar' : 'Ativar'}</Botao>
                                                    <Botao perigo disabled={mexendo === l.id} onClick={() => setApagando(l.id)}>Apagar</Botao>
                                                </>
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Cartao>
                </div>
            </Pagina>
        </AuthenticatedLayout>
    );
}
