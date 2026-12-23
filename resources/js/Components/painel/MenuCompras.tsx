import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/react';
import { Link } from '@inertiajs/react';
import { useTheme } from '@/Contexts/ThemeContext';
import { animacaoPainel, estiloNav, SetaMenu } from '@/Components/painel/estiloNav';

/**
 * As gavetas da barra: uma aba que abre um menu com várias telas.
 *
 *   • Compras: Padaria, Campanha de aniversário e Cadastro de produtos (as
 *     três vieram, no todo ou em parte, do Hiper Compras);
 *   • Estatísticas: Gerais, Fornecedores (o dossiê), Caminhões (de quem tem
 *     a aba, 23/12/2026) e Solicitações (só o administrador) — pedido de
 *     14/12/2026.
 *
 * A aba fica marcada quando a tela aberta é de uma delas, e um contador (as
 * fichas pendentes do Cadastro) aparece nela mesmo com o menu fechado.
 */

export interface AreaDeCompras { rota: string; padrao: string; rotulo: string; descricao: string; contador?: number }

export function areasDeCompras(can: { usarPadaria?: boolean; usarCampanha?: boolean; usarCadastro?: boolean; verHistoricoHiper?: boolean }, pendentesCadastro: number): AreaDeCompras[] {
    return [
        ...(can.usarPadaria ? [{ rota: 'padaria.inicio', padrao: 'padaria.*', rotulo: 'Padaria', descricao: 'Notas, relatórios, lojas e transferências' }] : []),
        ...(can.usarCampanha ? [{ rota: 'campanha.index', padrao: 'campanha.*', rotulo: 'Campanha', descricao: 'Carta, acordos e notas da campanha de aniversário' }] : []),
        ...(can.usarCadastro ? [{ rota: 'cadastro.fichas', padrao: 'cadastro.*', rotulo: 'Cadastro', descricao: 'Fichas de produtos dos fornecedores', contador: pendentesCadastro }] : []),
        // O histórico que veio do Hiper Compras: consulta do admin.
        ...(can.verHistoricoHiper ? [{ rota: 'hiper.historico', padrao: 'hiper.historico', rotulo: 'Histórico do Hiper Compras', descricao: 'As ações registradas no sistema antigo' }] : []),
    ];
}

/** Estatísticas: cada tela pelo que a conta pode ver. */
export function areasDeEstatisticas(can: { verEstatisticas?: boolean; verDossie?: boolean; usarChegadas?: boolean; gerenciarSolicitacoes?: boolean }): AreaDeCompras[] {
    return [
        ...(can.verEstatisticas ? [{ rota: 'estatisticas.index', padrao: 'estatisticas.index', rotulo: 'Gerais', descricao: 'Notas: entrada, atendimento, motivos e lojas' }] : []),
        ...(can.verDossie ? [{ rota: 'dossie.index', padrao: 'dossie.*', rotulo: 'Fornecedores', descricao: 'O dossiê de cada fornecedor' }] : []),
        // Caminhões (23/12/2026): de quem tem a aba Caminhões.
        ...(can.usarChegadas ? [{ rota: 'estatisticas.caminhoes', padrao: 'estatisticas.caminhoes', rotulo: 'Caminhões', descricao: 'Espera, tempo de recebimento, conferentes e horários' }] : []),
        ...(can.gerenciarSolicitacoes ? [{ rota: 'estatisticas.solicitacoes', padrao: 'estatisticas.solicitacoes', rotulo: 'Solicitações', descricao: 'Quanto demora, média de atendimento e quem tem feito' }] : []),
    ];
}

const Contador = ({ n, classe }: { n: number; classe: string }) => (
    <span className={`rounded-full px-1.5 text-[11px] font-semibold leading-[18px] tabular-nums ${classe}`} aria-label={`${n} ficha(s) pendente(s)`}>
        {n > 99 ? '99+' : n}
    </span>
);

export default function MenuCompras({ areas }: { areas: AreaDeCompras[] }) {
    return <MenuDeAreas titulo="Compras" areas={areas} />;
}

export function MenuDeAreas({ titulo, areas }: { titulo: string; areas: AreaDeCompras[] }) {
    const { isDark } = useTheme();
    const e = estiloNav(isDark);
    const ativa = areas.some(a => route().current(a.padrao));
    const pendentes = areas.reduce((s, a) => s + (a.contador || 0), 0);
    const corContador = isDark ? 'bg-[#2f81f7] text-white' : 'bg-[#0969da] text-white';

    if (!areas.length) return null;

    return (
        <Menu>
            <MenuButton
                aria-current={ativa ? 'page' : undefined}
                className={`group relative inline-flex h-16 shrink-0 items-center gap-1 rounded-md px-2.5 text-sm font-medium transition-colors duration-150 ${e.focoInterno} ${ativa ? e.linkAtivo : e.linkInativo} ${isDark ? 'data-[open]:text-[#e6edf3]' : 'data-[open]:text-[#1f2328]'}`}
            >
                {titulo}
                {pendentes > 0 && <Contador n={pendentes} classe={corContador} />}
                <SetaMenu />
                <span aria-hidden="true"
                    className={`absolute inset-x-2.5 bottom-0 h-0.5 rounded-t-full transition-opacity duration-150 ${e.indicador} ${ativa ? 'opacity-100' : 'opacity-0'}`} />
            </MenuButton>

            <MenuItems
                anchor={{ to: 'bottom start', gap: 2 }}
                transition
                className={`z-50 w-72 origin-top-left rounded-lg p-1 focus:outline-none ${e.painel} ${animacaoPainel}`}
            >
                {areas.map(a => (
                    <MenuItem key={a.rota}>
                        <Link href={route(a.rota)} aria-current={route().current(a.padrao) ? 'page' : undefined}
                            className={`flex items-start justify-between gap-3 rounded-md px-3 py-2 ${e.item}`}>
                            <span className="min-w-0">
                                <span className="flex items-center gap-2 text-sm font-medium">
                                    {a.rotulo}
                                    {route().current(a.padrao) && <span aria-hidden="true" className={`h-1.5 w-1.5 rounded-full ${e.indicador}`} />}
                                </span>
                                <span className={`block text-xs ${e.suave}`}>{a.descricao}</span>
                            </span>
                            {(a.contador ?? 0) > 0 && <Contador n={a.contador!} classe={corContador} />}
                        </Link>
                    </MenuItem>
                ))}
            </MenuItems>
        </Menu>
    );
}
