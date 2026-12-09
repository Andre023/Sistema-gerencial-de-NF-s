/**
 * As classes da navbar, num lugar só.
 *
 * As cores são as da paleta do painel (lib/tema.ts: SURFACE, BORDER, TEXT,
 * MUTED, ACCENT), para a barra conversar com a fila logo abaixo dela — antes ela
 * misturava os cinzas do Tailwind com os da paleta, e o azul forte do botão do
 * usuário era a coisa mais chamativa da tela.
 *
 * É .tsx, e não .ts, de propósito: o Tailwind só procura classes em
 * resources/js/**\/*.tsx (tailwind.config.js). Num .ts estas classes não
 * entrariam no CSS e a barra sairia sem cor.
 */
export function estiloNav(isDark: boolean) {
    return isDark
        ? {
              barra: 'bg-[#161b22] border-[#21262d]',
              divisor: 'bg-[#30363d]',
              guia: 'border-[#30363d]',
              texto: 'text-[#e6edf3]',
              suave: 'text-[#7d8590]',
              logo: 'text-[#2f81f7]',
              linkInativo: 'text-[#7d8590] hover:text-[#e6edf3]',
              linkAtivo: 'text-[#e6edf3]',
              indicador: 'bg-[#2f81f7]',
              botao: 'text-[#7d8590] hover:text-[#e6edf3] hover:bg-[#e6edf3]/[.08] data-[open]:text-[#e6edf3] data-[open]:bg-[#e6edf3]/[.08]',
              foco: 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#2f81f7]',
              focoInterno: 'focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#2f81f7]',
              painel: 'bg-[#161b22] border border-[#30363d] shadow-[0_8px_24px_rgba(1,4,9,0.6)]',
              item: 'text-[#e6edf3] data-[focus]:bg-[#e6edf3]/[.08]',
              itemCelular: 'text-[#e6edf3] hover:bg-[#e6edf3]/[.06]',
              itemCelularAtivo: 'bg-[#2f81f7]/[.15] text-[#e6edf3]',
              subitemCelular: 'text-[#7d8590] hover:text-[#e6edf3] hover:bg-[#e6edf3]/[.06]',
          }
        : {
              barra: 'bg-white border-[#d0d7de]',
              divisor: 'bg-[#d8dee4]',
              guia: 'border-[#d8dee4]',
              texto: 'text-[#1f2328]',
              suave: 'text-[#656d76]',
              logo: 'text-[#0969da]',
              linkInativo: 'text-[#656d76] hover:text-[#1f2328]',
              linkAtivo: 'text-[#1f2328]',
              indicador: 'bg-[#0969da]',
              botao: 'text-[#656d76] hover:text-[#1f2328] hover:bg-[#1f2328]/[.06] data-[open]:text-[#1f2328] data-[open]:bg-[#1f2328]/[.06]',
              foco: 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0969da]',
              focoInterno: 'focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#0969da]',
              painel: 'bg-white border border-[#d0d7de] shadow-[0_8px_24px_rgba(140,149,159,0.2)]',
              item: 'text-[#1f2328] data-[focus]:bg-[#1f2328]/[.06]',
              itemCelular: 'text-[#1f2328] hover:bg-[#1f2328]/[.04]',
              itemCelularAtivo: 'bg-[#0969da]/[.08] text-[#0969da]',
              subitemCelular: 'text-[#656d76] hover:text-[#1f2328] hover:bg-[#1f2328]/[.04]',
          };
}

/**
 * O painel dos menus que abrem da barra (atalhos da fila e usuário).
 * Abre com escala + opacidade curtas, a partir da ponta de onde nasce; quem
 * desligou animação no sistema vê abrir de uma vez.
 */
export const animacaoPainel =
    'transition duration-150 ease-out data-[leave]:duration-75 data-[leave]:ease-in ' +
    'data-[closed]:opacity-0 data-[closed]:scale-95 motion-reduce:transition-none';

/** Setinha para baixo dos menus da barra (gira quando o menu abre). */
export function SetaMenu({ className = 'w-3.5 h-3.5' }: { className?: string }) {
    return (
        <svg className={`${className} transition-transform duration-150 ease-out group-data-[open]:rotate-180 motion-reduce:transition-none`}
            fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 9l-7 7-7-7" />
        </svg>
    );
}
