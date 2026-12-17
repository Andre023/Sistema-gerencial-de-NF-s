import { ReactNode, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, Palette } from '@/lib/tema';

interface Opcoes {
    notasNoInicio: boolean;
    esconderNumeros: boolean;
    /** "Começar do zero": a tela só mostra o que chegou a partir daqui. */
    comecaEm: string | null;
}

/** Interruptor de verdade (o mesmo da Campanha): o estado se lê de longe, sem depender da cor. */
function Interruptor({ ligado, onMudar, p, desabilitado, rotulo }: {
    ligado: boolean; onMudar: (v: boolean) => void; p: Palette; desabilitado?: boolean; rotulo: string;
}) {
    return (
        <button type="button" role="switch" aria-checked={ligado} aria-label={rotulo} disabled={desabilitado}
            onClick={() => onMudar(!ligado)}
            className="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition disabled:opacity-50"
            style={{ background: ligado ? p.GREEN : p.INPUT_BORDER }}>
            <span className="inline-block h-4 w-4 rounded-full bg-white transition-transform"
                style={{ transform: `translateX(${ligado ? 24 : 4}px)` }} />
        </button>
    );
}

/**
 * Configurações › Caminhões — só o admin.
 *
 * As opções da tela de Caminhões (Chegadas do dia): mostrar as notas no
 * "Iniciar recebimento", não mostrar o número das notas e "começar do zero".
 * Cada mudança vale na hora para todas as telas abertas.
 */
export default function Caminhoes({ opcoes }: { opcoes: Opcoes }) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;
    const [salvando, setSalvando] = useState(false);
    const [confirmandoZero, setConfirmandoZero] = useState(false);

    const mudar = (campo: 'notasNoInicio' | 'esconderNumeros', valor: boolean) => {
        setSalvando(true);
        router.patch(route('configuracoes.caminhoes.update'),
            { notasNoInicio: opcoes.notasNoInicio, esconderNumeros: opcoes.esconderNumeros, [campo]: valor },
            { preserveScroll: true, onFinish: () => setSalvando(false) });
    };

    const comeco = (acao: 'agora' | 'tudo') => {
        setSalvando(true);
        router.post(route('configuracoes.caminhoes.comeco'), { acao }, {
            preserveScroll: true,
            onFinish: () => { setSalvando(false); setConfirmandoZero(false); },
        });
    };

    const linha = (titulo: string, explicacao: ReactNode, ligado: boolean, campo: 'notasNoInicio' | 'esconderNumeros') => (
        <div className="flex items-start gap-4 py-3" style={{ borderTop: `1px solid ${p.BORDER}` }}>
            <div className="flex-1 min-w-0">
                <div className="text-sm font-medium" style={{ color: p.TEXT }}>{titulo}</div>
                <div className="text-xs mt-0.5" style={{ color: p.MUTED }}>{explicacao}</div>
            </div>
            <Interruptor ligado={ligado} onMudar={v => mudar(campo, v)} p={p} desabilitado={salvando} rotulo={titulo} />
        </div>
    );

    const quando = opcoes.comecaEm ? format(parseISO(opcoes.comecaEm), "dd/MM/yyyy 'às' HH:mm") : null;

    return (
        <Secoes atual="caminhoes">
            <Head title="Configurações — Caminhões" />

            <div className="space-y-5">
                <Cartao titulo="Números das notas"
                    descricao="Como as notas aparecem na tela de Caminhões. Vale na hora para todas as telas abertas."
                    p={p}>
                    {linha(
                        'Mostrar as notas do caminhão no "Iniciar recebimento"',
                        <>Quem está na doca vê as notas da linha com caixinhas: confirma as que vieram, tira as que não vieram (voltam a ser outra linha) e junta notas de outra linha azul, quando o mesmo caminhão traz mais de um fornecedor. Desligado, o caminhão é a linha que o sistema montou.</>,
                        opcoes.notasNoInicio, 'notasNoInicio',
                    )}
                    {linha(
                        'Não mostrar o número das notas do fornecedor',
                        <>Vem ligado: a tela e a planilha mostram só o caminhão, as lojas e a situação, sem o número da NF (o número nem sai do servidor).</>,
                        opcoes.esconderNumeros, 'esconderNumeros',
                    )}
                </Cartao>

                <Cartao titulo="Começar do zero"
                    descricao="Limpa a tela de Caminhões: ela passa a mostrar só o que chegar a partir de agora. Nada é apagado das notas: dá para voltar a mostrar tudo."
                    p={p}>
                    <p className="text-sm mb-3" style={{ color: p.TEXT }}>
                        {quando
                            ? <>A tela mostra o que chegou a partir de <strong>{quando}</strong>.</>
                            : 'A tela mostra tudo o que chegou.'}
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        {confirmandoZero ? (
                            <>
                                <span className="text-sm" style={{ color: p.TEXT }}>Os caminhões que estão na tela agora vão sumir. Continuar?</span>
                                <button type="button" onClick={() => comeco('agora')} disabled={salvando}
                                    className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-50"
                                    style={{ background: p.ACCENT, color: '#fff' }}>Sim, começar do zero</button>
                                <button type="button" onClick={() => setConfirmandoZero(false)} className="text-sm px-3 py-2" style={{ color: p.MUTED }}>Não</button>
                            </>
                        ) : (
                            <button type="button" onClick={() => setConfirmandoZero(true)} disabled={salvando}
                                className="text-sm font-medium px-3.5 py-2 rounded-lg disabled:opacity-50"
                                style={{ background: p.ACCENT, color: '#fff' }}>Começar do zero agora</button>
                        )}
                        {quando && !confirmandoZero && (
                            <button type="button" onClick={() => comeco('tudo')} disabled={salvando}
                                className="text-sm px-3.5 py-2 rounded-lg disabled:opacity-50"
                                style={{ color: p.TEXT, border: `1px solid ${p.BORDER}` }}>Mostrar tudo de novo</button>
                        )}
                    </div>
                </Cartao>
            </div>
        </Secoes>
    );
}
