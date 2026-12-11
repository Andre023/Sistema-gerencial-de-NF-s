// Veio do Hiper Compras (client/src/utils/reports.js). Muda só o Excel: é gerado
// no servidor (rota padaria.exportar.excel, ou a da área que chamou), sem a biblioteca xlsx.
import { moedaBR, numeroBR } from './formatos';

export const money = moedaBR;
export const normalize = value => String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
export const formatCell = (value, column) => {
  if (value === null || value === undefined || value === '') return '—';
  if (column.type === 'money') return money(value);
  if (column.type === 'number') return numeroBR(Number(value), { maximumFractionDigits: 4 });
  if (column.type === 'percent') return `${numeroBR(Number(value), { maximumFractionDigits: 2 })}%`;
  if (column.type === 'date') return String(value).slice(0, 10).split('-').reverse().join('/');
  return String(value);
};
const col = (key, label, type = 'text', sum = false) => ({ key, label, type, sum });
export const purchaseColumns = [col('dataCompra', 'Data', 'date'), col('numeroNFe', 'NF-e'), col('fornecedor', 'Fornecedor'), col('cnpjFornecedor', 'CNPJ'), col('loja', 'Loja'), col('tipoCompra', 'Tipo'), col('quantidadeItens', 'Itens', 'number', true), col('custoTotalCompra', 'Total (R$)', 'money', true)];
export const itemColumns = [...purchaseColumns.slice(0, 6), col('descricao', 'Produto'), col('gtin', 'GTIN'), col('referenciaFornecedor', 'Referência'), col('quantidade', 'Quantidade', 'number'), col('custoUnitario', 'Custo unitário (R$)', 'money'), col('total', 'Total (R$)', 'money', true)];
export const supplierColumns = [col('fornecedor', 'Fornecedor'), col('notas', 'Notas', 'number', true), col('produtos', 'Produtos distintos', 'number'), col('total', 'Total (R$)', 'money', true), col('ticket', 'Valor médio por nota (R$)', 'money')];
export const productColumns = [col('descricao', 'Produto'), col('gtin', 'GTIN'), col('quantidade', 'Quantidade', 'number'), col('custoMedio', 'Custo médio ponderado (R$)', 'money'), col('total', 'Total (R$)', 'money', true)];
export const monthlyColumns = [col('mes', 'Mês'), col('notas', 'Notas', 'number', true), col('fornecedores', 'Fornecedores', 'number'), col('total', 'Total (R$)', 'money', true), col('ticket', 'Valor médio por nota (R$)', 'money')];
export const abcColumns = [col('ranking', 'Posição', 'number'), col('descricao', 'Produto'), col('gtin', 'GTIN'), col('classe', 'Classe'), col('quantidadeTotal', 'Quantidade', 'number'), col('precoMedioPonderado', 'Custo médio (R$)', 'money'), col('totalGasto', 'Gasto (R$)', 'money', true), col('percentualIndividual', 'Participação', 'percent'), col('percentualAcumulado', 'Acumulado', 'percent')];
export const comparisonColumns = [col('dataCompra', 'Data', 'date'), col('fornecedor', 'Fornecedor'), col('descricao', 'Produto'), col('gtin', 'GTIN'), col('referenciaFornecedor', 'Referência'), col('quantidade', 'Quantidade', 'number'), col('custoUnitario', 'Custo unitário (R$)', 'money')];

