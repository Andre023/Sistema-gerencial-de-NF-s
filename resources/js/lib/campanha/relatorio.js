// Veio do Hiper Compras (client/src/utils/campaignReports.js): o relatório dos acordos.
const column = (key, label, type = 'text', sum = false) => ({ key, label, type, sum });

export const agreementColumns = [
  column('dataAcordo', 'Cadastro', 'date'), column('fornecedor', 'Fornecedor'), column('cnpj', 'CNPJ/CPF'),
  column('referenciaAcordo', 'Referência'), column('comprador', 'Comprador'),
  column('valorAcordado', 'Valor do acordo', 'money', true), column('pagoNotas', 'Pago em notas', 'money', true),
  column('pagoForaNota', 'Pago fora da nota', 'money', true), column('totalPago', 'Total pago', 'money', true),
  column('falta', 'Falta pagar', 'money', true), column('excedente', 'Excedente', 'money', true),
  column('notas', 'Notas', 'number', true), column('pagoBonificacao', 'Pago em bonificação', 'money', true),
  column('bonificacoes', 'Notas de bonificação'), column('parcelas', 'Parcelas', 'number'),
  column('situacao', 'Situação'), column('observacoes', 'Observações'),
];

// Columns shown before the user picks others: who, how much, what was paid and what is left.
export const defaultAgreementColumns = ['dataAcordo', 'fornecedor', 'comprador', 'valorAcordado', 'totalPago', 'falta', 'situacao', 'observacoes'];

const amount = value => Number(value || 0);

// The API already computes each agreement's current position; this only shapes it for the report.
export function campaignAgreementReport(agreements = []) {
  const rows = agreements.filter(item => !item.excluido).map(item => {
    const pagoNotas = amount(item.valorAbatido);
    const pagoForaNota = amount(item.valorRecebido);
    const falta = amount(item.saldo);
    const bonus = (item.pagamentosExternos || []).filter(payment => payment.forma === 'bonificacao' && !payment.estornadoEm);
    return { id: item.id, dataAcordo: item.createdAt, fornecedor: item.fornecedor, cnpj: item.cnpjFornecedor || '',
      referenciaAcordo: `#${item.id}`, comprador: item.compradorNome || 'Não registrado',
      valorAcordado: amount(item.valorInicial), pagoNotas, pagoForaNota, totalPago: pagoNotas + pagoForaNota,
      falta, excedente: amount(item.excedente), notas: amount(item.notas), parcelas: item.parcelasPagamento?.length || 0,
      pagoBonificacao: bonus.reduce((sum, payment) => sum + amount(payment.valorCentavos) / 100, 0),
      bonificacoes: bonus.map(payment => `NF ${payment.numeroNota || 'não informada'}`).join(', '),
      situacao: item.ativo === false ? 'Inativo' : falta > 0 ? 'Em aberto' : 'Quitado', observacoes: item.observacoes || '' };
  });
  const totals = rows.reduce((sum, row) => {
    for (const key of ['valorAcordado', 'totalPago', 'falta']) sum[key] += row[key];
    return sum;
  }, { valorAcordado: 0, totalPago: 0, falta: 0 });
  return { rows, totals, openCount: rows.filter(row => row.falta > 0).length };
}
