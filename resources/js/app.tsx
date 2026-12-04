import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/react';
import { sincronizarTiposCard } from '@/lib/tema';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { configureEcho } from '@laravel/echo-react';
import { ThemeProvider } from '@/Contexts/ThemeContext';

configureEcho({
    broadcaster: 'reverb',
});

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.tsx`,
            import.meta.glob('./Pages/**/*.tsx'),
        ),
    setup({ el, App, props }) {
        // Nome e cor dos tipos de card (Configurações › Tipos de card) antes
        // de a página desenhar — e de novo a cada página que trouxer a lista.
        sincronizarTiposCard((props.initialPage.props as any).tiposCard);
        router.on('navigate', e => sincronizarTiposCard((e.detail.page.props as any).tiposCard));

        /*
         * 419 = a sessão expirou e o token CSRF da página não vale mais.
         *
         * Sem isto o Inertia abre a resposta crua numa janela por cima da tela
         * ("419 | Page Expired", quase toda branca) e a pessoa só sai com F5.
         * Recarregar é exatamente o que o F5 faz: quem ainda está logado volta
         * para a mesma tela com token novo; quem não está cai no login.
         */
        router.on('invalid', e => {
            if (e.detail.response.status === 419) {
                e.preventDefault();
                window.location.reload();
            }
        });

        const root = createRoot(el);
        root.render(
            <ThemeProvider>
                <App {...props} />
            </ThemeProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});
