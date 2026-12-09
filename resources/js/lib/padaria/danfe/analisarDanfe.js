// A leitura da DANFE da Padaria. Veio do Hiper Compras
// (api/src/controllers/nfeController.js, analisarPDF), com a mesma lógica:
// aqui ela roda no navegador, sobre o texto que o pdf.js extraiu, e o servidor
// só confere se o número da NF-e já está cadastrado (rota padaria.compras.existe).
//
// Devolve { dados } com fornecedor, CNPJs, número, data e itens, ou { erro,
// diagnostico } quando a nota não pôde ser lida com segurança.
import {
  numeroPtBr,
  limparDescricaoFiscal,
  extrairColunasComerciais,
  extrairGtin,
  extrairItensPorAncoraFiscal,
  extrairItensPelaSequencia,
} from './danfeItens.js';
import { escolherLeitura } from './danfeConferencia.js';
import { extrairCnpjDestinatario } from './nfeDestinatario.js';
import { extrairValorTotalNota } from './danfeTotais.js';

function chaveDeAcessoValida(chave) {
  let soma = 0;
  let peso = 2;
  for (let i = 42; i >= 0; i--) {
    soma += Number(chave[i]) * peso;
    peso = peso === 9 ? 2 : peso + 1;
  }
  const resto = soma % 11;
  return (resto < 2 ? 0 : 11 - resto) === Number(chave[43]);
}