export function buildReport(purchases, type) {
  const rows = purchases.map(p => ({ ...p, loja: p.lojaDestino?.nome || 'Não informada', quantidadeItens: p.itens?.length || 0 }));
  if (type === 'compras') return { rows, columns: purchaseColumns };
  if (type === 'meses') {
    const groups = new Map();
    rows.forEach(row => {
      const month = String(row.dataCompra || '').slice(0, 7);
      if (!month) return;
      const group = groups.get(month) || { mes: month, notas: 0, total: 0, suppliers: new Set() };
      group.notas++;
      group.total += Number(row.custoTotalCompra) || 0;
      group.suppliers.add(normalize(row.cnpjFornecedor || row.fornecedor));
      groups.set(month, group);
    });
    return { rows: [...groups.values()].map(({ suppliers, ...group }) => ({ ...group, fornecedores: suppliers.size,
      ticket: group.notas ? group.total / group.notas : 0 })).sort((a, b) => b.mes.localeCompare(a.mes)),
    columns: monthlyColumns };
  }
  const items = rows.flatMap(p => (p.itens || []).map(item => ({ ...p, ...item, total: Number(item.quantidade) * Number(item.custoUnitario) })));
  if (type === 'itens') return { rows: items, columns: itemColumns };
  const groups = new Map();
  if (type === 'fornecedores') {
    rows.forEach(p => {
      const key = normalize(p.fornecedor);
      const group = groups.get(key) || { fornecedor: p.fornecedor, notas: 0, total: 0, keys: new Set() };
      group.notas++; group.total += Number(p.custoTotalCompra) || 0;
      (p.itens || []).forEach(item => group.keys.add(item.gtin ? `gtin:${item.gtin}` : `desc:${normalize(item.descricao)}`));
      groups.set(key, group);
    });
    return { rows: [...groups.values()].map(g => ({ fornecedor: g.fornecedor, notas: g.notas, total: g.total, produtos: g.keys.size, ticket: g.total / g.notas })).sort((a, b) => b.total - a.total), columns: supplierColumns };
  }
  items.forEach(item => {
    const key = item.gtin ? `gtin:${item.gtin.replace(/^0+/, '')}` : `desc:${normalize(item.descricao)}`;
    const group = groups.get(key) || { descricao: item.descricao, gtin: item.gtin, quantidade: 0, total: 0 };
    group.quantidade += Number(item.quantidade) || 0; group.total += item.total || 0;
    groups.set(key, group);
  });
  return { rows: [...groups.values()].map(g => ({ ...g, custoMedio: g.quantidade ? g.total / g.quantidade : 0 })).sort((a, b) => b.total - a.total), columns: productColumns };
}

export function selectReportRows(rows, columns, search, filters = {}, sort = {}, dateRange = {}) {
  const dateColumn = columns.find(c => c.type === 'date');
  const result = rows.map((row, index) => ({ row, index })).filter(({ row }) =>
    (!dateColumn || ((!dateRange.from || String(row[dateColumn.key] || '').slice(0, 10) >= dateRange.from) && (!dateRange.to || (!!row[dateColumn.key] && String(row[dateColumn.key]).slice(0, 10) <= dateRange.to)))) &&
    (!search || columns.some(c => normalize(formatCell(row[c.key], c)).includes(normalize(search)))) &&
    columns.every(c => !filters[c.key] || normalize(formatCell(row[c.key], c)).includes(normalize(filters[c.key])))
  );
  const column = columns.find(c => c.key === sort.key);
  if (column) result.sort((a, b) => {
    const av = a.row[column.key], bv = b.row[column.key];
    const diff = ['money', 'number', 'percent'].includes(column.type) ? Number(av || 0) - Number(bv || 0)
      : String(av ?? '').localeCompare(String(bv ?? ''), 'pt-BR', { numeric: true });
    return sort.direction === 'desc' ? -diff : diff;
  });
  return result;
}

/** O mesmo teto do servidor (RelatorioExcelController::LIMITE_LINHAS). */
export const LIMITE_LINHAS_EXCEL = 30000;

/**
 * rotaExcel: a rota do Excel na área de quem chama (a Campanha usa
 * campanha.exportar.excel). Com a rota de outra área, quem não tem acesso a ela
 * leva 403 ao baixar.
 */
