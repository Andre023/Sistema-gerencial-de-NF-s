import { FormEvent, useState } from 'react';
import axios from 'axios';
import { Palette } from '@/lib/tema';
import Icone from '@/Components/painel/Icone';
import { ComentarioFicha, dataHora, Ficha } from '@/lib/fichaCadastro';

const TAMANHO = 1000;
const LIXEIRA = 'M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16';

/**
 * Conversa interna sobre a ficha: quem vê a ficha lê e comenta (compradores,
 * quem cadastra, admin). O fornecedor nunca vê. Só quem escreveu (ou o admin)
 * apaga. Veio do Hiper Compras (ComentariosFicha.jsx).
 */
export default function ComentariosFicha({ ficha, meuId, admin, aberto, onFechar, onAtualizar, p }: {
    ficha: Ficha; meuId: number; admin: boolean; aberto: boolean;
    onFechar: () => void; onAtualizar: (ficha: Ficha, comentarios: ComentarioFicha[]) => void; p: Palette;
}) {
    const [texto, setTexto] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState('');
    const comentarios = ficha.comentarios ?? [];
    const nome = ficha.descricao || ficha.razao || 'ficha';

    if (!comentarios.length && !aberto) return null;

    async function enviar(e: FormEvent) {
        e.preventDefault();
        const limpo = texto.trim();
        if (!limpo) { setErro('Escreva o comentário.'); return; }
        setEnviando(true); setErro('');
        try {
            const { data } = await axios.post(route('cadastro.fichas.comentar', ficha.id), { texto: limpo });
            onAtualizar(ficha, data.comentarios ?? []);
            setTexto('');
            onFechar();
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível gravar o comentário.');
        } finally {
            setEnviando(false);
        }
    }

    async function apagar(c: ComentarioFicha) {
        if (!window.confirm('Apagar este comentário?')) return;
        setErro('');
        try {
            const { data } = await axios.delete(route('cadastro.fichas.comentarios.excluir', [ficha.id, c.id]));
            onAtualizar(ficha, data.comentarios ?? []);
        } catch (falha: any) {
            setErro(falha?.response?.data?.error || 'Não foi possível apagar o comentário.');
        }
    }

    return (
        <section className="mt-4 rounded-lg px-3 py-3" style={{ background: p.BG, border: `1px solid ${p.BORDER}` }} aria-label={`Comentários de ${nome}`}>
            <h4 className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide" style={{ color: p.MUTED }}>
                Comentários
                {comentarios.length > 0 && <span className="rounded-full px-1.5 text-[11px] tabular-nums" style={{ background: p.BORDER, color: p.TEXT }}>{comentarios.length}</span>}
            </h4>
            {comentarios.length > 0 && (
                <ul className="mt-2 space-y-2.5">
                    {comentarios.map(c => (
                        <li key={c.id} className="text-sm">
                            <div className="flex items-center gap-2">
                                <strong className="font-medium" style={{ color: p.TEXT }}>{c.autor || 'Usuário'}</strong>
                                <span className="text-xs" style={{ color: p.MUTED }}>{dataHora(c.criadoEm)}</span>
                                {(admin || c.autorId === meuId) && (
                                    <button type="button" onClick={() => apagar(c)} aria-label={`Apagar comentário de ${c.autor || 'usuário'}`}
                                        className="ml-auto rounded p-1 transition hover:opacity-80" style={{ color: p.MUTED }}>
                                        <Icone path={LIXEIRA} className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>
                            <p className="mt-0.5 whitespace-pre-line" style={{ color: p.TEXT }}>{c.texto}</p>
                        </li>
                    ))}
                </ul>
            )}
            {aberto && (
                <form onSubmit={enviar} className="mt-3">
                    <label className="sr-only" htmlFor={`comentario-${ficha.id}`}>Novo comentário em {nome}</label>
                    <textarea id={`comentario-${ficha.id}`} value={texto} maxLength={TAMANHO} rows={2} autoFocus
                        placeholder="Escreva para quem cuida desta ficha. O fornecedor não vê."
                        onChange={e => setTexto(e.target.value)} onKeyDown={e => { if (e.key === 'Escape') onFechar(); }}
                        className="block w-full rounded-lg px-3 py-2 text-sm outline-none"
                        style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                    <div className="mt-2 flex items-center gap-2">
                        <button type="submit" disabled={enviando} className="rounded-md px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                            {enviando ? 'Enviando…' : 'Comentar'}
                        </button>
                        <button type="button" onClick={onFechar} className="rounded-md px-3 py-1.5 text-xs" style={{ color: p.MUTED }}>Cancelar</button>
                        <span className="ml-auto text-xs tabular-nums" style={{ color: p.MUTED }}>{texto.length}/{TAMANHO}</span>
                    </div>
                </form>
            )}
            {erro && <p className="mt-2 text-xs" role="alert" style={{ color: p.RED }}>{erro}</p>}
        </section>
    );
}
