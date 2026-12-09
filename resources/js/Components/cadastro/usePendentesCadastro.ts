import { useEffect, useState } from 'react';
import axios from 'axios';

const A_CADA = 60000;

/**
 * Quantas fichas de cadastro esperam esta pessoa — o número ao lado de
 * "Cadastro" na navbar. Para o comprador, só as que o fornecedor o escolheu e
 * que ainda não têm o parecer dele.
 *
 * Pergunta ao servidor a cada minuto (com a aba visível), ao voltar para a aba
 * e quando a tela de fichas avisa que algo mudou ('cadastro:fichas-atualizadas').
 */
export default function usePendentesCadastro(ativo: boolean): number {
    const [pendentes, setPendentes] = useState(0);

    useEffect(() => {
        if (!ativo) return;
        let vivo = true;
        const buscar = () => {
            if (document.hidden) return;
            axios.get(route('cadastro.fichas.pendentes'))
                .then(r => { if (vivo) setPendentes(Number(r.data?.pendentes) || 0); })
                .catch(() => { /* sem rede: o número fica como estava */ });
        };
        buscar();
        const timer = setInterval(buscar, A_CADA);
        window.addEventListener('focus', buscar);
        window.addEventListener('cadastro:fichas-atualizadas', buscar);
        return () => {
            vivo = false;
            clearInterval(timer);
            window.removeEventListener('focus', buscar);
            window.removeEventListener('cadastro:fichas-atualizadas', buscar);
        };
    }, [ativo]);

    return pendentes;
}
