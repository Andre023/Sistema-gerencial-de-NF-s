<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Os filtros da tela de notas: busca, loja, envelhecimento (nível),
 * fase (reconferir) e tipo de divergência (card).
 */
class FiltroNotasTest extends TestCase
{
    use RefreshDatabase;

    private User $preLote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preLote = User::factory()->create(['role' => User::ROLE_PRE_LOTE]);
    }

    private function nota(array $extra = [], ?string $fornecedor = null): Nota
    {
        $forn = Fornecedor::firstOrCreate(['nome' => $fornecedor ?? 'FORNECEDOR TESTE']);

        $nota = Nota::create(array_merge([
            'numero_nota'   => (string) rand(1000, 99999),
            'fornecedor_id' => $forn->id,
            'user_id'       => $this->preLote->id,
            'loja'          => 1,
            'origem'        => 'recebimento',
        ], $extra));

        // created_at é gerenciado pelo Eloquent — para envelhecer a nota
        // precisamos escrever direto e recarregar.
        if (isset($extra['created_at'])) {
            $nota->forceFill(['created_at' => $extra['created_at']])->saveQuietly();
            $nota->refresh();
        }

        return $nota;
    }

    private function card(Nota $nota, string $tipo, string $status = Card::STATUS_ABERTO): Card
    {
        return $nota->cards()->create([
            'tipo'       => $tipo,
            'status'     => $status,
            'aberto_por' => $this->preLote->id,
        ]);
    }

    /** Números das notas devolvidas nas duas filas */
    private function numerosNaFila(array $params): array
    {
        $resposta = $this->actingAs($this->preLote)->get(route('notas.index', $params));
        $resposta->assertOk();

        $page = $resposta->viewData('page')['props'];

        return collect([...$page['recebimento'], ...$page['preLote']])
            ->pluck('numero_nota')
            ->sort()
            ->values()
            ->all();
    }

    // ── Busca e loja ──────────────────────────────────────────────────────────

    public function test_filtra_por_loja(): void
    {
        $this->nota(['numero_nota' => 'L1', 'loja' => 1]);
        $this->nota(['numero_nota' => 'L2', 'loja' => 2]);

        $this->assertSame(['L2'], $this->numerosNaFila(['loja' => 2]));
    }

    public function test_filtra_por_varias_lojas(): void
    {
        $this->nota(['numero_nota' => 'L1', 'loja' => 1]);
        $this->nota(['numero_nota' => 'L2', 'loja' => 2]);
        $this->nota(['numero_nota' => 'L3', 'loja' => 3]);
        $this->nota(['numero_nota' => 'L9', 'loja' => 9]);

        // Marcando 2, 3 e 9 → só essas aparecem (a 1 fica de fora)
        $this->assertSame(['L2', 'L3', 'L9'], $this->numerosNaFila(['loja' => [2, 3, 9]]));
    }

    public function test_busca_por_numero_e_por_fornecedor(): void
    {
        $this->nota(['numero_nota' => '5001'], 'CHUA ALIMENTOS');
        $this->nota(['numero_nota' => '7002'], 'SPAL BEBIDAS');

        $this->assertSame(['5001'], $this->numerosNaFila(['busca' => '5001']));
        $this->assertSame(['7002'], $this->numerosNaFila(['busca' => 'SPAL']));
    }

    // ── Chips de envelhecimento, fase e tipo ──────────────────────────────────
    //
    // Os chips NÃO cortam a fila no servidor: ele valida o filtro, devolve em
    // `filtros` e manda a fila inteira com o que a tela precisa para cortar
    // (nivel, status e os cards de cada nota). Quem corta é lib/filaNotas.ts.
    // Com a fila já cortada, o navegador não conseguia manter a lista sozinho e
    // recarregava a página a cada nota mexida por qualquer pessoa.

    /** A linha da nota como a tela a recebe. */
    private function linhas(array $params): \Illuminate\Support\Collection
    {
        $page = $this->actingAs($this->preLote)->get(route('notas.index', $params))
            ->assertOk()->viewData('page')['props'];

        return collect([...$page['recebimento'], ...$page['preLote']])->keyBy('numero_nota');
    }

    public function test_chip_de_nivel_nao_corta_a_fila_e_cada_nota_leva_o_seu_nivel(): void
    {
        $this->nota(['numero_nota' => 'NOVA']);
        $this->nota(['numero_nota' => 'VELHA', 'created_at' => now()->subDays(10)]);

        $linhas = $this->linhas(['nivel' => 'critico']);

        $this->assertSame(['NOVA', 'VELHA'], $linhas->keys()->sort()->values()->all());
        $this->assertSame('critico', $linhas['VELHA']['nivel']);
        $this->assertSame('normal', $linhas['NOVA']['nivel']);
    }

    public function test_chip_reconferir_nao_corta_a_fila_e_cada_nota_leva_o_seu_status(): void
    {
        $this->nota(['numero_nota' => 'PEND']);
        $aberta = $this->nota(['numero_nota' => 'ABERTA']);
        $this->card($aberta, 'cadastro');
        $pronta = $this->nota(['numero_nota' => 'PRONTA']);
        $this->card($pronta, 'custo', Card::STATUS_RESOLVIDO);

        $linhas = $this->linhas(['status' => 'reconferir']);

        $this->assertCount(3, $linhas);
        $this->assertSame('reconferir', $linhas['PRONTA']['status']);
        $this->assertSame('com_divergencia', $linhas['ABERTA']['status']);
        $this->assertSame('pendente', $linhas['PEND']['status']);
    }

    public function test_filtro_validado_volta_em_filtros(): void
    {
        $this->actingAs($this->preLote)
            ->get(route('notas.index', ['nivel' => 'critico', 'status' => 'reconferir', 'tipo' => 'custo']))
            ->assertInertia(fn($page) => $page
                ->where('filtros.nivel', 'critico')
                ->where('filtros.status', 'reconferir')
                ->where('filtros.tipo', 'custo')
            );
    }

    public function test_contadores_mantem_o_panorama_do_dia_mesmo_com_nivel_filtrado(): void
    {
        $this->nota(['numero_nota' => 'C1', 'created_at' => now()->subDays(10)]);
        $this->nota(['numero_nota' => 'A1', 'created_at' => now()->subDays(4)]);

        $this->actingAs($this->preLote)
            ->get(route('notas.index', ['nivel' => 'critico']))
            ->assertInertia(fn($page) => $page
                ->where('resumoAlertas.critico', 1)
                ->where('resumoAlertas.alerta', 1)   // continua contando, mesmo filtrado
                ->has('recebimento', 2)              // a fila vem inteira; a tela corta
            );
    }

    public function test_chip_de_tipo_nao_corta_a_fila_e_cada_nota_leva_os_seus_cards(): void
    {
        $comCadastro = $this->nota(['numero_nota' => 'CAD']);
        $this->card($comCadastro, 'cadastro');

        // Divergência JÁ resolvida: vai com o status, para a tela não contá-la
        // como "tem cadastro pendente".
        $resolvida = $this->nota(['numero_nota' => 'RESOLV']);
        $this->card($resolvida, 'cadastro', Card::STATUS_RESOLVIDO);

        $this->nota(['numero_nota' => 'SEMCARD']);

        $linhas = $this->linhas(['tipo' => 'cadastro']);

        $this->assertCount(3, $linhas);
        $this->assertSame(Card::STATUS_ABERTO, $linhas['CAD']['cards'][0]['status']);
        $this->assertSame('cadastro', $linhas['CAD']['cards'][0]['tipo']);
        $this->assertSame(Card::STATUS_RESOLVIDO, $linhas['RESOLV']['cards'][0]['status']);
        $this->assertSame([], $linhas['SEMCARD']['cards']);
    }

    public function test_tipo_invalido_e_ignorado(): void
    {
        $this->nota(['numero_nota' => 'N1']);

        $this->assertSame(['N1'], $this->numerosNaFila(['tipo' => 'inventado']));
    }

    public function test_contador_por_tipo_ignora_card_resolvido_e_sobrevive_ao_filtro(): void
    {
        $a = $this->nota(['numero_nota' => 'A']);
        $this->card($a, 'custo');

        $b = $this->nota(['numero_nota' => 'B']);
        $this->card($b, 'custo');
        $this->card($b, 'cadastro');

        $c = $this->nota(['numero_nota' => 'C']);
        $this->card($c, 'cadastro', Card::STATUS_RESOLVIDO); // histórico, não conta

        $this->actingAs($this->preLote)
            ->get(route('notas.index', ['tipo' => 'custo']))
            ->assertInertia(fn($page) => $page
                ->where('resumoTipos.custo', 2)
                ->where('resumoTipos.cadastro', 1)     // só a de B, a de C está resolvida
                ->where('resumoTipos.regra', 0)
                ->where('resumoTipos.quantidade', 0)
                ->has('recebimento', 3)                 // A, B e C: a tela é quem corta
                ->where('filtros.tipo', 'custo')
            );
    }
}
