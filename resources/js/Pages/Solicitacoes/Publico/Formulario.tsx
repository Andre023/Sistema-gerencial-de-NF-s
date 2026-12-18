import { Cartao, usePaletas } from '@/Components/padaria/ui';
import { useQuemEsta } from '@/Components/solicitacoes/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import FormularioDoPedido, { DadosDoFormulario } from '@/Components/solicitacoes/FormularioDoPedido';

/**
 * O pedido a um setor. Sem login: o nome, o que precisa e a prioridade; se o
 * setor tem a lista de pessoas, dá para escolher quem precisa atender. As
 * lojas do pedido (uma, várias ou todas, pelo número) são obrigatórias quando
 * há lojas no cadastro de Solicitações › Lojas. Depois de enviar, a pessoa vai para a página do pedido, com o
 * link para acompanhar.
 *
 * No computador conectado com a senha de um setor, o formulário pergunta
 * primeiro "Quem está pedindo?" (as pessoas desse setor): o pedido entra em
 * "Feitos pelo setor", no painel do setor, com o nome de quem pediu. Escolher
 * a pessoa preenche "Seu nome". Quem pediu da última vez neste computador vem
 * primeiro, mas ninguém vem marcado: o computador é dividido.
 *
 * Tipo com o formato do ERP (ex.: "Acerto de estoque"): a descrição vira a
 * lista de itens, um por linha, código;quantidade. A prévia mostra como cada
 * linha vai para o setor, completada com zeros (00000000000000;0000000.000),
 * e o que precisa de correção. Quem confere de verdade é o servidor.
 *
 * O formulário em si é o FormularioDoPedido (o mesmo da janela "Novo pedido"
 * da tela de Solicitações, com a conta).
 */
export default function Formulario(props: DadosDoFormulario) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    const { setor } = props;

    return (
        <LayoutPublico titulo={`Pedido para ${setor.nome}`} caminho={[...inicioDoCaminho(temConta, true), { rotulo: setor.nome }]}>
            <Cartao>
                <p className="text-xs font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>Pedido para</p>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>{setor.nome}</h1>
                <div className="mt-5"><FormularioDoPedido {...props} /></div>
            </Cartao>
        </LayoutPublico>
    );
}
