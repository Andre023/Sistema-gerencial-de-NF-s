import ApplicationLogo from '@/Components/ApplicationLogo';
import NavLink from '@/Components/NavLink';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink';
import OnlineSidebar from '@/Components/OnlineSidebar';
import SinoNotificacoes from '@/Components/painel/SinoNotificacoes';
import NotificacoesProvider from '@/Components/painel/NotificacoesProvider';
import ChatProvider from '@/Components/chat/ChatProvider';
import AtalhosDaFila, { atalhosDaFila, irParaSecao } from '@/Components/painel/AtalhosDaFila';
import MenuCompras, { areasDeCompras } from '@/Components/painel/MenuCompras';
import { AvisosDoSetorProvider, PilulaDoSetor } from '@/Components/solicitacoes/AvisosDoSetor';
import AvisosDaConta from '@/Components/solicitacoes/AvisosDaConta';
import Avatar from '@/Components/painel/Avatar';
import Icone from '@/Components/painel/Icone';
import usePendentesCadastro from '@/Components/cadastro/usePendentesCadastro';
import { animacaoPainel, estiloNav, SetaMenu } from '@/Components/painel/estiloNav';
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/react';
import { Link, usePage, router } from '@inertiajs/react';
import { PropsWithChildren, ReactNode, useState, useEffect, useRef, useCallback } from 'react';
import { User, Permissoes, ConfigTipoCard } from '@/types';
import { useTheme } from '@/Contexts/ThemeContext';
import { sincronizarTiposCard } from '@/lib/tema';

interface FlashMessage {
    sucesso?: string;
    erro?: string;
}

// Ícones do botão de tema, no mesmo traço do sino (Icone, 1.75).
const SOL = 'M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707M17.657 17.657l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z';
const LUA = 'M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z';
const MENU = 'M4 6h16M4 12h16M4 18h16';
const FECHAR = 'M6 18L18 6M6 6l12 12';

/**
 * Está em alguma tela de Solicitações? (a do sistema, as de pedir e
 * acompanhar, que com conta abrem nesta barra, e as do administrador)
 */
const emSolicitacoes = () =>
    route().current('solicitacoes.index') || route().current('solicitacoes.setores.*') || route().current('solicitacoes.todas.*')
    || route().current('solicitacoes.publico.*') || route().current('solicitacoes.setor.entrar');

/**
 * Está em alguma seção de Configurações?
 *
 * Três famílias de rota, porque duas seções guardaram o nome antigo quando
 * mudaram de casa: Usuários (usuarios.*) e Matriz/Filial (fornecedores.*).
 */
