import { useCallback, useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import axios from 'axios';
import { biparSolicitacao } from '@/lib/som';
import {
    aindaNaoAnunciados, AvisoNaTela, avisarNoWindows, juntarAvisos, NovaSolicitacao, PilhaDeSolicitacoes, somLigado, useSetorConectado,
} from './AvisosDoSetor';

/**
 * Os avisos de pedido novo na tela da CONTA de quem está na lista de um setor
 * (a pessoa ligada à conta em Ajustes do setor ou em Configurações › Pessoas
 * dos setores). Chegam em qualquer tela do sistema, sem a senha do setor:
 *
 *   • os pedidos em que quem pediu escolheu esta pessoa;
 *   • os pedidos para o setor em que ninguém foi escolhido.
 *
 * O cartão é o mesmo do setor (canto inferior esquerdo, com a prioridade; alta
 * e urgente ficam até alguém fechar), com o mesmo som e o aviso do Windows.
 *
 * Com o navegador TAMBÉM logado como o mesmo setor, quem avisa é o setor (que
 * vê a fila inteira), para o mesmo pedido não aparecer duas vezes.
 *
 * Como chega: evento ao vivo no canal pessoal da conta (`usuario.{id}`, que o
 * chat e o sino também usam: aqui só se para de ouvir este evento, nunca se sai
 * do canal) e, por garantia, uma conferência a cada 45 segundos.
 */

interface ContaNoSetor { pessoaId: number; setorId: number; setorNome: string }

const INTERVALO = 45_000;
const EVENTO = '.SolicitacaoParaVoce';

/** Em Solicitações, a lista onde o pedido está: "Para mim" (escolheram a pessoa) ou a fila do setor. */
const onde = (paraVoce: boolean) => route('solicitacoes.index', { ver: paraVoce ? 'para-mim' : 'fila' });

/** O último pedido que esta conta já conhecia. Fica no módulo: sobrevive à troca de página. */
let ultimaDaConta: number | undefined;

export default function AvisosDaConta() {
    const props = usePage().props as { contaNoSetor?: ContaNoSetor | null; auth?: { user?: { id: number } | null; can?: { usarSolicitacoes?: boolean } } };
    const conta = props.contaNoSetor ?? null;
    const userId = props.auth?.user?.id ?? null;
    const podeAbrirSolicitacoes = !!props.auth?.can?.usarSolicitacoes;
    const { setor: setorDoNavegador } = useSetorConectado();

    // O setor logado neste navegador já avisa tudo da fila dele.
    const ativo = conta !== null && userId !== null && setorDoNavegador?.id !== conta.setorId;
    const setorNome = conta?.setorNome ?? '';

    const [avisos, setAvisos] = useState<AvisoNaTela[]>([]);
    const emCurso = useRef(false);
    const deNovo = useRef(false);

    const verificar = useCallback(async (): Promise<void> => {
        if (!ativo || userId === null) return;
        if (emCurso.current) { deNovo.current = true; return; }
        emCurso.current = true;
        try {
            const anterior = ultimaDaConta;
            const { data } = await axios.get(route('solicitacoes.avisos'), { params: anterior === undefined ? {} : { depois: anterior } });
            ultimaDaConta = Math.max(anterior ?? 0, data.ultimaId ?? 0);

            const novas: NovaSolicitacao[] = data.novas ?? [];
            if (anterior !== undefined && novas.length) {
                setAvisos(a => juntarAvisos(a, novas.map(n => ({ ...n, chave: `conta-${n.id}` }))));
                const anunciar = await aindaNaoAnunciados(`conta:${userId}`, novas.map(n => n.id));
                if (anunciar.length) {
                    if (somLigado()) biparSolicitacao();
                    novas.filter(n => anunciar.includes(n.id))
                        .forEach(n => avisarNoWindows(setorNome, n, podeAbrirSolicitacoes ? onde(!!n.paraVoce) : route('solicitacoes.setor.painel')));
                }
            }
        } catch {
            /* sem rede ou sessão vencida: a próxima conferência tenta de novo */
        } finally {
            emCurso.current = false;
            if (deNovo.current) { deNovo.current = false; void verificar(); }
        }
    }, [ativo, userId, setorNome, podeAbrirSolicitacoes]);

    useEffect(() => {
        if (!ativo || userId === null) return;
        void verificar();

        const canal = `usuario.${userId}`;
        let ouvindo = false;
        try {
            window.Echo?.private(canal).listen(EVENTO, () => void verificar());
            ouvindo = true;
        } catch { /* sem tempo real: a conferência periódica cobre */ }

        const relogio = window.setInterval(() => void verificar(), INTERVALO);
        const aoVoltar = () => { if (document.visibilityState === 'visible') void verificar(); };
        document.addEventListener('visibilitychange', aoVoltar);

        return () => {
            window.clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            // O canal é dividido com o chat e o sino: só para de ouvir este evento.
            if (ouvindo) { try { window.Echo?.private(canal).stopListening(EVENTO); } catch { /* */ } }
        };
    }, [ativo, userId, verificar]);

    const fechar = useCallback((chave: string) => setAvisos(a => a.filter(x => x.chave !== chave)), []);

    if (!ativo) return null;

    return (
        <PilhaDeSolicitacoes avisos={avisos} titulo={`Solicitação · ${setorNome}`} onFechar={fechar}
            link={!podeAbrirSolicitacoes
                ? { href: route('solicitacoes.setor.painel'), rotulo: 'Abrir a fila do setor' }
                : avisos.some(a => a.paraVoce)
                    ? { href: onde(true), rotulo: 'Ver os pedidos para você' }
                    : { href: onde(false), rotulo: 'Ver a fila do setor' }} />
    );
}
