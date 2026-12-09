import ApplicationLogo from '@/Components/ApplicationLogo';
import Dropdown from '@/Components/Dropdown';
import NavLink from '@/Components/NavLink';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink';
import OnlineSidebar from '@/Components/OnlineSidebar';
import SinoNotificacoes from '@/Components/painel/SinoNotificacoes';
import NotificacoesProvider from '@/Components/painel/NotificacoesProvider';
import ChatProvider from '@/Components/chat/ChatProvider';
import AtalhosDaFila from '@/Components/painel/AtalhosDaFila';
import Avatar from '@/Components/painel/Avatar';
import { Link, usePage, router } from '@inertiajs/react';
import { PropsWithChildren, ReactNode, useState, useEffect, useRef, useCallback } from 'react';
import { User, Permissoes, ConfigTipoCard } from '@/types';
import { useTheme } from '@/Contexts/ThemeContext';
import { sincronizarTiposCard } from '@/lib/tema';

interface FlashMessage {
    sucesso?: string;
    erro?: string;
}

// ── Ícone Sol ──────────────────────────────────────────────────────────────────
function IconeSol() {
    return (
        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2}
                d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707M17.657 17.657l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z" />
        </svg>
    );
}

/**
 * Está em alguma seção de Configurações?
 *
 * Três famílias de rota, porque duas seções guardaram o nome antigo quando
 * mudaram de casa: Usuários (usuarios.*) e Matriz/Filial (fornecedores.*).
 */
const emConfiguracoes = () =>
    route().current('configuracoes.*') || route().current('usuarios.*') || route().current('fornecedores.*');

// ── Ícone Lua ──────────────────────────────────────────────────────────────────
function IconeLua() {
    return (
        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2}
                d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
        </svg>
    );
}

