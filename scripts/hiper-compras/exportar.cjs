#!/usr/bin/env node
/*
 * Exporta do Hiper Compras (MongoDB) o que vem para este sistema: lojas,
 * notas da Padaria, transferências, a Campanha de aniversário (acordos e
 * notas), fichas do Cadastro (com fotos e comentários), o formulário da ficha,
 * o catálogo de fornecedores (só para ligar aos fornecedores daqui), o
 * histórico de ações e a lista de usuários (nome, e-mail e áreas, para casar
 * com as contas daqui; sem senha). SOMENTE LEITURA: só faz find().
 *
 * Roda de dentro da pasta da API do Hiper Compras (é de lá que vêm o driver
 * do MongoDB e o .env com MONGODB_URI):
 *
 *   cd <pasta do Hiper Compras>/api
 *   node <este repositório>/scripts/hiper-compras/exportar.cjs <pasta de saída>
 *
 * A pasta de saída tem dados da empresa: não vai para o Git nem para chat.
 * Depois, aqui: php artisan hiper:importar <pasta de saída> (ver LEIA-ME.md).
 */
const fs = require('node:fs');
const path = require('node:path');
const { createRequire } = require('node:module');

const saida = process.argv[2];
if (!saida) {
    console.error('Uso: node exportar.cjs <pasta de saída>   (rodando de dentro da pasta api do Hiper Compras)');
    process.exit(1);
}
if (fs.existsSync(saida) && fs.readdirSync(saida).length) {
    console.error(`A pasta ${saida} já existe e não está vazia. Escolha uma pasta nova.`);
    process.exit(1);
}

const doHiper = createRequire(path.join(process.cwd(), 'package.json'));
let MongoClient, ObjectId;
try {
    ({ MongoClient, ObjectId } = doHiper('mongodb'));
} catch {
    console.error('Não achei o driver do MongoDB. Rode este comando de dentro da pasta "api" do Hiper Compras (depois de npm install).');
    process.exit(1);
}

