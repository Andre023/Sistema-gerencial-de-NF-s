// Veio do Hiper Compras (client/src/utils/agreementInsights.js): as contas do painel dos acordos.
// Igual ao original, com o id daqui no lugar do _id do MongoDB.
import { alocacao as installmentAllocation } from './acordos';

// Everything here works in cents to avoid rounding drift, and converts back to reais at the end.
const DAY_MS = 86400000;
const toCents = value => Math.round((Number(value) || 0) * 100);
const reais = value => value / 100;
const pad = value => String(value).padStart(2, '0');
export const validDate = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)
  && new Date(`${value}T00:00:00Z`).toISOString().slice(0, 10) === value;
export const addDays = (date, days) => {
  const value = new Date(`${date}T00:00:00Z`);
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
};
export const daysBetween = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / DAY_MS);
// One formatter for every date (building one per call weighs on dashboards with many payments).
const BRAZIL_DAY = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit' });
const brazilDate = value => {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const parts = Object.fromEntries(BRAZIL_DAY.formatToParts(date).map(part => [part.type, part.value]));
  return `${parts.year}-${parts.month}-${parts.day}`;
};
export const brazilToday = () => brazilDate(new Date());
const mondayOf = date => addDays(date, -((new Date(`${date}T00:00:00Z`).getUTCDay() + 6) % 7));
const nextMonth = key => {
  const [year, month] = key.split('-').map(Number);
  return month === 12 ? `${year + 1}-01` : `${year}-${pad(month + 1)}`;
};

export const AGING_BUCKETS = [
  { key: '1', label: '1 a 7 dias', min: 1, max: 7, tone: 'aging-1' },
  { key: '2', label: '8 a 30 dias', min: 8, max: 30, tone: 'aging-2' },
  { key: '3', label: '31 a 60 dias', min: 31, max: 60, tone: 'aging-3' },
  { key: '4', label: 'Mais de 60 dias', min: 61, max: Infinity, tone: 'aging-4' },
];

// What is still expected from one agreement and when. Payments settle the earliest due dates first,
// so a late installment only shows as late while the agreement still has a balance to cover it.
export function agreementSchedule(row) {
  const total = toCents(row.valorInicial);
  let budget = Math.min(toCents(row.saldo), total);
  const installments = row.parcelasPagamento || [];
  if (!installments.length) {
    return [{ id: `${row.id}:integral`, kind: 'integral', due: validDate(row.vencimentoNota) ? row.vencimentoNota : '', amount: total, open: budget }];
  }
  const allocation = installmentAllocation(row);
  const entries = installments.map((item, index) => ({ id: `${row.id}:${item.id || index}`, kind: 'parcela', number: index + 1,
    due: validDate(item.vencimento) ? item.vencimento : '', amount: Number(item.valorCentavos) || 0,
    raw: item.recebidoEm ? 0 : Math.max(0, (Number(item.valorCentavos) || 0) - (allocation[index] || 0)), open: 0 }));
  [...entries].sort((a, b) => (a.due || '9999').localeCompare(b.due || '9999') || a.number - b.number).forEach(entry => {
    entry.open = Math.min(entry.raw, budget);
    budget -= entry.open;
  });
  const planned = entries.reduce((sum, entry) => sum + entry.amount, 0);
  if (total > planned || budget > 0)
    entries.push({ id: `${row.id}:restante`, kind: 'restante', due: '', amount: Math.max(total - planned, budget), open: budget });
  entries.forEach(entry => { delete entry.raw; });
  return entries;
}

// Dated payments: notes deducted, payments outside the note and installments marked as received.
export function agreementPayments(row) {
  const payments = [];
  (row.abatimentos || []).forEach(item => { if (validDate(item.data)) payments.push({ date: item.data, amount: toCents(item.valor), kind: 'nota' }); });
  (row.pagamentosExternos || []).forEach(item => {
    if (!item.estornadoEm && validDate(item.dataPagamento)) payments.push({ date: item.dataPagamento, amount: Number(item.valorCentavos) || 0, kind: 'fora' });
  });
  (row.parcelasPagamento || []).forEach(item => {
    const date = item.recebidoEm ? brazilDate(item.recebidoEm) : '';
    if (date) payments.push({ date, amount: Number(item.valorCentavos) || 0, kind: 'parcela' });
  });
  return payments;
}

// Comprador que veio do Hiper e ainda não tem conta aqui: agrupa pelo nome (e não some em "Sem comprador").
export const buyerKey = row => row.compradorId ? String(row.compradorId) : row.compradorNome ? `nome:${row.compradorNome}` : 'unassigned';

