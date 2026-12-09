import FormularioDeNota, { Loja, NotaTela } from '@/Components/notas/FormularioDeNota';
import { Comprador } from '@/lib/campanha/acordos';

/**
 * Nota da Campanha de aniversário: à mão ou pela DANFE, com o valor total da
 * nota e o acordo que ela abate. Veio do Hiper Compras (PurchaseForm com
 * campaign); o formulário é o mesmo da Padaria.
 */
export default function Nota({ nota, lojas, compradores }: { nota: NotaTela | null; lojas: Loja[]; compradores: Comprador[] }) {
    return <FormularioDeNota modo="campanha" nota={nota} lojas={lojas} compradores={compradores} />;
}
