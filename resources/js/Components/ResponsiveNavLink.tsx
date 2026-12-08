import { InertiaLinkProps, Link } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { estiloNav } from '@/Components/painel/estiloNav';

/**
 * Item do menu do celular. Segue o tema (claro/escuro) como o resto do painel e
 * tem altura de dedo (48px), não de ponteiro do mouse.
 *
 * O item ativo é marcado pelo fundo levemente azulado, e não por uma faixa
 * grossa na lateral: a faixa pesava mais que o próprio texto.
 */
export default function ResponsiveNavLink({
    active = false,
    className = '',
    children,
    ...props
}: InertiaLinkProps & { active?: boolean }) {
    const { isDark } = useTheme();
    const e = estiloNav(isDark);

    return (
        <Link
            {...props}
            aria-current={active ? 'page' : undefined}
            className={`flex w-full min-h-[48px] items-center rounded-md px-3 text-base font-medium transition-colors duration-150 ${active ? e.itemCelularAtivo : e.itemCelular} ${e.focoInterno} ${className}`}
        >
            {children}
        </Link>
    );
}
