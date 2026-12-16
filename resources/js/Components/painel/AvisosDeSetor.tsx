import { useEffect, useRef, useState } from 'react';
import { Palette, hoje } from '@/lib/tema';

// ─── Os cards Padaria / Sushi / Restaurante / Açougue… da tela de Notas ───────
//
// Vêm do passo 5 da cotação: o item que é de outro setor e o fornecedor que vai
// entregá-lo. O pré-lote e o recebimento veem aqui qual nota designar. O
// servidor já tirou o que não vale mais (recebido em outro dia, atrasado há
// mais de uma semana); a tela só esconde o recebido quando vira o dia com ela
// aberta.

export interface FornecedorDoAviso {
    fornecedor: string;
    cadastro: string | null;
    estado: 'recebido' | 'nota_chegou' | 'aguardando' | 'atrasado';
    recebido_em: string | null;
    notas: string[];
    chegada: string;
    cotacao: string;
    itens: { desc: string; gtin: string; quantidade: number | string | null }[];
}

export interface CardDeSetor {
    destino: string;
    nome: string;
    /** O emoji da opção (Configurações › Destinos da cotação). */
    icone?: string;
    lojas: { loja: string; nome: string; fornecedores: FornecedorDoAviso[] }[];
}

// Card sem `icone` (servidor ainda na versão anterior, nos segundos da
// publicação): vale o emoji de antes.
const ICONE_ANTIGO: Record<string, string> = { padaria: '🥖', sushi: '🍣', restaurante: '🍽️' };
const icone = (c: CardDeSetor) => c.icone || ICONE_ANTIGO[c.destino] || '📦';

const dataCurta = (iso: string) => {
    const [a, m, d] = iso.slice(0, 10).split('-').map(Number);
    return new Date(a, m - 1, d).toLocaleDateString('pt-BR', { weekday: 'short', day: '2-digit', month: '2-digit' });
};

