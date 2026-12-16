import { FormEvent, useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { Aviso, Botao, Cartao, classeEntrada, estiloEntrada, usePaletas } from '@/Components/padaria/ui';
import { ChipPrioridade, ChipStatus, useQuemEsta } from '@/Components/solicitacoes/ui';
import LayoutPublico from '@/Components/solicitacoes/LayoutPublico';
import { inicioDoCaminho } from '@/Components/solicitacoes/Caminho';

import { codigosGuardados, esquecerCodigo, haQuanto, Prioridade, StatusSolicitacao } from '@/lib/solicitacoes';

/**
 * Acompanhar um pedido: pelo código, ou pela lista dos pedidos feitos neste
 * aparelho (o navegador lembra os códigos; o servidor não sabe quem é quem).
 */

interface Guardado { codigo: string; codigoLegivel: string; setor: string | null; tipo: string | null; status: StatusSolicitacao; prioridade: Prioridade; criadaEm: string | null; resumo: string }

export default function Buscar({ naoEncontrado }: { naoEncontrado: string | null }) {
    const { p } = usePaletas();
    const { temConta } = useQuemEsta();
    const [codigo, setCodigo] = useState(naoEncontrado ?? '');
    const [lista, setLista] = useState<Guardado[] | null>(null);

    useEffect(() => {
        const codigos = codigosGuardados();
        if (!codigos.length) { setLista([]); return; }
        axios.post(route('solicitacoes.publico.situacoes'), { codigos })
            .then(r => setLista(r.data.solicitacoes))
            .catch(() => setLista([]));
    }, []);

    const buscar = (e: FormEvent) => {
        e.preventDefault();
        if (codigo.trim()) router.get(route('solicitacoes.publico.buscar'), { codigo: codigo.trim() });
    };

    return (
        <LayoutPublico titulo="Acompanhar um pedido" caminho={[...inicioDoCaminho(temConta), { rotulo: 'Acompanhar um pedido' }]}>
            <header>
                <h1 className="text-xl font-semibold" style={{ color: p.TEXT }}>Acompanhar um pedido</h1>
                <p className="mt-1 text-sm" style={{ color: p.MUTED }}>Digite o código que apareceu quando você fez o pedido, ou abra o link que você guardou.</p>
            </header>

            <Cartao>
                <form onSubmit={buscar} className="flex flex-wrap gap-2">
                    <input value={codigo} onChange={e => setCodigo(e.target.value.toUpperCase())} placeholder="Ex.: K7PM-4QXH" aria-label="Código do pedido"
                        maxLength={20} autoCapitalize="characters" autoComplete="off" spellCheck={false}
                        className={`${classeEntrada} min-w-[12rem] flex-1 font-mono tracking-wider`} style={estiloEntrada(p, !!naoEncontrado)} />
                    <Botao primario type="submit" disabled={!codigo.trim()}>Ver pedido</Botao>
                </form>
                {naoEncontrado && <div className="mt-3"><Aviso>Não achamos nenhum pedido com o código {naoEncontrado}. Confira as letras e os números.</Aviso></div>}
            </Cartao>

            <Cartao titulo="Pedidos feitos neste aparelho" semPadding>
                {lista === null ? (
                    <p className="px-4 py-6 text-sm" style={{ color: p.MUTED }}>Carregando…</p>
                ) : lista.length === 0 ? (
                    <p className="px-4 py-6 text-sm" style={{ color: p.MUTED }}>Nenhum pedido feito neste aparelho ainda. <Link href={route('solicitacoes.publico.setores')} className="font-medium" style={{ color: p.ACCENT }}>Fazer um pedido</Link></p>
                ) : (
                    <ul>
                        {lista.map((s, i) => (
                            <li key={s.codigo} className="flex items-start gap-3 px-4 py-3" style={{
                                borderTop: i ? `1px solid ${p.BORDER}` : undefined,
                                // Pronto (resolvido): a linha fica verde, como os cartões das listas.
                                ...(s.status === 'resolvida' ? { background: p.GREEN + '14', boxShadow: `inset 4px 0 0 ${p.GREEN}` } : {}),
                            }}>
                                <Link href={route('solicitacoes.publico.acompanhar', s.codigo)} className="min-w-0 flex-1">
                                    <span className="flex flex-wrap items-center gap-2">
                                        <ChipStatus status={s.status} visao="publica" />
                                        <ChipPrioridade prioridade={s.prioridade} compacto />
                                        <span className="text-sm font-medium" style={{ color: p.TEXT }}>{s.setor}{s.tipo ? ` · ${s.tipo}` : ''}</span>
                                    </span>
                                    <span className="mt-1 block truncate text-sm" style={{ color: p.MUTED }}>{s.resumo}</span>
                                    <span className="mt-0.5 block text-xs" style={{ color: p.MUTED }}><span className="font-mono">{s.codigoLegivel}</span> · {haQuanto(s.criadaEm)}</span>
                                </Link>
                                <button type="button" onClick={() => { esquecerCodigo(s.codigo); setLista(l => (l ?? []).filter(x => x.codigo !== s.codigo)); }}
                                    className="shrink-0 rounded-md px-2 py-1 text-xs" style={{ color: p.MUTED }} aria-label={`Tirar o pedido ${s.codigoLegivel} desta lista`}>
                                    Tirar da lista
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </Cartao>
        </LayoutPublico>
    );
}
