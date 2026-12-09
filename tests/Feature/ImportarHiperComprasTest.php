<?php

namespace Tests\Feature;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaAtendimento;
use App\Models\CampanhaFornecedor;
use App\Models\PerfilAcesso;
use App\Models\CampanhaNota;
use App\Models\CampanhaPagamento;
use App\Models\CompraPadaria;
use App\Support\Campanha\PosicaoDoAcordo;
use App\Models\FichaCadastro;
use App\Models\FichaFoto;
use App\Models\FichaFormulario;
use App\Models\Fornecedor;
use App\Models\Loja;
use App\Models\TransferenciaPadaria;
use App\Models\User;
use App\Models\UsuarioAcesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * hiper:importar — os dados do Hiper Compras (exportados por
 * scripts/hiper-compras/exportar.cjs) entrando nas tabelas novas.
 *
 * A exportação de exemplo tem o formato que o exportador grava: uma linha
 * JSON por documento, ObjectId e datas como texto, fotos em arquivos.
 */
class ImportarHiperComprasTest extends TestCase
{
    use RefreshDatabase;

    private string $pasta;
    private User $carla;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FichaFoto::DISCO);

        $this->carla = User::factory()->create(['email' => 'carla@empresa.test', 'role' => User::ROLE_COMPRAS, 'name' => 'Carla']);
        $this->pasta = storage_path('framework/testing/hiper-' . uniqid());
        $this->exportacao();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->pasta);
        parent::tearDown();
    }

    private function webp(): string
    {
        $corpo = 'WEBPVP8 ' . str_repeat("\0", 40);

        return 'RIFF' . pack('V', strlen($corpo)) . $corpo;
    }

    private function ndjson(string $arquivo, array $docs): void
    {
        File::put("{$this->pasta}/{$arquivo}", implode("\n", array_map(fn($d) => json_encode($d, JSON_UNESCAPED_UNICODE), $docs)) . "\n");
    }

    /** Uma exportação pequena, com os casos que importam. */
    private function exportacao(): void
    {
        File::makeDirectory("{$this->pasta}/fotos", 0777, true);
        File::put("{$this->pasta}/manifesto.json", json_encode(['formato' => 1, 'exportadoEm' => '2026-12-07T12:00:00.000Z', 'contagens' => []]));

        $this->ndjson('usuarios.ndjson', [
            ['_id' => 'u1', 'nome' => 'Carla Compradora', 'email' => 'CARLA@empresa.test', 'perfil' => 'comprador', 'areas' => ['padaria', 'cadastro'], 'role' => 'user'],
            ['_id' => 'u2', 'nome' => 'Pedro Sem Conta', 'email' => 'pedro@empresa.test', 'perfil' => 'auxiliar', 'areas' => ['cadastro'], 'role' => 'user'],
        ]);
        $this->ndjson('lojas.ndjson', [
            ['_id' => 'l1', 'nome' => 'Loja Centro', 'codigo' => 1, 'cnpj' => '11222333000181', 'ativa' => true, 'createdAt' => '2026-01-10T10:00:00.000Z', 'updatedAt' => '2026-01-10T10:00:00.000Z'],
            ['_id' => 'l2', 'nome' => 'Loja Bairro', 'codigo' => 2, 'ativa' => false, 'createdAt' => '2026-01-11T10:00:00.000Z', 'updatedAt' => '2026-01-11T10:00:00.000Z'],
        ]);
        $this->ndjson('compras.ndjson', [
            ['_id' => 'c1', 'lojaDestino' => 'l1', 'tipoCompra' => 'Para venda', 'fornecedor' => 'Moinho Bom Trigo', 'cnpjFornecedor' => '44.555.666/0001-99',
                'cnpjDestinatario' => '11222333000181', 'numeroNFe' => '00123', 'dataCompra' => '2026-11-10T00:00:00.000Z', 'custoTotalCompra' => 382,
                'itens' => [['descricao' => 'Farinha 25kg 7891234567895', 'quantidade' => 4, 'custoUnitario' => 95.5, 'gtin' => '7891234567895', 'referenciaFornecedor' => 'F25']],
                'createdAt' => '2026-11-10T13:00:00.000Z', 'updatedAt' => '2026-11-10T13:00:00.000Z'],
            ['_id' => 'c2', 'lojaDestino' => 'l2', 'tipoCompra' => 'Campanha', 'fornecedor' => 'Distribuidora Nova', 'cnpjFornecedor' => '',
                'cnpjDestinatario' => '', 'numeroNFe' => '', 'dataCompra' => '2026-10-01T00:00:00.000Z', 'custoTotalCompra' => 10,
                'itens' => [['descricao' => 'Detergente', 'quantidade' => 2, 'custoUnitario' => 5, 'gtin' => '']]],
            ['_id' => 'c3', 'lojaDestino' => 'lx', 'tipoCompra' => 'Para venda', 'fornecedor' => 'X', 'numeroNFe' => '9', 'dataCompra' => '2026-10-02T00:00:00.000Z', 'itens' => []],
        ]);
        $this->ndjson('transferencias.ndjson', [
            ['_id' => 't1', 'origem' => 'l1', 'destino' => 'l2', 'dataTransferencia' => '2026-11-20T00:00:00.000Z', 'observacao' => 'Reposição',
                'itens' => [['descricao' => 'Pão francês', 'quantidade' => 120, 'gtin' => '']], 'createdAt' => '2026-11-20T10:00:00.000Z', 'updatedAt' => '2026-11-20T10:00:00.000Z'],
        ]);
        $this->ndjson('fichas.ndjson', [
            ['_id' => 'f1', 'razao' => 'Laticínios Boa Vista', 'cnpj' => '11222333000181', 'descricao' => 'Queijo minas 500g', 'marca' => 'Boa Vista',
                'ean' => '7891234567895', 'compra' => 'Caixa', 'qtd' => 12, 'ncm' => '04061010', 'custo' => 12.5, 'gestor' => 'Carla Compradora',
                'extras' => ['validade' => '30 dias'], 'qtdFotos' => 2, 'status' => 'pendente', 'parecer' => 'pode', 'parecerPor' => 'Carla Compradora',
                'parecerEm' => '2026-12-01T15:00:00.000Z', 'responsavel' => 'u1', 'origemHash' => str_repeat('a', 64),
                'comentarios' => [['texto' => 'Pode cadastrar na seção de frios.', 'autor' => 'Carla Compradora', 'autorId' => 'u1', 'criadoEm' => '2026-12-01T15:01:00.000Z']],
                'createdAt' => '2026-12-01T12:00:00.000Z', 'updatedAt' => '2026-12-01T15:01:00.000Z'],
            ['_id' => 'f2', 'razao' => 'Doces Lua', 'descricao' => 'Bala 1kg', 'status' => 'cadastrado', 'responsavel' => 'u2',  // ficha antiga: sem o campo parecer
                'tratadoPor' => 'Pedro Sem Conta', 'tratadoPorId' => 'u2', 'tratadoEm' => '2026-10-01T10:00:00.000Z', 'qtdFotos' => 1,
                'createdAt' => '2026-09-20T12:00:00.000Z', 'updatedAt' => '2026-10-01T10:00:00.000Z'],
        ]);

        $this->ndjson('acordos.ndjson', [
            ['_id' => str_repeat('a', 64), 'area' => 'aniversario', 'fornecedor' => 'Café Três Corações', 'cnpjFornecedor' => '17.467.515/0001-07',
                'compradorId' => 'u1', 'compradorNome' => 'Carla Compradora', 'lancadoPorId' => 'u2', 'lancadoPorNome' => 'Pedro Sem Conta',
                'valorInicialCentavos' => 100000, 'vencimentoNota' => '', 'observacoes' => 'Aniversário 2026', 'ativo' => true, 'excluidoEm' => null,
                'parcelasPagamento' => [
                    ['_id' => str_repeat('1', 24), 'valorCentavos' => 50000, 'vencimento' => '2026-12-10', 'forma' => 'pix', 'recebidoEm' => '2026-12-01T13:00:00.000Z'],
                    ['_id' => str_repeat('2', 24), 'valorCentavos' => 50000, 'vencimento' => '2027-01-10', 'forma' => 'bonificacao', 'recebidoEm' => null],
                ],
                'pagamentosExternos' => [
                    ['_id' => '11111111-1111-4111-8111-111111111111', 'valorCentavos' => 20000, 'dataPagamento' => '2026-12-02', 'parcelaId' => str_repeat('2', 24),
                        'forma' => 'bonificacao', 'numeroNota' => '555', 'observacao' => '', 'loteId' => null, 'registradoEm' => '2026-12-02T12:00:00.000Z',
                        'registradoPorId' => 'u1', 'registradoPorNome' => 'Carla Compradora', 'estornadoEm' => null],
                    ['_id' => '22222222-2222-4222-8222-222222222222', 'valorCentavos' => 5000, 'dataPagamento' => '2026-11-20', 'parcelaId' => null,
                        'forma' => 'pix', 'numeroNota' => '', 'registradoEm' => '2026-11-20T12:00:00.000Z', 'registradoPorId' => 'u2', 'registradoPorNome' => 'Pedro Sem Conta',
                        'estornadoEm' => '2026-11-21T12:00:00.000Z', 'estornadoPorNome' => 'Carla Compradora'],
                ],
                'createdAt' => '2026-11-01T12:00:00.000Z', 'updatedAt' => '2026-12-02T12:00:00.000Z'],
            ['_id' => str_repeat('b', 64), 'area' => 'aniversario', 'fornecedor' => 'Excluído Ltda', 'valorInicialCentavos' => 3000, 'ativo' => false,
                'excluidoEm' => '2026-10-01T12:00:00.000Z', 'parcelasPagamento' => [], 'pagamentosExternos' => [], 'createdAt' => '2026-09-01T12:00:00.000Z'],
        ]);
        $this->ndjson('campanha-notas.ndjson', [
            ['_id' => 'cn1', 'lojaDestino' => 'l1', 'fornecedor' => 'CAFE TRES CORACOES SA', 'cnpjFornecedor' => '17467515000107', 'numeroNFe' => '3101573',
                'dataCompra' => '2026-11-27T00:00:00.000Z', 'valorTotalNota' => 300, 'custoTotalCompra' => 300, 'recebivelFornecedor' => str_repeat('a', 64),
                'itens' => [['descricao' => 'Café 500g', 'quantidade' => 10, 'custoUnitario' => 25]]],
            ['_id' => 'cn2', 'fornecedor' => 'Repetida', 'numeroNFe' => '00123', 'dataCompra' => '2026-11-28T00:00:00.000Z', 'itens' => [['descricao' => 'X', 'quantidade' => 1, 'custoUnitario' => 1]]],
        ]);

        File::put("{$this->pasta}/fotos/p1.webp", $this->webp());
        File::put("{$this->pasta}/fotos/p2.webp", 'isto não é imagem');
        File::put("{$this->pasta}/fotos/p3.webp", $this->webp());
        $this->ndjson('fotos.ndjson', [
            ['_id' => 'p1', 'ficha' => 'f1', 'ordem' => 0, 'tipo' => 'image/webp', 'arquivo' => 'fotos/p1.webp', 'createdAt' => null],
            ['_id' => 'p2', 'ficha' => 'f1', 'ordem' => 1, 'tipo' => 'image/webp', 'arquivo' => 'fotos/p2.webp', 'createdAt' => null],
            ['_id' => 'p3', 'ficha' => 'f2', 'ordem' => 0, 'tipo' => 'image/webp', 'arquivo' => 'fotos/p3.webp', 'createdAt' => '2026-10-01T10:00:00.000Z'],
        ]);

        File::put("{$this->pasta}/formulario.json", json_encode([
            '_id' => 'cadastro-produtos', 'revision' => 7, 'schemaVersion' => 2, 'titulo' => 'Ficha do Hiper', 'introducao' => 'Olá',
            'aviso' => '', 'fotosAtivas' => true, 'fotoHint' => '', 'observacaoAtiva' => true, 'observacaoTitulo' => 'Obs', 'observacaoHint' => '',
            'campos' => [['id' => 'razao', 'label' => 'Razão social', 'type' => 'text', 'required' => true, 'active' => true]],
            'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-06-01T00:00:00.000Z',
        ]));
    }

    private function importar(array $opcoes = [])
    {
        $this->travelTo(now()->setDate(2026, 12, 7));

        return $this->artisan('hiper:importar', ['pasta' => $this->pasta] + $opcoes);
    }

    private function linhas(string $tabela): int
    {
        return DB::table($tabela)->count();
    }

    public function test_importa_tudo_nas_tabelas_novas(): void
    {
        $this->importar()->assertSuccessful();

        $this->assertSame(2, Loja::count());
        $this->assertFalse(Loja::where('importado_de', 'l2')->sole()->ativa);
        $this->assertSame('2026-01-10', Loja::where('importado_de', 'l1')->sole()->created_at->toDateString());

        $c1 = CompraPadaria::where('importado_de', 'c1')->with('itens')->sole();
        $this->assertSame('123', $c1->numero_nfe);
        $this->assertSame('2026-11-10', $c1->data_compra->toDateString());
        $this->assertSame(382.0, $c1->valor_total);
        $this->assertSame('44555666000199', $c1->fornecedor_cnpj);
        $this->assertSame('FARINHA 25KG', $c1->itens[0]->produto_chave, 'O código de barras grudado na descrição sai da chave.');
        $this->assertSame('7891234567895', $c1->itens[0]->produto_gtin);

        $c2 = CompraPadaria::where('importado_de', 'c2')->sole();
        $this->assertNull($c2->numero_nfe);
        $this->assertSame('Outros', $c2->tipo_compra);
        $this->assertNull(CompraPadaria::where('importado_de', 'c3')->first(), 'Nota de loja desconhecida não entra.');

        $t = TransferenciaPadaria::with('itens')->sole();
        $this->assertSame('Reposição', $t->observacao);
        $this->assertCount(1, $t->itens);

        $f1 = FichaCadastro::where('origem_id', 'f1')->sole();
        $this->assertSame($this->carla->id, $f1->responsavel_id, 'O comprador casa pelo e-mail, sem diferenciar maiúsculas.');
        $this->assertSame(['validade' => '30 dias'], $f1->extras);
        $this->assertSame('pode', $f1->parecer);
        $this->assertSame('2026-12-01', $f1->created_at->toDateString());
        $this->assertDatabaseHas('ficha_comentarios', ['ficha_id' => $f1->id, 'user_id' => $this->carla->id, 'texto' => 'Pode cadastrar na seção de frios.']);

        $f2 = FichaCadastro::where('origem_id', 'f2')->sole();
        $this->assertNull($f2->responsavel_id);
        $this->assertSame('Pedro Sem Conta', $f2->tratado_por);
        $this->assertSame('', $f2->parecer, 'Ficha antiga, sem o campo parecer, entra sem parecer.');

        // Fotos: a válida da ficha aberta entra; a que não é imagem e a de prazo vencido, não.
        $fotos = FichaFoto::all();
        $this->assertCount(1, $fotos);
        $this->assertSame($f1->id, $fotos[0]->ficha_id);
        $this->assertNull($fotos[0]->prazo_desde);
        Storage::disk(FichaFoto::DISCO)->assertExists($fotos[0]->caminho);
        $this->assertSame($fotos[0]->tamanho, $f1->fresh()->bytes_fotos);

        // Campanha: acordo com plano, pagamentos (o estornado fica marcado) e a nota que o abate.
        $acordo = CampanhaAcordo::where('importado_de', str_repeat('a', 64))->sole();
        $this->assertSame($this->carla->id, $acordo->comprador_id);
        $this->assertNull($acordo->lancado_por_id, 'Pedro não tem conta aqui: fica só o nome.');
        $this->assertSame('17467515000107', $acordo->cnpj);
        $this->assertSame(2, $acordo->parcelas()->count());
        $this->assertNotNull($acordo->parcelas()->first()->recebido_em);
        $bonus = CampanhaPagamento::where('uuid', '11111111-1111-4111-8111-111111111111')->sole();
        $this->assertSame($acordo->parcelas()->orderBy('ordem')->get()[1]->id, $bonus->parcela_id);
        $this->assertNotNull(CampanhaPagamento::where('uuid', '22222222-2222-4222-8222-222222222222')->value('estornado_em'));
        $nota = CampanhaNota::where('importado_de', 'cn1')->sole();
        $this->assertSame($acordo->id, $nota->acordo_id);
        $this->assertEquals(300, $nota->valor_abatido);
        $this->assertNull(CampanhaNota::where('importado_de', 'cn2')->first(), 'A NF-e 123 já era da Padaria.');
        $posicao = PosicaoDoAcordo::lista(CampanhaAcordo::visiveis()->with(['parcelas', 'pagamentos'])->get());
        $this->assertCount(1, $posicao, 'O acordo excluído no Hiper vem escondido.');
        $this->assertEquals(0, $posicao[0]['saldo']);   // 1.000 − 300 (nota) − 500 (parcela) − 200 (bonificação)
        $this->assertNotNull(CampanhaAcordo::where('importado_de', str_repeat('b', 64))->value('excluido_em'));

        $form = FichaFormulario::sole();
        $this->assertSame(7, $form->revision);
        $this->assertSame('Ficha do Hiper', $form->config['titulo']);
        $this->assertArrayNotHasKey('_id', $form->config);
    }

    public function test_rodar_de_novo_nao_duplica_nada(): void
    {
        $this->importar()->assertSuccessful();
        $antes = [CompraPadaria::count(), $this->linhas('padaria_compra_itens'), Loja::count(), TransferenciaPadaria::count(), FichaCadastro::count(), FichaFoto::count(), $this->linhas('ficha_comentarios'),
            CampanhaAcordo::count(), $this->linhas('campanha_acordo_parcelas'), CampanhaPagamento::count(), CampanhaNota::count(), $this->linhas('campanha_nota_itens')];

        $this->importar()->assertSuccessful();

        $this->assertSame($antes, [CompraPadaria::count(), $this->linhas('padaria_compra_itens'), Loja::count(), TransferenciaPadaria::count(), FichaCadastro::count(), FichaFoto::count(), $this->linhas('ficha_comentarios'),
            CampanhaAcordo::count(), $this->linhas('campanha_acordo_parcelas'), CampanhaPagamento::count(), CampanhaNota::count(), $this->linhas('campanha_nota_itens')]);
    }

    public function test_simular_nao_grava_nada(): void
    {
        $this->importar(['--simular' => true])->assertSuccessful()->expectsOutputToContain('nada foi gravado');

        $this->assertSame(0, Loja::count());
        $this->assertSame(0, CompraPadaria::count());
        $this->assertSame(0, FichaCadastro::count());
        $this->assertSame(0, FichaFormulario::count());
        $this->assertSame(0, CampanhaAcordo::count());
        $this->assertSame(0, CampanhaNota::count());
        $this->assertSame([], Storage::disk(FichaFoto::DISCO)->allFiles());
    }

    public function test_nao_mexe_no_que_ja_existe_aqui(): void
    {
        $lojaDaqui = Loja::create(['codigo' => 1, 'nome' => 'Hiper Centro (daqui)', 'cnpj' => null, 'ativa' => true]);
        $fornecedor = Fornecedor::create(['nome' => 'MOINHO BOM TRIGO S/A', 'cnpj' => '44.555.666/0001-99']);
        $antes = $fornecedor->fresh()->getAttributes();
        $form = FichaFormulario::create(['revision' => 3, 'config' => ['titulo' => 'Daqui']]);
        $jaLancada = CompraPadaria::create(['loja_id' => $lojaDaqui->id, 'tipo_compra' => 'Para venda', 'fornecedor_nome' => 'X', 'numero_nfe' => '123', 'data_compra' => '2026-11-10', 'valor_total' => 1]);

        $this->importar()->assertSuccessful();

        $this->assertSame('Hiper Centro (daqui)', $lojaDaqui->fresh()->nome, 'Loja com o mesmo código é reaproveitada, sem mudar.');
        $this->assertNull($lojaDaqui->fresh()->importado_de);
        $this->assertSame(2, Loja::count());
        $this->assertSame($antes, $fornecedor->fresh()->getAttributes());
        $this->assertSame(1, Fornecedor::count(), 'Sem --criar-fornecedores, o cadastro de fornecedores não ganha linhas.');
        $this->assertNull(CompraPadaria::where('importado_de', 'c1')->first(), 'A NF-e 123 já existia aqui.');
        $this->assertSame(1, CompraPadaria::where('numero_nfe', '123')->count());
        $this->assertSame($jaLancada->id, CompraPadaria::where('numero_nfe', '123')->value('id'));
        $this->assertSame('Daqui', $form->fresh()->config['titulo']);
    }

    public function test_liga_ao_fornecedor_existente_e_so_cria_com_a_opcao(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'MOINHO BOM TRIGO S/A', 'cnpj' => '44.555.666/0001-99']);

        $this->importar()->assertSuccessful();
        $this->assertSame($fornecedor->id, CompraPadaria::where('importado_de', 'c1')->value('fornecedor_id'));
        $this->assertNull(CompraPadaria::where('importado_de', 'c2')->value('fornecedor_id'));
        $this->assertSame(1, Fornecedor::count());

        CompraPadaria::query()->delete();
        $this->importar(['--criar-fornecedores' => true])->assertSuccessful();
        $this->assertSame(2, Fornecedor::count());
        $this->assertSame('DISTRIBUIDORA NOVA', Fornecedor::find(CompraPadaria::where('importado_de', 'c2')->value('fornecedor_id'))->nome);
    }

    public function test_com_acessos_libera_as_areas_de_quem_tem_conta(): void
    {
        $this->importar()->assertSuccessful();
        $this->assertNull(UsuarioAcesso::where('user_id', $this->carla->id)->first(), 'Sem a opção, ninguém ganha área.');

        $this->importar(['--com-acessos' => true])->assertSuccessful();
        $acesso = UsuarioAcesso::where('user_id', $this->carla->id)->sole();
        $this->assertTrue($acesso->padaria);
        $this->assertTrue($acesso->cadastro);
        $this->assertSame('comprador', $acesso->perfil_cadastro);
        $this->assertSame(1, UsuarioAcesso::count());
    }

    public function test_catalogo_do_hiper_so_liga_ao_fornecedor_que_ja_existe(): void
    {
        // O nome no cadastro daqui é outro; só o CNPJ do catálogo do Hiper liga os dois.
        $daqui = Fornecedor::create(['nome' => 'DISTRIBUIDORA NOVA COMERCIO LTDA', 'cnpj' => '55.666.777/0001-88']);
        $this->ndjson('catalogo.ndjson', [
            ['_id' => 'cat1', 'nome' => 'Distribuidora Nova', 'documento' => '55.666.777/0001-88', 'tipoDocumento' => 'CNPJ'],
            ['_id' => 'cat2', 'nome' => 'Sem Documento', 'documento' => '', 'tipoDocumento' => 'Sem documento'],
        ]);

        $this->importar()->assertSuccessful();

        $this->assertSame($daqui->id, CompraPadaria::where('importado_de', 'c2')->value('fornecedor_id'));
        $this->assertSame(1, Fornecedor::count(), 'O catálogo não cria fornecedor.');
        $this->assertSame('', CompraPadaria::where('importado_de', 'c2')->value('fornecedor_cnpj'), 'A nota continua com o CNPJ que veio.');
    }

    public function test_historico_vira_arquivo_de_consulta_do_admin(): void
    {
        $this->ndjson('historico.ndjson', [
            ['_id' => 'log1', 'acao' => 'CRIAR_RECEBIVEL', 'entidade' => 'SupplierReceivable', 'entidadeId' => str_repeat('a', 64),
                'detalhes' => ['area' => 'aniversario', 'fornecedor' => 'Café Três Corações', 'valorInicialCentavos' => 100000],
                'usuarioNome' => 'Carla Compradora', 'usuarioEmail' => 'CARLA@empresa.test', 'criadoEm' => '2026-11-01T12:00:00.000Z'],
            ['_id' => 'log2', 'acao' => 'LOGIN', 'entidade' => 'User', 'detalhes' => ['email' => 'pedro@empresa.test'],
                'usuarioNome' => 'Pedro', 'usuarioEmail' => 'pedro@empresa.test', 'criadoEm' => '2026-11-02T09:00:00.000Z'],
        ]);

        $this->importar()->assertSuccessful();
        $this->importar()->assertSuccessful();

        $this->assertSame(2, \App\Models\HiperHistorico::count(), 'Rodar de novo não duplica.');
        $log = \App\Models\HiperHistorico::where('importado_de', 'log1')->sole();
        $this->assertSame($this->carla->id, $log->user_id);
        $this->assertSame('Café Três Corações', $log->detalhes['fornecedor']);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($this->carla)->get(route('hiper.historico'))->assertForbidden();
        $this->actingAs($admin)->get(route('hiper.historico'))->assertOk()
            ->assertInertia(fn($p) => $p->component('Hiper/Historico')->where('total', 2));
        $busca = $this->actingAs($admin)->getJson(route('hiper.historico.lista', ['q' => 'Três Corações']))->assertOk()->json();
        $this->assertSame(1, $busca['total']);
        $this->assertSame('CRIAR_RECEBIVEL', $busca['linhas'][0]['acao']);
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('hiper.historico.lista', ['acao' => 'LOGIN']))->json('total'));
    }

    public function test_conta_criada_depois_e_ligada_ao_rodar_de_novo(): void
    {
        $this->ndjson('historico.ndjson', [
            ['_id' => 'log9', 'acao' => 'LOGIN', 'entidade' => 'User', 'usuarioNome' => 'Pedro', 'usuarioEmail' => 'pedro@empresa.test', 'criadoEm' => '2026-11-02T09:00:00.000Z'],
        ]);
        $this->importar()->assertSuccessful();
        $f2 = FichaCadastro::where('origem_id', 'f2')->sole();
        $this->assertNull($f2->responsavel_id);

        // O admin cria a conta do Pedro (mesmo e-mail do Hiper) e roda a importação de novo.
        $pedro = User::factory()->create(['email' => 'pedro@empresa.test', 'role' => User::ROLE_PRE_LOTE]);
        $this->importar()->assertSuccessful();

        $this->assertSame($pedro->id, $f2->fresh()->responsavel_id);
        $this->assertSame($pedro->id, $f2->fresh()->tratado_por_id);
        $this->assertSame($pedro->id, CampanhaAcordo::where('importado_de', str_repeat('a', 64))->value('lancado_por_id'));
        $this->assertSame($this->carla->id, CampanhaAcordo::where('importado_de', str_repeat('a', 64))->value('comprador_id'), 'O que já estava ligado não muda.');
        $this->assertSame($pedro->id, CampanhaPagamento::where('uuid', '22222222-2222-4222-8222-222222222222')->value('registrado_por_id'));
        $this->assertSame($pedro->id, \App\Models\HiperHistorico::where('importado_de', 'log9')->value('user_id'));
        $this->assertSame(2, FichaCadastro::count(), 'Ligar não duplica nada.');
    }

    public function test_pasta_que_nao_e_exportacao(): void
    {
        File::put("{$this->pasta}/manifesto.json", json_encode(['formato' => 99]));

        $this->importar()->assertFailed();
        $this->assertSame(0, Loja::count());
    }

    // ─── hiper:conferir: a exportação contra o banco ─────────────────────────

    public function test_conferir_depois_de_importar_diz_que_esta_tudo_certo(): void
    {
        $this->importar()->assertSuccessful();

        // Os de fora têm motivo (loja inexistente, NF-e repetida, foto que não é
        // imagem, foto com prazo vencido) e não contam como falta.
        $this->artisan('hiper:conferir', ['pasta' => $this->pasta])
            ->expectsOutputToContain('Tudo conferido')
            ->assertSuccessful();
    }

    public function test_conferir_acusa_registro_que_falta(): void
    {
        $this->importar()->assertSuccessful();
        TransferenciaPadaria::query()->delete();

        $this->artisan('hiper:conferir', ['pasta' => $this->pasta])
            ->expectsOutputToContain('Transferências')
            ->assertFailed();
    }

    public function test_conferir_acusa_valor_que_nao_bate(): void
    {
        $this->importar()->assertSuccessful();
        CampanhaAcordo::where('importado_de', str_repeat('a', 64))->update(['valor' => 999.99]);

        $this->artisan('hiper:conferir', ['pasta' => $this->pasta])->assertFailed();
    }

    public function test_conferir_antes_de_importar_acusa_tudo_e_nao_grava_nada(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7));
        $this->artisan('hiper:conferir', ['pasta' => $this->pasta])->assertFailed();
        $this->assertSame(0, Loja::count());
    }

    // ─── Contas pelo nome e as telas que a pessoa usava no Hiper ─────────────

    public function test_sem_email_igual_liga_pelo_nome_e_da_as_telas_do_hiper(): void
    {
        // Pedro do Hiper (pedro@empresa.test) aqui tem outro e-mail e o nome completo
        $pedro = User::factory()->create(['name' => 'Pedro Sem Conta da Silva', 'email' => 'pedro.silva@empresa.test', 'role' => User::ROLE_PRE_LOTE]);

        $this->importar(['--com-acessos' => true])
            ->expectsOutputToContain('Ligado pelo nome: Pedro Sem Conta')
            ->assertSuccessful();

        $pedro = $pedro->fresh();
        $ficha = FichaCadastro::where('origem_id', 'f2')->sole();
        $this->assertSame($pedro->id, $ficha->responsavel_id);
        $this->assertSame($pedro->id, $ficha->tratado_por_id);
        $this->assertSame('Pré-lote + Cadastro', $pedro->perfilDeAcesso()->nome);
        $this->assertTrue($pedro->podeUsarCadastro());
        $this->assertTrue($pedro->podeVerFila(), 'continua com o que já tinha');
        $this->assertFalse($pedro->ehCompradorDoCadastro(), 'no Hiper era auxiliar');

        // A Carla (mesmo e-mail) era compradora com Padaria e Cadastro
        $carla = $this->carla->fresh();
        $this->assertSame('Compras + Padaria + Cadastro', $carla->perfilDeAcesso()->nome);
        $this->assertTrue($carla->ehCompradorDoCadastro());
        $this->assertTrue($carla->podeUsarPadaria());
    }

    public function test_nome_com_duvida_nao_liga(): void
    {
        User::factory()->create(['name' => 'Pedro Sem Conta Alves', 'email' => 'p1@empresa.test']);
        User::factory()->create(['name' => 'Pedro Sem Conta Borges', 'email' => 'p2@empresa.test']);

        $this->importar(['--com-acessos' => true])
            ->expectsOutputToContain('Sem conta aqui')
            ->assertSuccessful();

        $this->assertNull(FichaCadastro::where('origem_id', 'f2')->value('responsavel_id'));
    }

    public function test_rodar_de_novo_nao_troca_o_perfil_de_novo(): void
    {
        $this->importar(['--com-acessos' => true])->assertSuccessful();
        $perfis = PerfilAcesso::count();
        $this->importar(['--com-acessos' => true])->assertSuccessful();

        $this->assertSame($perfis, PerfilAcesso::count());
        $this->assertSame('Compras + Padaria + Cadastro', $this->carla->fresh()->perfilDeAcesso()->nome);
    }

    // ─── Fornecedor nas duas listas da campanha: vale o do Hiper ─────────────

    private function atendidoDoCafe(): CampanhaAtendimento
    {
        return CampanhaAtendimento::create([
            'user_id' => $this->carla->id, 'fornecedor' => 'CAFE TRES CORACOES', 'chave' => CampanhaFornecedor::chaveDe('Café Três Corações'),
            'faturamento' => null, 'investimento' => 800, 'pago' => 0,
        ]);
    }

    public function test_atendidos_antes_do_hiper_a_copia_fica_escondida(): void
    {
        $this->atendidoDoCafe();
        $this->artisan('campanha:trazer-atendidos')->assertSuccessful();
        $this->importar()->assertSuccessful();

        $copia = CampanhaAcordo::whereNotNull('atendimento_id')->sole();
        $doHiper = CampanhaAcordo::where('importado_de', str_repeat('a', 64))->sole();
        $this->assertNotNull($copia->excluido_em, 'a cópia da lista de atendidos fica escondida');
        $this->assertStringContainsString('vale o acordo de lá', $copia->observacoes);
        $this->assertNull($doHiper->excluido_em);
        $this->assertSame(1, CampanhaAcordo::visiveis()->where('chave', $doHiper->chave)->count());
        $this->assertSame(1, CampanhaAtendimento::count(), 'a lista original não muda');
    }

    public function test_hiper_antes_dos_atendidos_a_copia_ja_nasce_escondida(): void
    {
        $this->atendidoDoCafe();
        $this->importar()->assertSuccessful();
        $this->artisan('campanha:trazer-atendidos')->assertSuccessful();

        $this->assertNotNull(CampanhaAcordo::whereNotNull('atendimento_id')->sole()->excluido_em);
        $this->assertSame(1, CampanhaAcordo::visiveis()->where('chave', CampanhaFornecedor::chaveDe('Café Três Corações'))->count());
    }

    public function test_planilha_dos_repetidos_e_a_troca_de_qual_vale(): void
    {
        $this->atendidoDoCafe();
        $this->artisan('campanha:trazer-atendidos')->assertSuccessful();
        $this->importar()->assertSuccessful();

        $csv = "{$this->pasta}/repetidos.csv";
        $this->artisan('campanha:repetidos', ['--csv' => $csv])->assertSuccessful();
        $linhas = array_map(fn ($l) => str_getcsv($l, ';'), file($csv, FILE_IGNORE_NEW_LINES));
        $this->assertCount(2, $linhas); // cabeçalho + o café
        $this->assertSame('CAFE TRES CORACOES', $linhas[1][0]);
        $this->assertSame('800,00', $linhas[1][3]);
        $this->assertSame('1.000,00', $linhas[1][7]);

        // Valer o da lista do André; e a importação de novo não desfaz a escolha
        $copia = CampanhaAcordo::whereNotNull('atendimento_id')->sole();
        $this->artisan('campanha:repetidos', ['--valer-o-dos-atendidos' => $copia->id])->assertSuccessful();
        $this->importar()->assertSuccessful();

        $this->assertNull($copia->fresh()->excluido_em);
        $this->assertNotNull(CampanhaAcordo::where('importado_de', str_repeat('a', 64))->sole()->excluido_em);

        // E dá para voltar
        $this->artisan('campanha:repetidos', ['--valer-o-do-hiper' => CampanhaAcordo::where('importado_de', str_repeat('a', 64))->value('id')])->assertSuccessful();
        $this->assertNotNull($copia->fresh()->excluido_em);
    }
}