const diaLocal = (iso: string) => {
    const d = new Date(iso);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

function situacao(f: FornecedorDoAviso, p: Palette): { texto: string; cor: string } {
    switch (f.estado) {
        case 'recebido':    return { texto: '✅ recebido', cor: p.GREEN };
        case 'nota_chegou': return { texto: `📄 nota chegou${f.notas.length ? ` (NF ${f.notas.join(', ')})` : ''}`, cor: p.ACCENT };
        case 'atrasado':    return { texto: `🔴 deveria ter chegado ${dataCurta(f.chegada)}`, cor: p.RED };
        default:            return { texto: `⏳ chega ${dataCurta(f.chegada)}`, cor: p.MUTED };
    }
}

export default function AvisosDeSetor({ cards: iniciais, p }: { cards: CardDeSetor[]; p: Palette }) {
    const [aberto, setAberto] = useState<string | null>(null);
    const [cards, setCards] = useState(iniciais);
    const caixa = useRef<HTMLDivElement>(null);

    useEffect(() => setCards(iniciais), [iniciais]);

    // Busca de novo só quando o servidor avisa que os cards mudaram (nota de
    // um fornecedor com aviso, item designado) — pelo endereço leve, e não
    // recarregando a tela de Notas. A espera aleatória espalha os pedidos das
    // várias telas abertas, em vez de todas baterem no servidor no mesmo
    // instante.
    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const buscar = () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                try {
                    const { data } = await window.axios.get(route('notas.avisos-setor'));
                    setCards(data.cards ?? []);
                } catch { /* fica o que está na tela */ }
            }, 300 + Math.random() * 2500);
        };

        const canal = window.Echo.private('notas');
        canal.listen('.AvisosDeSetorAlterados', buscar);

        // Virou o dia com a tela aberta: o recebido de ontem sai.
        const agora = new Date();
        const meiaNoite = setTimeout(buscar,
            new Date(agora.getFullYear(), agora.getMonth(), agora.getDate() + 1, 0, 1).getTime() - agora.getTime());

        return () => {
            canal.stopListening('.AvisosDeSetorAlterados', buscar);
            clearTimeout(timer);
            clearTimeout(meiaNoite);
        };
    }, []);

    useEffect(() => {
        if (!aberto) return;
        const fora = (e: MouseEvent) => { if (!caixa.current?.contains(e.target as Node)) setAberto(null); };
        const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') setAberto(null); };
        document.addEventListener('mousedown', fora);
        document.addEventListener('keydown', esc);
        return () => { document.removeEventListener('mousedown', fora); document.removeEventListener('keydown', esc); };
    }, [aberto]);

    const dia = hoje();
    const visiveis = cards
        .map(c => ({
            ...c,
            lojas: c.lojas
                .map(l => ({ ...l, fornecedores: l.fornecedores.filter(f => f.estado !== 'recebido' || !f.recebido_em || diaLocal(f.recebido_em) === dia) }))
                .filter(l => l.fornecedores.length),
        }))
        .filter(c => c.lojas.length);

    if (!visiveis.length) return null;

    const atual = visiveis.find(c => c.destino === aberto);

    return (
        <div ref={caixa} className="relative flex flex-wrap items-center gap-1.5">
            {visiveis.map(c => {
                const fornecedores = c.lojas.flatMap(l => l.fornecedores);
                const pendentes = fornecedores.filter(f => f.estado !== 'recebido').length;
                const atrasados = fornecedores.some(f => f.estado === 'atrasado');
                const ativo = aberto === c.destino;
                const cor = atrasados ? p.RED : pendentes ? p.AMBER : p.GREEN;

                return (
                    <button key={c.destino} type="button" onClick={() => setAberto(ativo ? null : c.destino)}
                        aria-expanded={ativo}
                        title={`${c.nome}: ${pendentes ? `${pendentes} fornecedor${pendentes > 1 ? 'es' : ''} a receber` : 'tudo recebido hoje'}`}
                        className="flex items-center gap-1.5 text-sm font-medium px-3 py-1.5 rounded-lg transition"
                        style={{ background: ativo ? cor + '26' : cor + '14', border: `1px solid ${cor}${ativo ? '' : '66'}`, color: p.TEXT }}>
                        <span>{icone(c)}</span>
                        {c.nome}
                        <span className="text-xs tabular-nums px-1.5 rounded-full" style={{ background: cor, color: '#fff' }}>
                            {pendentes || '✓'}
                        </span>
                        <span className="text-xs" style={{ color: p.MUTED }}>{ativo ? '▴' : '▾'}</span>
                    </button>
                );
            })}

            {atual && (
                <div className="absolute left-0 top-full mt-1.5 z-40 w-[min(560px,calc(100vw-32px))] max-h-[70vh] overflow-auto rounded-xl shadow-xl"
                    style={{ background: p.SURFACE, border: `1px solid ${p.BORDER}` }}>
                    <div className="px-4 py-2.5 text-sm font-semibold flex items-center justify-between sticky top-0"
                        style={{ background: p.SURFACE, color: p.TEXT, borderBottom: `1px solid ${p.BORDER}` }}>
                        {icone(atual)} Notas para {atual.nome}
                        <button onClick={() => setAberto(null)} className="text-xs" style={{ color: p.MUTED }}>fechar ✕</button>
                    </div>
                    <div className="px-4 py-3 space-y-4">
                        {atual.lojas.map(l => (
                            <div key={l.loja}>
                                <div className="text-xs font-semibold uppercase tracking-wide mb-1.5" style={{ color: p.MUTED }}>{l.nome}</div>
                                <div className="space-y-2.5">
                                    {l.fornecedores.map(f => {
                                        const s = situacao(f, p);
                                        return (
                                            <div key={f.fornecedor + f.cotacao} className="rounded-lg px-3 py-2"
                                                style={{ border: `1px solid ${f.estado === 'atrasado' ? p.RED + '66' : p.BORDER}`, opacity: f.estado === 'recebido' ? 0.75 : 1 }}>
                                                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                                    <span className="text-sm font-semibold" style={{ color: p.TEXT }}>
                                                        {f.cadastro ?? f.fornecedor}
                                                        {f.cadastro && f.cadastro.toLowerCase() !== f.fornecedor.toLowerCase() && (
                                                            <span className="ml-1.5 text-xs font-normal" style={{ color: p.MUTED }}>({f.fornecedor})</span>
                                                        )}
                                                    </span>
                                                    <span className="text-xs" style={{ color: s.cor }}>{s.texto}</span>
                                                </div>
                                                <ul className="mt-1 text-sm space-y-0.5">
                                                    {f.itens.map((i, n) => (
                                                        <li key={n} className="flex gap-2" style={{ color: p.TEXT }}>
                                                            <span className="tabular-nums w-12 text-right shrink-0 font-medium">{i.quantidade ?? '—'}</span>
                                                            <span className="truncate">{i.desc}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
