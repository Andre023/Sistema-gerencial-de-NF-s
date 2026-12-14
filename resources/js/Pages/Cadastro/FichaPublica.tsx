import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import { usePaleta } from '@/lib/tema';
import {
    CampoFicha, ConfigFicha, DICAS_CAMPO, ehDadoDaEmpresa, filtrarDigitacao, normalizarCnpj,
    nomeDaFoto, reduzirImagem, somenteDigitos, tecladoDoCampo, validarCampo,
} from '@/lib/fichaCadastro';

/**
 * A ficha que o fornecedor preenche, sem login. Veio do Hiper Compras
 * (FichaPublica.jsx), com o mesmo comportamento:
 *
 *   • até 10 produtos de uma vez ("+ Adicionar outro produto");
 *   • os dados da empresa (Razão Social, CNPJ, comprador…) continuam
 *     preenchidos de um produto para o outro, e depois do envio;
 *   • 1 ou 2 fotos por produto, OBRIGATÓRIAS desde 09/12/2026 (o servidor
 *     também recusa sem foto), reduzidas no próprio aparelho;
 *   • campo-isca contra robôs; a resposta nunca devolve dados.
 */

const MAX_FOTOS = 2;
const FOTO_OBRIGATORIA = 'Envie pelo menos uma foto do produto.';
const MAX_LOTE = 10;

interface Foto { blob: Blob; url: string }
interface Valores { [campo: string]: unknown; extras: Record<string, string>; observacao: string; website: string }
interface Produto { valores: Valores; fotos: Foto[] }

const vazio = (campos: CampoFicha[]): Valores => ({
    ...Object.fromEntries(campos.filter(c => !c.id.startsWith('extra_')).map(c => [c.id, ''])),
    extras: {}, observacao: '', website: '',
});

/** Próximo produto: só os dados da empresa continuam. */
const produtoVazio = (atuais: Valores, campos: CampoFicha[], empresa: string[]): Valores => {
    const novo = vazio(campos);
    for (const id of empresa) {
        if (id.startsWith('extra_')) novo.extras[id] = atuais.extras?.[id] ?? '';
        else novo[id] = atuais[id] ?? '';
    }
    return novo;
};

const temProduto = (v: Valores, fotos: Foto[], empresa: string[]) => fotos.length > 0
    || Object.entries(v).some(([id, valor]) => typeof valor === 'string' && !empresa.includes(id) && id !== 'website' && valor.trim() !== '')
    || Object.entries(v.extras).some(([id, valor]) => !empresa.includes(id) && String(valor).trim() !== '');

const resumo = (p: Produto) => [p.valores.descricao, p.valores.ean].filter(Boolean).join(' · ') || 'Produto sem descrição';

