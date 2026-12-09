import { FormEvent, useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CabecalhoCampanha } from '@/Components/campanha/CabecalhoCampanha';
import { Aviso, Campo, Cartao, classeEntrada, estiloEntrada, Pagina, usePaletas, Vazio } from '@/Components/padaria/ui';
import { acordoCombina, avisarMudanca, dataBR, dinheiro, mensagemDeErro, OpcaoDeAcordo, rotuloDoAcordo } from '@/lib/campanha/acordos';

/**
 * Liga uma nota da campanha já gravada a um acordo. Veio do Hiper Compras
 * (CampaignAgreementLink.jsx): não cria outra nota nem mexe nos itens, só no
 * acordo que ela abate.
 */

interface NotaTela { id: number; numeroNFe: string; fornecedor: string; cnpjFornecedor: string; dataCompra: string; valorAbatido: number; acordoId: number | null }

export default function Vincular({ nota }: { nota: NotaTela }) {
    const { p } = usePaletas();
    const [opcoes, setOpcoes] = useState<OpcaoDeAcordo[]>([]);
    const [modo, setModo] = useState<'exato' | 'manual'>('exato');
    const [escolha, setEscolha] = useState('');
    const [confirmado, setConfirmado] = useState(false);
    const [busca, setBusca] = useState('');
    const [carregando, setCarregando] = useState(true);
    const [salvando, setSalvando] = useState(false);
    const [erro, setErro] = useState('');

    useEffect(() => {
        const controle = new AbortController();
        (async () => {
            try {
                const exatos: OpcaoDeAcordo[] = (await axios.get(route('campanha.acordos.opcoes'), { params: { cnpj: nota.cnpjFornecedor }, signal: controle.signal })).data || [];
                const lista: OpcaoDeAcordo[] = exatos.length ? exatos : (await axios.get(route('campanha.acordos.opcoes'), { params: { todos: 1 }, signal: controle.signal })).data || [];
                if (controle.signal.aborted) return;
                setOpcoes(lista); setModo(exatos.length ? 'exato' : 'manual');
                setEscolha(lista.some(o => o.id === nota.acordoId) ? String(nota.acordoId) : exatos.length === 1 ? String(exatos[0].id) : '');
            } catch {
                if (!controle.signal.aborted) setErro('Não foi possível consultar os acordos. Atualize a página e tente de novo.');
            } finally { if (!controle.signal.aborted) setCarregando(false); }
        })();
        return () => controle.abort();
    }, [nota]);

    async function salvar(e: FormEvent) {
        e.preventDefault();
        if (!opcoes.some(o => String(o.id) === escolha)) { setErro('Selecione um acordo ativo para esta nota.'); return; }
        if (modo === 'manual' && !confirmado) { setErro('Confirme a escolha manual, pois o CNPJ da nota não corresponde ao acordo.'); return; }
        setSalvando(true); setErro('');
        try {
            await axios.patch(route('campanha.notas.vincular', nota.id), { acordoId: Number(escolha), ...(modo === 'manual' ? { confirmarAcordoDiferente: true } : {}) });
            avisarMudanca();
            router.visit(route('campanha.acordos', { vinculada: nota.numeroNFe }));
        } catch (falha) {
            setErro(mensagemDeErro(falha, 'A resposta não chegou. Confira o saldo antes de tentar vincular de novo.'));
        } finally { setSalvando(false); }
    }

    const visiveis = opcoes.length > 5 && busca.trim() ? opcoes.filter(o => String(o.id) === escolha || acordoCombina({ ...o, pagamentosExternos: [] }, busca)) : opcoes;
    const entrada = { className: classeEntrada, style: estiloEntrada(p) };

    return (
        <AuthenticatedLayout>
            <Head title="Vincular nota a um acordo" />
            <Pagina>
                <CabecalhoCampanha titulo="Vincular nota a um acordo" descricao="A nota já está cadastrada. Aqui só se escolhe o acordo que ela abate; nada mais da nota muda." />
                <Cartao titulo={`NF-e ${nota.numeroNFe}`} detalhe={dataBR(nota.dataCompra)}>
                    <p className="text-sm" style={{ color: p.TEXT }}>{nota.fornecedor}{nota.cnpjFornecedor ? ` · ${nota.cnpjFornecedor}` : ' · sem CNPJ'} · abate {dinheiro(nota.valorAbatido)}</p>
                </Cartao>
                {carregando ? <Vazio>Consultando acordos…</Vazio> : (
                    <Cartao titulo="Acordo">
                        <form onSubmit={salvar} className="space-y-3">
                            {opcoes.length > 5 && <Campo rotulo="Buscar acordo"><input type="search" value={busca} onChange={e => setBusca(e.target.value)} {...entrada} /></Campo>}
                            <Campo rotulo="Acordo para abatimento">
                                <select value={escolha} onChange={e => { setEscolha(e.target.value); setConfirmado(false); }} {...entrada}>
                                    <option value="">{opcoes.length ? 'Selecione o acordo' : 'Nenhum acordo ativo'}</option>
                                    {visiveis.map(o => <option key={o.id} value={o.id}>{rotuloDoAcordo(o, modo === 'manual')}</option>)}
                                </select>
                            </Campo>
                            {modo === 'manual' && opcoes.length > 0 && (
                                <>
                                    <Aviso tom="atencao">Nenhum acordo ativo tem o CNPJ desta nota. Escolha com cuidado e confirme.</Aviso>
                                    <label className="flex items-start gap-2 text-sm" style={{ color: p.TEXT }}>
                                        <input type="checkbox" checked={confirmado} onChange={e => setConfirmado(e.target.checked)} style={{ accentColor: p.ACCENT }} className="mt-0.5" />
                                        Confirmei que este acordo deve receber o abatimento, mesmo sem o mesmo CNPJ.
                                    </label>
                                </>
                            )}
                            {erro && <Aviso>{erro}</Aviso>}
                            <button type="submit" disabled={salvando || !opcoes.length} className="rounded-md px-4 py-2 text-sm font-medium text-white disabled:opacity-50" style={{ background: p.ACCENT }}>
                                {salvando ? 'Vinculando…' : 'Vincular ao acordo'}
                            </button>
                        </form>
                    </Cartao>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
