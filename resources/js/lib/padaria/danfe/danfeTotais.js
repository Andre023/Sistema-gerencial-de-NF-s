// Veio do Hiper Compras (api/src/utils/danfeTotais.js), igual ao original, em ESM.
// Valor total da NF-e (vNF) lido do bloco "Cálculo do imposto" do DANFE.
//
// No texto extraído do PDF os rótulos e os valores desse bloco quase nunca
// ficam alinhados (os valores saem em outra linha e em outra ordem), então o
// valor só é aceito quando fecha a conta da nota:
//   total da nota = produtos + ICMS ST + IPI + frete + seguro + outras despesas − desconto
// Quando a conta não fecha com um único valor, devolve null e quem importa digita.

const VALOR_MONETARIO = /(?<![\d.,])(\d{1,3}(?:\.\d{3})+|\d+),(\d{2})(?![\d,])/g;
const INICIO_PRODUTOS = /DADOS\s+DOS?\s+PRODUTOS?|C[ÓO]DIGO\s+(?:DO\s+PRODUTO\s+)?DESCRI[ÇC][ÃA]O/i;
const FIM_DOS_TOTAIS = /C[ÁA]LCULO\s+DO\s+ISSQN|DADOS\s+ADICIONAIS/i;
const ROTULO_TOTAL_NOTA = /V(?:ALOR|\.|L\.?)\s*TOTAL\s*DA\s*NOTA\s*:?\s*(?:R\$\s*)?((?:\d{1,3}(?:\.\d{3})+|\d+),\d{2})(?![\d,])/i;
const ROTULO_TOTAL_PRODUTOS = /V(?:ALOR|\.|L\.?)\s*TOTAL\s*DOS\s*PRODUTOS\s*:?\s*(?:R\$\s*)?((?:\d{1,3}(?:\.\d{3})+|\d+),\d{2})(?![\d,])/i;
const MAX_PARCELAS = 12;

const centavos = texto => Number(String(texto).replace(/\./g, '').replace(',', ''));

function regiaoDosTotais(texto) {
  const inicioProdutos = texto.search(INICIO_PRODUTOS);
  if (inicioProdutos > 0) return texto.slice(0, inicioProdutos);
  const fim = texto.search(FIM_DOS_TOTAIS);
  return fim > 0 ? texto.slice(0, fim) : texto;
}

// Algum subconjunto de `parcelas` somado (com no máximo um valor subtraído,
// o desconto) dá exatamente `diferenca` centavos?
function fechaConta(diferenca, parcelas) {
  const n = parcelas.length;
  for (let mascara = 0; mascara < (1 << n); mascara++) {
    let soma = 0;
    for (let i = 0; i < n; i++) if (mascara & (1 << i)) soma += parcelas[i];
    if (soma === diferenca) return true;
    for (let i = 0; i < n; i++) {
      if (!(mascara & (1 << i)) && soma - parcelas[i] === diferenca) return true;
    }
  }
  return false;
}

export function extrairValorTotalNota(texto, itens = []) {
  if (!texto) return null;
  const regiao = regiaoDosTotais(String(texto));
  const valores = [...regiao.matchAll(VALOR_MONETARIO)].map(m => centavos(`${m[1]},${m[2]}`));
  const somaItens = Math.round(itens.reduce((total, item) =>
    total + (Number(item.quantidade) || 0) * (Number(item.custoUnitario) || 0), 0) * 100);

  // Total dos produtos: o valor impresso no bloco que bate com a soma dos itens
  // (diferença de arredondamento de até 5 centavos), ou o rótulo explícito.
  let produtos = valores.find(valor => somaItens > 0 && Math.abs(valor - somaItens) <= 5);
  if (produtos === undefined) {
    const rotulo = regiao.match(ROTULO_TOTAL_PRODUTOS);
    produtos = rotulo ? centavos(rotulo[1]) : somaItens;
  }
  if (!(produtos > 0)) return null;

  const distintos = [...new Set(valores)].filter(valor => valor > 0);
  const confere = total => {
    if (total === produtos) return valores.filter(valor => valor === produtos).length >= 2;
    const parcelas = distintos.filter(valor => valor !== total && valor !== produtos && valor < Math.max(total, produtos));
    return parcelas.length <= MAX_PARCELAS && fechaConta(total - produtos, parcelas);
  };
  const unico = candidatos => (candidatos.length === 1 ? candidatos[0] / 100 : null);

  const rotulo = regiao.match(ROTULO_TOTAL_NOTA);
  if (rotulo && confere(centavos(rotulo[1]))) return centavos(rotulo[1]) / 100;

  const acimaDosProdutos = distintos.filter(valor => valor > produtos && confere(valor));
  if (acimaDosProdutos.length) return unico(acimaDosProdutos);
  // Nota sem impostos somados: o total da nota repete o total dos produtos.
  if (confere(produtos)) return produtos / 100;
  // Nota com desconto maior que os acréscimos.
  return unico(distintos.filter(valor => valor < produtos && valor >= produtos / 2 && confere(valor)));
}