export function analisarDanfe(texto) {
    const normalizarNumeroNFe = valor => {
      const digitos = String(valor || '').replace(/\D/g, '');
      const semZeros = digitos.replace(/^0+/, '');
      return /^\d{1,9}$/.test(semZeros) ? semZeros : '';
    };
    // "Nº 003.101.573": o número pode vir com pontos a cada três dígitos.
    const numeroExplicito = texto.match(
      /(?:N(?:Ú|U)MERO\s*(?:DA\s*)?(?:NF-?E|NOTA(?:\s+FISCAL)?)|N(?:[º°]|RO|R\.))\s*[:.#-]?\s*(\d{1,3}(?:\.\d{3})+(?!\d)|\d{1,18})/iu
    );
    let numeroNFe = normalizarNumeroNFe(numeroExplicito?.[1]);

    // A chave de acesso possui 44 dígitos e reserva nove posições para o
    // número da NF-e. Com o dígito verificador conferido, ela vale mais que o
    // campo "Nº", que cada gerador imprime de um jeito.
    const chavesPossiveis = texto.match(/(?:\d[\s.]*){44}/g) || [];
    for (const chavePossivel of chavesPossiveis) {
      const chave = chavePossivel.replace(/\D/g, '');
      if (chave.length !== 44 || chave.slice(20, 22) !== '55') continue;
      const numeroDaChave = normalizarNumeroNFe(chave.slice(25, 34));
      if (!numeroDaChave) continue;
      if (chaveDeAcessoValida(chave)) {
        numeroNFe = numeroDaChave;
        break;
      }
      if (!numeroNFe) numeroNFe = numeroDaChave;
    }

    const dataNotaMatch = texto.match(/\b([0-3]\d)\/([01]\d)\/(\d{4})\b/);
    let dataNota = '';
    if (dataNotaMatch) {
      const [, dia, mes, ano] = dataNotaMatch;
      const candidata = new Date(Date.UTC(Number(ano), Number(mes) - 1, Number(dia)));
      if (
        candidata.getUTCFullYear() === Number(ano)
        && candidata.getUTCMonth() === Number(mes) - 1
        && candidata.getUTCDate() === Number(dia)
      ) {
        dataNota = `${ano}-${mes}-${dia}`;
      }
    }

    let cnpjFornecedor = '';
    const cnpjMatches = texto.match(/\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}/g);
    if (cnpjMatches && cnpjMatches.length > 0) {
       cnpjFornecedor = cnpjMatches[0];
    }
    const cnpjDestinatario = extrairCnpjDestinatario(texto);

    const linhas = texto.replace(/\|/g, ' ').split('\n').map(l => l.trim()).filter(Boolean);

    let fornecedor = "Fornecedor Desconhecido";
    const textoUpper = texto.toUpperCase();
    let isCDVIX = false;
    const isIdeal = textoUpper.includes('IDEAL INDUSTRIA DE ALIMENTOS LTDA');

    // --- CORREÇÃO 1: Identificação inteligente de fornecedor ---
    if (isIdeal) {
        fornecedor = "IDEAL INDUSTRIA DE ALIMENTOS LTDA";
    } else if (textoUpper.includes("CDVIX")) {
        fornecedor = "CDVIX DISTRIBUIDOR LTDA";
        isCDVIX = true;
    } else if (textoUpper.includes("CECOTI")) {
        fornecedor = "COMERCIO E REPRESENTACOES CECOTI LTDA";
    } else if (textoUpper.includes("MIXPAN")) {
        fornecedor = "MIXPAN INDUSTRIA E COMERCIO LTDA";
    } else if (linhas.length > 0) {
        // Se for um fornecedor novo, procura uma linha que pareça uma razão social
        let linhaEmpresa = linhas.find(l => l.toUpperCase().includes("LTDA") || l.toUpperCase().includes("S.A") || l.toUpperCase().includes("S/A"));
        fornecedor = linhaEmpresa ? linhaEmpresa : linhas[0];
        const recebemos = fornecedor.match(/RECEBEMOS\s+DE\s+(.+?\b(?:LTDA|S\/?A|S\.A)\b)/i);
        if (recebemos) fornecedor = recebemos[1].trim();
        
        // Impede que o extrator pegue o cabeçalho "NF-e"
        if (fornecedor.toUpperCase().includes("NF-E") && linhas.length > 1) {
            fornecedor = linhas[1];
        }
    }

    const itens = [];
    let produtosIdentificados = 0;
    const extrairValoresIdealCompactos = bloco => {
      const colunasComEspacosOuDecimais = extrairColunasComerciais(bloco);
      if (colunasComEspacosOuDecimais) return colunasComEspacosOuDecimais;

      for (let tamanhoQtd = 1; tamanhoQtd <= 4 && tamanhoQtd < bloco.length; tamanhoQtd++) {
        const quantidade = Number(bloco.slice(0, tamanhoQtd));
        const valores = bloco.slice(tamanhoQtd).match(/^(\d{1,3}(?:\.\d{3})*,\d{4})(\d{1,3}(?:\.\d{3})*,\d{2})/);
        if (!valores || quantidade <= 0) continue;
        const custoUnitario = numeroPtBr(valores[1]);
        const total = numeroPtBr(valores[2]);
        if (Math.abs((quantidade * custoUnitario) - total) <= 0.05) {
          return { quantidade, custoUnitario };
        }
      }
      return null;
    };

    // Leitor principal: cada linha fiscal (NCM, CST, CFOP, unidade e valores)
    // marca um produto, qualquer que seja o formato do código do fornecedor.
    const leituraPorAncora = isIdeal || isCDVIX ? null : extrairItensPorAncoraFiscal(linhas);

    if (isIdeal) {
      // Alguns DANFEs da IDEAL imprimem a descrição na linha anterior ao
      // código. A linha seguinte contém código, tributação, NCM, unidade,
      // quantidade, valor unitário e total.
      let lendoProdutos = false;
      for (let i = 0; i < linhas.length; i++) {
        const linhaUpper = linhas[i].toUpperCase();
        if (linhaUpper.includes('DADOS DO PRODUTO')) {
          lendoProdutos = true;
          continue;
        }
        if (lendoProdutos && (linhaUpper.includes('CALCULO DO ISSQN') || linhaUpper.includes('CÁLCULO DO ISSQN') || linhaUpper.includes('DADOS ADICIONAIS'))) break;
        if (!lendoProdutos) continue;

        const colunas = linhas[i].match(/^(\d{1,15})\s+.*?\b(\d{8})\s+\d{3}\s+\d{4}\s+[A-Z]{1,4}\s+(\d+(?:[.,]\d+)?)\s+(\d{1,3}(?:\.\d{3})*,\d{2,4})\s+(\d{1,3}(?:\.\d{3})*,\d{2})\b/i);
        if (colunas && i > 0) {
          const descricao = limparDescricaoFiscal(linhas[i - 1]);
          if (!descricao || !/[A-Za-zÀ-ÿ]/.test(descricao)) continue;

          itens.push({
            descricao,
            gtin: extrairGtin(`${descricao} ${linhas[i]}`),
            referenciaFornecedor: colunas[1],
            quantidade: numeroPtBr(colunas[3]),
            custoUnitario: numeroPtBr(colunas[4]),
          });
          continue;
        }

        // O pdf-extraction pode devolver as colunas sem espaços, por exemplo:
        // NCM+CST+CFOP+UN+QTD+UNITÁRIO+TOTAL. O código e a descrição ficam
        // antes desse bloco compacto, mesmo que ocupe muitas linhas.
        if (!/^\d{1,15}$/.test(linhas[i]) || i + 1 >= linhas.length) continue;
        let dadosCompactos = null;
        let linhaDados = '';
        const linhasDescricao = [];
        let proximaPosicao = i + 1;
        for (let j = i + 1; j < linhas.length; j++) {
          const candidataUpper = linhas[j].toUpperCase();
          if (candidataUpper.includes('CALCULO DO ISSQN') || candidataUpper.includes('CÁLCULO DO ISSQN') || candidataUpper.includes('DADOS ADICIONAIS')) break;
          const cabecalho = linhas[j].match(/^(\d{8})(\d{3})(\d{4})([A-Z]{1,4})(.+)$/i);
          if (cabecalho) {
            dadosCompactos = extrairValoresIdealCompactos(cabecalho[5]);
            linhaDados = linhas[j];
            proximaPosicao = j;
            if (dadosCompactos) break;
          }
          if (/^\d{1,15}$/.test(linhas[j]) && linhasDescricao.length > 0) break;
          linhasDescricao.push(linhas[j]);
        }
        if (!dadosCompactos) continue;

        const descricao = limparDescricaoFiscal(linhasDescricao.join(' '));
        if (!descricao || !/[A-Za-zÀ-ÿ]/.test(descricao)) continue;

        itens.push({
          descricao,
          gtin: extrairGtin(`${descricao} ${linhaDados}`),
          referenciaFornecedor: linhas[i],
          quantidade: dadosCompactos.quantidade,
          custoUnitario: dadosCompactos.custoUnitario,
        });
        i = proximaPosicao;
      }
    } else if (isCDVIX) {
      // MOTOR CDVIX
      for (let i = 0; i < linhas.length; i++) {
        if (/^\d{6}$/.test(linhas[i])) {
          const codigoRef = linhas[i];
          let blocoTexto = [];
          
          let j = i;
          while (j < linhas.length && j < i + 20) {
            blocoTexto.push(linhas[j]);
            j++;
            if (j < linhas.length && /^\d{6}$/.test(linhas[j])) break;
          }
          i = j - 1; 

          let descricaoLimpa = blocoTexto.filter(l => /[a-zA-Z]/.test(l)).join(' ').trim();
          let gtin = '';
          gtin = extrairGtin(descricaoLimpa);

          const tokens = blocoTexto.join(' ').split(/\s+/);
          const decimais = [];
          const inteiros = [];

          tokens.forEach(token => {
             if (/^(\d{1,3}(\.\d{3})*|\d+),\d{2}$/.test(token)) {
                decimais.push(Number(token.replace(/\./g, '').replace(',', '.')));
             } else if (/^\d+$/.test(token)) {
                const num = parseInt(token, 10);
                if (num > 0) inteiros.push(num);
             }
          });

          let custoUnitario = 0;
          let quantidade = 1;
          let encontrouMatematica = false;

          for (let p = 0; p < decimais.length; p++) {
             for (let q = 0; q < inteiros.length; q++) {
                for (let t = 0; t < decimais.length; t++) {
                   if (p !== t && Math.abs((decimais[p] * inteiros[q]) - decimais[t]) <= 0.05) {
                      custoUnitario = decimais[p]; quantidade = inteiros[q]; encontrouMatematica = true; break;
                   }
                }
                if (encontrouMatematica) break;
             }
             if (encontrouMatematica) break;
          }

          if (!encontrouMatematica && decimais.length > 0) custoUnitario = decimais[0];

          itens.push({
            descricao: descricaoLimpa || `Produto Ref: ${codigoRef}`,
            gtin: gtin,
            referenciaFornecedor: codigoRef,
            quantidade: quantidade,
            custoUnitario: custoUnitario
          });
        }
      }
    } else if (leituraPorAncora.produtosIdentificados > 0) {
      itens.push(...leituraPorAncora.itens);
      produtosIdentificados = leituraPorAncora.produtosIdentificados;
    } else {
      // MOTOR UNIVERSAL HÍBRIDO (DANFE): usado quando a nota não tem linhas
      // fiscais reconhecíveis (sem NCM/CFOP no formato do DANFE).
      let lendoProdutos = false;
      for (let i = 0; i < linhas.length; i++) {
        const linha = linhas[i];
        const linhaUpper = linha.toUpperCase();

        if (linhaUpper.includes("DADOS DO PRODUTO") || linhaUpper.includes("DESCRIÇÃO DOS PRODUTOS")) {
          lendoProdutos = true;
          continue;
        }
        if (lendoProdutos && (linhaUpper.includes("CÁLCULO DO ISSQN") || linhaUpper.includes("CALCULO DO ISSQN") || linhaUpper.includes("DADOS ADICIONAIS"))) {
          break; 
        }

        if (lendoProdutos) {
          if (linhaUpper.includes("CÓDIGO") || linhaUpper.includes("NCM/SH") || linhaUpper.includes("VALOR TOTAL")) continue;

          // --- CORREÇÃO 2: A Regex agora aceita códigos a partir de 1 dígito (como o 374) ---
          if (/^\d{1,15}(\s|$)/.test(linha) || /^[a-zA-Z0-9]+.*?\d{8}/.test(linha)) {
              const codigoIsolado = /^\d{1,15}$/.test(linha)
                && linhas.slice(i + 1, i + 4).some(proxima => /[A-Za-zÀ-ÿ]{3}/.test(proxima));
              const codigoComDescricao = /^\d{1,15}\s+.*[A-Za-zÀ-ÿ]{3}/.test(linha);
              if (codigoIsolado || codigoComDescricao) produtosIdentificados++;

              let blocoTexto = [linha];
              let j = i + 1;
              while(j < linhas.length) {
                  const prox = linhas[j];
                  if (prox.toUpperCase().includes("CÁLCULO DO ISSQN") || prox.toUpperCase().includes("DADOS ADICIONAIS")) break;

                  // Linhas de continuação podem iniciar com NCM, GTIN ou valores. Só
                  // encerramos o bloco quando o item atual já tem NCM e a próxima linha
                  // realmente parece iniciar outro produto (código + descrição).
                  const blocoAtual = blocoTexto.join(' ');
                  const proximoCodigo = prox.match(/^(\d{1,15})\s+(.+)/);
                  const cabecalhoAtual = blocoAtual.match(/\d{8}\s*\d{3,4}\s*\d{4}\s*[A-Za-zÀ-ÿ]{1,4}\s*(.*)$/i);
                  const blocoCompleto = cabecalhoAtual && extrairColunasComerciais(cabecalhoAtual[1]);
                  const proximoSomenteCodigo = /^\d{1,15}$/.test(prox);
                  const proximoTemDescricao = proximoCodigo && /[A-Za-zÀ-ÿ]/.test(proximoCodigo[2]);
                  const proximoEhNcm = proximoCodigo && proximoCodigo[1].length === 8 && !/[A-Za-zÀ-ÿ]/.test(proximoCodigo[2].split(/\s+/)[0]);
                  if (blocoCompleto && (proximoSomenteCodigo || (proximoTemDescricao && !proximoEhNcm))) break;

                  blocoTexto.push(prox);
                  j++;
              }
              i = j - 1;

              let rawString = blocoTexto.join(' ').trim();
              let codigoRef = ''; let descricaoLimpa = ''; let gtin = ''; let qtd = null; let valorUnit = null;

              gtin = extrairGtin(rawString);
              if (gtin) rawString = rawString.replace(new RegExp(`\\[${gtin}\\]`, 'g'), '');

              const firstSpace = rawString.indexOf(' ');
              if (firstSpace !== -1 && /^\d+$/.test(rawString.substring(0, firstSpace))) {
                  codigoRef = rawString.substring(0, firstSpace);
                  rawString = rawString.substring(firstSpace + 1).trim();
              }

              // The digit after SAC/KG/UN belongs to quantity, not the unit.
              // Consuming it turns e.g. SAC55099,0000 into a false price.
              const regexColado = /^(.*?)(?:\s*)?(\d{8})\s*(\d{3,4})\s*(\d{4})\s*([A-Za-zÀ-ÿ]{1,4})\s*(.*)$/i;
              const matchColado = rawString.match(regexColado);

              if (matchColado) {
                  descricaoLimpa = limparDescricaoFiscal(matchColado[1]);
                  const stringNumeros = matchColado[6]; 

                  const colunasComerciais = extrairColunasComerciais(stringNumeros);
                  if (colunasComerciais) {
                    qtd = colunasComerciais.quantidade;
                    valorUnit = colunasComerciais.custoUnitario;
                  }

                  let tokens = stringNumeros.split(/\s+/).filter(Boolean);
                  let decimais = [];
                  let inteiros = [];
                  tokens.forEach(tk => {
                      let clean = tk.replace(/[^0-9.,]/g, '');
                      if(!clean) return;
                      if (/^(\d{1,3}(\.\d{3})*|\d+),\d{2,4}$/.test(clean)) {
                          decimais.push(Number(clean.replace(/\./g, '').replace(',', '.')));
                      } else if (/^\d+\.\d{2,4}$/.test(clean) && !clean.includes(',')) {
                          decimais.push(Number(clean));
                      } else if (/^\d+$/.test(clean)) {
                          let n = parseInt(clean, 10);
                          if(n > 0 && n < 10000) inteiros.push(n);
                      }
                  });

                  let achouMath = Boolean(colunasComerciais);
                  for(let d of decimais) {
                      for(let q of inteiros) {
                          for(let t of decimais) {
                              if (d !== t && Math.abs((d*q)-t) <= 0.05) { valorUnit = d; qtd = q; achouMath = true; break; }
                          }
                          if(achouMath) break;
                      }
                      if(achouMath) break;
                  }
                  
                  if (!achouMath) {
                      for(let p of decimais) {
                          for(let t of decimais) {
                              if (p !== t && p > 0) {
                                  let calc = t / p;
                                  if(calc > 0 && Math.abs(calc - Math.round(calc)) <= 0.05) {
                                      valorUnit = p; qtd = Math.round(calc); achouMath = true; break;
                                  }
                              }
                          }
                          if(achouMath) break;
                      }
                  }

                  if (!achouMath) {
                      const normalizedStr = stringNumeros.replace(/\s+/g, '');
                      let colunas = normalizedStr.replace(/(\,\d{2,4})(?=\d)/g, '$1 ').split(' ').map(s => s.trim()).filter(Boolean);

                      if (colunas.length >= 2) {
                          const blocoQtdPreco = colunas[0]; 
                          const blocoTotalStr = colunas[1]; 
                          const valorTotalReal = Number(blocoTotalStr.replace(/\./g, '').replace(',', '.'));
                          const indiceVirgula = blocoQtdPreco.lastIndexOf(',');

                          if (indiceVirgula !== -1) {
                              const pInteira = blocoQtdPreco.substring(0, indiceVirgula).replace(/\./g, '');
                              const pDecimal = blocoQtdPreco.substring(indiceVirgula);
                              
                              for (let k = 1; k < pInteira.length; k++) {
                                  const qtdTeste = parseInt(pInteira.substring(0, k), 10);
                                  const vUnTeste = Number(pInteira.substring(k) + pDecimal.replace(',', '.'));
                                  
                                  if (qtdTeste > 0 && Math.abs((qtdTeste * vUnTeste) - valorTotalReal) <= 0.05) {
                                      qtd = qtdTeste; valorUnit = vUnTeste; achouMath = true; break;
                                  }
                              }
                              if (!achouMath) {
                                  valorUnit = Number(blocoQtdPreco.replace(/\./g, '').replace(',', '.'));
                                  qtd = Math.round(valorTotalReal / valorUnit) || 1;
                              }
                          }
                      } else if (colunas.length === 1) {
                          valorUnit = Number(colunas[0].replace(/\./g, '').replace(',', '.'));
                      }
                  }
              } else {
                  const mNormal = rawString.match(/^(.*?)\b(\d{8})\b/);
                  if (mNormal) descricaoLimpa = limparDescricaoFiscal(mNormal[1]);
                  else {
                      const partes = rawString.split(/\s+/);
                      let dWords = [];
                      for(let w = 0; w < partes.length; w++) {
                          if (/^(\d{1,3}(\.\d{3})*|\d+),\d{2,4}$/.test(partes[w])) break;
                          dWords.push(partes[w]);
                      }
                      descricaoLimpa = limparDescricaoFiscal(dWords.join(' ').replace(/^[0\s]+/, ''));
                  }

                  const decimais = []; const inteiros = [];
                  rawString.split(/\s+/).forEach(tk => {
                      let clean = tk.replace(/[^0-9.,]/g, '');
                      if(!clean) return;
                      if (/^(\d{1,3}(\.\d{3})*|\d+),\d{2,4}$/.test(clean)) decimais.push(Number(clean.replace(/\./g, '').replace(',', '.')));
                      else if (/^\d+$/.test(clean)) {
                          let n = parseInt(clean, 10); if(n > 0 && n < 10000) inteiros.push(n);
                      }
                  });

                  let achou = false;
                  for(let d of decimais) {
                      for(let q of inteiros) {
                          for(let t of decimais) {
                              if (d !== t && Math.abs((d*q)-t) <= 0.05) { valorUnit = d; qtd = q; achou = true; break; }
                          }
                          if(achou) break;
                      }
                      if(achou) break;
                  }
                  
                  if(!achou) {
                      for(let p of decimais) {
                          for(let t of decimais) {
                              if (p !== t && p > 0) {
                                  let calc = t / p;
                                  if(calc > 0 && Math.abs(calc - Math.round(calc)) <= 0.05) { valorUnit = p; qtd = Math.round(calc); achou = true; break; }
                              }
                          }
                          if(achou) break;
                      }
                  }
                  if(!achou && decimais.length > 0) valorUnit = decimais[0];
              }

              if (
                descricaoLimpa
                && Number.isFinite(qtd)
                && qtd > 0
                && Number.isFinite(valorUnit)
                && valorUnit >= 0
              ) {
                  itens.push({ descricao: descricaoLimpa, gtin: gtin || '', referenciaFornecedor: codigoRef, quantidade: qtd, custoUnitario: valorUnit });
              }
          }
        }
      }
    }

    // Cada fornecedor monta o DANFE de um jeito. A leitura acima segue valendo
    // quando a soma dos itens confere com o total dos produtos impresso na nota;
    // se não conferir, vale a leitura pela sequência de valores, que não depende
    // do layout, desde que ela confira.
    const leitura = escolherLeitura(linhas, { itens, produtosIdentificados }, [extrairItensPelaSequencia]);
    const itensLidos = leitura.itens;
    const produtosNaNota = leitura.produtosIdentificados;

    if (leitura.somaDiferente) {
      return { erro: `Foram lidos ${produtosNaNota} produtos, mas a soma deles não bate com o valor total dos produtos impresso na nota. Nenhum dado foi importado.`,
        diagnostico: { produtosIdentificados: produtosNaNota, produtosImportados: 0, totalConferido: false },
      };
    }

    if (produtosNaNota > itensLidos.length) {
      return { erro: `A nota aparenta ter ${produtosNaNota} produtos, mas somente ${itensLidos.length} puderam ser lidos com segurança. Nenhum dado foi importado.`,
        diagnostico: { produtosIdentificados: produtosNaNota, produtosImportados: itensLidos.length },
      };
    }

    if (itensLidos.length === 0) {
      return { erro: 'Nenhum produto pôde ser reconhecido com segurança neste PDF. Nenhum dado foi importado.',
        diagnostico: { produtosIdentificados: produtosNaNota, produtosImportados: 0 },
      };
    }

    const dadosEstruturados = {
      fornecedor: fornecedor,
      cnpjFornecedor: cnpjFornecedor,
      cnpjDestinatario,
      numeroNFe,
      dataNota,
      itens: itensLidos,
      // Só a campanha de aniversário abate o acordo pelo total da nota
      // (produtos + impostos); a Padaria segue pela soma dos produtos.
      valorTotalNota: extrairValorTotalNota(texto, itensLidos),
      diagnostico: {
        produtosIdentificados: produtosNaNota || itensLidos.length,
        produtosImportados: itensLidos.length,
        // false: a soma dos itens não bate com nenhum total dos produtos
        // impresso na nota; a tela pede para conferir antes de salvar.
        totalConferido: leitura.totalConferido,
      },
    };



    return { dados: dadosEstruturados };
}