// O .env da API (MONGODB_URI e, se houver, MONGODB_DNS_SERVERS). A URI nunca é impressa.
const env = { ...process.env };
const arquivoEnv = path.join(process.cwd(), '.env');
if (fs.existsSync(arquivoEnv)) {
    for (const linha of fs.readFileSync(arquivoEnv, 'utf8').split(/\r?\n/)) {
        const m = linha.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
        if (m && env[m[1]] === undefined) env[m[1]] = m[2].replace(/^["']|["']$/g, '');
    }
}
if (!env.MONGODB_URI) {
    console.error('MONGODB_URI não encontrada (nem no ambiente nem no .env da pasta atual).');
    process.exit(1);
}
if (env.MONGODB_DNS_SERVERS) require('node:dns').setServers(env.MONGODB_DNS_SERVERS.split(',').map(s => s.trim()));

/** Converte ObjectId e Date em texto; o resto passa como está. */
function simples(valor) {
    if (valor === null || valor === undefined) return valor ?? null;
    if (valor instanceof ObjectId) return valor.toHexString();
    if (valor instanceof Date) return valor.toISOString();
    if (Array.isArray(valor)) return valor.map(simples);
    if (typeof valor === 'object' && valor._bsontype === 'Decimal128') return Number(valor.toString());
    if (typeof valor === 'object' && !(valor._bsontype === 'Binary')) {
        return Object.fromEntries(Object.entries(valor).map(([k, v]) => [k, simples(v)]));
    }
    return valor;
}

async function paraArquivo(cursor, arquivo, transformar = d => d) {
    const out = fs.createWriteStream(path.join(saida, arquivo), { encoding: 'utf8' });
    let n = 0;
    for await (const doc of cursor) {
        if (!out.write(JSON.stringify(simples(transformar(doc))) + '\n')) await new Promise(r => out.once('drain', r));
        n++;
    }
    await new Promise((r, e) => out.end(err => (err ? e(err) : r())));
    return n;
}

(async () => {
    fs.mkdirSync(path.join(saida, 'fotos'), { recursive: true });
    const cliente = new MongoClient(env.MONGODB_URI, { readPreference: 'secondaryPreferred', serverSelectionTimeoutMS: 30000 });
    await cliente.connect();
    const db = cliente.db();
    const contagens = {};

    contagens.usuarios = await paraArquivo(
        db.collection('users').find({}, { projection: { nome: 1, email: 1, perfil: 1, areas: 1, role: 1 } }),
        'usuarios.ndjson',
    );
    contagens.lojas = await paraArquivo(db.collection('lojas').find({}), 'lojas.ndjson');
    contagens.catalogo = await paraArquivo(
        db.collection('suppliercatalogs').find({}, { projection: { nome: 1, documento: 1, tipoDocumento: 1 } }),
        'catalogo.ndjson',
    );
    contagens.compras = await paraArquivo(
        db.collection('purchases').find({ area: { $ne: 'aniversario' } }, {
            projection: { lojaDestino: 1, tipoCompra: 1, fornecedor: 1, cnpjFornecedor: 1, cnpjDestinatario: 1, numeroNFe: 1, dataCompra: 1, itens: 1, custoTotalCompra: 1, createdAt: 1, updatedAt: 1 },
        }).sort({ _id: 1 }),
        'compras.ndjson',
    );
    contagens.transferencias = await paraArquivo(db.collection('transferencias').find({}).sort({ _id: 1 }), 'transferencias.ndjson');
    // Campanha de aniversário: os acordos (valores a receber) e as notas que os abatem.
    contagens.acordos = await paraArquivo(db.collection('supplierreceivables').find({ area: 'aniversario' }).sort({ createdAt: 1, _id: 1 }), 'acordos.ndjson');
    contagens.campanhaNotas = await paraArquivo(
        db.collection('purchases').find({ area: 'aniversario' }, {
            projection: { lojaDestino: 1, fornecedor: 1, cnpjFornecedor: 1, cnpjDestinatario: 1, numeroNFe: 1, dataCompra: 1, itens: 1, valorTotalNota: 1, custoTotalCompra: 1, recebivelFornecedor: 1, createdAt: 1, updatedAt: 1 },
        }).sort({ _id: 1 }),
        'campanha-notas.ndjson',
    );
    contagens.fichas = await paraArquivo(db.collection('fichacadastros').find({}).sort({ _id: 1 }), 'fichas.ndjson');
    // Histórico de ações (quem fez o quê, e quando): vira um arquivo de consulta do admin.
    contagens.historico = await paraArquivo(
        db.collection('logs').find({}, { projection: { acao: 1, entidade: 1, entidadeId: 1, detalhes: 1, usuarioNome: 1, usuarioEmail: 1, criadoEm: 1 } }).sort({ criadoEm: 1, _id: 1 }),
        'historico.ndjson',
    );

    // Fotos: cada uma vira um arquivo; a linha diz de que ficha é.
    contagens.fotos = await paraArquivo(db.collection('fichafotos').find({}).sort({ _id: 1 }), 'fotos.ndjson', foto => {
        const extensao = foto.tipo === 'image/webp' ? 'webp' : 'jpg';
        const arquivo = `fotos/${foto._id.toHexString()}.${extensao}`;
        const bytes = foto.dados?.buffer ? Buffer.from(foto.dados.buffer) : Buffer.from(foto.dados ?? []);
        fs.writeFileSync(path.join(saida, arquivo), bytes);
        const { dados, ...resto } = foto;
        return { ...resto, arquivo, tamanho: bytes.length };
    });

    const formulario = await db.collection('fichaformularios').findOne({ _id: 'cadastro-produtos' });
    fs.writeFileSync(path.join(saida, 'formulario.json'), JSON.stringify(simples(formulario), null, 2));
    contagens.formulario = formulario ? 1 : 0;

    fs.writeFileSync(path.join(saida, 'manifesto.json'), JSON.stringify({ formato: 1, origem: 'Hiper Compras', exportadoEm: new Date().toISOString(), banco: db.databaseName, contagens }, null, 2));
    await cliente.close();

    console.log('Exportação concluída em', path.resolve(saida));
    for (const [k, v] of Object.entries(contagens)) console.log(`  ${k.padEnd(15)} ${v}`);
})().catch(erro => {
    console.error('Falhou:', String(erro?.message || erro).replace(/mongodb(\+srv)?:\/\/\S+/g, '<uri>'));
    process.exit(1);
});
