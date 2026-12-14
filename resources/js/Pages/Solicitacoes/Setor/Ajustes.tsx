import { useForm } from '@inertiajs/react';
import { Cartao, usePaletas } from '@/Components/padaria/ui';
import LayoutDoSetor, { SetorDoPainel } from '@/Components/solicitacoes/LayoutDoSetor';
import { BotaoCopiar } from '@/Components/solicitacoes/ui';
import { FORMATO_ERP } from '@/lib/solicitacoes';
import { Item, Lista, ListaDePessoas, NovoItem, PessoaDaLista, RotasDePessoas } from '@/Components/solicitacoes/ListasDoSetor';

/**
 * O que o setor arruma sozinho: quem trabalha nele e os tipos de pedido do
 * formulário. Nada se apaga: quem sai da lista fica guardado, para o histórico
 * continuar dizendo quem fez cada pedido.
 *
 * Cada pessoa da lista pode ser ligada à conta dela no sistema: ao digitar o
 * nome aparecem as contas com nome parecido. Conta que já está em algum setor
 * não aparece, e quem sai da lista solta a conta. A mesma lista está em
 * Configurações › Pessoas dos setores, para o administrador (ListasDoSetor).
 *
 * Um tipo de pedido pode usar o formato do ERP: a descrição vira a lista
 * código;quantidade no tamanho do ERP, e a fila filtrada por esse tipo baixa o
 * .txt para mandar ao ERP.
 */

interface TipoDaLista extends Item { erp: boolean }

const ROTAS_DO_SETOR = (): RotasDePessoas => ({
    criar: route('solicitacoes.setor.pessoas.store'),
    atualizar: id => route('solicitacoes.setor.pessoas.update', id),
    ligar: id => route('solicitacoes.setor.pessoas.conta', id),
    soltar: id => route('solicitacoes.setor.pessoas.conta.destroy', id),
    contas: route('solicitacoes.setor.contas'),
});

export default function Ajustes({ setor, pessoas, tipos }: { setor: SetorDoPainel; pessoas: PessoaDaLista[]; tipos: TipoDaLista[] }) {
    const { p } = usePaletas();

    return (
        <LayoutDoSetor setor={setor} titulo="Ajustes">
            <header>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Ajustes do setor</h1>
                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Quem trabalha no setor e os tipos de pedido. A senha do setor é trocada pelo administrador do sistema.</p>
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
                <ListaDePessoas pessoas={pessoas} rotas={ROTAS_DO_SETOR()} />
                <Lista
                    titulo="Tipos de pedido"
                    explicacao="Aparecem como opções no formulário de quem pede (sempre com a opção “Outro”). Sem tipos, a pessoa só descreve o que precisa. Tipo com o formato do ERP (ex.: Acerto de estoque) pede os itens como código;quantidade e sai num .txt para o ERP."
                    itens={tipos}
                    formulario={<NovoTipo />}
                    vazio="Nenhum tipo cadastrado: o formulário pede só a descrição."
                    rotaAtualizar={id => route('solicitacoes.setor.tipos.update', id)}
                    sair="Tirar do formulário"
                    voltar="Voltar ao formulário"
                    tituloInativos="Fora do formulário"
                    detalhe={t => t.erp && (
                        <span className="block text-xs" style={{ color: p.MUTED }}>
                            Formato do ERP: um item por linha, <span className="font-mono">{FORMATO_ERP}</span>. Filtrada por este tipo, a fila baixa o .txt.
                        </span>
                    )}
                    acoes={(t, enviar) => (
                        <button type="button" onClick={() => enviar('patch', route('solicitacoes.setor.tipos.update', t.id), { erp: !t.erp })}
                            className="rounded-md px-2 py-1 text-xs font-medium" style={{ color: t.erp ? p.MUTED : p.ACCENT }}
                            title={t.erp ? 'A descrição volta a ser texto livre. Os pedidos que já existem não mudam.' : 'A descrição vira a lista código;quantidade, completada com zeros, e a fila baixa o .txt para o ERP.'}>
                            {t.erp ? 'Tirar o formato do ERP' : 'Usar o formato do ERP'}
                        </button>
                    )}
                />
            </div>
        </LayoutDoSetor>
    );
}

function NovoTipo() {
    const form = useForm({ tipo: '' });

    return (
        <NovoItem valor={form.data.tipo} onChange={v => form.setData('tipo', v)} rotulo="Novo tipo, ex.: Acerto de estoque"
            erro={form.errors.tipo} ocupado={form.processing}
            onEnviar={() => form.post(route('solicitacoes.setor.tipos.store'), { preserveScroll: true, onSuccess: () => form.reset() })} />
    );
}
