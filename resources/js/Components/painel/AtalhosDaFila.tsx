import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/react';
import { router } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { animacaoPainel, estiloNav, SetaMenu } from '@/Components/painel/estiloNav';

export interface Atalho { id: string; rotulo: string }

/**
 * Atalhos para as planilhas da página de notas.
 *
 * A página ficou longa: recebimento, pré-lote, devoluções, liberadas e
 * canceladas, uma embaixo da outra. Chegar nas canceladas era rolar a fila
 * inteira.
 *
 * Até 12/2026 eram cinco botões soltos na navbar, entre as abas. Disputavam
 * espaço com elas e, de 1024 a 1280px, apareciam cortados ("Dev", "Cancel").
 * Agora moram num menu que abre na setinha ao lado de "Notas": continuam a um
 * clique de qualquer tela, e a barra fica só com as telas.
 */
export const atalhosDaFila = (podeVerDevolucoes: boolean): Atalho[] => [
    { id: 'secao-recebimento', rotulo: 'Recebimento' },
    ...(podeVerDevolucoes ? [{ id: 'secao-devolucoes', rotulo: 'Devoluções' }] : []),
    { id: 'secao-pre-lote',    rotulo: 'Pré-lote' },
    { id: 'secao-liberadas',   rotulo: 'Liberadas' },
    { id: 'secao-canceladas',  rotulo: 'Canceladas' },
];

/**
 * Rola até a seção.
 *
 * Tenta suave e CONFERE se saiu do lugar. Nem todo navegador honra o
 * `behavior: 'smooth'` — onde ele não pega, o atalho ficava mudo: a pessoa
 * clicava e a tela não mexia. Quem desliga animação no sistema ("reduzir
 * movimento") cai no mesmo caso, e de propósito.
 */
const rolarAte = (alvo: HTMLElement) => {
    const antes = window.scrollY;

    alvo.scrollIntoView({ behavior: 'smooth', block: 'start' });

    setTimeout(() => {
        if (Math.abs(window.scrollY - antes) < 2) {
            alvo.scrollIntoView({ block: 'start' });
        }
    }, 250);
};

/** Se a seção não existe, a pessoa está noutra página: vai para a fila primeiro. */
export const irParaSecao = (id: string) => {
    const alvo = document.getElementById(id);

    if (alvo) {
        rolarAte(alvo);
        return;
    }

    router.visit(route('notas.index'), {
        onSuccess: () => {
            requestAnimationFrame(() => {
                const chegou = document.getElementById(id);
                if (chegou) rolarAte(chegou);
            });
        },
    });
};

/**
 * A setinha ao lado de "Notas" e o menu que ela abre.
 *
 * Menu do Headless UI: setas do teclado andam pelos itens, Esc fecha, e o foco
 * volta para a setinha. O painel é desenhado fora da barra (anchor), então a
 * rolagem horizontal da lista de abas não o corta.
 */
export default function AtalhosDaFila({ podeVerDevolucoes }: { podeVerDevolucoes: boolean }) {
    const { isDark } = useTheme();
    const e = estiloNav(isDark);

    return (
        <Menu>
            <MenuButton
                title="Ir para uma parte da fila"
                aria-label="Atalhos da fila de notas"
                className={`group -ml-1.5 flex h-7 w-6 shrink-0 items-center justify-center rounded-md transition-colors duration-150 ${e.botao} ${e.foco}`}
            >
                <SetaMenu />
            </MenuButton>

            <MenuItems
                anchor={{ to: 'bottom start', gap: 14, offset: -64 }}
                transition
                className={`z-50 w-44 origin-top-left rounded-lg p-1 focus:outline-none ${e.painel} ${animacaoPainel}`}
            >
                {atalhosDaFila(podeVerDevolucoes).map(a => (
                    <MenuItem key={a.id}>
                        <button
                            type="button"
                            onClick={() => irParaSecao(a.id)}
                            className={`flex w-full items-center rounded-md px-2.5 py-1.5 text-left text-sm ${e.item}`}
                        >
                            {a.rotulo}
                        </button>
                    </MenuItem>
                ))}
            </MenuItems>
        </Menu>
    );
}
