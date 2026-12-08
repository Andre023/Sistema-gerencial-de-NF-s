<?php

namespace Tests\Feature;

use App\Models\CompraPadaria;
use App\Models\Fornecedor;
use App\Models\Loja;
use App\Models\TransferenciaPadaria;
use App\Models\User;
use App\Models\UsuarioAcesso;
use App\Support\Padaria\ProdutoPadaria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Padaria — as compras que vieram do Hiper Compras.
 *
 * Cobre quem entra, o lançamento da nota (NF-e repetida, validações, total),
 * a ligação com o cadastro de fornecedores do sistema (sem nunca alterar um
 * fornecedor que já existe), o histórico do admin, as consultas (resumo,
 * relatório paginado, curva ABC, uso e consumo, comparador, sugestões), o
 * Excel, as lojas e as transferências.
 */
class PadariaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $padeira;
    private User $semArea;
    private Loja $loja;
    private Loja $outraLoja;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin   = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->padeira = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        UsuarioAcesso::create(['user_id' => $this->padeira->id, 'padaria' => true]);
        $this->padeira = $this->padeira->fresh();
        $this->semArea = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->loja      = Loja::create(['codigo' => 1, 'nome' => 'Hiper Centro', 'cnpj' => '11222333000181', 'ativa' => true]);
        $this->outraLoja = Loja::create(['codigo' => 2, 'nome' => 'Hiper Bairro', 'cnpj' => null, 'ativa' => true]);
    }

    /** Uma nota como a tela manda. */
    private function nota(array $extra = []): array
    {
        return array_merge([
            'numeroNFe' => '1234', 'dataCompra' => '2026-11-10', 'fornecedor' => 'Moinho Bom Trigo Ltda',
            'cnpjFornecedor' => '44.555.666/0001-99', 'cnpjDestinatario' => '11.222.333/0001-81',
            'lojaDestino' => $this->loja->id, 'tipoCompra' => 'Para venda',
            'itens' => [
                ['descricao' => 'Farinha de trigo 25kg', 'quantidade' => 4, 'custoUnitario' => 95.5, 'gtin' => '7891234567895', 'referenciaFornecedor' => 'FT25'],
                ['descricao' => 'Fermento biologico 500g', 'quantidade' => 10, 'custoUnitario' => 8.2, 'gtin' => '', 'referenciaFornecedor' => ''],
            ],
        ], $extra);
    }

    private function lancar(array $extra = [], ?User $quem = null)
    {
        return $this->actingAs($quem ?? $this->padeira)->postJson(route('padaria.compras.store'), $this->nota($extra));
    }

    /** Grava direto (sem passar pela tela) uma nota com um item. */
    private function compra(string $numero, string $data, string $descricao, float $qtd, float $custo, string $tipo = 'Para venda', string $fornecedor = 'Fornecedor A', string $gtin = ''): CompraPadaria
    {
        $c = CompraPadaria::create([
            'loja_id' => $this->loja->id, 'tipo_compra' => $tipo, 'fornecedor_nome' => $fornecedor, 'fornecedor_cnpj' => '',
            'cnpj_destinatario' => '', 'numero_nfe' => $numero, 'data_compra' => $data, 'valor_total' => round($qtd * $custo, 2),
        ]);
        $c->itens()->create(['ordem' => 0, 'descricao' => $descricao, 'quantidade' => $qtd, 'custo_unitario' => $custo, 'gtin' => $gtin, 'referencia_fornecedor' => '']);

        return $c;
    }

    // ─── Quem entra ──────────────────────────────────────────────────────────

    public function test_so_quem_tem_a_area_entra_na_padaria(): void
    {
        $this->actingAs($this->semArea)->get(route('padaria.inicio'))->assertForbidden();
        $this->actingAs($this->semArea)->postJson(route('padaria.compras.store'), $this->nota())->assertForbidden();

        $this->actingAs($this->padeira)->get(route('padaria.inicio'))->assertOk()
            ->assertInertia(fn($p) => $p->component('Padaria/Inicio')->where('auth.can.usarPadaria', true)->where('auth.can.gerenciarPadaria', false));
        $this->actingAs($this->admin)->get(route('padaria.inicio'))->assertOk()
            ->assertInertia(fn($p) => $p->where('auth.can.gerenciarPadaria', true));
    }

    public function test_visitante_nao_entra_mesmo_com_a_area_marcada(): void
    {
        $visitante = User::factory()->create(['role' => User::ROLE_VISITANTE]);
        UsuarioAcesso::create(['user_id' => $visitante->id, 'padaria' => true]);

        $this->actingAs($visitante->fresh())->get(route('padaria.inicio'))->assertForbidden();
    }

    public function test_todas_as_telas_abrem_para_o_admin(): void
    {
        $compra = $this->compra('77', '2026-11-01', 'Acucar 5kg', 2, 20);
        foreach (['padaria.inicio', 'padaria.relatorios', 'padaria.fornecedores', 'padaria.uso-consumo', 'padaria.comparador',
            'padaria.curva-abc', 'padaria.compras.nova', 'padaria.compras.historico', 'padaria.lojas', 'padaria.transferencias'] as $rota) {
            $this->actingAs($this->admin)->get(route($rota))->assertOk();
        }
        $this->actingAs($this->admin)->get(route('padaria.compras.editar', $compra))->assertOk()
            ->assertInertia(fn($p) => $p->component('Padaria/Compra')->where('compra.numeroNFe', '77')->has('compra.itens', 1));
    }

    // ─── Lançar a nota ───────────────────────────────────────────────────────

    public function test_lanca_a_nota_com_itens_e_total_calculado_no_servidor(): void
    {
        $this->lancar()->assertCreated()->assertJsonPath('numeroNFe', '1234')->assertJsonPath('custoTotalCompra', 464);

        $compra = CompraPadaria::with('itens')->sole();
        $this->assertSame(464.0, $compra->valor_total); // 4 × 95,50 + 10 × 8,20
        $this->assertSame($this->padeira->id, $compra->criado_por);
        $this->assertSame('44555666000199', $compra->fornecedor_cnpj);
        $this->assertSame('11222333000181', $compra->cnpj_destinatario);
        $this->assertCount(2, $compra->itens);
        $this->assertSame(ProdutoPadaria::chave('Farinha de trigo 25kg'), $compra->itens[0]->produto_chave);
        $this->assertSame('7891234567895', $compra->itens[0]->produto_gtin);
    }

    public function test_nfe_repetida_e_recusada_mesmo_com_zeros_a_esquerda(): void
    {
        $this->lancar(['numeroNFe' => '1234'])->assertCreated();
        $this->lancar(['numeroNFe' => '0001234'])->assertStatus(409)->assertJsonPath('message', fn($m) => str_contains($m, '1234'));

        $this->assertSame(1, CompraPadaria::count());
        $this->actingAs($this->padeira)->getJson(route('padaria.compras.existe', ['numero' => '001234']))->assertExactJson(['existe' => true]);
        $this->actingAs($this->padeira)->getJson(route('padaria.compras.existe', ['numero' => '999']))->assertExactJson(['existe' => false]);
    }

    public function test_validacoes_da_nota(): void
    {
        $this->lancar(['numeroNFe' => '1234567890'])->assertUnprocessable()->assertJsonValidationErrors('numeroNFe');
        $this->lancar(['numeroNFe' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('numeroNFe');
        $this->lancar(['cnpjFornecedor' => '123'])->assertUnprocessable()->assertJsonValidationErrors('cnpjFornecedor');
        $this->lancar(['lojaDestino' => 9999])->assertUnprocessable()->assertJsonValidationErrors('lojaDestino');
        $this->lancar(['tipoCompra' => 'Campanha'])->assertUnprocessable()->assertJsonValidationErrors('tipoCompra');
        $this->lancar(['itens' => []])->assertUnprocessable()->assertJsonValidationErrors('itens');
        $this->lancar(['itens' => [['descricao' => 'X', 'quantidade' => 0, 'custoUnitario' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('itens.0.quantidade');

        $this->assertSame(0, CompraPadaria::count());
        $this->assertSame(0, Fornecedor::count(), 'Nota recusada não pode criar fornecedor.');
    }

    // ─── Fornecedor: o cadastro do sistema ───────────────────────────────────

    public function test_acha_o_fornecedor_pelo_cnpj_com_pontuacao_e_nao_altera_nada_nele(): void
    {
        $existente = Fornecedor::create(['nome' => 'MOINHO BOM TRIGO S/A', 'cnpj' => '44.555.666/0001-99', 'prioridade' => true]);
        $antes = $existente->fresh()->getAttributes();

        $this->lancar(['fornecedor' => 'Moinho Bom Trigo Ltda (nome da DANFE)'])->assertCreated();

        $this->assertSame(1, Fornecedor::count());
        $this->assertSame($existente->id, CompraPadaria::sole()->fornecedor_id);
        $this->assertSame('Moinho Bom Trigo Ltda (nome da DANFE)', CompraPadaria::sole()->fornecedor_nome);
        $this->assertSame($antes, $existente->fresh()->getAttributes(), 'O fornecedor existente não pode mudar.');
    }

    public function test_acha_pelo_nome_sem_diferenciar_maiusculas_e_usa_a_matriz(): void
    {
        $matriz = Fornecedor::create(['nome' => 'DISTRIBUIDORA SOL', 'cnpj' => '10.000.000/0001-00']);
        $filial = Fornecedor::create(['nome' => 'DISTRIBUIDORA SOL FILIAL', 'cnpj' => null, 'matriz_id' => $matriz->id]);

        $this->lancar(['fornecedor' => 'Distribuidora Sol Filial', 'cnpjFornecedor' => ''])->assertCreated();

        $this->assertSame(2, Fornecedor::count());
        $this->assertSame($matriz->id, CompraPadaria::sole()->fornecedor_id, 'A nota da filial vai para a matriz, como na fila de notas.');
        $this->assertSame($matriz->id, $filial->fresh()->matriz_id);
    }

    public function test_fornecedor_novo_entra_no_cadastro_no_formato_do_sistema(): void
    {
        $this->lancar(['fornecedor' => 'Laticínios Serra Azul', 'cnpjFornecedor' => '12345678000195'])->assertCreated();

        $novo = Fornecedor::sole();
        $this->assertSame('LATICÍNIOS SERRA AZUL', $novo->nome);
        $this->assertSame('12.345.678/0001-95', $novo->cnpj);
        $this->assertSame($novo->id, CompraPadaria::sole()->fornecedor_id);

        // A segunda nota do mesmo fornecedor reaproveita o cadastro.
        $this->lancar(['numeroNFe' => '5555', 'fornecedor' => 'Laticinios Serra Azul Ltda', 'cnpjFornecedor' => '12.345.678/0001-95'])->assertCreated();
        $this->assertSame(1, Fornecedor::count());
    }

    public function test_sugestoes_de_fornecedor_mostram_a_matriz_e_acham_pelo_cnpj(): void
    {
        $matriz = Fornecedor::create(['nome' => 'PANIFICADORA ESTRELA', 'cnpj' => '22.333.444/0001-55']);
        Fornecedor::create(['nome' => 'ESTRELA FILIAL NORTE', 'cnpj' => null, 'matriz_id' => $matriz->id]);

        $porNomeDaFilial = $this->actingAs($this->padeira)->getJson(route('padaria.compras.sugestoes', ['tipo' => 'fornecedor', 'q' => 'filial norte']))->assertOk()->json();
        $this->assertSame(['PANIFICADORA ESTRELA'], array_column($porNomeDaFilial, 'fornecedor'));

        $porCnpj = $this->actingAs($this->padeira)->getJson(route('padaria.compras.sugestoes', ['tipo' => 'fornecedor', 'q' => '333444']))->assertOk()->json();
        $this->assertSame('PANIFICADORA ESTRELA', $porCnpj[0]['fornecedor']);

        $this->actingAs($this->padeira)->getJson(route('padaria.compras.sugestoes', ['tipo' => 'outro', 'q' => 'x']))->assertUnprocessable();
    }

    // ─── Histórico (admin): consultar, editar, excluir ───────────────────────

    public function test_historico_editar_e_excluir_sao_do_admin(): void
    {
        $this->lancar()->assertCreated();
        $compra = CompraPadaria::sole();

        $this->actingAs($this->padeira)->get(route('padaria.compras.historico'))->assertForbidden();
        $this->actingAs($this->padeira)->getJson(route('padaria.compras.lista'))->assertForbidden();
        $this->actingAs($this->padeira)->get(route('padaria.compras.editar', $compra))->assertForbidden();
        $this->actingAs($this->padeira)->putJson(route('padaria.compras.update', $compra), $this->nota())->assertForbidden();
        $this->actingAs($this->padeira)->deleteJson(route('padaria.compras.destroy', $compra))->assertForbidden();
        $this->assertSame(1, CompraPadaria::count());

        $this->actingAs($this->admin)->putJson(route('padaria.compras.update', $compra), $this->nota([
            'itens' => [['descricao' => 'Farinha integral 5kg', 'quantidade' => 3, 'custoUnitario' => 30]],
        ]))->assertOk()->assertJsonPath('custoTotalCompra', 90)->assertJsonCount(1, 'itens');

        $this->actingAs($this->admin)->deleteJson(route('padaria.compras.destroy', $compra))->assertOk();
        $this->assertSame(0, CompraPadaria::count());
        $this->assertDatabaseCount('padaria_compra_itens', 0);
    }

    public function test_editar_nao_aceita_numero_de_outra_nota(): void
    {
        $this->lancar(['numeroNFe' => '10'])->assertCreated();
        $this->lancar(['numeroNFe' => '20'])->assertCreated();
        $segunda = CompraPadaria::where('numero_nfe', '20')->sole();

        $this->actingAs($this->admin)->putJson(route('padaria.compras.update', $segunda), $this->nota(['numeroNFe' => '10']))->assertStatus(409);
        $this->actingAs($this->admin)->putJson(route('padaria.compras.update', $segunda), $this->nota(['numeroNFe' => '20']))->assertOk();
    }

    public function test_lista_do_historico_filtra_por_produto_loja_e_periodo(): void
    {
        $this->compra('1', '2026-10-01', 'Farinha de trigo 25kg', 1, 100);
        $this->compra('2', '2026-11-01', 'Acucar refinado 5kg', 2, 20);
        $c3 = $this->compra('3', '2026-11-15', 'Farinha de trigo 25kg', 1, 110);
        $c3->update(['loja_id' => $this->outraLoja->id]);

        $lista = fn(array $f) => $this->actingAs($this->admin)->getJson(route('padaria.compras.lista', $f))->assertOk()->json();

        $this->assertSame(3, $lista([])['total']);
        $this->assertSame(['3', '1'], array_column($lista(['q' => 'trigo farinha'])['rows'], 'numeroNFe'));
        $this->assertSame(['3'], array_column($lista(['loja' => $this->outraLoja->id])['rows'], 'numeroNFe'));
        $periodo = $lista(['inicio' => '2026-11-01', 'fim' => '2026-11-30']);
        $this->assertSame(2, $periodo['total']);
        $this->assertEqualsWithDelta(150.0, $periodo['amount'], 0.001);

        $this->actingAs($this->admin)->getJson(route('padaria.compras.show', $c3))->assertOk()->assertJsonPath('itens.0.descricao', 'Farinha de trigo 25kg');
    }

    // ─── Consultas ───────────────────────────────────────────────────────────

    public function test_resumo_do_mes_compara_com_o_mes_anterior(): void
    {
        $this->compra('1', '2026-10-20', 'Item', 1, 50);
        $this->compra('2', '2026-11-03', 'Item', 1, 100, fornecedor: 'Fornecedor B');
        $this->compra('3', '2026-11-25', 'Item', 1, 200);

        $r = $this->actingAs($this->padeira)->getJson(route('padaria.resumo', ['periodo' => 'mes', 'ano' => 2026, 'mes' => 11]))->assertOk()->json();
        $this->assertEqualsWithDelta(300.0, $r['total'], 0.001);
        $this->assertSame(2, $r['count']);
        $this->assertSame(2, $r['supplierCount']);
        $this->assertEqualsWithDelta(50.0, $r['previousTotal'], 0.001);
        $this->assertSame('dia', $r['seriesGranularity']);
        $this->assertSame(['2026-11-03', '2026-11-25'], array_column($r['days'], '_id'));

        $todos = $this->actingAs($this->padeira)->getJson(route('padaria.resumo', ['periodo' => 'todos']))->assertOk()->json();
        $this->assertSame(['2026-10', '2026-11'], array_column($todos['days'], '_id'));

        $this->actingAs($this->padeira)->getJson(route('padaria.resumo', ['periodo' => 'semana']))->assertUnprocessable();
        $this->actingAs($this->padeira)->getJson(route('padaria.resumo', ['periodo' => 'intervalo', 'inicio' => '2026-11-01']))->assertUnprocessable();
    }

    public function test_relatorio_traz_as_notas_com_itens_e_o_cursor_da_proxima_pagina(): void
    {
        $velha = $this->compra('1', '2026-10-01', 'Farinha', 1, 100);
        $nova  = $this->compra('2', '2026-11-01', 'Acucar', 2, 20);

        $pagina = $this->actingAs($this->padeira)->getJson(route('padaria.relatorio'))->assertOk()->json();
        $this->assertSame([$nova->id, $velha->id], array_column($pagina['rows'], 'id'));
        $this->assertNull($pagina['nextCursor']);
        $this->assertSame('Hiper Centro', $pagina['rows'][0]['lojaDestino']['nome']);
        $this->assertSame('Acucar', $pagina['rows'][0]['itens'][0]['descricao']);
        $this->assertSame('DESC:ACUCAR', $pagina['rows'][0]['itens'][0]['chaveProduto']);

        // Depois do cursor da nota nova, só vem a antiga.
        $depois = $this->actingAs($this->padeira)->getJson(route('padaria.relatorio', ['depoisData' => '2026-11-01', 'depoisId' => $nova->id]))->json();
        $this->assertSame([$velha->id], array_column($depois['rows'], 'id'));

        $this->actingAs($this->padeira)->getJson(route('padaria.relatorio', ['depoisData' => 'ontem', 'depoisId' => 1]))->assertUnprocessable();
    }

    public function test_curva_abc_classifica_pelo_gasto_acumulado(): void
    {
        $this->compra('1', '2026-11-01', 'Produto A', 1, 700);
        $this->compra('2', '2026-11-02', 'Produto B', 1, 150);
        $this->compra('3', '2026-11-03', 'Produto C', 1, 100);
        $this->compra('4', '2026-11-04', 'Produto D', 1, 50);
        $this->compra('5', '2026-11-05', 'Produto sem valor', 3, 0);

        $r = $this->actingAs($this->padeira)->getJson(route('padaria.curva-abc.dados'))->assertOk()->json();

        $this->assertEqualsWithDelta(1000.0, $r['totalGastoGeral'], 0.001);
        $this->assertSame(['Produto A', 'Produto B', 'Produto C', 'Produto D'], array_column($r['curvaABC'], 'descricao'));
        // Antes de cada um: 0% (A), 70% (A), 85% (B), 95% (C).
        $this->assertSame(['A', 'A', 'B', 'C'], array_column($r['curvaABC'], 'classe'));
        $this->assertEqualsWithDelta(100.0, end($r['curvaABC'])['percentualAcumulado'], 0.001);
    }

    public function test_o_mesmo_produto_com_codigos_de_barras_diferentes_vira_dois(): void
    {
        $this->compra('1', '2026-11-01', 'Leite integral 1L', 10, 5, gtin: '7891000100103');
        $this->compra('2', '2026-11-02', 'LEITE INTEGRAL 1L', 10, 6, gtin: '7896005800010');
        $this->compra('3', '2026-11-03', 'Manteiga 200g', 5, 10);
        $this->compra('4', '2026-11-04', 'manteiga  200G', 5, 12);

        $curva = collect($this->actingAs($this->padeira)->getJson(route('padaria.curva-abc.dados'))->json('curvaABC'));

        $this->assertEqualsCanonicalizing(
            ['DESC:LEITE INTEGRAL 1L|GTIN:7891000100103', 'DESC:LEITE INTEGRAL 1L|GTIN:7896005800010', 'DESC:MANTEIGA 200G'],
            $curva->pluck('chaveProduto')->all(),
        );
        $this->assertEqualsWithDelta(110.0, $curva->firstWhere('chaveProduto', 'DESC:MANTEIGA 200G')['totalGasto'], 0.001);
    }

    public function test_uso_e_consumo_so_traz_notas_desse_tipo(): void
    {
        $this->compra('1', '2026-11-01', 'Detergente 5L', 2, 30, tipo: 'Uso e consumo');
        $this->compra('2', '2026-11-05', 'Detergente 5L', 1, 32, tipo: 'Uso e consumo', fornecedor: 'Fornecedor B');
        $this->compra('3', '2026-11-02', 'Farinha', 1, 100);

        $r = $this->actingAs($this->padeira)->getJson(route('padaria.uso-consumo.dados'))->assertOk()->json();

        $this->assertCount(1, $r);
        $this->assertSame('Detergente 5L', $r[0]['descricao']);
        $this->assertEqualsWithDelta(92.0, $r[0]['gastoTotal'], 0.001);
        $this->assertSame(2, $r[0]['vezesComprado']);
        $this->assertSame('2026-11-05', $r[0]['ultimaCompra']);
        $this->assertEqualsCanonicalizing(['Fornecedor A', 'Fornecedor B'], $r[0]['fornecedores']);
    }

    public function test_comparador_e_sugestoes_de_produto(): void
    {
        $this->compra('1', '2026-10-01', 'Farinha de trigo 25kg', 1, 100, fornecedor: 'Moinho A');
        $this->compra('2', '2026-11-01', 'Farinha de trigo 25kg', 1, 90, fornecedor: 'Moinho B');
        $this->compra('3', '2026-11-02', 'Farinha de milho 1kg', 1, 7, fornecedor: 'Moinho B');

        $sugestoes = $this->actingAs($this->padeira)->getJson(route('padaria.compras.sugestoes', ['tipo' => 'produto', 'q' => 'farinha trigo']))->assertOk()->json();
        $this->assertSame('Farinha de trigo 25kg', $sugestoes[0]['descricao']);
        $this->assertSame('DESC:FARINHA DE TRIGO 25KG', $sugestoes[0]['chaveProduto']);

        $historico = $this->actingAs($this->padeira)->getJson(route('padaria.comparador.dados', ['q' => 'farinha', 'chave' => $sugestoes[0]['chaveProduto']]))->assertOk()->json();
        $this->assertCount(2, $historico);
        $this->assertEqualsCanonicalizing(['Moinho A', 'Moinho B'], array_column($historico, 'fornecedor'));

        $semChave = $this->actingAs($this->padeira)->getJson(route('padaria.comparador.dados', ['q' => 'farinha']))->json();
        $this->assertCount(3, $semChave, 'Só com o texto vem tudo o que bate; a tela avisa que são produtos diferentes.');
    }

    public function test_excel_do_relatorio(): void
    {
        $resposta = $this->actingAs($this->padeira)->post(route('padaria.exportar.excel'), [
            'titulo' => 'Compras por nota',
            'colunas' => [['key' => 'numeroNFe', 'label' => 'NF-e'], ['key' => 'custoTotalCompra', 'label' => 'Total']],
            'linhas' => [['123', 10.5], ['124', 7]],
        ]);

        $resposta->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('Compras-por-nota.xlsx', $resposta->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $resposta->getContent());

        $this->actingAs($this->padeira)->postJson(route('padaria.exportar.excel'), ['titulo' => 'X', 'colunas' => [], 'linhas' => []])->assertUnprocessable();

        $grande = ['titulo' => 'X', 'colunas' => [['key' => 'a', 'label' => 'A']], 'linhas' => array_fill(0, 30001, [1])];
        $this->actingAs($this->padeira)->postJson(route('padaria.exportar.excel'), $grande)
            ->assertUnprocessable()->assertJsonPath('errors.linhas.0', 'O Excel aceita até 30.000 linhas por vez. Filtre por período e baixe em partes.');
    }

    // ─── Lojas ───────────────────────────────────────────────────────────────

    public function test_lojas_cadastrar_editar_e_desativar(): void
    {
        $nova = $this->actingAs($this->padeira)->postJson(route('padaria.lojas.store'), ['nome' => 'Hiper Praia', 'codigo' => 3, 'cnpj' => '55.666.777/0001-88'])
            ->assertCreated()->assertJsonPath('cnpj', '55666777000188')->json();

        $this->actingAs($this->padeira)->postJson(route('padaria.lojas.store'), ['nome' => 'Hiper Praia', 'codigo' => 4])->assertJsonValidationErrors('nome');
        $this->actingAs($this->padeira)->postJson(route('padaria.lojas.store'), ['nome' => 'Outra', 'codigo' => 3])->assertJsonValidationErrors('codigo');
        $this->actingAs($this->padeira)->postJson(route('padaria.lojas.store'), ['nome' => 'Outra', 'codigo' => 5, 'cnpj' => '123'])->assertJsonValidationErrors('cnpj');

        $this->actingAs($this->padeira)->putJson(route('padaria.lojas.update', $nova['id']), ['nome' => 'Hiper Praia Nova', 'codigo' => 3, 'cnpj' => ''])
            ->assertOk()->assertJsonPath('nome', 'Hiper Praia Nova')->assertJsonPath('cnpj', '');
        $this->actingAs($this->padeira)->patchJson(route('padaria.lojas.alternar', $nova['id']))->assertOk()->assertJsonPath('ativa', false);

        $this->actingAs($this->semArea)->postJson(route('padaria.lojas.store'), ['nome' => 'X', 'codigo' => 9])->assertForbidden();
    }

    public function test_loja_com_compra_ou_transferencia_nao_e_apagada(): void
    {
        $this->compra('1', '2026-11-01', 'Item', 1, 10);
        $this->actingAs($this->padeira)->deleteJson(route('padaria.lojas.destroy', $this->loja))->assertUnprocessable();

        $vazia = Loja::create(['codigo' => 7, 'nome' => 'Sem uso', 'ativa' => true]);
        TransferenciaPadaria::create(['loja_origem_id' => $this->outraLoja->id, 'loja_destino_id' => $vazia->id, 'data_transferencia' => '2026-11-01']);
        $this->actingAs($this->padeira)->deleteJson(route('padaria.lojas.destroy', $vazia))->assertUnprocessable();

        $livre = Loja::create(['codigo' => 8, 'nome' => 'Livre', 'ativa' => true]);
        $this->actingAs($this->padeira)->deleteJson(route('padaria.lojas.destroy', $livre))->assertOk();
        $this->assertSame(3, Loja::count());
    }

    // ─── Transferências ──────────────────────────────────────────────────────

    public function test_transferencias_registrar_listar_editar_e_excluir(): void
    {
        $corpo = [
            'origem' => $this->loja->id, 'destino' => $this->outraLoja->id, 'dataTransferencia' => '2026-11-20', 'observacao' => 'Reposição',
            'itens' => [['descricao' => 'Pão francês', 'quantidade' => 120, 'gtin' => ''], ['descricao' => 'Bolo de fubá', 'quantidade' => 4.5]],
        ];

        $criada = $this->actingAs($this->padeira)->postJson(route('padaria.transferencias.store'), $corpo)
            ->assertCreated()->assertJsonPath('origemNome', 'Hiper Centro')->assertJsonPath('destinoNome', 'Hiper Bairro')->assertJsonCount(2, 'itens')->json();

        $this->actingAs($this->padeira)->postJson(route('padaria.transferencias.store'), ['destino' => $this->loja->id] + $corpo)->assertJsonValidationErrors('destino');

        $lista = $this->actingAs($this->padeira)->getJson(route('padaria.transferencias.lista'))->assertOk()->json();
        $this->assertSame(1, $lista['total']);
        $this->assertSame(1, $lista['totalPages']);

        $this->actingAs($this->padeira)->putJson(route('padaria.transferencias.update', $criada['id']), ['itens' => [['descricao' => 'Pão francês', 'quantidade' => 100]]] + $corpo)
            ->assertOk()->assertJsonCount(1, 'itens');

        $this->actingAs($this->padeira)->deleteJson(route('padaria.transferencias.destroy', $criada['id']))->assertOk();
        $this->assertDatabaseCount('padaria_transferencias', 0);
        $this->assertDatabaseCount('padaria_transferencia_itens', 0);
    }

    // ─── Área na tela de usuários ────────────────────────────────────────────

    public function test_admin_libera_a_padaria_na_tela_de_usuarios(): void
    {
        $this->assertFalse($this->semArea->podeUsarPadaria());

        UsuarioAcesso::updateOrCreate(['user_id' => $this->semArea->id], ['padaria' => true]);

        $this->assertTrue($this->semArea->fresh()->podeUsarPadaria());
        $this->actingAs($this->semArea->fresh())->get(route('padaria.inicio'))->assertOk();
    }
}
