import { FormEvent, ReactNode, useEffect, useMemo } from 'react';
import { useForm } from '@inertiajs/react';
import { Campo, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { ChipPrioridade, Contador, EscolhaDeLojas, EscolhaDePrioridade, useQuemEsta } from '@/Components/solicitacoes/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';
import { PreviaDoErp } from '@/Components/solicitacoes/Erp';

import { formatarParaErp, lembrarNome, Loja, MAX_TEXTO_ERP, nomeLembrado, Pessoa, Prioridade } from '@/lib/solicitacoes';

/**
 * O pedido a um setor. Sem login: o nome, o que precisa e a prioridade; se o
 * setor tem a lista de pessoas, dá para escolher quem precisa atender. As
 * lojas do pedido (uma, várias ou todas, pelo número) são obrigatórias quando
 * há lojas no cadastro de Solicitações › Lojas. Depois de enviar, a pessoa vai para a página do pedido, com o
 * link para acompanhar.
 *
 * No computador conectado com a senha de um setor, o formulário pergunta
 * primeiro "Quem está pedindo?" (as pessoas desse setor): o pedido entra em
 * "Feitos pelo setor", no painel do setor, com o nome de quem pediu. Escolher
 * a pessoa preenche "Seu nome". Quem pediu da última vez neste computador vem
 * primeiro, mas ninguém vem marcado: o computador é dividido.
 *
 * Tipo com o formato do ERP (ex.: "Acerto de estoque"): a descrição vira a
 * lista de itens, um por linha, código;quantidade. A prévia mostra como cada
 * linha vai para o setor, completada com zeros (00000000000000;0000000.000),
 * e o que precisa de correção. Quem confere de verdade é o servidor.
 */
export default function Formulario({ setor, tipos, pessoas, lojas, conta, origem = null }: {
    setor: { nome: string; slug: string };
    tipos: { id: number; nome: string; erp: boolean }[];
    pessoas: Pessoa[];
    lojas: Loja[];
    conta: { nome: string } | null;
    /** O setor deste computador (conectado com a senha dele) e as pessoas dele. */
    origem?: { setor: string; setorId: number; pessoas: Pessoa[] } | null;
}) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    // As lojas vão pelo número (lojas_numeros), do cadastro de Solicitações › Lojas.
    const form = useForm<{ nome: string; tipo: string; lojas_numeros: number[]; pessoa_id: string; origem_pessoa_id: string; descricao: string; prioridade: Prioridade; website: string }>({
        nome: conta?.nome ?? '', tipo: '', lojas_numeros: [], pessoa_id: '', origem_pessoa_id: '', descricao: '', prioridade: 'normal', website: '',
    });
    // Quem pediu da última vez neste computador vem primeiro (sem vir marcado).
    const chaveQuemPede = origem ? `solicitacoes:quem-pede:${origem.setorId}` : null;
    const ultimoQuePediu = useMemo(() => {
        try { return chaveQuemPede ? Number(localStorage.getItem(chaveQuemPede)) || 0 : 0; } catch { return 0; }
    }, [chaveQuemPede]);
    const quemPode = useMemo(() => [...(origem?.pessoas ?? [])].sort((a, b) => (b.id === ultimoQuePediu ? 1 : 0) - (a.id === ultimoQuePediu ? 1 : 0)),
        [origem, ultimoQuePediu]);

    const tipoEscolhido = tipos.find(t => String(t.id) === form.data.tipo);
    const doErp = !!tipoEscolhido?.erp;
    const previa = useMemo(() => (doErp ? formatarParaErp(form.data.descricao) : null), [doErp, form.data.descricao]);
    const maximo = doErp ? MAX_TEXTO_ERP : 2000;

    useEffect(() => {
        if (!conta && !form.data.nome) form.setData('nome', nomeLembrado());
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        lembrarNome(form.data.nome);
        if (chaveQuemPede && form.data.origem_pessoa_id) {
            try { localStorage.setItem(chaveQuemPede, form.data.origem_pessoa_id); } catch { /* */ }
        }
        // "Quem está pedindo?" só vai do computador do setor (sem ele, o servidor nem pergunta).
        form.transform(({ origem_pessoa_id, ...resto }) => (origem ? { ...resto, origem_pessoa_id } : resto));
        form.post(route('solicitacoes.publico.enviar', setor.slug));
    };

    return (
        <LayoutPublico titulo={`Pedido para ${setor.nome}`} caminho={[...inicioDoCaminho(temConta, true), { rotulo: setor.nome }]}>
            <Cartao>
                <p className="text-xs font-medium uppercase tracking-wide" style={{ color: p.MUTED }}>Pedido para</p>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>{setor.nome}</h1>

                <form onSubmit={enviar} className="mt-5 space-y-4" noValidate>
                    {origem && quemPode.length > 0 && (
                        <Grupo rotulo="Quem está pedindo?" erro={form.errors.origem_pessoa_id}
                            dica={`Este computador está conectado como o setor ${origem.setor}: o pedido aparece em “Feitos pelo setor”, com o nome de quem pediu.`}>
                            <div role="radiogroup" aria-label="Quem está pedindo" className="flex flex-wrap gap-2">
                                {quemPode.map(x => {
                                    const marcada = form.data.origem_pessoa_id === String(x.id);
                                    return (
                                        <button key={x.id} type="button" role="radio" aria-checked={marcada}
                                            onClick={() => {
                                                form.setData(d => ({ ...d, origem_pessoa_id: String(x.id), nome: x.nome }));
                                                form.clearErrors('origem_pessoa_id', 'nome');
                                            }}
                                            className="rounded-full px-3 py-1.5 text-sm font-medium transition focus-visible:outline focus-visible:outline-2"
                                            style={marcada
                                                ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                                                : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${x.id === ultimoQuePediu ? p.ACCENT : p.BORDER}`, outlineColor: p.ACCENT }}>
                                            {x.nome}
                                        </button>
                                    );
                                })}
                            </div>
                        </Grupo>
                    )}

                    <Campo rotulo="Seu nome" erro={form.errors.nome}
                        dica={conta ? 'Você está conectado no sistema: o pedido também fica em “Meus pedidos”.' : undefined}>
                        <input value={form.data.nome} onChange={e => form.setData('nome', e.target.value)} autoComplete="name" maxLength={80}
                            className={classeEntrada} style={estiloEntrada(p, !!form.errors.nome)} />
                    </Campo>

                    {tipos.length > 0 && (
                        <Campo rotulo="O que é?" erro={form.errors.tipo}>
                            <select value={form.data.tipo} onChange={e => form.setData('tipo', e.target.value)}
                                className={classeEntrada} style={estiloEntrada(p, !!form.errors.tipo)}>
                                <option value="">Escolha</option>
                                {tipos.map(t => <option key={t.id} value={t.id}>{t.nome}</option>)}
                                <option value="outro">Outro assunto</option>
                            </select>
                        </Campo>
                    )}

                    {lojas.length > 0 && (
                        <Grupo rotulo="Para qual loja?" erro={form.errors.lojas_numeros}
                            dica="Marque uma ou mais. “Todas as lojas” marca todas de uma vez.">
                            <EscolhaDeLojas lojas={lojas} valor={form.data.lojas_numeros} onChange={ids => { form.setData('lojas_numeros', ids); form.clearErrors('lojas_numeros'); }} />
                        </Grupo>
                    )}

                    {pessoas.length > 0 && (
                        <Grupo rotulo="Quem precisa atender?" erro={form.errors.pessoa_id}
                            dica="Escolha alguém se o pedido é para uma pessoa específica. Ela recebe o aviso na tela.">
                            <div role="radiogroup" aria-label="Quem precisa atender" className="flex flex-wrap gap-2">
                                {[{ id: '', nome: 'Qualquer pessoa do setor' }, ...pessoas.map(x => ({ id: String(x.id), nome: x.nome }))].map(x => {
                                    const marcada = form.data.pessoa_id === x.id;
                                    return (
                                        <button key={x.id || 'qualquer'} type="button" role="radio" aria-checked={marcada}
                                            onClick={() => form.setData('pessoa_id', x.id)}
                                            className="rounded-full px-3 py-1.5 text-sm font-medium transition focus-visible:outline focus-visible:outline-2"
                                            style={marcada
                                                ? { background: p.ACCENT, color: '#fff', border: `1px solid ${p.ACCENT}`, outlineColor: p.ACCENT }
                                                : { background: p.SURFACE, color: p.TEXT, border: `1px solid ${p.BORDER}`, outlineColor: p.ACCENT }}>
                                            {x.nome}
                                        </button>
                                    );
                                })}
                            </div>
                        </Grupo>
                    )}

                    {doErp ? (
                        <Campo rotulo="Itens: um por linha, código;quantidade" erro={form.errors.descricao}
                            dica="O código vai com 14 números e a quantidade com 7 números e 3 casas: o que faltar, o sistema completa com zeros. Use a vírgula só nas casas decimais.">
                            <textarea value={form.data.descricao} onChange={e => form.setData('descricao', e.target.value)} rows={8} maxLength={maximo}
                                placeholder={'7891234567890;12\n7891000100103;3,5'} spellCheck={false}
                                className={`${classeEntrada} font-mono`} style={estiloEntrada(p, !!form.errors.descricao)} />
                            <Contador atual={form.data.descricao.length} maximo={maximo} />
                        </Campo>
                    ) : (
                        <Campo rotulo="O que você precisa?" erro={form.errors.descricao}>
                            <textarea value={form.data.descricao} onChange={e => form.setData('descricao', e.target.value)} rows={6} maxLength={maximo}
                                placeholder={`Conte com detalhes: produto, código, ${lojas.length > 0 ? '' : 'loja, '}quantidade… o que ajudar o setor a resolver sem precisar te procurar.`}
                                className={classeEntrada} style={estiloEntrada(p, !!form.errors.descricao)} />
                            <Contador atual={form.data.descricao.length} maximo={maximo} />
                        </Campo>
                    )}

                    {previa && (previa.linhas.length > 0 || previa.erros.length > 0) && <PreviaDoErp linhas={previa.linhas} erros={previa.erros} />}

                    {/* Acerto de estoque (tipo do ERP) é sempre urgente: não pergunta. */}
                    {doErp ? (
                        <p className="flex flex-wrap items-center gap-2 text-sm" style={{ color: p.MUTED }}>
                            <ChipPrioridade prioridade="urgente" /> {tipoEscolhido?.nome ?? 'Este pedido'} vai sempre como urgente.
                        </p>
                    ) : (
                        <Grupo rotulo="Prioridade" erro={form.errors.prioridade}>
                            <EscolhaDePrioridade valor={form.data.prioridade} onChange={v => form.setData('prioridade', v)} />
                        </Grupo>
                    )}

                    {/* Campo-isca: escondido de pessoas; robô costuma preencher. */}
                    <div aria-hidden className="absolute -left-[9999px] h-0 w-0 overflow-hidden">
                        <label>Site <input tabIndex={-1} autoComplete="off" value={form.data.website} onChange={e => form.setData('website', e.target.value)} /></label>
                    </div>

                    <button type="submit" disabled={form.processing}
                        className="w-full rounded-md px-3 py-2.5 text-sm font-semibold text-white disabled:opacity-60 sm:w-auto sm:px-6"
                        style={{ background: p.ACCENT }}>
                        {form.processing ? 'Enviando…' : 'Enviar pedido'}
                    </button>
                    <p className="text-xs" style={{ color: p.MUTED }}>Depois de enviar, você recebe um link para ver se o pedido já foi feito.</p>
                </form>
            </Cartao>
        </LayoutPublico>
    );
}

/**
 * Como o Campo, mas para um grupo de botões: o Campo é um <label>, e um clique
 * no espaço entre os botões marcaria o primeiro deles.
 */
function Grupo({ rotulo, erro, dica, children }: { rotulo: string; erro?: string; dica?: string; children: ReactNode }) {
    const { p } = usePaletas();
    return (
        <fieldset className="block text-sm">
            <legend className="mb-1 block text-xs font-medium" style={{ color: p.MUTED }}>{rotulo}</legend>
            {children}
            {dica && !erro && <span className="mt-1 block text-xs" style={{ color: p.MUTED }}>{dica}</span>}
            {erro && <span className="mt-1 block text-xs" style={{ color: p.RED }}>{erro}</span>}
        </fieldset>
    );
}
