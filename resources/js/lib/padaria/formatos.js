// Veio do Hiper Compras (client/src/utils/formatos.js). Sem mudança de lógica.
// Formatação pt-BR com formatadores guardados. `valor.toLocaleString('pt-BR', opções)` monta um formatador novo a cada
// chamada, o que pesa em tabelas e gráficos com centenas de valores; o texto produzido aqui é o mesmo.
const numeros = new Map();
const datas = new Map();
const guardado = (mapa, Classe, opcoes) => {
  const chave = JSON.stringify(opcoes);
  let formatador = mapa.get(chave);
  if (!formatador) { formatador = new Classe('pt-BR', opcoes); mapa.set(chave, formatador); }
  return formatador;
};

// Igual a `Number(valor).toLocaleString('pt-BR', opcoes)`.
export const numeroBR = (valor, opcoes = {}) => guardado(numeros, Intl.NumberFormat, opcoes).format(valor);
export const moedaBR = valor => numeroBR(Number(valor || 0), { style: 'currency', currency: 'BRL' });

// `toLocaleDateString` mostra só a data; `toLocaleString` sem opções mostra data e hora; com opções, usa só elas.
const DATA_E_HORA = { year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric' };
export const dataBR = (valor, opcoes = {}) => guardado(datas, Intl.DateTimeFormat, opcoes).format(valor instanceof Date ? valor : new Date(valor));
export const dataHoraBR = (valor, opcoes) => dataBR(valor, opcoes && Object.keys(opcoes).length ? opcoes : DATA_E_HORA);
