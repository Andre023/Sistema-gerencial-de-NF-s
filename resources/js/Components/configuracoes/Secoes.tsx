import { ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import { Permissoes } from '@/types';
import { MARCAS, MarcaSlug } from '@/lib/marcas';

/**
 * A moldura de Configurações: seletor à esquerda, seção à direita.
 *
 * Cada seção é uma página Inertia própria e reusa esta moldura — o que dá a
 * sensação de aba sem manter estado nenhum no cliente.
 *
 * A tela abre para TODO MUNDO; o que muda por papel é a lista à esquerda:
 *
 *   • Usuários, Perfis de acesso, Pessoas dos setores, Campanha,
 *     Fornecedores, Destinos da cotação, Caminhões, Conferentes,
 *     Novidades                                                       — só admin
 *   • Matriz/Filial                    — todos menos o visitante
 *   • Consignados, Feira, Uso e consumo — todos (o visitante só olha)
 *
 * O filtro aqui é só de exibição. Quem manda é o servidor: cada rota tem seu
 * Gate, e digitar o endereço de uma seção proibida dá 403.
 */

type Secao = 'usuarios' | 'perfis' | 'pessoas-setores' | 'desempenho' | 'tipos-card' | 'campanha' | 'fornecedores' | 'destinos-cotacao' | 'caminhoes' | 'conferentes' | 'novidades' | 'matriz-filial' | MarcaSlug;

interface ItemSecao {
    id: Secao;
    titulo: string;
    descricao: string;
    href: string;
    icone: string;
    /** Quem vê o item no seletor. */
    visivel: (can: Permissoes) => boolean;
}

const ICONE_USUARIOS = 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z';
const ICONE_FORNECEDORES = 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4';
const ICONE_CAMPANHA = 'M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z';
// Megafone com brilho: a novidade que o Hipermon espalha.
const ICONE_NOVIDADES = 'M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z';
// Dois nós ligados: a filial pendurada na matriz.
const ICONE_MATRIZ_FILIAL = 'M13 10V3L4 14h7v7l9-11h-7z';
// Etiqueta: o selo que a nota do fornecedor marcado carrega.
const ICONE_MARCA = 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z';

// Escudo com visto: quais telas cada setor vê.
const ICONE_PERFIS = 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z';

// Caixa de entrada com pessoa: quem atende os pedidos de cada setor.
const ICONE_PESSOAS_SETORES = 'M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z';

// Batimento: o pulso do sistema (está rápido?).
const ICONE_DESEMPENHO = 'M3 12h4l3-8 4 16 3-8h4';

// Cartões empilhados: os tipos de card das notas.
const ICONE_TIPOS_CARD = 'M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10';

// Alfinete de mapa: para onde vai o item da cotação (Padaria, Sushi, Açougue…).
const ICONE_DESTINOS_COTACAO = 'M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0zM15 11a3 3 0 11-6 0 3 3 0 016 0z';

// Caminhão: quem usa a aba Caminhões e as opções da tela (Chegadas do dia).
const ICONE_CAMINHOES = 'M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0zM13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0';

// Prancheta com visto: quem confere a mercadoria na doca (tela de Chegadas).
const ICONE_CONFERENTES = 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4';

// Função, e não constante: `route()` (Ziggy) só existe depois de a página carregar.
const secoesDoSistema = (): ItemSecao[] => [
    {
        id: 'usuarios',
        titulo: 'Usuários',
        descricao: 'Contas e papéis',
        href: route('usuarios.index'),
        icone: ICONE_USUARIOS,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'perfis',
        titulo: 'Perfis de acesso',
        descricao: 'Quais telas cada setor vê',
        href: route('perfis.index'),
        icone: ICONE_PERFIS,
        visivel: can => can.gerenciarUsuarios,
    },
    {
        id: 'pessoas-setores',
        titulo: 'Pessoas dos setores',
        descricao: 'Quem atende em cada setor das Solicitações e a conta de cada um',
        href: route('configuracoes.pessoas-setores.index'),
        icone: ICONE_PESSOAS_SETORES,
        visivel: can => can.gerenciarSolicitacoes,
    },
    {
        id: 'desempenho',
        titulo: 'Desempenho',
        descricao: 'O sistema está rápido? Telas lentas e o servidor',
        href: route('configuracoes.desempenho'),
        icone: ICONE_DESEMPENHO,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'tipos-card',
        titulo: 'Tipos de card',
        descricao: 'Cria e configura as divergências das notas',
        href: route('configuracoes.tipos-card'),
        icone: ICONE_TIPOS_CARD,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'campanha',
        titulo: 'Campanha de aniversário',
        descricao: 'Liga a aba e define o texto padrão',
        href: route('configuracoes.campanha'),
        icone: ICONE_CAMPANHA,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'fornecedores',
        titulo: 'Fornecedores',
        descricao: 'Corrige nomes das duas listas',
        href: route('configuracoes.fornecedores'),
        icone: ICONE_FORNECEDORES,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'destinos-cotacao',
        titulo: 'Destinos da cotação',
        descricao: 'Padaria, Sushi, Açougue…: as opções do passo 5 e os avisos em Notas',
        href: route('configuracoes.destinos-cotacao'),
        icone: ICONE_DESTINOS_COTACAO,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'caminhoes',
        titulo: 'Caminhões',
        descricao: 'Quem usa a aba (por pessoa: só vê ou pode mexer), as tags e os fornecedores que entram e as opções: notas no "Iniciar recebimento", número das notas, começar do zero',
        href: route('configuracoes.caminhoes'),
        icone: ICONE_CAMINHOES,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'conferentes',
        titulo: 'Conferentes',
        descricao: 'Quem recebe os caminhões: a lista do "Iniciar recebimento" em Caminhões',
        href: route('configuracoes.conferentes'),
        icone: ICONE_CONFERENTES,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'novidades',
        titulo: 'Novidades',
        descricao: 'O Hipermon conta as atualizações no chat',
        href: route('configuracoes.novidades'),
        icone: ICONE_NOVIDADES,
        visivel: can => can.gerenciarConfiguracoes,
    },
    {
        id: 'matriz-filial',
        titulo: 'Matriz/Filial',
        descricao: 'Junta o mesmo fornecedor cadastrado duas vezes',
        href: route('fornecedores.index'),
        icone: ICONE_MATRIZ_FILIAL,
        visivel: can => can.vincularFornecedores,
    },
    // As marcas de fornecedor (consignados, feira, uso e consumo): uma seção
    // cada, todas com a mesma página e o mesmo ícone de etiqueta.
    ...MARCAS.map((m): ItemSecao => ({
        id: m.slug,
        titulo: m.titulo,
        descricao: `Fornecedores cujas notas levam o selo ${m.selo}`,
        href: route('configuracoes.marca', m.slug),
        icone: ICONE_MARCA,
        visivel: () => true,
    })),
];

export default function Secoes({ atual, children }: { atual: Secao; children: ReactNode }) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const { can } = (usePage().props as { auth: { can: Permissoes } }).auth;

    const secoes = secoesDoSistema().filter(s => s.visivel(can));

    return (
        <AuthenticatedLayout header={null}>
            <div className="flex-1 w-full py-6 px-4 sm:px-6 lg:px-8 mx-auto transition-colors duration-200"
                style={{ background: p.BG }}>

                <h1 className="text-lg font-semibold mb-5" style={{ color: p.TEXT }}>Configurações</h1>

                {/* No celular o seletor vira uma fileira que rola; no desktop,
                    coluna fixa à esquerda. */}
                <div className="flex flex-col lg:flex-row gap-5">
                    <nav className="lg:w-72 xl:w-80 shrink-0 flex lg:flex-col gap-1.5 overflow-x-auto scrollbar-oculta lg:overflow-visible">
                        {secoes.map(secao => {
                            const ativa = secao.id === atual;

                            return (
                                <Link
                                    key={secao.id}
                                    href={secao.href}
                                    title={secao.descricao}
                                    className="flex items-start gap-2.5 rounded-xl px-3 py-2.5 text-left transition shrink-0 lg:shrink"
                                    style={{
                                        background: ativa ? (isDark ? 'rgba(47,129,247,0.12)' : '#eaf2ff') : 'transparent',
                                        border: `1px solid ${ativa ? p.ACCENT + '55' : 'transparent'}`,
                                        color: ativa ? p.ACCENT : p.TEXT,
                                    }}
                                    onMouseEnter={e => { if (!ativa) e.currentTarget.style.background = p.HOVER_ROW; }}
                                    onMouseLeave={e => { if (!ativa) e.currentTarget.style.background = 'transparent'; }}
                                >
                                    <span className="mt-0.5 shrink-0" style={{ color: ativa ? p.ACCENT : p.MUTED }}>
                                        <Icone path={secao.icone} />
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block text-sm font-medium whitespace-nowrap lg:whitespace-normal">
                                            {secao.titulo}
                                        </span>
                                        {/* No máximo 2 linhas; o texto inteiro aparece ao parar o mouse. */}
                                        <span className="hidden lg:block text-xs mt-0.5" style={{ color: p.MUTED }}>
                                            <span className="line-clamp-2">{secao.descricao}</span>
                                        </span>
                                    </span>
                                </Link>
                            );
                        })}
                    </nav>

                    <div className="flex-1 min-w-0">{children}</div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

/** Cartão padrão das seções — título, explicação e conteúdo. */
export function Cartao({ titulo, descricao, children, p }: {
    titulo: string; descricao?: string; children: ReactNode; p: Palette;
}) {
    return (
        <section className="rounded-xl p-4 sm:p-5" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>{titulo}</h2>
            {descricao && <p className="text-xs mt-1 mb-4" style={{ color: p.MUTED }}>{descricao}</p>}
            {children}
        </section>
    );
}
