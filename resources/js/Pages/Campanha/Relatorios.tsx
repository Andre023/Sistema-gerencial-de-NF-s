import { useCallback, useEffect, useMemo, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { CabecalhoCampanha } from '@/Components/campanha/CabecalhoCampanha';
import { Andamento } from '@/Components/campanha/Graficos';
import PainelRelatorio from '@/Components/padaria/PainelRelatorio';
import { Aviso, Botao, Cartao, Metrica, Pagina, usePaletas, usePermissoes, Vazio } from '@/Components/padaria/ui';
import { BarrasH } from '@/Components/estatisticas/Graficos';
import { Acordo, dinheiro } from '@/lib/campanha/acordos';
import { agreementColumns, campaignAgreementReport, defaultAgreementColumns } from '@/lib/campanha/relatorio';

/**
 * Relatório dos acordos da campanha. Veio do Hiper Compras
 * (CampaignReports.jsx): cada acordo com o valor combinado, quanto já foi pago
 * (em notas e fora delas) e quanto falta, com Excel e PDF. Os gráficos são do
 * admin, como lá.
 */
export default function Relatorios() {
    const { p, g } = usePaletas();
    const can = usePermissoes();
    const [acordos, setAcordos] = useState<Acordo[] | null>(null);
    const [erro, setErro] = useState('');

    const carregar = useCallback(async () => {
        setAcordos(null); setErro('');
        try { setAcordos((await axios.get(route('campanha.acordos.lista'))).data); }
        catch { setErro('Não foi possível carregar os acordos.'); setAcordos([]); }
    }, []);
    useEffect(() => { carregar(); }, [carregar]);

    const relatorio = useMemo(() => campaignAgreementReport(acordos ?? []), [acordos]);
    const andamento = useMemo(() => {
        const abertos = relatorio.rows.filter((r: any) => r.situacao !== 'Inativo' && r.falta > 0).sort((a: any, b: any) => b.falta - a.falta);
        const porComprador = new Map<string, number>();
        abertos.forEach((r: any) => porComprador.set(r.comprador, (porComprador.get(r.comprador) || 0) + r.falta));
        return {
            itens: abertos.slice(0, 8).map((r: any) => ({ chave: String(r.id), rotulo: r.fornecedor, detalhe: `${r.comprador} · ${r.referenciaAcordo}`, pago: r.totalPago, meta: r.valorAcordado, falta: r.falta })),
            escondidos: Math.max(0, abertos.length - 8),
            compradores: [...porComprador].sort((a, b) => b[1] - a[1]).map(([label, v]) => ({ label, valor: Math.round(v) })),
        };
    }, [relatorio]);
    const t = relatorio.totals;
    const pagoPct = t.valorAcordado > 0 ? Math.min(100, (t.totalPago / t.valorAcordado) * 100) : 0;

    return (
        <AuthenticatedLayout>
            <Head title="Relatório dos acordos" />
            <Pagina>
                <CabecalhoCampanha titulo="Relatório dos acordos" descricao="Cada acordo com o valor combinado, quanto já foi pago e quanto ainda falta."
                    acoes={<Botao onClick={carregar} disabled={!acordos}>Atualizar dados</Botao>} />
                {erro && <Aviso>{erro}</Aviso>}
                {!acordos ? <Vazio>Carregando acordos…</Vazio> : (
                    <>
                        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                            <Metrica rotulo="Acordos" valor={String(relatorio.rows.length)} detalhe={`${relatorio.openCount} em aberto`} />
                            <Metrica rotulo="Valor dos acordos" valor={dinheiro(t.valorAcordado)} />
                            <Metrica rotulo="Já pago" valor={dinheiro(t.totalPago)} detalhe="Notas e pagamentos" />
                            <Metrica rotulo="Falta pagar" valor={dinheiro(t.falta)} />
                        </div>
                        {can.gerenciarCampanha && relatorio.rows.length > 0 && (
                            <div className="grid gap-5 lg:grid-cols-2">
                                <Cartao titulo="Andamento dos pagamentos" detalhe="Pago em notas e fora da nota">
                                    <div className="mb-4 space-y-1">
                                        <div className="flex justify-between text-sm" style={{ color: p.TEXT }}>
                                            <span><strong>{pagoPct.toLocaleString('pt-BR', { maximumFractionDigits: 0 })}%</strong> do valor acordado já foi pago</span>
                                            <span className="tabular-nums" style={{ color: p.MUTED }}>{dinheiro(t.totalPago)} de {dinheiro(t.valorAcordado)}</span>
                                        </div>
                                        <div className="h-3 overflow-hidden rounded" style={{ background: g.BAR_BG }}><div className="h-full" style={{ width: `${pagoPct}%`, background: g.GREEN }} /></div>
                                    </div>
                                    {andamento.itens.length ? <Andamento itens={andamento.itens} g={g} /> : <Vazio>Todos os acordos ativos estão pagos.</Vazio>}
                                    {andamento.escondidos > 0 && <p className="mt-3 text-xs" style={{ color: p.MUTED }}>Mostrando os 8 maiores saldos. Outros {andamento.escondidos} estão na tabela abaixo.</p>}
                                </Cartao>
                                {andamento.compradores.length > 1 && (
                                    <Cartao titulo="Falta pagar por comprador" detalhe="Acordos ativos com saldo">
                                        <BarrasH p={g} cor={g.AMBER} items={andamento.compradores} />
                                    </Cartao>
                                )}
                            </div>
                        )}
                        <PainelRelatorio title="Acordos da campanha" subtitle="Posição atual de cada acordo" rows={relatorio.rows} columns={agreementColumns} defaultColumns={defaultAgreementColumns} rotaExcel="campanha.exportar.excel" />
                    </>
                )}
            </Pagina>
        </AuthenticatedLayout>
    );
}
