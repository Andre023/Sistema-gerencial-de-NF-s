import FormularioDeNota, { Loja, NotaTela } from '@/Components/notas/FormularioDeNota';

/**
 * Nota de compra da Padaria: lançar à mão ou importar a DANFE em PDF, e
 * editar (admin). O formulário é o mesmo da Campanha de aniversário
 * (Components/notas/FormularioDeNota), aqui com o tipo de compra.
 */
export default function Compra({ compra, lojas, tipos }: { compra: NotaTela | null; lojas: Loja[]; tipos: string[] }) {
    return <FormularioDeNota modo="padaria" nota={compra} lojas={lojas} tipos={tipos} />;
}