export default function FichaPublica({ config }: { config: ConfigFicha }) {
    const { p } = usePaleta();
    const campos = config.campos;
    const empresa = useMemo(() => campos.filter(ehDadoDaEmpresa).map(c => c.id), [campos]);
    const primeiroDoProduto = campos.find(c => !empresa.includes(c.id))?.id;

    const [valores, setValores] = useState<Valores>(() => vazio(campos));
    const [erros, setErros] = useState<Record<string, string>>({});
    const [fotos, setFotos] = useState<Foto[]>([]);
    const [erroFoto, setErroFoto] = useState('');
    const [lendoFoto, setLendoFoto] = useState(false);
    const [lote, setLote] = useState<Produto[]>([]);
    const [mensagem, setMensagem] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [enviadas, setEnviadas] = useState(0);
    const [empresaMantida, setEmpresaMantida] = useState(false);
    const seletor = useRef<HTMLInputElement>(null);
    const botaoFoto = useRef<HTMLButtonElement>(null);
    const focarAoVoltar = useRef(false);

    const total = lote.length + (lote.length === 0 || temProduto(valores, fotos, empresa) ? 1 : 0);

    useEffect(() => {
        if (enviadas || !focarAoVoltar.current) return;
        focarAoVoltar.current = false;
        document.getElementById(`ficha-${primeiroDoProduto}`)?.focus();
    }, [enviadas, primeiroDoProduto]);

    const valorCampo = (c: CampoFicha) => String(c.id.startsWith('extra_') ? valores.extras[c.id] ?? '' : valores[c.id] ?? '');
    const alterar = (c: CampoFicha, valor: string) => setValores(atual => c.id.startsWith('extra_')
        ? { ...atual, extras: { ...atual.extras, [c.id]: valor } }
        : { ...atual, [c.id]: valor });

    const conferir = (c: CampoFicha) => {
        const bruto = valorCampo(c);
        const limpo = c.id === 'cnpj' ? normalizarCnpj(bruto) : ['ean', 'dun', 'ncm'].includes(c.id) ? somenteDigitos(bruto) : bruto;
        if (limpo !== bruto) alterar(c, limpo);
        setErros(atual => ({ ...atual, [c.id]: validarCampo(c, limpo, valores) }));
    };

    /** Normaliza e confere o produto da tela. Devolve null quando há erro (já destacado). */
    function prepararProduto(): Produto | null {
        if (lendoFoto) {
            setMensagem('Espere a foto terminar de carregar e envie de novo.');
            return null;
        }
        const v: Valores = { ...valores, extras: { ...valores.extras } };
        for (const id of ['ean', 'dun', 'ncm']) if (id in v) v[id] = somenteDigitos(v[id]);
        if ('cnpj' in v) v.cnpj = normalizarCnpj(v.cnpj);
        const novos = Object.fromEntries(campos.map(c => [c.id, validarCampo(c, c.id.startsWith('extra_') ? v.extras[c.id] : v[c.id], v)]));
        setValores(v);
        setErros(novos);
        const primeiro = campos.find(c => novos[c.id]);
        const semFoto = fotos.length === 0;
        setErroFoto(semFoto ? FOTO_OBRIGATORIA : '');
        if (primeiro) {
            setMensagem(semFoto ? 'Corrija os campos destacados e adicione pelo menos uma foto.' : 'Corrija os campos destacados.');
            document.getElementById(`ficha-${primeiro.id}`)?.focus();
            return null;
        }
        if (semFoto) {
            setMensagem(FOTO_OBRIGATORIA);
            botaoFoto.current?.focus();
            return null;
        }
        return { valores: v, fotos };
    }

    async function adicionarFoto(e: React.ChangeEvent<HTMLInputElement>) {
        const arquivo = e.target.files?.[0];
        e.target.value = '';
        if (!arquivo || fotos.length >= MAX_FOTOS) return;
        setErroFoto('');
        setLendoFoto(true);
        try {
            const blob = await reduzirImagem(arquivo);
            setFotos(atuais => [...atuais, { blob, url: URL.createObjectURL(blob) }].slice(0, MAX_FOTOS));
        } catch (falha) {
            setErroFoto((falha as Error).message);
        } finally {
            setLendoFoto(false);
        }
    }

    function adicionarOutro() {
        setMensagem('');
        if (lote.length >= MAX_LOTE - 1) {
            setMensagem(`Envie até ${MAX_LOTE} produtos de cada vez. Envie estes e preencha os próximos em seguida.`);
            return;
        }
        const produto = prepararProduto();
        if (!produto) return;
        setLote(atual => [...atual, produto]);
        setValores(produtoVazio(produto.valores, campos, empresa));
        setFotos([]); setErros({}); setErroFoto('');
        document.getElementById(`ficha-${primeiroDoProduto}`)?.focus();
    }

    function editarDoLote(indice: number) {
        if (temProduto(valores, fotos, empresa)) {
            setMensagem('Adicione ou limpe o produto da tela antes de editar outro.');
            return;
        }
        setMensagem('');
        setValores(lote[indice].valores);
        setFotos(lote[indice].fotos);
        setLote(atual => atual.filter((_, i) => i !== indice));
    }

    function enviarOutro() {
        setValores(atual => produtoVazio(atual, campos, empresa));
        setErros({}); setFotos([]); setErroFoto(''); setMensagem('');
        setEmpresaMantida(empresa.length > 0);
        focarAoVoltar.current = true;
        setEnviadas(0);
    }

    function corpoDoEnvio(produto: Produto): FormData {
        const dados = new FormData();
        for (const [id, valor] of Object.entries(produto.valores)) {
            if (id === 'extras') continue;
            dados.append(id, String(valor ?? ''));
        }
        for (const [id, valor] of Object.entries(produto.valores.extras)) dados.append(`extras[${id}]`, valor);
        produto.fotos.forEach((foto, i) => dados.append('fotos[]', foto.blob, nomeDaFoto(foto.blob, i + 1)));
        dados.append('formRevision', String(config.revision));
        dados.append('formSchemaVersion', String(config.schemaVersion));
        return dados;
    }

    async function enviar(e: FormEvent) {
        e.preventDefault();
        if (enviando) return;
        setMensagem('');

        let fila = lote;
        // Com produtos já guardados, a tela vazia é ignorada; sozinha, ela precisa estar completa.
        const incluirTela = lote.length === 0 || temProduto(valores, fotos, empresa);
        if (incluirTela) {
            if (lote.length >= MAX_LOTE) { setMensagem(`Envie até ${MAX_LOTE} produtos de cada vez.`); return; }
            const produto = prepararProduto();
            if (!produto) return;
            fila = [...lote, produto];
        }

        setEnviando(true);
        let feitas = 0;
        try {
            for (const produto of fila) {
                await axios.post(route('ficha-publica.receber'), corpoDoEnvio(produto));
                feitas += 1;
            }
            setLote([]);
            setEnviadas(feitas);
        } catch (falha: any) {
            const status = falha?.response?.status;
            const motivo = status === 413 ? 'As fotos ficaram grandes demais. Remova uma foto ou use imagens menores.'
                : status === 419 ? 'A página ficou aberta por muito tempo. Recarregue a página e envie de novo.'
                    : falha?.response?.data?.error || 'Não foi possível enviar a ficha agora. Tente novamente em instantes.';
            const restantes = fila.slice(feitas);
            if (fila.length === 1) {
                if (falha?.response?.data?.errors) setErros(falha.response.data.errors);
                if (falha?.response?.data?.errors?.fotos) setErroFoto(falha.response.data.errors.fotos);
                setMensagem(motivo);
            } else {
                setLote(restantes);
                if (incluirTela) { setValores(produtoVazio(valores, campos, empresa)); setFotos([]); setErros({}); }
                setMensagem(`${feitas ? `${feitas} enviada(s). ` : ''}"${resumo(restantes[0])}" não foi enviado: ${motivo} Os produtos restantes continuam na lista.`);
            }
        } finally {
            setEnviando(false);
        }
    }

    const cartao = { background: p.SURFACE, border: `1px solid ${p.BORDER}` };
    const entrada = (erro?: string) => ({
        background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${erro ? p.RED : p.INPUT_BORDER}`,
    });
    const botaoPrincipal = 'inline-flex items-center justify-center rounded-lg px-5 py-2.5 text-sm font-semibold text-white transition disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2';
    const botaoLeve = 'inline-flex items-center justify-center rounded-lg px-4 py-2.5 text-sm font-medium transition disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2';

    const Topo = (
        <header className="flex items-center gap-4">
            <img src="/img/hiper-comercial.png" alt="Hiper Comercial Monlevade" width={75} height={55} className="shrink-0" />
            <div className="min-w-0">
                <h1 className="text-xl sm:text-2xl font-semibold tracking-tight" style={{ color: p.TEXT }}>{config.titulo}</h1>
                {config.introducao && <p className="mt-1 text-sm" style={{ color: p.MUTED }}>{config.introducao}</p>}
            </div>
        </header>
    );

    if (enviadas > 0) {
        return (
            <main className="min-h-screen px-4 py-8 sm:py-12" style={{ background: p.BG }}>
                <Head title="Ficha enviada" />
                <div className="mx-auto max-w-2xl space-y-6">
                    {Topo}
                    <section className="rounded-xl p-6 sm:p-8" style={cartao} role="status">
                        <h2 className="text-lg font-semibold" style={{ color: p.TEXT }}>Ficha enviada</h2>
                        <p className="mt-2 text-sm" style={{ color: p.MUTED }}>
                            {enviadas > 1 ? `Recebemos ${enviadas} fichas de produtos.` : 'Recebemos o cadastro do produto.'} O setor de cadastro fará a conferência e o registro.
                        </p>
                        <button type="button" onClick={enviarOutro} className={`${botaoPrincipal} mt-6`} style={{ background: p.ACCENT, outlineColor: p.ACCENT }}>
                            Enviar outro produto
                        </button>
                    </section>
                </div>
            </main>
        );
    }

    return (
        <main className="min-h-screen px-4 py-8 sm:py-12" style={{ background: p.BG }}>
            <Head title={config.titulo} />
            <div className="mx-auto max-w-3xl space-y-5">
                {Topo}
                <p className="text-sm">
                    <a href={route('ficha-publica.guia')} className="underline underline-offset-2" style={{ color: p.ACCENT }}>
                        Precisa de ajuda? Veja o passo a passo
                    </a>
                </p>

                <form onSubmit={enviar} noValidate className="space-y-5">
                    {lote.length > 0 && (
                        <section className="rounded-xl p-5" style={cartao} aria-label="Produtos já preenchidos">
                            <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>
                                Produtos prontos para enviar <span className="ml-1 font-normal" style={{ color: p.MUTED }}>{lote.length}</span>
                            </h2>
                            <ol className="mt-3 divide-y" style={{ borderColor: p.BORDER }}>
                                {lote.map((produto, i) => (
                                    <li key={i} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-sm" style={{ borderColor: p.BORDER }}>
                                        <span className="min-w-0 flex-1 truncate" style={{ color: p.TEXT }}>{resumo(produto)}</span>
                                        <button type="button" onClick={() => editarDoLote(i)} className="underline underline-offset-2" style={{ color: p.ACCENT }}>Editar</button>
                                        <button type="button" onClick={() => setLote(atual => atual.filter((_, j) => j !== i))} className="underline underline-offset-2" style={{ color: p.MUTED }}>Remover</button>
                                    </li>
                                ))}
                            </ol>
                            <p className="mt-2 text-xs" style={{ color: p.MUTED }}>Preencha abaixo o próximo produto. Os dados da empresa foram mantidos.</p>
                        </section>
                    )}

                    <section className="rounded-xl p-5 sm:p-6 space-y-5" style={cartao}>
                        {empresaMantida && lote.length === 0 && (
                            <p className="text-sm" role="status" style={{ color: p.MUTED }}>
                                Os dados da empresa do envio anterior foram mantidos. Confira e preencha o próximo produto.
                            </p>
                        )}
                        {config.aviso && (
                            <p className="rounded-lg px-4 py-3 text-sm" style={{ background: p.AMBER + '14', color: p.TEXT, border: `1px solid ${p.AMBER}40` }}>
                                {config.aviso}
                            </p>
                        )}
                        <div className="grid gap-x-5 gap-y-4 sm:grid-cols-2">
                            {campos.map(c => {
                                const id = `ficha-${c.id}`;
                                const erro = erros[c.id];
                                const obrigatorio = c.required || (c.id === 'qtd' && ['Caixa', 'Quilo'].includes(String(valores.compra ?? '')));
                                const descritores = [DICAS_CAMPO[c.id] && `${id}-dica`, erro && `${id}-erro`].filter(Boolean).join(' ') || undefined;
                                const classe = 'block w-full rounded-lg px-3 py-2.5 text-[15px] sm:text-sm outline-none focus-visible:ring-2';
                                return (
                                    <div key={c.id} className={c.fullRow || c.type === 'textarea' ? 'sm:col-span-2' : ''}>
                                        <label htmlFor={id} className="mb-1.5 flex items-center gap-2 text-sm font-medium" style={{ color: p.TEXT }}>
                                            <span>{c.label}{obrigatorio && <span aria-hidden="true" style={{ color: p.RED }}> *</span>}</span>
                                            {c.important && (
                                                <span className="rounded px-1.5 py-px text-[11px] font-semibold uppercase tracking-wide" style={{ background: p.AMBER + '1f', color: p.AMBER }}>
                                                    importante
                                                </span>
                                            )}
                                        </label>
                                        {c.type === 'select' ? (
                                            <select id={id} value={valorCampo(c)} aria-invalid={!!erro} aria-describedby={descritores}
                                                onChange={e => { alterar(c, e.target.value); setErros(a => ({ ...a, [c.id]: '' })); }}
                                                className={classe} style={entrada(erro)}>
                                                <option value="">Selecione…</option>
                                                {(c.options ?? []).map(o => <option key={o}>{o}</option>)}
                                            </select>
                                        ) : c.type === 'textarea' ? (
                                            <textarea id={id} value={valorCampo(c)} rows={3} aria-invalid={!!erro} aria-describedby={descritores}
                                                onChange={e => alterar(c, e.target.value)} onBlur={() => conferir(c)}
                                                className={classe} style={entrada(erro)} />
                                        ) : (
                                            <input id={id} type={c.type === 'date' ? 'date' : 'text'} value={valorCampo(c)} autoComplete="off"
                                                inputMode={tecladoDoCampo(c)} aria-invalid={!!erro} aria-describedby={descritores}
                                                onChange={e => alterar(c, filtrarDigitacao(c, e.target.value))} onBlur={() => conferir(c)}
                                                className={classe} style={entrada(erro)} />
                                        )}
                                        {DICAS_CAMPO[c.id] && <p id={`${id}-dica`} className="mt-1 text-xs" style={{ color: p.MUTED }}>{DICAS_CAMPO[c.id]}</p>}
                                        {erro && <p id={`${id}-erro`} className="mt-1 text-xs" style={{ color: p.RED }}>{erro}</p>}
                                    </div>
                                );
                            })}
                        </div>
                    </section>

                    {config.fotosAtivas !== false && (
                        <section className="rounded-xl p-5 sm:p-6" style={cartao}>
                            <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>
                                Fotos do produto<span aria-hidden="true" style={{ color: p.RED }}> *</span>
                                <span className="ml-1 font-normal" style={{ color: p.MUTED }}>obrigatório · 1 ou {MAX_FOTOS}</span>
                            </h2>
                            {config.fotoHint && <p className="mt-1 text-sm" style={{ color: p.MUTED }}>{config.fotoHint}</p>}
                            <ul className="mt-4 flex flex-wrap gap-3" aria-label="Fotos escolhidas">
                                {fotos.map((foto, i) => (
                                    <li key={foto.url} className="relative">
                                        <img src={foto.url} alt={`Foto ${i + 1} do produto`} className="h-28 w-28 rounded-lg object-cover" style={{ border: `1px solid ${p.BORDER}` }} />
                                        <button type="button" aria-label={`Remover foto ${i + 1}`}
                                            onClick={() => setFotos(atuais => atuais.filter((_, j) => j !== i))}
                                            className="absolute -right-2 -top-2 flex h-7 w-7 items-center justify-center rounded-full text-sm font-semibold text-white"
                                            style={{ background: p.TEXT }}>×</button>
                                    </li>
                                ))}
                                {fotos.length < MAX_FOTOS && (
                                    <li>
                                        <button ref={botaoFoto} type="button" disabled={lendoFoto} onClick={() => seletor.current?.click()}
                                            aria-describedby={erroFoto ? 'ficha-fotos-erro' : undefined}
                                            className="flex h-28 w-28 items-center justify-center rounded-lg text-sm font-medium transition disabled:opacity-60"
                                            style={{ border: `1px dashed ${erroFoto && fotos.length === 0 ? p.RED : p.INPUT_BORDER}`, color: p.ACCENT }}>
                                            {lendoFoto ? 'Preparando…' : '+ Adicionar foto'}
                                        </button>
                                    </li>
                                )}
                            </ul>
                            <input ref={seletor} type="file" accept="image/*" className="sr-only" tabIndex={-1} aria-label="Escolher foto do produto" onChange={adicionarFoto} />
                            {erroFoto && <p id="ficha-fotos-erro" className="mt-2 text-sm" role="alert" style={{ color: p.RED }}>{erroFoto}</p>}
                        </section>
                    )}

                    {config.observacaoAtiva !== false && (
                        <section className="rounded-xl p-5 sm:p-6" style={cartao}>
                            <label htmlFor="ficha-observacao" className="text-sm font-semibold" style={{ color: p.TEXT }}>{config.observacaoTitulo}</label>
                            {config.observacaoHint && <p className="mt-1 text-sm" style={{ color: p.MUTED }}>{config.observacaoHint}</p>}
                            <textarea id="ficha-observacao" maxLength={2000} rows={3} value={valores.observacao}
                                onChange={e => setValores(a => ({ ...a, observacao: e.target.value }))}
                                placeholder="Escreva aqui, se necessário"
                                className="mt-3 block w-full rounded-lg px-3 py-2.5 text-[15px] sm:text-sm outline-none" style={entrada()} />
                        </section>
                    )}

                    {/* Campo-isca: invisível para pessoas; robôs costumam preenchê-lo. */}
                    <div aria-hidden="true" className="absolute -left-[9999px] h-px w-px overflow-hidden">
                        <label>Não preencha
                            <input tabIndex={-1} autoComplete="off" value={valores.website}
                                onChange={e => setValores(a => ({ ...a, website: e.target.value }))} />
                        </label>
                    </div>

                    <section className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        {mensagem && <p className="w-full text-sm" role="alert" style={{ color: p.RED }}>{mensagem}</p>}
                        <button type="submit" disabled={enviando} className={botaoPrincipal} style={{ background: p.ACCENT, outlineColor: p.ACCENT }}>
                            {enviando ? 'Enviando…' : total > 1 ? `Enviar ${total} fichas` : 'Enviar ficha'}
                        </button>
                        <button type="button" disabled={enviando} onClick={adicionarOutro} className={botaoLeve}
                            style={{ color: p.ACCENT, border: `1px solid ${p.BORDER}`, background: p.SURFACE, outlineColor: p.ACCENT }}>
                            + Adicionar outro produto
                        </button>
                        <button type="button" className={botaoLeve} style={{ color: p.MUTED, outlineColor: p.ACCENT }}
                            onClick={() => {
                                setValores(lote.length || empresaMantida ? produtoVazio(valores, campos, empresa) : vazio(campos));
                                setErros({}); setMensagem(''); setFotos([]); setErroFoto('');
                            }}>
                            Limpar ficha
                        </button>
                    </section>
                </form>
            </div>
        </main>
    );
}
