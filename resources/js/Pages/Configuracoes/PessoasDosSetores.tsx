import { Head, Link } from '@inertiajs/react';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import { usePaletas } from '@/Components/padaria/ui';
import { ListaDePessoas, PessoaDaLista, RotasDePessoas } from '@/Components/solicitacoes/ListasDoSetor';

/**
 * Configurações › Pessoas dos setores (só o administrador): quem trabalha em
 * cada setor das Solicitações e a conta do sistema de cada pessoa, todos os
 * setores numa tela.
 *
 * É a mesma lista dos Ajustes de cada setor (Solicitações › Setores e senhas,
 * também só do administrador), com as mesmas regras: uma conta fica em um setor só, quem sai da lista solta a conta e
 * nada se apaga. Com a conta ligada, a pessoa recebe na tela os pedidos para
 * ela, sem precisar da senha do setor.
 */

interface Setor { id: number; nome: string; pessoas: PessoaDaLista[] }

const rotasDoSetor = (setorId: number): RotasDePessoas => ({
    criar: route('configuracoes.pessoas-setores.pessoas.store', setorId),
    atualizar: id => route('configuracoes.pessoas-setores.pessoas.update', id),
    ligar: id => route('configuracoes.pessoas-setores.pessoas.conta', id),
    soltar: id => route('configuracoes.pessoas-setores.pessoas.conta.destroy', id),
    contas: route('configuracoes.pessoas-setores.contas'),
});

export default function PessoasDosSetores({ setores, desativados }: { setores: Setor[]; desativados: number }) {
    const { p } = usePaletas();
    const ligadas = setores.reduce((n, s) => n + s.pessoas.filter(x => x.ativo && x.conta).length, 0);
    const naLista = setores.reduce((n, s) => n + s.pessoas.filter(x => x.ativo).length, 0);

    return (
        <Secoes atual="pessoas-setores">
            <Head title="Configurações — Pessoas dos setores" />
            <div className="space-y-5">
                <Cartao titulo="Pessoas dos setores" p={p}
                    descricao="Quem trabalha em cada setor das Solicitações e a conta do sistema de cada pessoa. É a mesma lista dos Ajustes de cada setor, em Setores e senhas.">
                    <ul className="space-y-1.5 text-sm" style={{ color: p.TEXT }}>
                        <li>• Quem pede escolhe nesta lista a pessoa que precisa atender.</li>
                        <li>• Com a conta ligada, a pessoa recebe o aviso na tela, em qualquer página do sistema, sem a senha do setor.</li>
                        <li>• Uma conta fica em um setor só. Quem sai da lista solta a conta, e nada se apaga.</li>
                    </ul>
                    <p className="mt-3 text-xs" style={{ color: p.MUTED }}>
                        {naLista === 0 ? 'Ninguém nas listas ainda.' : `${naLista} ${naLista === 1 ? 'pessoa' : 'pessoas'} nas listas, ${ligadas} com a conta ligada.`}
                        {' '}Para criar setores ou trocar senhas: <Link href={route('solicitacoes.setores.index')} className="font-medium underline" style={{ color: p.ACCENT }}>Setores e senhas</Link>.
                    </p>
                </Cartao>

                {setores.length === 0 ? (
                    <Cartao titulo="Nenhum setor ativo" p={p}>
                        <p className="text-sm" style={{ color: p.MUTED }}>Crie o primeiro setor em “Setores e senhas”.</p>
                    </Cartao>
                ) : (
                    <div className="grid gap-5 xl:grid-cols-2">
                        {setores.map(s => (
                            <ListaDePessoas key={s.id} titulo={s.nome} pessoas={s.pessoas} rotas={rotasDoSetor(s.id)}
                                explicacao="Ao digitar o nome, aparecem as contas do sistema com nome parecido. Conta que já está em algum setor não aparece." />
                        ))}
                    </div>
                )}

                {desativados > 0 && (
                    <p className="text-xs" style={{ color: p.MUTED }}>
                        {desativados === 1 ? '1 setor desativado não aparece aqui.' : `${desativados} setores desativados não aparecem aqui.`}
                    </p>
                )}
            </div>
        </Secoes>
    );
}
