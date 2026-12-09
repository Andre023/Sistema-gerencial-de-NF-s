// Veio do Hiper Compras (client/src/utils/charts.js). Sem mudança de lógica.
import { numeroBR } from './formatos';
// Helpers shared by the bar charts. Dates are handled as UTC keys, the same way the API groups them.
const pad = value => String(value).padStart(2, '0');
const monthShort = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const monthLong = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
const weekdays = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
const maxPoints = 1000;

export const compactMoney = value => numeroBR(Number(value || 0), {
  style: 'currency', currency: 'BRL', notation: 'compact', maximumFractionDigits: 1,
});
export const percent = (value, digits = 1) => `${numeroBR(Number(value || 0), {
  minimumFractionDigits: digits, maximumFractionDigits: digits })}%`;
export const share = (value, total) => total > 0 ? Number(value || 0) / total * 100 : 0;
export const localToday = () => {
  const now = new Date();
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
};

const nextKey = (key, granularity) => {
  if (granularity === 'mes') {
    const [year, month] = key.split('-').map(Number);
    return month === 12 ? `${year + 1}-01` : `${year}-${pad(month + 1)}`;
  }
  const date = new Date(`${key}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + 1);
  return date.toISOString().slice(0, 10);
};
const validKey = (key, granularity) => granularity === 'mes'
  ? /^\d{4}-(0[1-9]|1[0-2])$/.test(key || '')
  : /^\d{4}-\d{2}-\d{2}$/.test(key || '') && Number.isFinite(Date.parse(`${key}T00:00:00Z`));

// A time axis must not skip empty days or months, otherwise distant bars look adjacent.
export function fillSeries(points = [], granularity = 'dia', { start, end } = {}) {
  const byKey = new Map(points.filter(point => validKey(point?._id, granularity)).map(point => [point._id, point]));
  const keys = [...byKey.keys()].sort();
  const bounds = [validKey(start, granularity) && start, keys[0]].filter(Boolean).sort();
  const ends = [validKey(end, granularity) && end, keys.at(-1)].filter(Boolean).sort();
  const first = bounds[0];
  const last = ends.at(-1);
  if (!first || !last || first > last) return [];
  const series = [];
  for (let key = first; key <= last && series.length < maxPoints; key = nextKey(key, granularity)) {
    const point = byKey.get(key);
    series.push({ key, total: Number(point?.total) || 0, count: Number(point?.count) || 0 });
  }
  return series;
}

export function seriesLabel(key, granularity, long = false) {
  if (granularity === 'mes') {
    const [year, month] = key.split('-');
    return long ? `${monthLong[Number(month) - 1]} de ${year}` : `${monthShort[Number(month) - 1]}/${year.slice(2)}`;
  }
  const [year, month, day] = key.split('-');
  if (!long) return `${day}/${month}`;
  return `${weekdays[new Date(`${key}T00:00:00Z`).getUTCDay()]}, ${day}/${month}/${year}`;
}

// Round axis ticks: 0, 2,5 mil, 5 mil… instead of arbitrary fractions of the maximum.
export function niceScale(max, maxSteps = 5) {
  if (!(max > 0)) return { max: 1, ticks: [0] };
  const magnitude = 10 ** Math.floor(Math.log10(max / maxSteps));
  const steps = [1, 2, 2.5, 5, 10, 20].map(factor => factor * magnitude);
  // Smallest round step that covers the maximum in at most `maxSteps` intervals: little empty headroom.
  const step = steps.find(candidate => Math.ceil(max / candidate - 1e-9) <= maxSteps) || steps.at(-1);
  const top = Math.ceil(max / step - 1e-9) * step;
  const ticks = [];
  for (let index = 0; index * step <= top + step / 2; index++) ticks.push(Number((index * step).toPrecision(12)));
  return { max: top, ticks };
}

// Keeps the largest entries and folds the remainder into one row so the chart still adds up to the total.
export function rankWithRest(items = [], { limit = 8, total, restLabel = 'Demais' } = {}) {
  const sorted = items.filter(item => Number(item.value) > 0).sort((a, b) => b.value - a.value);
  const top = sorted.slice(0, limit);
  const grand = total ?? sorted.reduce((sum, item) => sum + item.value, 0);
  const rest = grand - top.reduce((sum, item) => sum + item.value, 0);
  return { items: rest > 0.005 ? [...top, { key: '__rest', label: restLabel, value: rest, muted: true }] : top, total: grand };
}

// Series for the report page, built from the notes that the filters returned.
export function purchaseSeries(purchases = [], filters = {}, today = localToday()) {
  const dates = purchases.map(purchase => String(purchase.dataCompra || '').slice(0, 10)).filter(date => validKey(date, 'dia')).sort();
  if (!dates.length) return { granularity: 'dia', points: [] };
  const start = validKey(filters.inicio, 'dia') ? filters.inicio : dates[0];
  const end = validKey(filters.fim, 'dia') ? filters.fim : today > dates.at(-1) ? today : dates.at(-1);
  const days = (Date.parse(`${end}T00:00:00Z`) - Date.parse(`${start}T00:00:00Z`)) / 86400000;
  // Same rule as the overview API: about three months fit per day, longer periods are shown per month.
  const granularity = days > 92 ? 'mes' : 'dia';
  const keyOf = date => granularity === 'mes' ? date.slice(0, 7) : date;
  const groups = new Map();
  purchases.forEach(purchase => {
    const date = String(purchase.dataCompra || '').slice(0, 10);
    if (!validKey(date, 'dia')) return;
    const group = groups.get(keyOf(date)) || { _id: keyOf(date), total: 0, count: 0 };
    group.total += Number(purchase.custoTotalCompra) || 0;
    group.count++;
    groups.set(group._id, group);
  });
  return { granularity, points: fillSeries([...groups.values()], granularity, { start: keyOf(start), end: keyOf(end) }) };
}

// Range shown on the overview chart, matching the period the user applied.
export function overviewRange(period, today = localToday()) {
  if (period.mode === 'mes') {
    const [year, month] = period.month.split('-').map(Number);
    const last = `${period.month}-${pad(new Date(Date.UTC(year, month, 0)).getUTCDate())}`;
    return { start: `${period.month}-01`, end: today.startsWith(period.month) ? today : last };
  }
  if (period.mode === 'intervalo') return { start: period.inicio, end: period.fim };
  // Whole history: from the first purchase up to the current month, so recent quiet months still show.
  return { end: today };
}

export function seriesStats(points = []) {
  if (!points.length) return null;
  const total = points.reduce((sum, point) => sum + point.total, 0);
  const peak = points.reduce((best, point) => point.total > best.total ? point : best, points[0]);
  return { total, peak, average: total / points.length, active: points.filter(point => point.count > 0 || point.total > 0).length };
}
