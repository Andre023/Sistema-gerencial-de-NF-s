<?php

namespace Tests\Feature;

use App\Models\CompraPadaria;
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
            ['_id' => 'f2', 'razao' => 'Doces Lua', 'descricao' => 'Bala 1kg', 'status' => 'cadastrado', 'parecer' => '', 'responsavel' => 'u2',
                'tratadoPor' => 'Pedro Sem Conta', 'tratadoPorId' => 'u2', 'tratadoEm' => '2026-10-01T10:00:00.000Z', 'qtdFotos' => 1,
                'createdAt' => '2026-09-20T12:00:00.000Z', 'updatedAt' => '2026-10-01T10:00:00.000Z'],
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

        // Fotos: a válida da ficha aberta entra; a que não é imagem e a de prazo vencido, não.
        $fotos = FichaFoto::all();
        $this->assertCount(1, $fotos);
        $this->assertSame($f1->id, $fotos[0]->ficha_id);
        $this->assertNull($fotos[0]->prazo_desde);
        Storage::disk(FichaFoto::DISCO)->assertExists($fotos[0]->caminho);
        $this->assertSame($fotos[0]->tamanho, $f1->fresh()->bytes_fotos);

        $form = FichaFormulario::sole();
        $this->assertSame(7, $form->revision);
        $this->assertSame('Ficha do Hiper', $form->config['titulo']);
        $this->assertArrayNotHasKey('_id', $form->config);
    }

    public function test_rodar_de_novo_nao_duplica_nada(): void
    {
        $this->importar()->assertSuccessful();
        $antes = [CompraPadaria::count(), $this->linhas('padaria_compra_itens'), Loja::count(), TransferenciaPadaria::count(), FichaCadastro::count(), FichaFoto::count(), $this->linhas('ficha_comentarios')];

        $this->importar()->assertSuccessful();

        $this->assertSame($antes, [CompraPadaria::count(), $this->linhas('padaria_compra_itens'), Loja::count(), TransferenciaPadaria::count(), FichaCadastro::count(), FichaFoto::count(), $this->linhas('ficha_comentarios')]);
    }

    public function test_simular_nao_grava_nada(): void
    {
        $this->importar(['--simular' => true])->assertSuccessful()->expectsOutputToContain('nada foi gravado');

        $this->assertSame(0, Loja::count());
        $this->assertSame(0, CompraPadaria::count());
        $this->assertSame(0, FichaCadastro::count());
        $this->assertSame(0, FichaFormulario::count());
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

    public function test_pasta_que_nao_e_exportacao(): void
    {
        File::put("{$this->pasta}/manifesto.json", json_encode(['formato' => 99]));

        $this->importar()->assertFailed();
        $this->assertSame(0, Loja::count());
    }
}
