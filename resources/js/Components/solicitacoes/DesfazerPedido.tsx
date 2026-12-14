import { ReactNode, useState } from 'react';
import { router } from '@inertiajs/react';
import { Aviso, Botao, usePaletas } from '@/Components/padaria/ui';
import { esquecerCodigo } from '@/lib/solicitacoes';
import { Dialogo } from './ui';

/**
 * "Desfazer o pedido" (pedido de 14/12/2026): enquanto ninguém do setor marcou
 * "Estou fazendo", quem pediu tira o pedido da fila. Pedido enviado não se
 * edita: errou, desfaz e faz outro. Pergunta antes, porque não tem volta.
 *
 * O servidor confere de novo (alguém pode ter pegado o pedido agora há
 * pouco). Se pegou, a página volta com a situação nova e a janela explica.
 * Por isso a janela fica aberta mesmo quando `pode` vira falso.
 *
 * `voltarParaLista`: em "Feitos por mim" a tela continua a mesma; na página
 * do pedido, vai para o formulário do setor (o pedido não existe mais).
 * `moldura`: o que fica em volta do botão (só aparece junto com ele).
 */
export default function DesfazerPedido({ codigo, codigoLegivel, setor, pode, voltarParaLista = false, compacto = false, moldura }: {
    codigo: string; codigoLegivel: string; setor: string | null; pode: boolean; voltarParaLista?: boolean; compacto?: boolean;
    moldura?: (botao: ReactNode) => ReactNode;
}) {
    const { p } = usePaletas();
    const [aberto, setAberto] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState('');

    const desfazer = () => {
        setEnviando(true);
        setErro('');
        router.post(route('solicitacoes.publico.desfazer', codigo), voltarParaLista ? { voltar: 'lista' } : {}, {
            preserveScroll: true,
            onSuccess: () => { esquecerCodigo(codigo); setAberto(false); },
            onError: e => setErro(String(e.desfazer ?? Object.values(e)[0] ?? 'Não foi possível desfazer. Tente de novo.')),
            onFinish: () => setEnviando(false),
        });
    };

    return (
        <>
            {pode && (moldura ?? (b => b))(compacto ? (
                <button type="button" onClick={() => setAberto(true)} className="text-xs font-medium hover:underline" style={{ color: p.RED }}>
                    Desfazer pedido
                </button>
            ) : (
                <Botao perigo onClick={() => setAberto(true)}>Desfazer pedido</Botao>
            ))}
            {aberto && (
                <Dialogo titulo={`Desfazer o pedido ${codigoLegivel}?`} aoFechar={() => setAberto(false)} travado={enviando}
                    subtitulo={setor ? `Pedido para ${setor}` : undefined}>
                    {erro ? <Aviso>{erro}</Aviso> : (
                        <>
                            <p className="text-sm" style={{ color: p.TEXT }}>
                                O pedido sai da fila {setor ? `de ${setor}` : 'do setor'} e <strong>não tem volta</strong>.
                                Dá para desfazer só enquanto ninguém do setor começou a fazer.
                            </p>
                            <p className="text-sm" style={{ color: p.MUTED }}>Precisa mudar alguma coisa? Desfaça e faça um novo pedido.</p>
                        </>
                    )}
                    <div className="flex justify-end gap-2">
                        <Botao onClick={() => setAberto(false)} disabled={enviando}>{erro ? 'Fechar' : 'Voltar'}</Botao>
                        {!erro && (
                            <button type="button" onClick={desfazer} disabled={enviando}
                                className="rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.RED }}>
                                {enviando ? 'Desfazendo…' : 'Desfazer pedido'}
                            </button>
                        )}
                    </div>
                </Dialogo>
            )}
        </>
    );
}
