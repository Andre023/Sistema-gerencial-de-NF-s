import { Transition } from '@headlessui/react';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageProps } from '@/types';

/**
 * Liga/desliga o sino. Salva na hora — não faz sentido um botão "salvar" para
 * um interruptor só.
 */
export default function NotificacoesForm({ className = '' }: { className?: string }) {
    const { auth } = usePage<PageProps>().props;

    const [ativas, setAtivas] = useState(auth.user.notificacoes_ativas ?? true);
    const [salvando, setSalvando] = useState(false);
    const [salvo, setSalvo] = useState(false);

    const alternar = () => {
        const valor = !ativas;

        setAtivas(valor); // otimista: o interruptor responde na hora
        setSalvando(true);

        router.patch(route('profile.notificacoes'), { notificacoes_ativas: valor }, {
            preserveScroll: true,
            onSuccess: () => {
                setSalvo(true);
                setTimeout(() => setSalvo(false), 2000);
            },
            onError: () => setAtivas(!valor), // deu erro: volta como estava
            onFinish: () => setSalvando(false),
        });
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-gray-900">Notificações</h2>

                <p className="mt-1 text-sm text-gray-600">
                    Avisos de divergência, correção e liberação de nota, no sino do topo.
                </p>
            </header>

            <div className="mt-6 flex items-center gap-4">
                <button
                    type="button"
                    role="switch"
                    aria-checked={ativas}
                    disabled={salvando}
                    onClick={alternar}
                    className={`relative inline-flex h-6 w-11 shrink-0 rounded-full transition-colors disabled:opacity-50 ${
                        ativas ? 'bg-blue-600' : 'bg-gray-300'
                    }`}
                >
                    <span
                        className={`inline-block h-5 w-5 mt-0.5 rounded-full bg-white shadow transition-transform ${
                            ativas ? 'translate-x-[22px]' : 'translate-x-0.5'
                        }`}
                    />
                </button>

                <span className="text-sm text-gray-700">
                    {ativas ? 'Recebendo notificações' : 'Notificações desligadas'}
                </span>

                <Transition
                    show={salvo}
                    enter="transition ease-in-out"
                    enterFrom="opacity-0"
                    leave="transition ease-in-out"
                    leaveTo="opacity-0"
                >
                    <p className="text-sm text-gray-600">Salvo.</p>
                </Transition>
            </div>

            {!ativas && (
                <p className="mt-3 text-sm text-amber-700">
                    Você deixa de receber avisos novos. Os que já chegaram continuam no sino.
                </p>
            )}

            {ativas && <QuaisAvisos desligadosIniciais={auth.user.notificacoes_desligadas ?? []} />}
        </section>
    );
}

/**
 * Cada aviso do sino, com o que ele quer dizer. A ordem é a do caminho da
 * nota: lançada, divergência, correção, liberação.
 */
const AVISOS: { tipo: string; titulo: string; texto: string }[] = [
    { tipo: 'lancada',     titulo: 'Nota recém lançada',        texto: 'O caminhão chegou e a nota precisa da análise do pré-lote.' },
    { tipo: 'divergencia', titulo: 'Divergência para corrigir', texto: 'Abriram um card que você corrige no ERP (cadastro, custo, quantidade…).' },
    { tipo: 'reaberto',    titulo: 'Card reaberto',             texto: 'A correção não resolveu e o card voltou para você.' },
    { tipo: 'corrigido',   titulo: 'Corrigido — reconferir',    texto: 'Compras corrigiu o card que você abriu e a nota espera a reconferência.' },
    { tipo: 'doca',        titulo: 'Resolver na doca',          texto: 'Recusa ou devolução: quem está com a mercadoria precisa decidir.' },
    { tipo: 'regra',       titulo: 'Card para o pré-lote',      texto: 'Compras abriu um card que o pré-lote resolve direto (regra, Bluesoft…).' },
    { tipo: 'liberada',    titulo: 'Nota liberada',             texto: 'A nota que você lançou foi liberada pelo pré-lote.' },
];

/** As caixas de marcar: o que estiver desmarcado não chega mais no sino. */
function QuaisAvisos({ desligadosIniciais }: { desligadosIniciais: string[] }) {
    const [desligados, setDesligados] = useState<string[]>(desligadosIniciais);
    const [salvo, setSalvo] = useState(false);

    const alternar = (tipo: string) => {
        const antes = desligados;
        const novo = desligados.includes(tipo) ? desligados.filter(t => t !== tipo) : [...desligados, tipo];

        setDesligados(novo); // otimista: a caixa responde na hora
        router.patch(route('profile.notificacoes'), { notificacoes_desligadas: novo }, {
            preserveScroll: true,
            onSuccess: () => { setSalvo(true); setTimeout(() => setSalvo(false), 2000); },
            onError: () => setDesligados(antes),
        });
    };

    return (
        <div className="mt-6">
            <div className="flex items-center gap-3">
                <h3 className="text-sm font-medium text-gray-900">Quais avisos você quer receber</h3>
                {salvo && <span className="text-xs text-gray-500">Salvo.</span>}
            </div>
            <p className="mt-1 text-xs text-gray-600">
                Cada um chega só para quem ele cobra — desmarcar aqui é para quando o aviso chega e você não precisa dele.
            </p>
            <ul className="mt-3 space-y-2">
                {AVISOS.map(a => (
                    <li key={a.tipo}>
                        <label className="flex items-start gap-3 cursor-pointer">
                            <input type="checkbox" className="mt-0.5 rounded border-gray-300 text-blue-600"
                                checked={!desligados.includes(a.tipo)} onChange={() => alternar(a.tipo)} />
                            <span>
                                <span className="block text-sm text-gray-800">{a.titulo}</span>
                                <span className="block text-xs text-gray-500">{a.texto}</span>
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
        </div>
    );
}
