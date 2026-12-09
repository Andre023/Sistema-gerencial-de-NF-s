// Veio do Hiper Compras (api/src/utils/danfeItens.js), sem mudança de lógica:
// só o formato do módulo (require/module.exports -> import/export), porque
// aqui a leitura da DANFE roda no navegador, e não no servidor.
// Leitura dos produtos de um DANFE a partir do texto extraído do PDF.
//
// Todo produto do DANFE tem uma linha fiscal com NCM, CST, CFOP, unidade,
// quantidade, valor unitário e valor total. Essa linha é a âncora do item: o
// texto entre a âncora anterior e a atual é o código e a descrição do produto.
// Assim a leitura não depende do formato do código (374, 0000000000, 100653/1,
// AB-1020...) nem de quantas linhas a descrição ocupa.

const numeroPtBr = valor => Number(String(valor).replace(/\./g, '').replace(',', '.'));

const MARCADORES_FISCAIS = [
  /\b(?:pICMS|pRedBCST|pMVAST|vBCST|pIcmsSt|vIcmsSt|vICMSDeson|pFCP|vFCP|cBenef)\b/i,
  /\bRESOLU(?:C|Ç)[AÃ]O\s+DO\s+SENADO\s+FEDERAL\b/i,
  /\bFCI(?:\s+N(?:O|[º°])\.?)?\b/i,
  /\bFICHA\s+DE\s+CONTE[UÚ]DO\s+DE\s+IMPORTA(?:C|Ç)[AÃ]O\b/i,
  /\bVALOR\s+(?:DO|DE)\s+ICMS\s+DESONERADO\b/i,
  /\bMOTIVO\s+(?:DA|DE)\s+DESONERA(?:C|Ç)[AÃ]O\b/i,
  // Lote e validade (informação adicional do item) mudam a cada nota; ficando
  // na descrição, o mesmo produto viraria outro produto nos relatórios.
  /\bLOTE\s*:\s*[A-Za-z0-9-]*\d/i,
  /\bVALIDADE\s*:\s*\d{1,2}\/\d{1,2}\/\d{2,4}/i,
  /\b(?:VAL|FAB|FABRICA[CÇ][AÃ]O|VENC|VENCIMENTO)\s*[.:]?\s*\d{1,2}\/\d{1,2}\/\d{2,4}/i,
  /\bPEDIDO\s*(?:N[º°O]?\.?\s*)?[:#-]?\s*\d/i,
  // Base legal que o fornecedor imprime junto da descrição (informações
  // adicionais do produto), às vezes em várias linhas: "ICMS ST destacado
  // conf. Art. 12...", "Reduçao de Base de calculo ICMS conf. Parte 1...".
  /\bICMS\b/i,
  /\bIPI\b/i,
  /\bCOFINS\b/i,
  /\bPIS\s*(?:\/|-|E\b)\s*COFINS\b/i,
  /\bRICMS\b/i,
  /\bREDU(?:C|Ç)[AÃ]O\s+(?:(?:DA|DE|NA)\s+)?(?:BASE|BC)\b/i,
  /\bBASE\s+DE\s+C[AÁ]LCULO\b/i,
  /\bSUBST(?:\.|ITUI(?:C|Ç)[AÃ]O)\s*TRIBUT/i,
  /\bAL[IÍ]QUOTA\b/i,
  /\bIBS\s*\/\s*CBS\b/i,
  /\bcClassTrib\b/i,
  /\bDIFERIMENTO\b/i,
  /\bBENEF[IÍ]CIO\s+FISCAL\b/i,
  /\b(?:(?:PRODUTO|MERCADORIA|ITEM)\s+)?SUJEIT[OA]\s+(?:A|À|AO)\b/i,
  /\bOPERA(?:C|Ç)[AÃ]O\b/i,
  /\bconf(?:\.|orme)\s+(?:(?:o|a|ao|à)\s+)?(?:art|lei|parte|anexo|ricms|decreto|conv|protocolo|lc\b|resolu|portaria|item)/i,
  // "Art." só com a grafia da lei: "ART. 5" pode ser pão artesanal.
  /\b[Aa]rt\.\s*\d/,
  /\bLC\s*(?:N[º°O]?\.?\s*)?\d{2,3}\s*(?:\/\s*\d{2,4}|,?\s*DE\s+\d{4})/i,
  /\bLEI\s+(?:N\s*[º°O.]?\s*)?\d{1,2}\.?\d{3}\b/i,
  /\bLEI\s+COMPLEMENTAR\b/i,
  /\bDECRETO\s+(?:N\s*[º°O.]?\s*)?\d/i,
  /\bANEXO\s+[IVXL]+\b/i,
];

// CST/CFOP numa coluna só ("520/5102") que sobrou no fim da descrição.
const CST_CFOP_NO_FIM = /(?:\s+\d{2,4}\s*\/\s*[1-7]\d{3})+$/;

// Palavra escrita como frase ("Cap.", "Liquido-", "sujeito"), e não como o
// nome cadastrado do produto, que costuma vir todo em maiúsculas. Medidas como
// "500g" (começam com número) e unidades escritas ("Kg", "Un") não contam.
const UNIDADE_ESCRITA = /^(?:kg|g|gr|mg|ml|l|lt|lts|un|und|unid|cx|pct|pc|pç|fd|dz|m|cm|mm)\.?$/i;
const palavraDeFrase = palavra => /^[A-Za-zÀ-ÿ]/.test(palavra) && /[a-zß-öø-ÿ]/.test(palavra)
  && !UNIDADE_ESCRITA.test(palavra);

// O texto legal às vezes começa com palavras antes do primeiro marcador
// ("6X260ML Cap. Liquido- Reduçao BC e ST conf..."). Elas só saem quando o
// nome que sobra tem duas palavras ou mais, todas em maiúsculas; um nome
// escrito em minúsculas fica como está.
function semInicioDeFrase(texto) {
  const palavras = texto.split(' ');
  let corte = palavras.length;
  while (corte > 0 && palavraDeFrase(palavras[corte - 1])) corte--;
  const nome = palavras.slice(0, corte);
  if (corte === palavras.length || nome.length < 2 || nome.some(palavraDeFrase)) return texto;
  return nome.join(' ');
}

const semPontuacaoNoFim = texto => texto.replace(/[\s,;:-]+$/, '').trim();

function limparDescricaoFiscal(valor) {
  const descricao = String(valor || '').replace(/\s+/g, ' ').trim();
  const primeiroMarcador = MARCADORES_FISCAIS.reduce((menorIndice, marcador) => {
    const correspondencia = marcador.exec(descricao);
    return correspondencia && correspondencia.index < menorIndice
      ? correspondencia.index
      : menorIndice;
  }, descricao.length);

  let limpa = semPontuacaoNoFim(descricao.slice(0, primeiroMarcador));
  if (primeiroMarcador < descricao.length) limpa = semPontuacaoNoFim(semInicioDeFrase(limpa));
  return limpa.replace(CST_CFOP_NO_FIM, '').trim();
}

function extrairColunasComerciais(bloco) {
  const textoColunas = String(bloco || '').trim();
  // A quantidade pode ter separador de milhar (1.000,0000) ou decimais (29,2).
  const separados = textoColunas.matchAll(/((?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d+)?|\d+\.\d+)\s+(\d{1,3}(?:\.\d{3})*,\d{2,4})\s+(\d{1,3}(?:\.\d{3})*,\d{2})(?=\s|$)/g);
  for (const separado of separados) {
    const quantidade = numeroPtBr(separado[1]);
    const custoUnitario = numeroPtBr(separado[2]);
    const total = numeroPtBr(separado[3]);
    if (quantidade > 0 && custoUnitario >= 0 && Math.abs((quantidade * custoUnitario) - total) <= 0.05) {
      return { quantidade, custoUnitario };
    }
  }

  const compacto = textoColunas.replace(/\s+/g, '');
  // Alguns geradores concatenam um dígito da unidade (KG1, UN1) antes da
  // quantidade. Testamos pequenos deslocamentos, mas só aceitamos a divisão
  // que fecha quantidade x valor unitário = valor total.
  for (let inicio = 0; inicio <= 3 && inicio < compacto.length; inicio++) {
    const candidato = compacto.slice(inicio);
    for (let tamanhoQtd = 1; tamanhoQtd <= 8 && tamanhoQtd < candidato.length; tamanhoQtd++) {
      const textoQuantidade = candidato.slice(0, tamanhoQtd);
      if (!/^\d+(?:[.,]\d+)?$/.test(textoQuantidade)) continue;
      const quantidade = numeroPtBr(textoQuantidade);
      const valores = candidato.slice(tamanhoQtd).match(/^(\d{1,3}(?:\.\d{3})*,\d{2,4})(\d{1,3}(?:\.\d{3})*,\d{2})/);
      if (!valores || quantidade <= 0) continue;
      const custoUnitario = numeroPtBr(valores[1]);
      const total = numeroPtBr(valores[2]);
      if (Math.abs((quantidade * custoUnitario) - total) <= 0.05) return { quantidade, custoUnitario };
    }
  }
  return null;
}

const GTIN_ROTULADO = /(?:GTIN|EAN|C[ÓO]D(?:IGO)?\s*DE\s*BARRAS)\s*[:#-]?\s*(\d{7,14})/i;

function extrairGtin(textoItem) {
  const entreColchetes = textoItem.match(/\[(\d{7,14})\]/);
  if (entreColchetes) return entreColchetes[1];

  const identificado = textoItem.match(GTIN_ROTULADO);
  return identificado ? identificado[1] : '';
}

// Dígito verificador GS1: evita confundir um número qualquer com um GTIN.
function gtinValido(digitos) {
  if (!/^(?:\d{12}|\d{13}|\d{14})$/.test(digitos)) return false;
  const corpo = digitos.slice(0, -1).split('').reverse();
  const soma = corpo.reduce((total, digito, indice) => total + Number(digito) * (indice % 2 === 0 ? 3 : 1), 0);
  return (10 - (soma % 10)) % 10 === Number(digitos.slice(-1));
}

const INICIO_TABELA = /DADOS\s+DOS?\s+PRODUTOS?|DESCRI[CÇ][AÃ]O\s+DOS?\s+PRODUTOS?/i;
const FIM_TABELA = /C[AÁ]LCULO\s+DO\s+ISSQN|DADOS\s+ADICIONAIS/i;

// Palavras genéricas, que também aparecem em descrições de produtos.
const PALAVRAS_LIGACAO = new Set(['DO', 'DOS', 'DA', 'DAS', 'DE', 'O', 'COM', 'V', 'B', '%', '-']);
const PALAVRAS_CABECALHO = new Set([
  ...PALAVRAS_LIGACAO,
  'CODIGO', 'COD', 'PRODUTO', 'PRODUTOS', 'PROD', 'DESCRICAO', 'DESCR', 'SERVICO', 'SERVICOS', 'SERV',
  'ITEM', 'SEQ', 'REF', 'REFERENCIA', 'NCM', 'SH', 'CST', 'CSOSN', 'CFOP', 'CEST', 'EAN', 'GTIN',
  'UN', 'UND', 'UNID', 'UNIDADE', 'COMERCIAL', 'TRIBUTAVEL', 'TRIB', 'QUANT', 'QTD', 'QTDE', 'QUANTIDADE',
  'VALOR', 'VALORES', 'VLR', 'VL', 'PRECO', 'UNITARIO', 'UNIT', 'TOTAL', 'LIQUIDO', 'LIQ', 'DESC', 'DESCONTO',
  'BC', 'BASE', 'CALC', 'CALCULO', 'ICMS', 'IPI', 'ST', 'FCP', 'MVA', 'IBS', 'CBS', 'CLASS', 'TRIBUTOS',
  'APROX', 'APROXIMADO', 'ALIQUOTA', 'ALIQUOTAS', 'ALIQ',
  // Colunas da reforma tributária (IBS, CBS e Imposto Seletivo).
  'BASES', 'IS', 'UF', 'MUN', 'CCLASSTRIB', 'CLASSTRIB',
]);

const palavrasDaLinha = linha => linha
  .normalize('NFD').replace(/[̀-ͯ]/g, '')
  .toUpperCase()
  .split(/[\s/.:()]+/)
  .filter(Boolean);

// Pedaços do cabeçalho da tabela (VALOR, UNITÁRIO, ICMS % IPI %...) que o
// extrator separa em linhas próprias.
function ehCabecalhoDaTabela(linha) {
  const palavras = palavrasDaLinha(linha);
  return palavras.length > 0 && palavras.every(palavra => PALAVRAS_CABECALHO.has(palavra));
}

// Logo após o título da tabela, uma linha sem números formada em sua maioria
// por nomes de colunas (ex.: "UNIDADE COMERCIAL") ainda é cabeçalho.
function pareceCabecalho(linha) {
  if (/\d/.test(linha)) return false;
  const significativas = palavrasDaLinha(linha).filter(palavra => !PALAVRAS_LIGACAO.has(palavra));
  const deCabecalho = significativas.filter(palavra => PALAVRAS_CABECALHO.has(palavra)).length;
  return significativas.length > 0 && deCabecalho / significativas.length > 0.5;
}

// NCM + (CEST) + CST/CSOSN + CFOP + unidade, com ou sem espaços entre as colunas.
const ANCORA_FISCAL = /(?<!\d)\d{8}(?:\s+\d{7})?\s*(?:\d{2,4}|\d\/\d{2,3})\s*[1-7]\.?\d{3}\s*[A-Za-zÀ-ÿ]{1,6}\.?\s*(.*)$/;
const NCM_ISOLADO = /(?<!\d)\d{8}(?!\d)/g;

function localizarAncora(linha) {
  const completa = ANCORA_FISCAL.exec(linha);
  if (completa) {
    return { prefixo: linha.slice(0, completa.index).trim(), cauda: completa[1] };
  }

  // Layout fora do padrão (CST ou CFOP ausentes/invertidos): só aceitamos o NCM
  // quando as colunas seguintes fecham quantidade x unitário = total.
  const ncms = [...linha.matchAll(NCM_ISOLADO)].reverse();
  for (const ncm of ncms) {
    const cauda = linha.slice(ncm.index + ncm[0].length);
    if (extrairColunasComerciais(cauda)) {
      return { prefixo: linha.slice(0, ncm.index).trim(), cauda };
    }
  }
  return null;
}

function extrairValoresDaCauda(cauda) {
  const ordenados = extrairColunasComerciais(cauda);
  if (ordenados) return ordenados;

  // Colunas fora de ordem (ex.: desconto entre unitário e total).
  const decimais = [];
  const inteiros = [];
  for (const token of cauda.split(/\s+/)) {
    const limpo = token.replace(/[^0-9.,]/g, '');
    if (/^(?:\d{1,3}(?:\.\d{3})*|\d+),\d{2,4}$/.test(limpo)) decimais.push(numeroPtBr(limpo));
    else if (/^\d+$/.test(limpo) && Number(limpo) > 0 && Number(limpo) < 10000) inteiros.push(Number(limpo));
  }
  for (let u = 0; u < decimais.length; u++) {
    for (const quantidade of inteiros) {
      for (let t = 0; t < decimais.length; t++) {
        if (u !== t && decimais[u] > 0 && Math.abs((decimais[u] * quantidade) - decimais[t]) <= 0.05) {
          return { quantidade, custoUnitario: decimais[u] };
        }
      }
    }
  }
  return null;
}

function separarGtin(textoItem) {
  let gtin = extrairGtin(textoItem);
  let texto = textoItem
    .replace(/\[\d{7,14}\]/g, ' ')
    .replace(new RegExp(GTIN_ROTULADO.source, 'gi'), ' ')
    .trim();
  const [primeiraPalavra, ...demais] = texto.split(/\s+/);
  if (!gtin && gtinValido(primeiraPalavra) && demais.length) {
    // Coluna EAN impressa entre o código e a descrição.
    gtin = primeiraPalavra;
    texto = demais.join(' ');
  }
  return { gtin, texto };
}

// Data (10/05/2027), número de lei (48.589/2023) e artigo (Art.16) aparecem no
// começo de linha quando o texto legal quebra; nunca são código de produto.
const NAO_E_CODIGO = /^(?:\d{1,2}\/\d{1,2}\/\d{2,4}|\d{1,3}(?:\.\d{3})+\/(?:19|20)\d{2}|art\.\d.*)$/i;
const pareceCodigo = token => /^[A-Za-z0-9][A-Za-z0-9./_-]{0,29}$/.test(token) && /\d/.test(token)
  && !NAO_E_CODIGO.test(token);
const temMarcadorFiscal = texto => MARCADORES_FISCAIS.some(marcador => marcador.test(texto));
const temDescricao = texto => /[A-Za-zÀ-ÿ]{2,}/.test(texto);
const formatoCodigo = codigo => codigo.replace(/\d/g, '9').replace(/[A-Za-z]/g, 'A');

function classificarLinha(linha) {
  const [primeiro, ...resto] = linha.split(/\s+/);
  if (pareceCodigo(primeiro)) {
    if (resto.length === 0) return 'codigo';
    return temDescricao(limparDescricaoFiscal(resto.join(' '))) ? 'codigo-descricao' : 'codigo-sem-descricao';
  }
  if (/^[=%]/.test(linha) || !temDescricao(limparDescricaoFiscal(linha))) return 'ruido';
  return 'descricao';
}

// Decide onde começa o produto dentro do texto que antecede a âncora. Linhas
// de tributos que sobraram do item anterior são ignoradas.
function montarItem(pendentes, prefixo) {
  const candidatas = prefixo ? [...pendentes, prefixo] : [...pendentes];
  const indicePrefixo = prefixo ? candidatas.length - 1 : -1;
  const tipos = candidatas.map(classificarLinha);
  if (indicePrefixo !== -1 && tipos[indicePrefixo] === 'codigo-descricao') {
    // O produto começa na própria linha dos valores; as linhas antes dela são
    // o resto do produto anterior. Depois que o texto legal dele começa, nada
    // ali inicia produto, nem um "200003" ou "22" que a quebra deixou sozinho.
    const inicioLegal = candidatas.findIndex((linha, k) => k < indicePrefixo && temMarcadorFiscal(linha));
    if (inicioLegal !== -1) {
      for (let k = inicioLegal + 1; k < indicePrefixo; k++) tipos[k] = 'ruido';
    }
  }

  let indiceCodigo = -1;
  let indiceDescricao = -1;
  for (let k = 0; k < candidatas.length; k++) {
    if (tipos[k] === 'codigo') {
      indiceCodigo = k;
      continue;
    }
    if (tipos[k] === 'ruido' || tipos[k] === 'codigo-sem-descricao') continue;
    if (tipos[k] === 'codigo-descricao' && indiceCodigo === -1) {
      indiceCodigo = k;
      indiceDescricao = k;
    } else {
      indiceDescricao = k;
    }
    break;
  }

  const separarCodigo = linha => {
    const [token, ...resto] = linha.split(/\s+/);
    return { token, resto: resto.join(' ') };
  };

  let codigo = '';
  let partesDescricao;
  if (indiceCodigo !== -1) {
    const linhaCodigo = separarCodigo(candidatas[indiceCodigo]);
    codigo = linhaCodigo.token;
    const seguintes = indiceDescricao === -1
      ? []
      : candidatas.slice(indiceDescricao === indiceCodigo ? indiceDescricao + 1 : indiceDescricao);
    partesDescricao = [linhaCodigo.resto, ...seguintes];
  } else if (indicePrefixo !== -1 && tipos[indicePrefixo] === 'codigo-descricao') {
    // Código e descrição na mesma linha da âncora; as linhas anteriores são a
    // continuação do produto anterior.
    const linhaCodigo = separarCodigo(prefixo);
    codigo = linhaCodigo.token;
    partesDescricao = [linhaCodigo.resto];
  } else if (indicePrefixo !== -1 && ['codigo', 'codigo-sem-descricao'].includes(tipos[indicePrefixo])) {
    // Descrição impressa antes do código (layout centralizado na vertical).
    const linhaCodigo = separarCodigo(prefixo);
    codigo = linhaCodigo.token;
    partesDescricao = [
      ...candidatas.slice(0, indicePrefixo).filter((_, k) => tipos[k] === 'descricao'),
      linhaCodigo.resto,
    ];
  } else {
    partesDescricao = candidatas.filter((_, k) => tipos[k] !== 'ruido');
  }
  const { gtin, texto: textoDescricao } = separarGtin(partesDescricao.filter(Boolean).join(' '));

  // Um código isolado com o mesmo formato do código do item indica outro
  // produto cuja linha fiscal não foi lida; contamos para bloquear o resultado.
  const inicioBusca = Math.max(indiceCodigo, indiceDescricao) + 1;
  // Dentro do texto legal, um número sozinho na linha ("125" de "Art. 125")
  // só conta como outro produto se vier com descrição logo abaixo.
  const inicioLegal = candidatas.findIndex((linha, k) => k >= inicioBusca - 1 && temMarcadorFiscal(linha));
  const produtosSemLinhaFiscal = indiceCodigo === -1 || codigo.length < 3 ? 0 : candidatas
    .slice(inicioBusca)
    .filter((linha, k) => {
      const indice = inicioBusca + k;
      if (tipos[indice] !== 'codigo' || formatoCodigo(linha) !== formatoCodigo(codigo)) return false;
      return inicioLegal === -1 || indice < inicioLegal || tipos[indice + 1] === 'descricao';
    })
    .length;

  return {
    descricao: limparDescricaoFiscal(textoDescricao),
    gtin,
    referenciaFornecedor: codigo,
    produtosSemLinhaFiscal,
  };
}

const QUEBRA_DE_TABELA = Symbol('quebra');

const itemValido = (item, valores) => valores
  && temDescricao(item.descricao)
  && Number.isFinite(valores.quantidade)
  && valores.quantidade > 0
  && Number.isFinite(valores.custoUnitario)
  && valores.custoUnitario >= 0;

// Linhas da tabela de produtos de todas as páginas, sem o cabeçalho, com uma
// quebra entre as páginas.
function linhasDaTabela(linhas) {
  const sequencia = [];
  let lendo = false;
  let logoAposCabecalho = false;
  for (const linha of linhas) {
    if (INICIO_TABELA.test(linha)) {
      lendo = true;
      logoAposCabecalho = true;
      sequencia.push(QUEBRA_DE_TABELA);
      continue;
    }
    if (!lendo) continue;
    if (FIM_TABELA.test(linha)) {
      lendo = false;
      sequencia.push(QUEBRA_DE_TABELA);
      continue;
    }
    if (ehCabecalhoDaTabela(linha)) continue;
    if (logoAposCabecalho && pareceCabecalho(linha)) continue;
    logoAposCabecalho = false;
    sequencia.push(linha);
  }
  return sequencia;
}

// Linhas fora da tabela de produtos (cabeçalho, totais, transporte, dados adicionais).
function linhasForaDaTabela(linhas) {
  let lendo = false;
  return linhas.filter(linha => {
    if (INICIO_TABELA.test(linha)) lendo = true;
    else if (FIM_TABELA.test(linha)) lendo = false;
    else return !lendo;
    return false;
  });
}

function extrairItensPorAncoraFiscal(linhas) {
  return lerAncorasNaLinha(linhasDaTabela(linhas));
}

// Formato tradicional: NCM, CST, CFOP, unidade e valores na mesma linha.
function lerAncorasNaLinha(sequencia) {
  const itens = [];
  let produtosIdentificados = 0;
  let pendentes = [];
  for (let i = 0; i < sequencia.length; i++) {
    const entrada = sequencia[i];
    if (entrada === QUEBRA_DE_TABELA) {
      pendentes = [];
      continue;
    }
    const ancora = localizarAncora(entrada);
    if (!ancora) {
      pendentes.push(entrada);
      continue;
    }

    produtosIdentificados++;
    let valores = extrairValoresDaCauda(ancora.cauda);
    const proxima = sequencia[i + 1];
    // Valores que quebraram para a linha seguinte (somente números).
    if (!valores && typeof proxima === 'string' && /^[\d\s.,]+$/.test(proxima) && /\d,\d/.test(proxima)) {
      valores = extrairValoresDaCauda(`${ancora.cauda} ${proxima}`);
      if (valores) i++;
    }

    const item = montarItem(pendentes, ancora.prefixo);
    pendentes = [];
    produtosIdentificados += item.produtosSemLinhaFiscal;
    if (itemValido(item, valores)) {
      itens.push({
        descricao: item.descricao,
        gtin: item.gtin,
        referenciaFornecedor: item.referenciaFornecedor,
        quantidade: valores.quantidade,
        custoUnitario: valores.custoUnitario,
      });
    }
  }

  return { itens, produtosIdentificados };
}

// ---------------------------------------------------------------------------
// Leitura pela sequência de valores, para qualquer layout de DANFE.
//
// Cada gerador de DANFE escolhe a ordem das colunas e onde cada uma quebra de
// linha. O layout da reforma tributária (IBS/CBS), por exemplo, empilha o
// código sobre o NCM, CST sobre CFOP e quantidade sobre unidade, e o pdf.js
// devolve uma coluna depois da outra:
//   2409                      código
//   22042100 000001           NCM + cClassTrib
//   BEB VH POR. BONS VENTOS   descrição, uma ou mais linhas
//   BRANCO 1X375ML CX
//   060                       CST
//   5405                      CFOP
//   1,0000                    quantidade
//   CX/20                     unidade
//   503,80 503,80 457,20 ...  unitário, total, bases, alíquotas e tributos
// Esta leitura não depende das linhas: percorre a tabela como uma sequência de
// valores e acha cada produto pela trinca quantidade, valor unitário e valor
// total (com até duas unidades no meio), aceita só quando quantidade x
// unitário = total. O texto antes da trinca dá o código e a descrição. Quem
// chama só usa esta leitura quando a soma dos itens bate com o total dos
// produtos impresso na própria nota (danfeConferencia.js).

const NUMERO_DECIMAL = /^(?:\d{1,3}(?:\.\d{3})+|\d+),\d+$/;
const NUMERO_INTEIRO = /^(?:\d{1,3}(?:\.\d{3})+|\d+)$/;
const VALOR_EM_REAIS = /^(?:\d{1,3}(?:\.\d{3})+|\d+),\d{2}$/;
const UNIDADE = /^[A-Za-zÀ-ÿ][A-Za-zÀ-ÿ0-9./-]{0,9}$/;
const NCM = /^\d{8}$/;
const COMPLEMENTO_DO_NCM = /^\d{6,7}$/; // cClassTrib (6 dígitos) ou CEST (7)
const CST = /^(?:\d{2,4}|\d\/\d{2,3})$/;
const CFOP = /^[1-7]\.?\d{3}$/;
const CST_E_CFOP = /^\d{2,4}\/[1-7]\d{3}$/; // "520/5102": as duas colunas numa só
// NCM sozinho na linha ou seguido do cClassTrib/CEST.
const LINHA_NCM = /^\d{8}(?:\s*\/\s*\d{6,7}|\s+\d{6,7})?$/;

function tokensDaTabela(sequencia) {
  const tokens = [];
  sequencia.forEach((linha, indiceLinha) => {
    if (linha === QUEBRA_DE_TABELA) {
      tokens.push({ quebra: true, texto: '', linha: indiceLinha });
      return;
    }
    for (const texto of linha.split(/\s+/)) {
      if (texto) tokens.push({ texto, linha: indiceLinha });
    }
  });
  return tokens;
}

const textoDe = token => (token && !token.quebra ? token.texto : '');

// Quantidade, unidades opcionais, valor unitário e valor total a partir de `inicio`.
function trincaComercial(tokens, inicio) {
  const textoQuantidade = textoDe(tokens[inicio]);
  if (!NUMERO_DECIMAL.test(textoQuantidade) && !NUMERO_INTEIRO.test(textoQuantidade)) return null;
  const quantidade = numeroPtBr(textoQuantidade);
  if (!(quantidade > 0)) return null;

  let posicao = inicio + 1;
  for (let unidades = 0; unidades < 2 && UNIDADE.test(textoDe(tokens[posicao])); unidades++) posicao++;
  const textoUnitario = textoDe(tokens[posicao]);
  const textoTotal = textoDe(tokens[posicao + 1]);
  if (!NUMERO_DECIMAL.test(textoUnitario) || !VALOR_EM_REAIS.test(textoTotal)) return null;

  const custoUnitario = numeroPtBr(textoUnitario);
  const total = numeroPtBr(textoTotal);
  if (!(custoUnitario > 0) || !(total > 0)) return null;
  if (Math.abs((quantidade * custoUnitario) - total) > 0.05) return null;
  return { fim: posicao + 1, quantidade, custoUnitario, total };
}

// Números grudados, como alguns PDFs devolvem as colunas:
// "206854190606102UND1.573199,18313.310,140,00" é NCM+CST+CFOP, unidade,
// quantidade 1.573, unitário 199,18, total 313.310,14 e um tributo 0,00.
// Testa todas as divisões possíveis e só aceita quando exatamente uma fecha
// quantidade x unitário = total (dentro do arredondamento das casas impressas).
const INTEIRO_PT_BR = /^(?:\d{1,3}(?:\.\d{3})+|\d+)$/;

function leiturasDeNumero(texto, inicio, casasMin, casasMax) {
  const leituras = [];
  for (let fimInteiro = inicio + 1; fimInteiro <= texto.length && fimInteiro - inicio <= 15; fimInteiro++) {
    const inteiro = texto.slice(inicio, fimInteiro);
    if (!INTEIRO_PT_BR.test(inteiro)) {
      if (!/^[\d.]+$/.test(inteiro)) break;
      continue;
    }
    if (casasMin === 0) leituras.push({ texto: inteiro, fim: fimInteiro, casas: 0 });
    if (texto[fimInteiro] !== ',') continue;
    for (let casas = Math.max(1, casasMin); casas <= casasMax; casas++) {
      const decimais = texto.slice(fimInteiro + 1, fimInteiro + 1 + casas);
      if (decimais.length < casas || !/^\d+$/.test(decimais)) break;
      leituras.push({ texto: `${inteiro},${decimais}`, fim: fimInteiro + 1 + casas, casas });
    }
  }
  return leituras;
}

function trincasNoTexto(texto, inicio) {
  const achadas = [];
  const pular = posicao => (texto[posicao] === ' ' ? posicao + 1 : posicao);
  for (const q of leiturasDeNumero(texto, inicio, 0, 4)) {
    for (const u of leiturasDeNumero(texto, pular(q.fim), 2, 10)) {
      for (const t of leiturasDeNumero(texto, pular(u.fim), 2, 2)) {
        const depois = texto[t.fim];
        if (depois !== undefined && depois !== ' ' && !/\d/.test(depois)) continue;
        const quantidade = numeroPtBr(q.texto);
        const custoUnitario = numeroPtBr(u.texto);
        const total = numeroPtBr(t.texto);
        if (!(quantidade > 0 && custoUnitario > 0 && total > 0)) continue;
        const tolerancia = 0.01 + (quantidade * (10 ** -u.casas));
        if (Math.abs((quantidade * custoUnitario) - total) <= tolerancia) {
          achadas.push({ quantidade, custoUnitario, total, fimNoTexto: t.fim });
        }
      }
    }
  }
  return achadas;
}

const PREFIXO_GRUDADO = /^(\d{8,23})?([A-Za-zÀ-ÿ]+[./-]?)/;

function trincaGrudada(tokens, inicio) {
  const partes = [];
  for (let k = inicio; k < inicio + 3 && tokens[k] && !tokens[k].quebra; k++) partes.push(tokens[k].texto);
  const texto = partes.join(' ');
  if (!/\d/.test(partes[0] || '') || (texto.match(/,/g) || []).length < 2) return null;

  // Antes da quantidade pode haver NCM, CST e CFOP grudados e a unidade, com
  // até três dígitos dela (CX/20, PCT10) encostados na quantidade.
  const prefixo = PREFIXO_GRUDADO.exec(partes[0]);
  const inicios = prefixo ? [0, 1, 2, 3].map(pulo => prefixo[0].length + pulo) : [0];
  const todas = inicios
    .filter(posicao => posicao === 0 || /^\d*$/.test(partes[0].slice(prefixo[0].length, posicao)))
    .flatMap(posicao => trincasNoTexto(texto, posicao));
  // Com mais de uma divisão possível, valem primeiro as que terminam num espaço
  // ou no fim (as outras cortam um número ao meio); entre elas, tem de haver uma só.
  const naFronteira = todas.filter(t => t.fimNoTexto === texto.length || texto[t.fimNoTexto] === ' ');
  const achadas = naFronteira.length ? naFronteira : todas;
  if (!achadas.length) return null;
  const [primeira] = achadas;
  if (achadas.some(t => t.quantidade !== primeira.quantidade || t.custoUnitario !== primeira.custoUnitario)) return null;

  // Token onde o total termina (as partes foram juntadas com um espaço).
  let fim = inicio;
  let comprimento = partes[0].length;
  while (comprimento < primeira.fimNoTexto) {
    fim++;
    comprimento += 1 + partes[fim - inicio].length;
  }
  return {
    fim,
    quantidade: primeira.quantidade,
    custoUnitario: primeira.custoUnitario,
    total: primeira.total,
    ncmGrudado: Boolean(prefixo && prefixo[1]),
  };
}

const palavraNormalizada = texto => texto
  .normalize('NFD').replace(/[̀-ͯ]/g, '')
  .toUpperCase()
  .replace(/[^A-Z]/g, '');

// Há descrição de produto entre duas trincas? Sem ela, a segunda trinca são
// números do mesmo produto (unidade tributável, tributos) e não outro item.
// Uma unidade solta (UN, PCT, CX/20) não conta: pede uma palavra de quatro
// letras ou mais, ou duas palavras.
function temTextoDeProduto(tokens) {
  let palavrasCurtas = 0;
  return tokens.some(token => {
    const letras = palavraNormalizada(token.texto).length;
    if (letras >= 4) return true;
    if (letras >= 2) palavrasCurtas++;
    return palavrasCurtas >= 2;
  });
}

function agruparEmLinhas(tokens) {
  const linhas = [];
  for (const token of tokens) {
    const ultima = linhas[linhas.length - 1];
    if (ultima && ultima.linha === token.linha) ultima.texto += ` ${token.texto}`;
    else linhas.push({ linha: token.linha, texto: token.texto });
  }
  return linhas;
}

// Colunas fiscais logo antes da quantidade (unidade, CFOP, CST, cClassTrib ou
// CEST e NCM), em qualquer ordem. Devolve onde elas começam e se o NCM está
// entre elas, como no formato de linha única.
function colunasFiscaisAntes(segmento) {
  let inicio = segmento.length;
  const vistas = new Set();
  while (inicio > 0) {
    const texto = segmento[inicio - 1].texto;
    const tipos = [];
    if (inicio === segmento.length && UNIDADE.test(texto)) tipos.push('unidade');
    if (CFOP.test(texto)) tipos.push('cfop');
    if (CST.test(texto)) tipos.push('cst');
    if (CST_E_CFOP.test(texto) && !vistas.has('cst') && !vistas.has('cfop')) tipos.push('cst-cfop');
    if (COMPLEMENTO_DO_NCM.test(texto)) tipos.push('complemento');
    if (NCM.test(texto)) tipos.push('ncm');
    const tipo = tipos.find(candidato => !vistas.has(candidato));
    if (!tipo) break;
    vistas.add(tipo);
    if (tipo === 'cst-cfop') vistas.add('cst').add('cfop');
    inicio--;
    if (tipo === 'ncm') break; // O NCM é a primeira coluna fiscal; antes dele vem o produto.
  }
  return { inicio, comNcm: vistas.has('ncm') };
}

// `linhaDoNcmGrudado`: linha da trinca quando NCM, CST, CFOP e unidade vieram
// grudados nela; aí as colunas fiscais já estão todas dentro da trinca.
function montarItemDoSegmento(segmento, linhaDoNcmGrudado = null) {
  const fiscais = linhaDoNcmGrudado === null
    ? colunasFiscaisAntes(segmento)
    : { inicio: segmento.length, comNcm: false };
  const linhas = agruparEmLinhas(segmento.slice(0, fiscais.inicio));
  const linhaDoNcm = fiscais.comNcm ? segmento[fiscais.inicio].linha : linhaDoNcmGrudado;
  if (linhaDoNcm !== null) {
    // Código e descrição antes do NCM, como no formato tradicional.
    const ultima = linhas[linhas.length - 1];
    const naLinhaDoNcm = ultima && ultima.linha === linhaDoNcm;
    const pendentes = (naLinhaDoNcm ? linhas.slice(0, -1) : linhas).map(linha => linha.texto);
    return montarItem(pendentes, naLinhaDoNcm ? ultima.texto : '');
  }
  return montarItemEmpilhado(linhas.map(linha => linha.texto));
}

// Produtos que ficaram sem trinca no fim de uma tabela: uma linha de NCM
// seguida de descrição, ou um NCM junto de texto de produto.
function produtosSemValores(segmento) {
  if (!segmento.length) return 0;
  const inicios = iniciosDeProduto(agruparEmLinhas(segmento).map(linha => linha.texto)).length;
  if (inicios) return inicios;
  return segmento.some(token => NCM.test(token.texto)) && temTextoDeProduto(segmento) ? 1 : 0;
}

function extrairItensPelaSequencia(linhas) {
  const tokens = tokensDaTabela(linhasDaTabela(linhas));
  const itens = [];
  const totais = [];
  let produtosIdentificados = 0;
  let inicioSegmento = 0;

  for (let i = 0; i < tokens.length; i++) {
    if (tokens[i].quebra) {
      produtosIdentificados += produtosSemValores(tokens.slice(inicioSegmento, i));
      inicioSegmento = i + 1;
      continue;
    }
    const trinca = trincaComercial(tokens, i) || trincaGrudada(tokens, i);
    if (!trinca) continue;
    const segmento = tokens.slice(inicioSegmento, i);
    if (!temTextoDeProduto(segmento)) continue;

    const item = montarItemDoSegmento(segmento, trinca.ncmGrudado ? tokens[i].linha : null);
    produtosIdentificados += 1 + item.produtosSemLinhaFiscal;
    if (itemValido(item, trinca)) {
      itens.push({
        descricao: item.descricao,
        gtin: item.gtin,
        referenciaFornecedor: item.referenciaFornecedor,
        quantidade: trinca.quantidade,
        custoUnitario: trinca.custoUnitario,
      });
      totais.push(trinca.total);
    }
    inicioSegmento = trinca.fim + 1;
    i = trinca.fim;
  }
  produtosIdentificados += produtosSemValores(tokens.slice(inicioSegmento));

  return { itens, produtosIdentificados, totais };
}

const linhaSemEspaco = linha => !/\s/.test(linha);

// Posições das linhas de NCM que começam um produto (seguidas da descrição).
function iniciosDeProduto(regiao) {
  const inicios = [];
  regiao.forEach((linha, k) => {
    if (!LINHA_NCM.test(linha)) return;
    const seguinte = COMPLEMENTO_DO_NCM.test(regiao[k + 1] || '') ? regiao[k + 2] : regiao[k + 1];
    if (seguinte && temDescricao(limparDescricaoFiscal(seguinte))) inicios.push(k);
  });
  return inicios;
}

// Colunas empilhadas: o código fica acima da linha do NCM e a descrição abaixo.
function montarItemEmpilhado(regiao) {
  const inicios = iniciosDeProduto(regiao);
  if (!inicios.length) {
    // Sem a linha do NCM entre código e descrição: segue a leitura comum.
    const semNcmFinal = LINHA_NCM.test(regiao[regiao.length - 1] || '') ? regiao.slice(0, -1) : regiao;
    return montarItem(semNcmFinal, '');
  }

  const indiceNcm = inicios[inicios.length - 1];
  // Código: linhas com um único código logo acima do NCM. Um código mais
  // largo que a coluna quebra em várias linhas, todas cheias menos a última.
  const partes = [];
  for (let k = indiceNcm - 1; k >= 0 && linhaSemEspaco(regiao[k]) && pareceCodigo(regiao[k]); k--) {
    partes.unshift(regiao[k]);
  }
  const gtinDoCodigo = partes.length > 1 && gtinValido(partes[partes.length - 1]) ? partes.pop() : '';
  let codigo = partes.pop() || '';
  while (partes.length && partes[partes.length - 1].length >= 8) codigo = partes.pop() + codigo;

  let linhasDescricao = regiao.slice(indiceNcm + 1);
  if (COMPLEMENTO_DO_NCM.test(linhasDescricao[0] || '')) linhasDescricao = linhasDescricao.slice(1);
  const { gtin, texto } = separarGtin(linhasDescricao.join(' '));

  return {
    descricao: limparDescricaoFiscal(texto),
    gtin: gtin || gtinDoCodigo,
    referenciaFornecedor: codigo,
    // Outra linha de NCM com descrição na mesma região é um produto cujos
    // valores não foram lidos; contamos para bloquear o resultado.
    produtosSemLinhaFiscal: inicios.length - 1,
  };
}

export {
  numeroPtBr,
  limparDescricaoFiscal,
  extrairColunasComerciais,
  extrairGtin,
  extrairItensPorAncoraFiscal,
  extrairItensPelaSequencia,
  linhasForaDaTabela,
};
