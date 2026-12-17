import { useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import Secoes, { Cartao } from '@/Components/configuracoes/Secoes';
import Avatar from '@/Components/painel/Avatar';
import { useTheme } from '@/Contexts/ThemeContext';
import { DARK, LIGHT, PAPEL_LABEL } from '@/lib/tema';
import { Avatar as AvatarTipo } from '@/types';

interface Publicacao {
    texto: string;
    em: string;
    pessoas: number;
}

/** Uma conta para "Escolher pessoas"; `caminhoes` = tem a aba Caminhões (para o atalho). */
interface Conta { id: number; nome: string; papel: string; caminhoes: boolean }

/** Busca sem acento e sem diferença de maiúscula. */
const normalizar = (t: string) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

interface Props {
    hipermon: { id: number; name: string; avatar: AvatarTipo } | null;
    pessoas: number;
    contas: Conta[];
    historico: Publicacao[];
    textoMax: number;
    diasDeVida: number;
}

const quando = (iso: string) =>
    new Date(iso.replace(' ', 'T')).toLocaleString('pt-BR', {
        day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });

/**
 * Configurações › Novidades.
 *
 * O admin escreve e o Hipermon manda, no chat, para cada conta do sistema
 * (App\Services\Novidades). A prévia mostra a mensagem como ela vai chegar —
 * com o robô e o nome dele — para quem escreve ver antes o que todo mundo vai
 * ver depois. Mensagem enviada não volta atrás, daí a confirmação.
 */
export default function Novidades({ hipermon, pessoas, contas, historico, textoMax, diasDeVida }: Props) {
    const { isDark } = useTheme();
    const p = isDark ? DARK : LIGHT;

    const [texto, setTexto] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [erro, setErro] = useState<string | null>(null);

    // Para quem vai (17/12/2026): todo mundo, ou as pessoas escolhidas.
    const [para, setPara] = useState<'todos' | 'escolher'>('todos');
    const [escolhidas, setEscolhidas] = useState<number[]>([]);
    const [busca, setBusca] = useState('');
    const escolher = para === 'escolher';
    const quantas = escolher ? escolhidas.length : pessoas;
    const comCaminhoes = contas.filter(c => c.caminhoes).map(c => c.id);
    const visiveis = useMemo(() => {
        const termo = normalizar(busca.trim());
        return termo ? contas.filter(c => normalizar(c.nome).includes(termo)) : contas;
    }, [contas, busca]);
    const alternar = (id: number) => setEscolhidas(e => (e.includes(id) ? e.filter(x => x !== id) : [...e, id]));

    const limpo = texto.trim();

    const enviar = () => {
        if (!limpo || !hipermon || quantas === 0) return;
        const quem = escolher ? ` escolhida${quantas === 1 ? '' : 's'}` : '';
        if (!confirm(`Enviar esta novidade para ${quantas} pessoa${quantas === 1 ? '' : 's'}${quem}? Depois de enviada ela não pode ser apagada.`)) return;

        setEnviando(true);
        setErro(null);
        router.post(route('configuracoes.novidades.publicar'), { texto: limpo, para, pessoas: escolher ? escolhidas : [] }, {
            preserveScroll: true,
            onSuccess: () => { setTexto(''); setEscolhidas([]); },
            onError: e => setErro(e.texto ?? e.pessoas ?? e.para ?? 'Não foi possível enviar.'),
            onFinish: () => setEnviando(false),
        });
    };

    return (
        <Secoes atual="novidades">
            <Head title="Configurações — Novidades" />

            <div className="space-y-5">
                <Cartao
                    titulo="Contar uma novidade"
                    descricao="O Hipermon manda a mensagem no chat para todo mundo ou só para as pessoas que você escolher. Ela chega como qualquer conversa — com o balãozinho de não lida — e ninguém consegue responder a ele."
                    p={p}
                >
                    {!hipermon ? (
                        <p className="text-sm rounded-lg px-3 py-2"
                            style={{ background: p.AMBER + '14', color: p.AMBER, border: `1px solid ${p.AMBER}33` }}>
                            A conta do Hipermon ainda não existe neste servidor — ela é criada pela migration
                            <code className="mx-1">create_hipermon</code>no próximo deploy.
                        </p>
                    ) : (
                        <>
                            <fieldset className="mb-3">
                                <legend className="text-sm font-medium mb-1.5" style={{ color: p.MUTED }}>Para quem</legend>
                                <div className="flex flex-wrap gap-2">
                                    {([['todos', `Todo mundo (${pessoas})`], ['escolher', 'Escolher pessoas']] as const).map(([valor, rotulo]) => {
                                        const on = para === valor;
                                        return (
                                            <label key={valor} className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm cursor-pointer select-none"
                                                style={{ background: on ? p.ACCENT + '14' : 'transparent', border: `1px solid ${on ? p.ACCENT : p.BORDER}`, color: p.TEXT }}>
                                                <input type="radio" name="para" value={valor} checked={on} onChange={() => setPara(valor)} style={{ accentColor: p.ACCENT }} />
                                                {rotulo}
                                            </label>
                                        );
                                    })}
                                </div>
                            </fieldset>

                            {escolher && (
                                <div className="mb-3 rounded-lg p-3" style={{ border: `1px solid ${p.BORDER}` }}>
                                    <div className="flex flex-wrap items-center gap-2 mb-2">
                                        <input type="search" value={busca} onChange={e => setBusca(e.target.value)} placeholder="Buscar pessoa…"
                                            aria-label="Buscar pessoa"
                                            className="flex-1 min-w-[10rem] rounded-lg text-sm px-3 py-1.5 outline-none"
                                            style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${p.INPUT_BORDER}` }} />
                                        <button type="button" onClick={() => setEscolhidas(comCaminhoes)}
                                            className="text-[13px] font-medium px-2.5 py-1.5 rounded-lg" style={{ color: p.ACCENT, border: `1px solid ${p.ACCENT}66` }}>
                                            Quem tem a aba Caminhões ({comCaminhoes.length})
                                        </button>
                                        <button type="button" onClick={() => setEscolhidas(contas.map(c => c.id))}
                                            className="text-[13px] font-medium px-2 py-1.5" style={{ color: p.ACCENT }}>Todos</button>
                                        <button type="button" onClick={() => setEscolhidas([])}
                                            className="text-[13px] font-medium px-2 py-1.5" style={{ color: p.MUTED }}>Nenhum</button>
                                    </div>
                                    <ul className="max-h-64 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-x-3" aria-label="Pessoas para escolher">
                                        {visiveis.map(c => (
                                            <li key={c.id}>
                                                <label className="flex items-center gap-2 py-1.5 text-sm cursor-pointer select-none" style={{ color: p.TEXT }}>
                                                    <input type="checkbox" checked={escolhidas.includes(c.id)} onChange={() => alternar(c.id)} style={{ accentColor: p.ACCENT }} />
                                                    <span className="truncate">{c.nome}</span>
                                                    <span className="text-xs shrink-0" style={{ color: p.MUTED }}>{PAPEL_LABEL[c.papel] ?? c.papel}</span>
                                                    {c.caminhoes && (
                                                        <span className="text-[11px] shrink-0 px-1.5 rounded" style={{ color: p.ACCENT, border: `1px solid ${p.ACCENT}55` }}>Caminhões</span>
                                                    )}
                                                </label>
                                            </li>
                                        ))}
                                        {visiveis.length === 0 && <li className="text-sm py-3" style={{ color: p.MUTED }}>Ninguém com esse nome.</li>}
                                    </ul>
                                    <p className="text-xs mt-2" style={{ color: p.MUTED }}>
                                        {escolhidas.length} {escolhidas.length === 1 ? 'pessoa escolhida' : 'pessoas escolhidas'}.
                                        {comCaminhoes.length === contas.filter(c => c.papel === 'admin').length && <> Hoje só os administradores têm a aba Caminhões: libere as pessoas em <a href={route('configuracoes.caminhoes')} className="underline" style={{ color: p.ACCENT }}>Configurações › Caminhões</a>.</>}
                                    </p>
                                </div>
                            )}

                            <textarea
                                value={texto}
                                onChange={e => setTexto(e.target.value.slice(0, textoMax))}
                                rows={8}
                                spellCheck
                                placeholder={'Ex.: Novidade no sistema! 🎉\n\n• Agora dá para fixar o cabeçalho da fila com o alfinete 📌\n• Clique no nome da coluna para ordenar a tabela'}
                                className="block w-full rounded-lg text-sm px-3 py-2.5 outline-none leading-relaxed resize-y"
                                style={{ background: p.INPUT_BG, color: p.TEXT, border: `1px solid ${erro ? p.RED : p.INPUT_BORDER}` }}
                            />

                            {erro && <p className="text-xs mt-1.5" style={{ color: p.RED }}>{erro}</p>}

                            {/* Prévia: como a mensagem chega no chat */}
                            {limpo && (
                                <div className="mt-4">
                                    <p className="text-xs mb-2" style={{ color: p.MUTED }}>Como vai chegar:</p>
                                    <div className="flex items-start gap-2.5">
                                        <Avatar user={hipermon} size={32} />
                                        <div className="min-w-0">
                                            <p className="text-xs font-semibold mb-1" style={{ color: p.TEXT }}>{hipermon.name}</p>
                                            <div className="rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap break-words max-w-md"
                                                style={{ background: p.HOVER_ROW, color: p.TEXT, borderTopLeftRadius: 4 }}>
                                                {limpo}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            )}

                            <div className="flex flex-wrap items-center gap-2 mt-4">
                                <button
                                    onClick={enviar}
                                    disabled={enviando || !limpo || quantas === 0}
                                    className="text-sm font-medium px-3.5 py-2 rounded-lg transition disabled:opacity-50"
                                    style={{ background: p.ACCENT, color: '#fff' }}
                                >
                                    {enviando ? 'Enviando…' : escolher
                                        ? `Enviar para ${quantas} ${quantas === 1 ? 'pessoa escolhida' : 'pessoas escolhidas'}`
                                        : `Enviar para todos (${pessoas})`}
                                </button>
                                <span className="text-xs ml-auto" style={{ color: p.MUTED }}>
                                    {texto.length.toLocaleString('pt-BR')} / {textoMax.toLocaleString('pt-BR')}
                                </span>
                            </div>
                        </>
                    )}
                </Cartao>

                <Cartao
                    titulo="Já enviadas"
                    descricao={`Como toda mensagem do chat, as novidades somem depois de ${diasDeVida} dias.`}
                    p={p}
                >
                    {historico.length === 0 ? (
                        <p className="text-sm py-4 text-center" style={{ color: p.MUTED }}>Nenhuma novidade enviada ainda.</p>
                    ) : (
                        <div className="space-y-3">
                            {historico.map(h => (
                                <div key={h.em + h.texto.slice(0, 20)} className="rounded-lg px-3 py-2.5"
                                    style={{ border: `1px solid ${p.BORDER}` }}>
                                    <p className="text-xs mb-1.5" style={{ color: p.MUTED }}>
                                        {quando(h.em)} · para {h.pessoas} pessoa{h.pessoas === 1 ? '' : 's'}
                                    </p>
                                    <p className="text-sm whitespace-pre-wrap break-words" style={{ color: p.TEXT }}>{h.texto}</p>
                                </div>
                            ))}
                        </div>
                    )}
                </Cartao>
            </div>
        </Secoes>
    );
}
