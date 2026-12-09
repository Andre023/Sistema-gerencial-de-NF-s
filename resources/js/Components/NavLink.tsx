import { InertiaLinkProps, Link } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { estiloNav } from '@/Components/painel/estiloNav';

/**
 * Aba da navbar.
 *
 * Ocupa a altura inteira da barra, e a marca da aba ativa é um traço colado na
 * borda de baixo — onde a barra encontra a página. Antes o traço ficava no meio
 * da altura, sob o texto, e a aba ativa não parecia ligada à tela aberta.
 *
 * O peso do texto não muda entre ativa e inativa: mudar o peso muda a largura,
 * e as abas vizinhas andariam a cada clique.
 */
export default function NavLink({
    active = false,
    className = '',
    children,
    ...props
}: InertiaLinkProps & { active: boolean }) {
    const { isDark } = useTheme();
    const e = estiloNav(isDark);

    return (
        <Link
            {...props}
            aria-current={active ? 'page' : undefined}
            className={`relative inline-flex h-16 shrink-0 items-center rounded-md px-2.5 text-sm font-medium transition-colors duration-150 ${e.focoInterno} ${active ? e.linkAtivo : e.linkInativo} ${className}`}
        >
            {children}
            <span
                aria-hidden="true"
                className={`absolute inset-x-2.5 bottom-0 h-0.5 rounded-t-full transition-opacity duration-150 ${e.indicador} ${active ? 'opacity-100' : 'opacity-0'}`}
            />
        </Link>
    );
}
