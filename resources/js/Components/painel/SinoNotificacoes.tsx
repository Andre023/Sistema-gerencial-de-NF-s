import { useEffect, useRef, useState } from 'react';
import { formatDistanceToNowStrict } from 'date-fns';
import { ptBR } from 'date-fns/locale';
import { Notificacao } from '@/types';
import { NOTIFICACAO_LABEL, notificacaoCor, usePaleta, lojaNome } from '@/lib/tema';
import { useNotificacoes, resumoTipos } from './NotificacoesProvider';
import Icone from './Icone';
import { estiloNav } from './estiloNav';

const SINO = 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9';

/**
 * O sino. É só a vitrine: quem escuta o canal, decide como avisar e guarda o
 * estado é o NotificacoesProvider — este componente aparece duas vezes na tela
 * (desktop e mobile) e não pode ter lógica própria.
 */
export default function SinoNotificacoes() {
    const { isDark, p } = usePaleta();
    const estiloBarra = estiloNav(isDark);
    const { estado, suportado, permissao, pedirPermissao, abrirNota, lerTodas } = useNotificacoes();

    const [aberto, setAberto] = useState(false);
    const caixaRef = useRef<HTMLDivElement>(null);

    // Fecha ao clicar fora
    useEffect(() => {
        if (!aberto) return;

        const fora = (ev: MouseEvent) => {
            if (caixaRef.current && !caixaRef.current.contains(ev.target as Node)) {
                setAberto(false);
            }
        };

        document.addEventListener('mousedown', fora);
        return () => document.removeEventListener('mousedown', fora);
    }, [aberto]);

    const abrir = (n: Notificacao) => {
        setAberto(false);
        abrirNota(n);
    };

    return (
        <div className="relative" ref={caixaRef}>
            <button
                type="button"
                onClick={() => setAberto(a => !a)}
                title={estado.ativas ? 'Notificações' : 'Notificações desligadas no perfil'}
                aria-label={estado.pendentes > 0 ? `Notificações: ${estado.pendentes} pendente(s)` : 'Notificações'}
                aria-expanded={aberto}
                className={`relative flex items-center justify-center w-10 h-10 lg:w-9 lg:h-9 rounded-md transition-colors duration-150 ${estiloBarra.botao} ${estiloBarra.foco} ${
                    aberto ? (isDark ? 'bg-[#e6edf3]/[.08] text-[#e6edf3]' : 'bg-[#1f2328]/[.06] text-[#1f2328]') : ''
                }`}
            >
                <Icone path={SINO} className={`w-5 h-5 ${estado.ativas ? '' : 'opacity-40'}`} />

                {estado.pendentes > 0 && (
                    <span
                        className="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full text-[11px] font-bold flex items-center justify-center text-white"
                        style={{ background: p.RED }}
                    >
                        {estado.pendentes > 9 ? '9+' : estado.pendentes}
                    </span>
                )}
            </button>

            {aberto && (
                /* No celular a caixa é larga demais para pendurar no sino (ela
                   sairia pela esquerda da tela): vira uma faixa presa às duas
                   bordas, logo abaixo da navbar. No desktop segue pendurada. */
                <div
                    className="fixed left-3 right-3 top-[4.25rem] sm:absolute sm:left-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-[22rem] rounded-lg shadow-xl overflow-hidden z-50"
                    style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}
                >
                    <div
                        className="flex items-center justify-between px-4 py-2.5"
                        style={{ borderBottom: `1px solid ${p.BORDER}` }}
                    >
                        <span className="text-sm font-semibold" style={{ color: p.TEXT }}>
                            Notificações
                        </span>

                        {estado.pendentes > 0 && (
                            <button
                                type="button"
                                onClick={lerTodas}
                                className="text-xs hover:underline"
                                style={{ color: p.ACCENT }}
                            >
                                Marcar todas como lidas
                            </button>
                        )}
                    </div>

                    {/* Avisos na área de trabalho: o navegador exige autorização do usuário */}
                    {suportado && permissao === 'default' && (
                        <button
                            type="button"
                            onClick={pedirPermissao}
                            className="w-full text-left px-4 py-2.5 text-xs leading-snug transition hover:underline"
                            style={{ background: p.ACCENT + '14', color: p.ACCENT, borderBottom: `1px solid ${p.BORDER}` }}
                        >
                            Ativar avisos na área de trabalho
                            <span className="block text-[11px] opacity-80 no-underline">
                                Aparecem no canto da tela mesmo com o sistema em outra janela
                            </span>
                        </button>
                    )}

                    {suportado && permissao === 'denied' && (
                        <p
                            className="px-4 py-2.5 text-[11px] leading-snug"
                            style={{ color: p.MUTED, borderBottom: `1px solid ${p.BORDER}` }}
                        >
                            Avisos na área de trabalho bloqueados. Para liberar, clique no cadeado
                            na barra de endereços do navegador e permita as notificações.
                        </p>
                    )}

                    <div className="max-h-[60vh] sm:max-h-[26rem] overflow-y-auto overscroll-contain">
                        {estado.itens.length === 0 ? (
                            <p className="px-4 py-8 text-center text-sm" style={{ color: p.MUTED }}>
                                {estado.ativas
                                    ? 'Nada por aqui.'
                                    : 'Notificações desligadas no seu perfil.'}
                            </p>
                        ) : (
                            estado.itens.map(n => <Item key={n.id} n={n} onClick={() => abrir(n)} />)
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

/**
 * Uma linha do sino, no formato que o pessoal já usa no grupo:
 *
 *   CHUA
 *   NF 5342 · Loja 01
 *   CUSTO, CADASTRO
 */
function Item({ n, onClick }: { n: Notificacao; onClick: () => void }) {
    const { isDark, p } = usePaleta();
    const cor = notificacaoCor(n.tipo, p);

    const quando = formatDistanceToNowStrict(new Date(n.updated_at), { addSuffix: true, locale: ptBR });

    return (
        <button
            type="button"
            onClick={onClick}
            className={`w-full text-left px-4 py-3 transition ${isDark ? 'hover:bg-[#21262d]' : 'hover:bg-gray-50'}`}
            style={{
                borderBottom: `1px solid ${p.BORDER}`,
                borderLeft: `3px solid ${n.lida ? 'transparent' : cor}`,
                opacity: n.lida ? 0.6 : 1,
            }}
        >
            <div className="flex items-baseline justify-between gap-2">
                <span className="text-sm font-semibold truncate" style={{ color: p.TEXT }}>
                    {n.fornecedor ?? '—'}
                </span>
                <span className="text-[11px] shrink-0" style={{ color: p.MUTED }}>
                    {quando}
                </span>
            </div>

            <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>
                NF {n.numero_nota} {n.loja != null && `· ${lojaNome(n.loja)}`}
            </div>

            <div className="text-xs font-medium mt-1" style={{ color: cor }}>
                {resumoTipos(n)}
            </div>

            {/* Quando há tipos, o rótulo do salto vira a legenda embaixo */}
            {n.tipos.length > 0 && (
                <div className="text-[11px] mt-0.5" style={{ color: p.MUTED }}>
                    {NOTIFICACAO_LABEL[n.tipo]}
                    {n.autor && ` · ${n.autor}`}
                </div>
            )}
        </button>
    );
}
