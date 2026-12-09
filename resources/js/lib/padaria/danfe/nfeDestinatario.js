// Veio do Hiper Compras (api/src/utils/nfeDestinatario.js), sem mudança de lógica:
// só o formato do módulo (require/module.exports -> import/export), porque
// aqui a leitura da DANFE roda no navegador, e não no servidor.
// O CNPJ formatado pode vir colado no rótulo ("CNPJ / CPF18.107.045/0002-06").
const CNPJ = /(?<!\d)\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}(?!\d)|\b\d{14}\b/g;
// DANFEs da reforma tributária (2026) trocaram o bloco "Cálculo do imposto"
// por "Total dos produtos e total da nota", "Total do ICMS / IPI" etc.
const FIM_DESTINATARIO_REFORMA = /TOTAL\s+DOS\s+PRODUTOS|TOTAL\s+DO\s+ICMS|TRANSPORTADOR\s*\/\s*VOLUMES/iu;

function extrairCnpjDestinatario(texto) {
  const upper = String(texto || '').toUpperCase();
  const inicio = upper.search(/DESTINAT[ÁA]RIO\s*\/\s*REMETENTE|DADOS\s+DO\s+DESTINAT[ÁA]RIO/);
  if (inicio < 0) return '';
  const trecho = texto.slice(inicio);
  const fimCurto = trecho.search(/C[ÁA]LCULO\s+DO\s+IMPOSTO/iu);
  const curtos = fimCurto > 0 ? [...trecho.slice(0, fimCurto).matchAll(CNPJ)].map(match => match[0]) : [];
  if (curtos.length === 1) return curtos[0];
  if (curtos.length > 1) return '';
  if (fimCurto < 0) {
    const fimReforma = trecho.search(FIM_DESTINATARIO_REFORMA);
    const daReforma = fimReforma > 0 ? [...trecho.slice(0, fimReforma).matchAll(CNPJ)].map(match => match[0]) : [];
    if (daReforma.length === 1) return daReforma[0];
  }

  // Alguns PDFs extraem as colunas fora da ordem visual: o CNPJ do destinatário
  // aparece após o cabeçalho de transporte, mas antes da tabela de produtos.
  const fimProdutos = trecho.search(/DADOS\s+DO[S]?\s+PRODUTO[S]?\s*\/\s*SERVI[ÇC]OS|C[ÓO]DIGO\s+DESCRI[ÇC][ÃA]O\s+DOS\s+PRODUTOS/iu);
  if (fimProdutos < 0) return '';
  const encontrados = [...trecho.slice(0, fimProdutos).matchAll(CNPJ)].map(match => match[0]);
  return encontrados.length === 1 ? encontrados[0] : '';
}

export { extrairCnpjDestinatario };
