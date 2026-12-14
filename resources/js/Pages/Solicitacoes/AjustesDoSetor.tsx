import { Head, Link, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Cartao, Pagina, usePaletas } from '@/Components/padaria/ui';
import { SetorDoPainel } from '@/Components/solicitacoes/LayoutDoSetor';
import { CaminhoDaPagina } from '@/Components/solicitacoes/Caminho';
import { BotaoCopiar } from '@/Components/solicitacoes/ui';
import { FORMATO_ERP } from '@/lib/solicitacoes';
import { Item, Lista, ListaDePessoas, NovoItem, PessoaDaLista, RotasDePessoas } from '@/Components/solicitacoes/ListasDoSetor';

/**
 * Solicitações › Setores e senhas › Ajustes (só o administrador do sistema):
 * quem trabalha no setor e os tipos de pedido do formulário. Quem entra com a
 * senha do setor não vê esta tela, só a fila. Nada se apaga: quem sai da lista
 * fica guardado, para o histórico continuar dizendo quem fez cada pedido.
 *
 * Cada pessoa da lista pode ser ligada à conta dela no sistema: ao digitar o
 * nome aparecem as contas com nome parecido. Conta que já está em algum setor
 * não aparece, e quem sai da lista solta a conta. É a mesma lista de
 * Configurações › Pessoas dos setores, com as mesmas rotas (ListasDoSetor).
 *
 * Um tipo de pedido pode usar o formato do ERP: a descrição vira a lista
 * código;quantidade no tamanho do ERP, e a fila filtrada por esse tipo baixa o
 * .txt para mandar ao ERP.
 */

interface TipoDaLista extends Item { erp: boolean }

const rotasDoSetor = (setorId: number): RotasDePessoas => ({
    criar: route('configuracoes.pessoas-setores.pessoas.store', setorId),
    atualizar: id => route('configuracoes.pessoas-setores.pessoas.update', id),
    ligar: id => route('configuracoes.pessoas-setores.pessoas.conta', id),
    soltar: id => route('configuracoes.pessoas-setores.pessoas.conta.destroy', id),
    contas: route('configuracoes.pessoas-setores.contas'),
});

export default function AjustesDoSetor({ setor, pessoas, tipos }: { setor: SetorDoPainel; pessoas: PessoaDaLista[]; tipos: TipoDaLista[] }) {
    const { p } = usePaletas();

    return (
        <AuthenticatedLayout header={
            <CaminhoDaPagina passos={[
                { rotulo: 'Solicitações', href: route('solicitacoes.index') },
                { rotulo: 'Setores e senhas', href: route('solicitacoes.setores.index') },
                { rotulo: `Ajustes · ${setor.nome}` },
            ]} />
        }>
            <Head title={`Ajustes · ${setor.nome}`} />
            <Pagina largo>
                <header>
                    <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Ajustes do setor {setor.nome}</h1>
                    <p className="mt-1 max-w-3xl text-sm" style={{ color: p.MUTED }}>
                        Quem trabalha no setor e os tipos de pedido. Só o administrador do sistema vê esta tela: quem entra com a senha do setor vê só a fila.
                        {' '}Para trocar a senha: <Link href={route('solicitacoes.setores.index')} className="font-medium underline" style={{ color: p.ACCENT }}>Setores e senhas</Link>.
                    </p>
                </header>

                <Cartao titulo="Link para pedir ao setor">
                    <p className="text-sm" style={{ color: p.MUTED }}>Quem tem este link faz um pedido sem login: diz o nome, a prioridade e, se quiser, quem do setor precisa atender. Depois recebe outro link para acompanhar.</p>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <code className="min-w-0 flex-1 truncate rounded-md px-3 py-2 text-sm" style={{ background: p.BG, color: p.TEXT, border: `1px solid ${p.BORDER}` }}>{setor.link}</code>
                        <BotaoCopiar texto={setor.link} primario />
                        <a href={setor.link} target="_blank" rel="noreferrer" className="rounded-md px-3 py-2 text-sm font-medium" style={{ color: p.ACCENT }}>Abrir</a>
                    </div>
                </Cartao>

                <div className="grid gap-5 lg:grid-cols-2">
                    <ListaDePessoas pessoas={pessoas} rotas={rotasDoSetor(setor.id)} />
                    <Lista
                        titulo="Tipos de pedido"
                        explicacao="Aparecem como opções no formulário de quem pede (sempre com a opção “Outro”). Sem tipos, a pessoa só descreve o que precisa. Tipo com o formato do ERP (ex.: Acerto de estoque) pede os itens como código;quantidade e sai num .txt para o ERP."
                        itens={tipos}
                        formulario={<NovoTipo setorId={setor.id} />}
                        vazio="Nenhum tipo cadastrado: o formulário pede só a descrição."
                        rotaAtualizar={id => route('solicitacoes.setores.tipos.update', [setor.id, id])}
                        sair="Tirar do formulário"
                        voltar="Voltar ao formulário"
                        tituloInativos="Fora do formulário"
                        detalhe={t => t.erp && (
                            <span className="block text-xs" style={{ color: p.MUTED }}>
                                Formato do ERP: um item por linha, <span className="font-mono">{FORMATO_ERP}</span>. Filtrada por este tipo, a fila baixa o .txt.
                            </span>
                        )}
                        acoes={(t, enviar) => (
                            <button type="button" onClick={() => enviar('patch', route('solicitacoes.setores.tipos.update', [setor.id, t.id]), { erp: !t.erp })}
                                className="rounded-md px-2 py-1 text-xs font-medium" style={{ color: t.erp ? p.MUTED : p.ACCENT }}
                                title={t.erp ? 'A descrição volta a ser texto livre. Os pedidos que já existem não mudam.' : 'A descrição vira a lista código;quantidade, completada com zeros, e a fila baixa o .txt para o ERP.'}>
                                {t.erp ? 'Tirar o formato do ERP' : 'Usar o formato do ERP'}
                            </button>
                        )}
                    />
                </div>
            </Pagina>
        </AuthenticatedLayout>
    );
}

function NovoTipo({ setorId }: { setorId: number }) {
    const form = useForm({ tipo: '' });

    return (
        <NovoItem valor={form.data.tipo} onChange={v => form.setData('tipo', v)} rotulo="Novo tipo, ex.: Acerto de estoque"
            erro={form.errors.tipo} ocupado={form.processing}
            onEnviar={() => form.post(route('solicitacoes.setores.tipos.store', setorId), { preserveScroll: true, onSuccess: () => form.reset() })} />
    );
}