export default function AuthenticatedLayout({
    header,
    children,
}: PropsWithChildren<{ header?: ReactNode }>) {
    const { auth, flash, tiposCard } = usePage().props as { auth: { user: User; can: Permissoes }; flash?: FlashMessage; tiposCard?: ConfigTipoCard[] };
    // Nome e cor de cada tipo de card, de Configurações › Tipos de card. Antes
    // de desenhar qualquer coisa: a página inteira lê os mapas do tema.
    sincronizarTiposCard(tiposCard);
    const user = auth.user;
    const can = auth.can;
    const { isDark, toggleTheme } = useTheme();

    const [showingNavDropdown, setShowingNavDropdown] = useState(false);
    const [flashMsg, setFlashMsg] = useState<FlashMessage | null>(null);

    /*
     * O relógio do toast, guardado FORA do efeito.
     *
     * Antes ele era uma variável dentro do efeito do `flash`, apagada na
     * limpeza — e era esse o bug do card verde que não saía da tela.
     *
     * O `flash` é `Inertia::always()`, então volta em TODA resposta, e volta
     * vazio quando a resposta não traz recado. Quando isso acontecia com um
     * toast na tela, o React rodava a limpeza (matando o relógio) e em seguida
     * o corpo do efeito, que não fazia nada por não haver mensagem. Resultado:
     * ninguém mais mandava o toast embora, e ele ficava lá até a pessoa
     * recarregar a página.
     *
     * Bastava qualquer navegação nos 4 segundos seguintes ao aviso — inclusive
     * a atualização automática disparada por outra pessoa mexendo numa nota.
     * Por isso aparecia "sozinho", sem ninguém conseguir reproduzir.
     */
    const relogioDoToast = useRef<number | null>(null);

    /** Mostra o aviso e reinicia a contagem, venha ele de onde vier. */
    const mostrarAviso = useCallback((msg: FlashMessage) => {
        if (!msg?.sucesso && !msg?.erro) return;

        setFlashMsg(msg);

        // Reinicia: um aviso novo merece os 4 segundos inteiros, e não o resto
        // do tempo do anterior.
        if (relogioDoToast.current !== null) clearTimeout(relogioDoToast.current);
        relogioDoToast.current = window.setTimeout(() => {
            setFlashMsg(null);
            relogioDoToast.current = null;
        }, 4000);
    }, []);

    // Só o desmonte cancela o relógio. A troca de `flash` não mexe nele.
    useEffect(() => () => {
        if (relogioDoToast.current !== null) clearTimeout(relogioDoToast.current);
    }, []);

    useEffect(() => {
        mostrarAviso(flash ?? {});
    }, [flash, mostrarAviso]);

    /*
     * O mesmo toast, para quem não passou pelo Inertia.
     *
     * As ações da fila que aplicam só a linha alterada vão por axios, e ali não
     * existe `flash` — ele nasce da sessão, numa resposta que estas não pedem.
     * Sem isto, o "Card resolvido." simplesmente não apareceria quando a tela
     * usasse o caminho rápido.
     *
     * Um evento do documento, e não uma prop descendo pelo layout: quem avisa é
     * a página de notas, três níveis abaixo, e enfiar um callback por essa
     * altura toda só para carregar um recado seria pior do que o problema.
     */
    useEffect(() => {
        const aviso = (e: Event) => mostrarAviso((e as CustomEvent<FlashMessage>).detail);

        document.addEventListener('nfs:aviso', aviso);

        return () => document.removeEventListener('nfs:aviso', aviso);
    }, [mostrarAviso]);

    // Trocou de tela pelo menu do celular: fecha o menu, senão ele fica aberto
    // por cima da página que acabou de abrir.
    useEffect(() => router.on('navigate', () => setShowingNavDropdown(false)), []);

    // ── Tokens de cor conforme tema
    const navBg     = isDark ? 'bg-[#161b22]'   : 'bg-white';
    const navBorder = isDark ? 'border-[#21262d]' : 'border-gray-100';
    const pageBg    = isDark ? 'bg-[#0d1117]'   : 'bg-gray-100';

    return (
        <NotificacoesProvider userId={user.id}>
        {/* O chat mora dentro do provedor do sino porque divide o mesmo canal
            privado (`usuario.{id}`) — ver ChatProvider. */}
        <ChatProvider userId={user.id}>
        <div className={`min-h-screen flex flex-col transition-colors duration-200 ${pageBg}`}>

            {/* ── NAVBAR ── */}
            <nav className={`border-b ${navBorder} ${navBg} shadow-sm sticky top-0 z-40 transition-colors duration-200`}>
                <div className="mx-auto max-w-screen-2xl px-4 sm:px-6 lg:px-8">
                    <div className="flex h-16 justify-between items-center gap-2">

                        {/* Logo + Links — os links completos só cabem a partir de
                            1024px (5 abas + e-mail + usuário); abaixo disso o menu
                            vira a sanfona do celular. */}
                        <div className="flex items-center gap-4 xl:gap-6 min-w-0">
                            <Link href="/" className="flex shrink-0 items-center">
                                <ApplicationLogo className={`block h-8 w-auto fill-current ${isDark ? 'text-blue-400' : 'text-blue-700'}`} />
                            </Link>

                            {/* `min-w-0` + rolagem: com conta de admin em 1024px são 5 abas
                                MAIS 5 atalhos, e sem isto o último link passava por
                                cima do sino. Rolar é melhor que esconder — quem tem
                                tudo isso continua alcançando tudo.

                                A barra de rolagem fica oculta (scrollbar-oculta): ela
                                dentro da navbar seria um risco no meio dos links. */}
                            <div className="hidden lg:flex items-center gap-1 xl:gap-1.5 min-w-0 overflow-x-auto scrollbar-oculta">
                                <NavLink href={route('notas.index')} active={route().current('notas.*')}>
                                    Notas
                                </NavLink>

                                {/* Atalhos para as planilhas da fila. Separados por
                                    barrinhas dos dois lados: são âncoras dentro de
                                    uma página, e não telas como os vizinhos. */}
                                <span className={`self-center w-px h-4 ${isDark ? 'bg-[#30363d]' : 'bg-gray-300'}`} />
                                <div className="flex items-center gap-0.5">
                                    <AtalhosDaFila podeVerDevolucoes={!!can.usarDevolucoes} />
                                </div>
                                <span className={`self-center w-px h-4 ${isDark ? 'bg-[#30363d]' : 'bg-gray-300'}`} />

                                {can.verEstatisticas && (
                                    <NavLink href={route('estatisticas.index')} active={route().current('estatisticas.*')}>
                                        Estatísticas
                                    </NavLink>
                                )}
                                {can.verDossie && (
                                    <NavLink href={route('dossie.index')} active={route().current('dossie.*')}>
                                        Fornecedores
                                    </NavLink>
                                )}
                                {can.gerenciarPrioridades && (
                                    <NavLink href={route('prioridades.index')} active={route().current('prioridades.*')}>
                                        Prioridades
                                    </NavLink>
                                )}
                                {can.usarCampanha && (
                                    <NavLink href={route('campanha.index')} active={route().current('campanha.*')}>
                                        Campanha
                                    </NavLink>
                                )}
                                {can.usarCotacao && (
                                    <NavLink href={route('cotacao.index')} active={route().current('cotacao.*')}>
                                        Cotação
                                    </NavLink>
                                )}
                                {/* Configurações é de todo mundo: o que muda por
                                    papel é a lista de seções lá dentro (Usuários,
                                    Campanha e Fornecedores só para o admin;
                                    Matriz/Filial e as marcas de fornecedor para
                                    os demais).
                                    Usuários e Matriz/Filial deixaram de ser abas
                                    e viraram seções — eram links demais
                                    disputando espaço com o sino em 1024px.

                                    O link aponta para a porta (configuracoes.index),
                                    que manda cada papel para a primeira seção dele. */}
                                <NavLink href={route('configuracoes.index')} active={emConfiguracoes()}>
                                    Configurações
                                </NavLink>
                            </div>
                        </div>

                        {/* Direita: sino + toggle + usuário */}
                        <div className="hidden lg:flex items-center gap-3 shrink-0">

                            <SinoNotificacoes />

                            {/* Botão Dark/Light */}
                            <button
                                onClick={toggleTheme}
                                title={isDark ? 'Mudar para modo claro' : 'Mudar para modo escuro'}
                                className={`
                                    flex items-center justify-center w-9 h-9 rounded-lg transition-all duration-200
                                    ${isDark
                                        ? 'bg-[#21262d] text-yellow-400 hover:bg-[#30363d]'
                                        : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                    }
                                `}
                            >
                                {isDark ? <IconeSol /> : <IconeLua />}
                            </button>

                            {/* O e-mail é o primeiro a sair quando o espaço aperta:
                                o nome já aparece no botão ao lado.

                                Só a partir de 1536px (2xl) desde que os atalhos das
                                planilhas entraram na navbar. Em 1280 com conta de
                                admin — 5 abas mais 5 atalhos — ele era o empurrão
                                que fazia "Usuários" passar por cima do sino. */}
                            <span className={`hidden 2xl:block text-sm truncate max-w-[220px] ${isDark ? 'text-[#7d8590]' : 'text-gray-500'}`}>
                                {user.email}
                            </span>

                            <Dropdown>
                                <Dropdown.Trigger>
                                    <button
                                        type="button"
                                        className="flex items-center gap-2 rounded-full bg-blue-600 text-white px-3 py-1.5 text-sm font-medium hover:bg-blue-700 transition"
                                    >
                                        <Avatar user={user} size={24} ring="rgba(255,255,255,0.9)" />
                                        {user.name.split(' ')[0]}
                                        <svg className="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                            <path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" />
                                        </svg>
                                    </button>
                                </Dropdown.Trigger>
                                <Dropdown.Content contentClasses={isDark ? 'py-1 bg-[#161b22]' : 'py-1 bg-white'}>
                                    <Dropdown.Link href={route('profile.edit')}>Perfil</Dropdown.Link>
                                    <Dropdown.Link href={route('logout')} method="post" as="button">
                                        Sair
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>

                        {/* Mobile menu button */}
                        <div className="lg:hidden flex items-center gap-1.5 shrink-0">
                            <SinoNotificacoes />
                            <button
                                onClick={toggleTheme}
                                aria-label={isDark ? 'Mudar para modo claro' : 'Mudar para modo escuro'}
                                className={`flex items-center justify-center w-10 h-10 rounded-lg transition ${isDark ? 'bg-[#21262d] text-yellow-400' : 'bg-gray-100 text-gray-600'}`}
                            >
                                {isDark ? <IconeSol /> : <IconeLua />}
                            </button>
                            <button
                                onClick={() => setShowingNavDropdown(s => !s)}
                                aria-label="Abrir menu"
                                aria-expanded={showingNavDropdown}
                                className={`inline-flex items-center justify-center rounded-md p-2.5 transition ${isDark ? 'text-[#7d8590] hover:bg-[#21262d]' : 'text-gray-400 hover:bg-gray-100'}`}
                            >
                                <svg className="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                                    {showingNavDropdown
                                        ? <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                        : <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 6h16M4 12h16M4 18h16" />}
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                {/* Mobile menu — com altura máxima e rolagem própria: em tela
                    baixa (celular deitado) a lista não cabia e o "Sair" ficava
                    fora do alcance. */}
                <div className={`${showingNavDropdown ? 'block' : 'hidden'} lg:hidden border-t ${navBorder} max-h-[calc(100dvh-4rem)] overflow-y-auto overscroll-contain`}>
                    <div className="space-y-1 px-4 pb-3 pt-2">
                        <ResponsiveNavLink href={route('notas.index')} active={route().current('notas.*')}>
                            Notas
                        </ResponsiveNavLink>
                        {can.verEstatisticas && (
                            <ResponsiveNavLink href={route('estatisticas.index')} active={route().current('estatisticas.*')}>
                                Estatísticas
                            </ResponsiveNavLink>
                        )}
                        {can.verDossie && (
                            <ResponsiveNavLink href={route('dossie.index')} active={route().current('dossie.*')}>
                                Fornecedores
                            </ResponsiveNavLink>
                        )}
                        {can.gerenciarPrioridades && (
                            <ResponsiveNavLink href={route('prioridades.index')} active={route().current('prioridades.*')}>
                                Prioridades
                            </ResponsiveNavLink>
                        )}
                        {can.usarCampanha && (
                            <ResponsiveNavLink href={route('campanha.index')} active={route().current('campanha.*')}>
                                Campanha
                            </ResponsiveNavLink>
                        )}
                        {can.usarCotacao && (
                            <ResponsiveNavLink href={route('cotacao.index')} active={route().current('cotacao.*')}>
                                Cotação
                            </ResponsiveNavLink>
                        )}
                        <ResponsiveNavLink href={route('configuracoes.index')} active={emConfiguracoes()}>
                            Configurações
                        </ResponsiveNavLink>
                    </div>
                    <div className={`border-t ${navBorder} pb-3 pt-4 px-4`}>
                        <div className={`text-base font-medium ${isDark ? 'text-[#e6edf3]' : 'text-gray-800'}`}>{user.name}</div>
                        <div className={`text-sm ${isDark ? 'text-[#7d8590]' : 'text-gray-500'}`}>{user.email}</div>
                        <div className="mt-3 space-y-1">
                            <ResponsiveNavLink href={route('profile.edit')}>Perfil</ResponsiveNavLink>
                            <ResponsiveNavLink method="post" href={route('logout')} as="button">Sair</ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            {/* ── FLASH ── */}
            {flashMsg && (
                <div className={`fixed top-20 right-4 left-4 sm:left-auto sm:max-w-sm z-50 rounded-lg px-4 py-3 shadow-lg text-sm font-medium transition-all ${
                    flashMsg.sucesso
                        ? 'bg-green-50 border border-green-200 text-green-800'
                        : 'bg-red-50 border border-red-200 text-red-800'
                }`}>
                    {flashMsg.sucesso ?? flashMsg.erro}
                </div>
            )}

            {/* ── CONTEÚDO + SIDEBAR ──
                Header e main ficam numa COLUNA, e a barra de online fica ao lado
                dela ocupando toda a altura (começa logo abaixo da navbar). Assim
                o `h-[calc(100vh-4rem)]` da barra bate certo mesmo com header na
                tela — antes o header empurrava a barra pra baixo e o fim dela
                era cortado em telas menores. */}
            <div className="flex flex-1 relative">
                <div className="flex-1 min-w-0 flex flex-col">
                    {header && (
                        <header className={`${isDark ? 'bg-[#161b22] border-b border-[#21262d]' : 'bg-white shadow-sm'}`}>
                            <div className="mx-auto max-w-screen-2xl px-4 py-5 sm:px-6 lg:px-8">
                                {header}
                            </div>
                        </header>
                    )}
                    {/* `flex flex-col` aqui + `flex-1` no conteúdo da página: o
                        fundo preenche a tela sem precisar de `min-h-screen` na
                        página. Com `min-h-screen` a página media 100vh DENTRO de
                        uma área que já era 100vh−navbar, e sobrava sempre uma
                        rolagem de 64px que não levava a lugar nenhum.

                        `overflow-x-clip`, e não `overflow-auto`: quem rola é a
                        janela, e um `overflow-auto` aqui fazia do <main> o
                        "rolador" de referência do `sticky` — o cabeçalho fixo
                        da fila (o alfinete) ficava preso a uma caixa que nunca
                        rola e não grudava. O `clip` corta o que vazar para o
                        lado sem virar rolador. */}
                    <main className="flex-1 min-w-0 overflow-x-clip flex flex-col">
                        {children}
                    </main>
                </div>
                <OnlineSidebar currentUserId={user.id} />
            </div>
        </div>
        </ChatProvider>
        </NotificacoesProvider>
    );
}
