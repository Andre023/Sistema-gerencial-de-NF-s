// Veio do Hiper Compras (api/src/utils/danfeConferencia.js), sem mudança de lógica:
// só o formato do módulo (require/module.exports -> import/export), porque
// aqui a leitura da DANFE roda no navegador, e não no servidor.
// Confere a leitura dos produtos com a própria nota.
//
// A SEFAZ só autoriza a NF-e quando o "valor total dos produtos" é igual à soma
// dos itens. Então, se a soma do que foi lido bate com esse total impresso no
// DANFE, a leitura achou todos os produtos com os valores certos. Isso deixa
// tentar leitores diferentes (cada fornecedor monta o DANFE de um jeito) e
// ficar com o que confere, em vez de depender de um layout.
import { linhasForaDaTabela } from './danfeItens.js';

const VALOR = '((?:\\d{1,3}(?:\\.\\d{3})+|\\d+),\\d{2})';
const VALOR_MONETARIO = /(?<![\d.,])((?:\d{1,3}(?:\.\d{3})+|\d+),\d{2})(?![\d,])/g;
const ROTULO_TOTAL_PRODUTOS = 'V(?:ALOR|L)?\\.?\\s*TOTAL\\s*(?:DOS\\s*)?PRODUTOS\\s*:?\\s*(?:R\\$\\s*)?';
// "V. TOTAL PRODUTOS 814,32" na mesma linha, ou o rótulo numa linha e o valor
// sozinho na seguinte. Rótulos seguidos de uma linha com vários valores ficam
// de fora: nesses DANFEs o valor nem sempre corresponde ao rótulo.
const ROTULO_COM_VALOR = new RegExp(`${ROTULO_TOTAL_PRODUTOS}${VALOR}\\s*$`, 'i');
const ROTULO_SOZINHO = new RegExp(`^${ROTULO_TOTAL_PRODUTOS}$`, 'i');
const VALOR_SOZINHO = new RegExp(`^(?:R\\$\\s*)?${VALOR}$`);

const centavos = texto => Number(String(texto).replace(/\./g, '').replace(',', ''));

function totalDosProdutosRotulado(linhas) {
  for (let i = 0; i < linhas.length; i++) {
    const naLinha = linhas[i].match(ROTULO_COM_VALOR);
    if (naLinha) return centavos(naLinha[1]);
    const seguinte = ROTULO_SOZINHO.test(linhas[i].trim()) && (linhas[i + 1] || '').trim().match(VALOR_SOZINHO);
    if (seguinte) return centavos(seguinte[1]);
  }
  return null;
}

// Soma dos itens, em centavos, e quanto ela pode variar por arredondamento:
// com o total impresso de cada item a soma é exata; com quantidade x unitário,
// até um centavo por item.
function somaDosItens(leitura) {
  if (Array.isArray(leitura.totais) && leitura.totais.length === leitura.itens.length) {
    return { soma: Math.round(leitura.totais.reduce((total, valor) => total + valor, 0) * 100), tolerancia: 0 };
  }
  const soma = leitura.itens.reduce((total, item) =>
    total + Math.round(Number(item.quantidade) * Number(item.custoUnitario) * 100), 0);
  return { soma, tolerancia: leitura.itens.length };
}

function somaDosItensConfere(linhas, leitura) {
  if (!leitura.itens.length) return false;
  // Item sem valor não se confere (bateria com qualquer "0,00" da nota).
  if (leitura.itens.some(item => !(Number(item.quantidade) * Number(item.custoUnitario) > 0))) return false;
  const { soma, tolerancia } = somaDosItens(leitura);
  if (!(soma > 0)) return false;
  const fora = linhasForaDaTabela(linhas);
  const rotulado = totalDosProdutosRotulado(fora);
  if (rotulado !== null) return Math.abs(soma - rotulado) <= tolerancia;
  // Sem o rótulo junto do valor, vale qualquer valor impresso fora da tabela
  // de produtos (no bloco de totais, o total dos produtos sempre aparece).
  return fora.some(linha => [...linha.matchAll(VALOR_MONETARIO)]
    .some(valor => Math.abs(centavos(valor[1]) - soma) <= tolerancia));
}

const leituraCompleta = leitura => leitura.itens.length > 0
  && leitura.produtosIdentificados <= leitura.itens.length;

// Fica com a leitura atual quando ela confere com a nota. Senão, a primeira
// alternativa completa que confere. Se nenhuma conferir, a leitura atual segue
// como antes, marcada como não conferida. As alternativas só valem conferidas:
// quando a atual também falhou, uma alternativa que não confere serve apenas
// para explicar a recusa (quantos produtos a nota parece ter, ou que a soma
// não bate com o total impresso).
function escolherLeitura(linhas, atual, alternativas) {
  const resultado = (leitura, extras) => ({
    itens: leitura.itens, produtosIdentificados: leitura.produtosIdentificados, ...extras,
  });
  if (leituraCompleta(atual) && somaDosItensConfere(linhas, atual)) return resultado(atual, { totalConferido: true });

  const recusadas = [];
  for (const ler of alternativas) {
    const leitura = ler(linhas);
    if (!leitura) continue;
    if (leituraCompleta(leitura) && somaDosItensConfere(linhas, leitura)) return resultado(leitura, { totalConferido: true });
    recusadas.push(leitura);
  }

  if (leituraCompleta(atual)) return resultado(atual, { totalConferido: false });
  const somaDiferente = recusadas.find(leituraCompleta);
  if (somaDiferente) {
    return { itens: [], produtosIdentificados: somaDiferente.produtosIdentificados, totalConferido: false, somaDiferente: true };
  }
  const explicacao = atual.produtosIdentificados > 0
    ? atual
    : recusadas.find(leitura => leitura.produtosIdentificados > 0) || atual;
  return resultado(explicacao, { totalConferido: false });
}

export { somaDosItensConfere, escolherLeitura };