const emConfiguracoes = () =>
    route().current('configuracoes.*') || route().current('usuarios.*') || route().current('perfis.*') || route().current('fornecedores.*');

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

    // ── Cores da barra: as da paleta do painel (ver estiloNav)
    const e = estiloNav(isDark);
    const pageBg = isDark ? 'bg-[#0d1117]' : 'bg-gray-100';
    const primeiroNome = user.name.split(' ')[0];
    const atalhos = atalhosDaFila(!!can.usarDevolucoes);
    const pendentesCadastro = usePendentesCadastro(!!can.usarCadastro);
    const compras = areasDeCompras(can, pendentesCadastro);

    /** No celular, o atalho fecha o menu antes de rolar, senão rola por baixo dele. */
    const irPeloCelular = (id: string) => {
        setShowingNavDropdown(false);
        irParaSecao(id);
    };

    const botaoTema = (tamanho: string) => (
        <button
            type="button"
            onClick={toggleTheme}
            title={isDark ? 'Mudar para modo claro' : 'Mudar para modo escuro'}
            aria-label={isDark ? 'Mudar para modo claro' : 'Mudar para modo escuro'}
            className={`flex items-center justify-center ${tamanho} rounded-md transition-colors duration-150 ${e.botao} ${e.foco}`}
        >
            <Icone path={isDark ? SOL : LUA} className="w-[18px] h-[18px]" />
        </button>
    );

    return (
        <NotificacoesProvider userId={user.id}>
        {/* O chat mora dentro do provedor do sino porque divide o mesmo canal
            privado (`usuario.{id}`) — ver ChatProvider. */}
        <ChatProvider userId={user.id}>
        {/* Solicitações: com o navegador também logado como setor, os avisos de
            pedido novo chegam em qualquer tela (cartão à esquerda, som próprio).
            Quem está na lista de um setor com a conta ligada recebe os pedidos
            para ela (AvisosDaConta), mesmo sem a senha do setor. */}
        <AvisosDoSetorProvider>
        <AvisosDaConta />
        <div className={`min-h-screen flex flex-col transition-colors duration-200 ${pageBg}`}>

            {/* ── NAVBAR ──
                Uma linha só, com três coisas: a marca, as telas e as ferramentas
                da pessoa (sino, tema, conta). Os atalhos da fila moram no menu
                da setinha ao lado de "Notas", e o e-mail, no menu da conta.

                A altura continua 64px (h-16) de propósito: a barra de online
                (sticky top-16) e os atalhos da fila (scroll-mt-20) contam com
                ela. */}
            <nav className={`sticky top-0 z-40 border-b transition-colors duration-200 ${e.barra}`}>
                <div className="mx-auto max-w-screen-2xl px-4 sm:px-6 lg:px-8">
                    <div className="flex h-16 items-center justify-between gap-4">

                        <div className="flex min-w-0 items-center gap-3 xl:gap-5">
                            <Link href="/" aria-label="Ir para a tela inicial" className={`flex shrink-0 items-center rounded-md ${e.foco}`}>
                                <ApplicationLogo className={`block h-7 w-auto fill-current ${e.logo}`} />
                            </Link>

                            {/* `min-w-0` + rolagem: rede de segurança para conta de
                                admin em 1024px com todas as abas. Rolar é melhor que
                                esconder — quem tem tudo isso continua alcançando
                                tudo. A barra de rolagem fica oculta
                                (scrollbar-oculta); os menus abrem fora dela. */}
                            <div className="hidden lg:flex min-w-0 items-center gap-0.5 xl:gap-1 overflow-x-auto scrollbar-oculta">
                                {/* A fila e as telas abaixo podem sair pelo perfil de
                                    acesso (Configurações › Perfis de acesso). */}
                                {can.verFila && (
                                    <div className="flex shrink-0 items-center">
                                        <NavLink href={route('notas.index')} active={route().current('notas.*')}>
                                            Notas
                                        </NavLink>
                                        <AtalhosDaFila podeVerDevolucoes={!!can.usarDevolucoes} />
                                    </div>
                                )}
                                {/* Os menus suspensos vêm primeiro e juntos (Notas ⌄ e Compras ⌄);
                                    depois, as telas de um clique só.
                                    Padaria, Campanha e Cadastro: as áreas de compras, num menu só */}
                                <MenuCompras areas={compras} />
                                {/* Solicitações: pedir algo a outro setor */}
                                {can.usarSolicitacoes && (
                                    <NavLink href={route('solicitacoes.index')} active={emSolicitacoes()}>
                                        Solicitações
                                    </NavLink>
                                )}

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
                                {can.usarCotacao && (
                                    <NavLink href={route('cotacao.index')} active={route().current('cotacao.*')}>
                                        Cotação
                                    </NavLink>
                                )}
                                {/* Configurações é de todo mundo: o que muda por
                                    papel é a lista de seções lá dentro. O link aponta
                                    para a porta (configuracoes.index), que manda cada
                                    papel para a primeira seção dele. */}
                                {can.verFila && (
                                    <NavLink href={route('configuracoes.index')} active={emConfiguracoes()}>
                                        Configurações
                                    </NavLink>
                                )}
                            </div>
                        </div>

                        {/* Direita: sino, tema e a conta. Botões sem fundo, que só
                            ganham cor no passar do mouse: o destaque da tela é da
                            ação principal da página, não da barra. */}
                        <div className="hidden lg:flex shrink-0 items-center gap-1">
                            <PilulaDoSetor />
                            <SinoNotificacoes />
                            {botaoTema('w-9 h-9')}

                            <Menu>
                                <MenuButton
                                    className={`group ml-1 flex items-center gap-2 rounded-md py-1 pl-1 pr-1.5 transition-colors duration-150 ${e.botao} ${e.foco}`}
                                >
                                    <Avatar user={user} size={28} />
                                    <span className={`text-sm font-medium ${e.texto}`}>{primeiroNome}</span>
                                    <SetaMenu />
                                </MenuButton>

                                <MenuItems
                                    anchor={{ to: 'bottom end', gap: 10 }}
                                    transition
                                    className={`z-50 w-60 origin-top-right rounded-lg p-1 focus:outline-none ${e.painel} ${animacaoPainel}`}
                                >
                                    <div className="px-2.5 pb-2 pt-1.5">
                                        <p className={`truncate text-sm font-medium ${e.texto}`}>{user.name}</p>
                                        <p className={`truncate text-xs ${e.suave}`}>{user.email}</p>
                                    </div>
                                    <div className={`mx-1 my-1 h-px ${e.divisor}`} />
                                    <MenuItem>
                                        <Link href={route('profile.edit')}
                                            className={`flex w-full items-center rounded-md px-2.5 py-1.5 text-sm ${e.item}`}>
                                            Perfil
                                        </Link>
                                    </MenuItem>
                                    <MenuItem>
                                        <Link href={route('logout')} method="post" as="button"
                                            className={`flex w-full items-center rounded-md px-2.5 py-1.5 text-left text-sm ${e.item}`}>
                                            Sair
                                        </Link>
                                    </MenuItem>
                                </MenuItems>
                            </Menu>
                        </div>

                        {/* Celular: sino, tema e o botão do menu */}
                        <div className="lg:hidden flex shrink-0 items-center gap-1">
                            <PilulaDoSetor compacta />
                            <SinoNotificacoes />
                            {botaoTema('w-10 h-10')}
                            <button
                                type="button"
                                onClick={() => setShowingNavDropdown(s => !s)}
                                aria-label={showingNavDropdown ? 'Fechar menu' : 'Abrir menu'}
                                aria-expanded={showingNavDropdown}
                                className={`flex h-10 w-10 items-center justify-center rounded-md transition-colors duration-150 ${e.botao} ${e.foco}`}
                            >
                                <Icone path={showingNavDropdown ? FECHAR : MENU} className="w-6 h-6" />
                            </button>
                        </div>
                    </div>
                </div>

                {/* Menu do celular — com altura máxima e rolagem própria: em tela
                    baixa (celular deitado) a lista não cabia e o "Sair" ficava
                    fora do alcance. */}
                <div className={`${showingNavDropdown ? 'block' : 'hidden'} lg:hidden border-t ${e.barra} max-h-[calc(100dvh-4rem)] overflow-y-auto overscroll-contain`}>
                    <div className="space-y-0.5 px-2 py-2">
                        {can.verFila && (
                            <>
                                <ResponsiveNavLink href={route('notas.index')} active={route().current('notas.*')}>
                                    Notas
                                </ResponsiveNavLink>

                                {/* Os atalhos da fila, pendurados em Notas por uma guia fina */}
                                <div className={`ml-5 border-l pl-2 ${e.guia}`}>
                                    {atalhos.map(a => (
                                        <button
                                            key={a.id}
                                            type="button"
                                            onClick={() => irPeloCelular(a.id)}
                                            className={`flex w-full min-h-[44px] items-center rounded-md px-3 text-left text-sm font-medium transition-colors duration-150 ${e.subitemCelular} ${e.focoInterno}`}
                                        >
                                            {a.rotulo}
                                        </button>
                                    ))}
                                </div>
                            </>
                        )}

                        {/* Compras: Padaria, Campanha e Cadastro, pendurados por uma guia fina */}
                        {compras.length > 0 && (
                            <>
                                <p className={`flex min-h-[48px] items-center px-3 text-base font-medium ${e.texto}`}>Compras</p>
                                <div className={`ml-5 border-l pl-2 ${e.guia}`}>
                                    {compras.map(a => (
                                        <ResponsiveNavLink key={a.rota} href={route(a.rota)} active={route().current(a.padrao)}>
                                            {a.rotulo}{(a.contador ?? 0) > 0 ? ` (${a.contador})` : ''}
                                        </ResponsiveNavLink>
                                    ))}
                                </div>
                            </>
                        )}
                        {can.usarSolicitacoes && (
                            <ResponsiveNavLink href={route('solicitacoes.index')} active={emSolicitacoes()}>
                                Solicitações
                            </ResponsiveNavLink>
                        )}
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
                        {can.usarCotacao && (
                            <ResponsiveNavLink href={route('cotacao.index')} active={route().current('cotacao.*')}>
                                Cotação
                            </ResponsiveNavLink>
                        )}
                        {can.verFila && (
                            <ResponsiveNavLink href={route('configuracoes.index')} active={emConfiguracoes()}>
                                Configurações
                            </ResponsiveNavLink>
                        )}
                    </div>

                    <div className={`border-t px-2 pb-3 pt-3 ${e.barra}`}>
                        <div className="flex items-center gap-3 px-3 pb-2">
                            <Avatar user={user} size={36} />
                            <div className="min-w-0">
                                <div className={`truncate text-base font-medium ${e.texto}`}>{user.name}</div>
                                <div className={`truncate text-sm ${e.suave}`}>{user.email}</div>
                            </div>
                        </div>
                        <div className="space-y-0.5">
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
        </AvisosDoSetorProvider>
        </ChatProvider>
        </NotificacoesProvider>
    );
}
