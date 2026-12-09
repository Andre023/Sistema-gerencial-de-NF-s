import { Head } from '@inertiajs/react';
import { usePaleta } from '@/lib/tema';

/**
 * Como o fornecedor preenche a ficha — página pública, sem login. O texto veio
 * do guia do Hiper Compras ("ficha-fornecedor"); os prints de lá mostravam as
 * telas daquele sistema e ficaram de fora.
 */
const PASSOS: { titulo: string; texto: string }[] = [
    { titulo: 'Abra o link recebido', texto: 'Abra o link da ficha que o Hiper Comercial enviou. Não é preciso login nem senha: a página mostra só o formulário.' },
    { titulo: 'Preencha os dados do fornecedor e do produto', texto: 'Informe Razão Social, CNPJ (numérico ou alfanumérico), descrição, marca e peso ou volume do produto. Os campos marcados como IMPORTANTE devem ser conferidos com atenção: errar nesses atrasa o cadastro.' },
    { titulo: 'Informe código de barras, faturamento e preço', texto: 'Digite o código de barras (EAN): um código só, apenas números, sem espaço nem vírgula. Escolha o Tipo de Faturamento (Unidade, Caixa ou Quilo) e, se for Caixa ou Quilo, a quantidade. Informe o NCM, o código do produto na sua nota e o preço de custo. Se houver o campo de comprador, escolha na lista o comprador que atende a sua empresa: é por essa escolha que o comprador certo recebe a sua ficha.' },
    { titulo: 'Adicione as fotos (obrigatório)', texto: 'Cada produto precisa de pelo menos 1 foto, e pode ter 2: uma da embalagem e outra do código de barras ou do rótulo. Sem foto, a ficha não é enviada. As fotos são reduzidas automaticamente e ficam guardadas enquanto a ficha está em análise; o Hiper as apaga 14 dias depois de cadastrar ou recusar o produto.' },
    { titulo: 'Tem mais de um produto? Adicione outro', texto: 'Cada ficha é um produto, mas você pode mandar vários de uma vez (até 10). Com o primeiro preenchido, clique em "+ Adicionar outro produto": ele vai para a lista de produtos prontos para enviar e o formulário volta limpo, já com os dados da empresa. Na lista, "Editar" corrige um produto e "Remover" tira da lista.' },
    { titulo: 'Escreva observações e envie', texto: 'Use as observações para avisar qualquer detalhe importante e clique em "Enviar ficha" (com mais de um produto, o botão mostra o total). Se algum campo estiver errado, ele fica destacado em vermelho com a explicação.' },
    { titulo: 'Confirme o envio', texto: 'Ao terminar aparece a confirmação com a quantidade de fichas recebidas. Se o envio falhar no meio, os produtos já enviados saem da lista e os que faltam continuam nela: clique em enviar de novo. Para mandar outros produtos depois, clique em "Enviar outro produto": os dados da empresa continuam preenchidos.' },
];

export default function GuiaFichaPublica() {
    const { p } = usePaleta();

    return (
        <main className="min-h-screen px-4 py-8 sm:py-12" style={{ background: p.BG }}>
            <Head title="Como preencher a ficha de cadastro" />
            <div className="mx-auto max-w-2xl">
                <header className="flex flex-wrap items-center gap-4">
                    <img src="/img/hiper-comercial.png" alt="Hiper Comercial Monlevade" width={75} height={55} />
                    <div className="min-w-0 flex-1">
                        <h1 className="text-xl sm:text-2xl font-semibold tracking-tight" style={{ color: p.TEXT }}>Como preencher a ficha de cadastro</h1>
                        <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Passo a passo para enviar os dados dos seus produtos ao Hiper Comercial.</p>
                    </div>
                    <a href={route('ficha-publica.mostrar')} className="rounded-lg px-4 py-2.5 text-sm font-semibold text-white" style={{ background: p.ACCENT }}>
                        Abrir o formulário
                    </a>
                </header>

                <ol className="mt-8 space-y-4">
                    {PASSOS.map((passo, i) => (
                        <li key={passo.titulo} className="flex gap-4 rounded-xl p-5" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold tabular-nums"
                                style={{ background: p.ACCENT + '1a', color: p.ACCENT }}>{i + 1}</span>
                            <div className="min-w-0">
                                <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>{passo.titulo}</h2>
                                <p className="mt-1 text-sm leading-relaxed" style={{ color: p.MUTED }}>{passo.texto}</p>
                            </div>
                        </li>
                    ))}
                </ol>
            </div>
        </main>
    );
}
