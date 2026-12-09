// Veio do Hiper Compras (client/src/utils/extractPdfText.js): o texto da DANFE
// é extraído no navegador pelo pdf.js, e só ele vai para a análise.
import { getDocument, GlobalWorkerOptions } from 'pdfjs-dist/legacy/build/pdf.mjs';
import pdfWorkerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';

GlobalWorkerOptions.workerSrc = pdfWorkerUrl;

export async function extractPdfText(file) {
  if (!/\.pdf$/i.test(file.name) || file.size > 5 * 1024 * 1024) {
    throw new Error('Selecione um PDF de até 5 MB.');
  }

  const data = new Uint8Array(await file.arrayBuffer());
  if (new TextDecoder('ascii').decode(data.subarray(0, 5)) !== '%PDF-') {
    throw new Error('O arquivo selecionado não é um PDF válido.');
  }

  // isEvalSupported: false — a política de segurança do sistema (CSP) não
  // permite gerar código em tempo de execução; o texto sai igual sem isso.
  const loadingTask = getDocument({ data, isEvalSupported: false });
  try {
    const document = await loadingTask.promise;
    const pages = [];
    for (let pageNumber = 1; pageNumber <= document.numPages; pageNumber++) {
      const page = await document.getPage(pageNumber);
      const { items } = await page.getTextContent({
        normalizeWhitespace: false,
        disableCombineTextItems: false,
      });
      let text = '';
      let lastY = null;
      // Em página girada (DANFE em paisagem), as linhas de uma mesma célula
      // têm o mesmo y; só o fim de linha marcado pelo pdf.js (hasEOL) as
      // separa. Sem isso, "MATAS DE MINAS" e "12X10X10G" chegavam coladas.
      // Em página normal o fim de linha já muda o y, e o texto fica igual.
      let fimDeLinhaPendente = false;
      let quebrouDesdeOTexto = false;
      for (const item of items) {
        if (typeof item.str !== 'string') continue;
        const y = item.transform?.[5];
        const temTexto = item.str.trim() !== '';
        if (lastY !== null && y !== lastY) {
          text += '\n';
          quebrouDesdeOTexto = true;
        } else if (temTexto && fimDeLinhaPendente && !quebrouDesdeOTexto) {
          text += '\n';
        }
        text += item.str;
        lastY = y;
        if (temTexto) {
          fimDeLinhaPendente = false;
          quebrouDesdeOTexto = false;
        }
        if (item.hasEOL) fimDeLinhaPendente = true;
      }
      pages.push(text);
    }
    const texto = pages.join('\n\n').trim();
    if (!texto || texto.length > 90000) {
      throw new Error('O PDF não contém texto legível ou é extenso demais para importar.');
    }
    return texto;
  } finally {
    await loadingTask.destroy();
  }
}