export async function exportReport({ format, title, subtitle, columns, rows, rotaExcel = 'padaria.exportar.excel' }) {
  if (!columns.length || !rows.length) throw new Error('Selecione pelo menos uma coluna e um registro.');
  const filename = `${title.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/gi, '_')}_${new Date().toISOString().slice(0, 10)}`;
  if (format === 'xlsx') {
    // O Excel é montado no servidor, pelo mesmo gerador das outras planilhas do
    // sistema (App\Services\PlanilhaExcel): número vai como número (soma no
    // Excel), o resto como texto formatado. Cada linha vai como lista de
    // valores na ordem das colunas — o pedido fica menor e a VM, folgada.
    if (rows.length > LIMITE_LINHAS_EXCEL) {
      throw new Error(`O Excel aceita até ${LIMITE_LINHAS_EXCEL.toLocaleString('pt-BR')} linhas por vez (este relatório tem ${rows.length.toLocaleString('pt-BR')}). Filtre por período e baixe em partes.`);
    }
    const linhas = rows.map(row => columns.map(c =>
      ['money', 'number', 'percent'].includes(c.type) ? Number(row[c.key] || 0) : (row[c.key] === null || row[c.key] === undefined || row[c.key] === '' ? '' : formatCell(row[c.key], c))));
    const resposta = await window.axios.post(route(rotaExcel), {
      titulo: title, colunas: columns.map(c => ({ key: c.key, label: c.label })), linhas,
    }, { responseType: 'blob' });
    const url = URL.createObjectURL(resposta.data);
    const link = document.createElement('a');
    link.href = url; link.download = `${filename}.xlsx`;
    document.body.appendChild(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    return;
  }
  const [{ jsPDF }, { default: autoTable }] = await Promise.all([import('jspdf'), import('jspdf-autotable')]);
  const doc = new jsPDF({ orientation: columns.length > 5 ? 'landscape' : 'portrait' });
  let logo;
  try {
    logo = await new Promise((resolve, reject) => { const img = new Image(); img.onload = () => resolve(img); img.onerror = reject; img.src = '/img/hiper-comercial.png'; });
  } catch { /* A missing brand asset must not prevent access to the report. */ }
  const numericStyles = Object.fromEntries(columns.map((c, i) => [i, ['money', 'number', 'percent'].includes(c.type) ? { halign: 'right' } : {}]));
  autoTable(doc, {
    head: [columns.map(c => c.label)], body: rows.map(row => columns.map(c => formatCell(row[c.key], c))),
    startY: 40, margin: { top: 40, bottom: 18, left: 14, right: 14 },
    styles: { font: 'helvetica', fontSize: 8, cellPadding: 3, overflow: 'linebreak', textColor: [40, 44, 48], lineColor: [225, 227, 224] },
    headStyles: { fillColor: [53, 58, 62], textColor: [255, 255, 255], fontStyle: 'bold' }, alternateRowStyles: { fillColor: [246, 246, 244] },
    foot: columns.some(c => c.sum) ? [columns.map((c, index) => c.sum ? formatCell(rows.reduce((sum, row) => sum + Number(row[c.key] || 0), 0), c) : index === 0 ? 'Total selecionado' : '')] : undefined,
    showFoot: 'lastPage', footStyles: { fillColor: [235, 236, 233], textColor: [40, 44, 48], fontStyle: 'bold' },
    columnStyles: numericStyles, horizontalPageBreak: true,
    // Keep invoice/product identity next to values when many selected columns span pages.
    horizontalPageBreakRepeat: columns.some(c => ['numeroNFe', 'descricao'].includes(c.key))
      ? columns.flatMap((c, index) => ['numeroNFe', 'descricao'].includes(c.key) ? [index] : []) : [0],
    didDrawPage: () => {
      if (logo) { const ratio = logo.naturalWidth / logo.naturalHeight; doc.addImage(logo, 'PNG', 14, 9, Math.min(18, 10 * ratio), Math.min(10, 18 / ratio)); }
      doc.setFontSize(9); doc.setTextColor(95); doc.text('HIPER COMERCIAL', 37, 15);
      doc.setFontSize(15); doc.setTextColor(35); doc.text(title.slice(0, 90), 14, 27);
      doc.setFontSize(8); doc.setTextColor(100); doc.text(doc.splitTextToSize(subtitle, doc.internal.pageSize.getWidth() - 28).slice(0, 2), 14, 33);
    },
  });
  const pages = doc.getNumberOfPages();
  for (let page = 1; page <= pages; page++) {
    doc.setPage(page); doc.setFontSize(8); doc.setTextColor(110);
    doc.text(`${rows.length} registros · ${new Date().toLocaleDateString('pt-BR')}`, 14, doc.internal.pageSize.getHeight() - 8);
    doc.text(`${page} / ${pages}`, doc.internal.pageSize.getWidth() - 14, doc.internal.pageSize.getHeight() - 8, { align: 'right' });
  }
  doc.save(`${filename}.pdf`);
}