export function buyerOptions(rows = []) {
  const options = new Map();
  rows.filter(row => !row.excluido && row.ativo !== false).forEach(row => {
    const key = buyerKey(row);
    if (!options.has(key)) options.set(key, { key, label: key === 'unassigned' ? 'Sem comprador' : row.compradorNome || 'Comprador anterior' });
  });
  return [...options.values()].sort((a, b) => (a.key === 'unassigned') - (b.key === 'unassigned') || a.label.localeCompare(b.label, 'pt-BR'));
}

const statusOf = (entry, today) => !entry.due ? 'semData' : entry.due < today ? 'atrasado' : 'emDia';

export function agreementInsights(rows = [], { today = brazilToday(), buyer = 'all', weeks = 8 } = {}) {
  const active = rows.filter(row => !row.excluido && row.ativo !== false);
  const selected = buyer === 'all' ? active : active.filter(row => buyerKey(row) === buyer);
  const totals = { acordado: 0, pagoNotas: 0, pagoFora: 0, falta: 0, emDia: 0, semData: 0, atrasado: 0, atrasadoCount: 0,
    emBreve: 0, emBreveCount: 0, quitados: 0, excedente: 0, count: selected.length };
  const months = new Map();
  const undated = { recebido: 0, aberto: 0 };
  const upcoming = new Map();
  const aging = AGING_BUCKETS.map(bucket => ({ ...bucket, value: 0, count: 0 }));
  const overdue = [];
  const planned = new Map();
  const realized = new Map();
  const buyers = new Map();
  const scatter = [];
  let datedNotes = true;
  const soon = addDays(today, 7);

  for (const row of selected) {
    const total = toCents(row.valorInicial);
    const notes = toCents(row.valorAbatido);
    const outside = toCents(row.valorRecebido);
    const balance = toCents(row.saldo);
    totals.acordado += total; totals.pagoNotas += notes; totals.pagoFora += outside; totals.falta += balance;
    totals.excedente += toCents(row.excedente);
    if (balance <= 0) totals.quitados++;
    if (notes > 0 && !Array.isArray(row.abatimentos)) datedNotes = false;
    const person = buyers.get(buyerKey(row)) || { key: buyerKey(row), label: buyerKey(row) === 'unassigned' ? 'Sem comprador' : row.compradorNome || 'Comprador anterior',
      pago: 0, emDia: 0, atrasado: 0, acordos: 0 };
    person.pago += Math.min(notes + outside, total); person.acordos++;
    let late = 0;
    let oldest = null;
    for (const entry of agreementSchedule(row)) {
      const status = statusOf(entry, today);
      const paid = Math.max(0, entry.amount - entry.open);
      if (entry.due) {
        const month = entry.due.slice(0, 7);
        const bucket = months.get(month) || { key: month, recebido: 0, aReceber: 0, atrasado: 0 };
        bucket.recebido += paid;
        if (status === 'atrasado') bucket.atrasado += entry.open; else bucket.aReceber += entry.open;
        months.set(month, bucket);
        planned.set(entry.due, (planned.get(entry.due) || 0) + entry.amount);
      } else { undated.recebido += paid; undated.aberto += entry.open; }
      if (!entry.open) continue;
      if (status === 'atrasado') {
        const days = daysBetween(entry.due, today);
        const bucket = aging.find(item => days >= item.min && days <= item.max);
        bucket.value += entry.open; bucket.count++;
        totals.atrasado += entry.open; totals.atrasadoCount++;
        late += entry.open;
        overdue.push({ id: entry.id, fornecedor: row.fornecedor, comprador: person.label, due: entry.due, days, amount: entry.open,
          label: entry.kind === 'parcela' ? `${entry.number}ª parcela` : 'Pagamento integral' });
        if (!oldest || entry.due < oldest) oldest = entry.due;
      } else if (status === 'emDia') {
        totals.emDia += entry.open; person.emDia += entry.open;
        if (entry.due <= soon) { totals.emBreve += entry.open; totals.emBreveCount++; }
        const day = upcoming.get(entry.due) || { value: 0, items: [] };
        day.value += entry.open; day.items.push({ fornecedor: row.fornecedor, amount: entry.open });
        upcoming.set(entry.due, day);
      } else { totals.semData += entry.open; person.emDia += entry.open; }
    }
    person.atrasado += late;
    buyers.set(person.key, person);
    for (const payment of agreementPayments(row)) realized.set(payment.date, (realized.get(payment.date) || 0) + payment.amount);
    scatter.push({ key: String(row.id), fornecedor: row.fornecedor, comprador: person.label, valor: total, falta: balance, atrasado: late,
      pago: Math.min(notes + outside, total), pct: total > 0 ? Math.min(100, (notes + outside) / total * 100) : 0,
      status: balance <= 0 ? 'quitado' : late > 0 ? 'atrasado' : 'emDia', oldest });
  }

  // Monthly agenda without gaps, so quiet months are visible too.
  const monthKeys = [...months.keys()].sort();
  const agenda = [];
  for (let key = monthKeys[0]; key && key <= monthKeys.at(-1) && agenda.length < 60; key = nextMonth(key)) {
    const month = months.get(key) || { key, recebido: 0, aReceber: 0, atrasado: 0 };
    agenda.push({ key, recebido: reais(month.recebido), aReceber: reais(month.aReceber), atrasado: reais(month.atrasado) });
  }

  // Calendar of the coming weeks, starting on this week's Monday.
  const start = mondayOf(today);
  const calendar = Array.from({ length: weeks }, (_, week) => Array.from({ length: 7 }, (_, weekday) => {
    const date = addDays(start, week * 7 + weekday);
    const day = upcoming.get(date);
    return { date, past: date < today, today: date === today, value: reais(day?.value || 0),
      items: (day?.items || []).sort((a, b) => b.amount - a.amount).map(item => ({ ...item, amount: reais(item.amount) })) };
  }));
  const calendarEnd = addDays(start, weeks * 7 - 1);
  const laterDue = [...upcoming].filter(([date]) => date > calendarEnd).reduce((sum, [, day]) => sum + day.value, 0);

  // Cumulative planned vs. paid, by day for short campaigns and by week for long ones.
  const dates = [...planned.keys(), ...realized.keys()].sort();
  let timeline = { available: datedNotes, granularity: 'dia', points: [] };
  if (dates.length) {
    const first = dates[0];
    const last = [dates.at(-1), today].sort().at(-1);
    const weekly = daysBetween(first, last) > 180;
    const keyOf = date => weekly ? mondayOf(date) : date;
    const step = weekly ? 7 : 1;
    let cumulativePlan = 0;
    let cumulativePaid = 0;
    const sortedPlan = [...planned].sort(([a], [b]) => a.localeCompare(b));
    const sortedPaid = [...realized].sort(([a], [b]) => a.localeCompare(b));
    const points = [];
    for (let key = keyOf(first); key <= keyOf(last) && points.length < 800; key = addDays(key, step)) {
      const until = weekly ? addDays(key, 6) : key;
      while (sortedPlan.length && sortedPlan[0][0] <= until) cumulativePlan += sortedPlan.shift()[1];
      while (sortedPaid.length && sortedPaid[0][0] <= until) cumulativePaid += sortedPaid.shift()[1];
      points.push({ key, values: { previsto: reais(cumulativePlan), realizado: key <= today ? reais(cumulativePaid) : null } });
    }
    timeline = { available: datedNotes, granularity: weekly ? 'semana' : 'dia', points, todayKey: keyOf(today) };
  }

  const toReais = item => ({ ...item, value: reais(item.value) });
  return {
    totals: Object.fromEntries(Object.entries(totals).map(([key, value]) => [key, key.endsWith('Count') || key === 'count' || key === 'quitados' ? value : reais(value)])),
    composition: [
      { key: 'notas', label: 'Pago em notas', value: reais(totals.pagoNotas), tone: 'paid' },
      { key: 'fora', label: 'Pago fora da nota e bonificações', value: reais(totals.pagoFora), tone: 'paid-2' },
      { key: 'emDia', label: 'A receber no prazo', value: reais(totals.emDia + totals.semData), tone: 'due' },
      { key: 'atrasado', label: 'Atrasado', value: reais(totals.atrasado), tone: 'late' },
    ],
    agenda, undated: { recebido: reais(undated.recebido), aberto: reais(undated.aberto) },
    calendar, laterDue: reais(laterDue),
    aging: aging.map(toReais),
    overdue: overdue.sort((a, b) => b.days - a.days || b.amount - a.amount).map(item => ({ ...item, amount: reais(item.amount) })),
    timeline,
    buyers: [...buyers.values()].map(person => ({ ...person, pago: reais(person.pago), emDia: reais(person.emDia), atrasado: reais(person.atrasado) }))
      .sort((a, b) => (b.pago + b.emDia + b.atrasado) - (a.pago + a.emDia + a.atrasado)),
    scatter: scatter.map(point => ({ ...point, valor: reais(point.valor), falta: reais(point.falta), atrasado: reais(point.atrasado), pago: reais(point.pago) })),
  };
}
