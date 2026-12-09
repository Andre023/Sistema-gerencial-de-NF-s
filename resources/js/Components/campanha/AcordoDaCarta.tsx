import { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import { Palette } from '@/lib/tema';
import { Acordo, avisarMudanca, dinheiro, mensagemDeErro, refAcordo } from '@/lib/campanha/acordos';

/**
 * Logo abaixo da prévia da carta: registrar o acordo com o fornecedor da
 * carta. Faz o papel que era da lista de atendidos — agora o controle é o dos
 * acordos (que veio do Hiper Compras), e o valor do acordo nasce do
 * investimento da carta.
 *
 * Mostra os acordos que esse fornecedor já tem, de qualquer comprador, para
 * ninguém combinar duas vezes sem saber.
 */

export interface Candidato { fornecedor: string; faturamento: number | null; investimento: number | null }

const chave = (nome: string) => nome.normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^A-Za-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim().toUpperCase();

export default function AcordoDaCarta({ candidato, p }: { candidato: Candidato; p: Palette }) {
    const [acordos, setAcordos] = useState<Acordo[] | null>(null);
    const [ocupado, setOcupado] = useState(false);
    const [mensagem, setMensagem] = useState('');
    const [erro, setErro] = useState('');

    const carregar = () => axios.get(route('campanha.acordos.lista')).then(r => setAcordos(r.data)).catch(() => setAcordos([]));
    useEffect(() => { carregar(); }, []);

    const nome = candidato.fornecedor.trim();
    const doFornecedor = nome.length >= 2 ? (acordos ?? []).filter(a => chave(a.fornecedor) === chave(nome)) : [];
    const pronto = nome.length >= 2 && (candidato.investimento ?? 0) > 0;

    async function registrar() {
        if (!pronto) return;
        if (doFornecedor.length && !window.confirm(`${nome} já tem ${doFornecedor.length} acordo(s). Registrar mais um?`)) return;
        setOcupado(true); setErro(''); setMensagem('');
        try {
            const { data } = await axios.post(route('campanha.acordos.store'), {
                fornecedor: nome, valorInicial: candidato.investimento, faturamento: candidato.faturamento, parcelasPagamento: [],
            });
            setMensagem(`Acordo ${refAcordo(data)} registrado: ${dinheiro(data.valorInicial)}. Em Acordos dá para pôr o CNPJ, o plano de pagamento e acompanhar o que entra.`);
            carregar(); avisarMudanca();
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'Não foi possível registrar o acordo.'));
        } finally { setOcupado(false); }
    }

    return (
        <section className="rounded-xl p-4 sm:p-5 space-y-3" style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-sm font-semibold" style={{ color: p.TEXT }}>Acordo com o fornecedor</h2>
                <Link href={route('campanha.acordos')} className="text-xs font-medium underline" style={{ color: p.ACCENT }}>Ver todos os acordos</Link>
            </div>
            <p className="text-sm" style={{ color: p.MUTED }}>
                Fechou com o fornecedor? Registre o acordo com o investimento da carta. As notas da campanha e os pagamentos abatem o saldo dele.
            </p>
            {doFornecedor.length > 0 && (
                <ul className="space-y-1 text-sm" aria-label={`Acordos de ${nome}`}>
                    {doFornecedor.map(a => (
                        <li key={a.id} className="flex flex-wrap justify-between gap-2" style={{ color: p.TEXT }}>
                            <span>{refAcordo(a)} · {a.compradorNome || 'sem comprador'}</span>
                            <span className="tabular-nums" style={{ color: p.MUTED }}>{dinheiro(a.valorInicial)} · falta {dinheiro(a.saldo)}</span>
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-wrap items-center gap-3">
                <button type="button" onClick={registrar} disabled={!pronto || ocupado}
                    className="text-sm font-medium px-3.5 py-2.5 rounded-lg text-white transition disabled:opacity-40" style={{ background: p.ACCENT }}>
                    {ocupado ? 'Registrando…' : pronto ? `Registrar acordo de ${dinheiro(candidato.investimento ?? 0)}` : 'Registrar acordo'}
                </button>
                {!pronto && <span className="text-xs" style={{ color: p.MUTED }}>Preencha o fornecedor e o investimento ao lado.</span>}
            </div>
            {mensagem && <p className="text-sm" role="status" style={{ color: p.GREEN }}>{mensagem}</p>}
            {erro && <p className="text-sm" role="alert" style={{ color: p.RED }}>{erro}</p>}
        </section>
    );
}
