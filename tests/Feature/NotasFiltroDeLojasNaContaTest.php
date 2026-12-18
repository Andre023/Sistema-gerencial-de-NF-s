<?php

namespace Tests\Feature;

use App\Models\Fornecedor;
use App\Models\Nota;
use App\Models\NotaFiltro;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Notas: as lojas marcadas ficam salvas na conta (pedido de 18/12/2026), como
 * na aba Caminhões. Entrar de novo (sem "loja" no endereço) abre só com elas;
 * a própria tela manda as lojas (ou "todas") em cada filtro; o link de uma
 * nota específica (sino) mostra todas as lojas.
 */
class NotasFiltroDeLojasNaContaTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;
    private User $outra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);
        $this->outra = User::factory()->create(['role' => User::ROLE_RECEBIMENTO]);

        $f = Fornecedor::create(['nome' => 'FORN TESTE']);
        foreach ([1 => 'L01', 2 => 'L02', 12 => 'L12'] as $loja => $numero) {
            Nota::create(['numero_nota' => $numero, 'fornecedor_id' => $f->id, 'user_id' => $this->ana->id, 'loja' => $loja, 'origem' => 'recebimento']);
        }
    }

    private function fila(User $quem, array $params = []): array
    {
        $props = $this->actingAs($quem)->get(route('notas.index', $params))->assertOk()->viewData('page')['props'];

        return [collect($props['recebimento'])->pluck('numero_nota')->sort()->values()->all(), $props['filtros']['loja']];
    }

    public function test_as_lojas_marcadas_ficam_salvas_na_conta(): void
    {
        // Sem nada salvo: todas.
        $this->assertSame([['L01', 'L02', 'L12'], []], $this->fila($this->ana));

        $this->actingAs($this->ana)->postJson(route('notas.filtro'), ['lojas' => [12, 2, 2]])->assertOk()->assertJsonPath('lojas', [2, 12]);

        // Entrar de novo (pelo menu, sem "loja" no endereço): só as salvas.
        $this->assertSame([['L02', 'L12'], [2, 12]], $this->fila($this->ana));
        // É da conta dela, não de todo mundo.
        $this->assertSame([['L01', 'L02', 'L12'], []], $this->fila($this->outra));

        // A tela manda as lojas em cada filtro: o endereço manda.
        $this->assertSame([['L01'], [1]], $this->fila($this->ana, ['loja' => [1]]));
        $this->assertSame([['L01', 'L02', 'L12'], []], $this->fila($this->ana, ['loja' => 'todas']));

        // Limpar (salva vazio): volta a mostrar todas ao entrar de novo.
        $this->actingAs($this->ana)->postJson(route('notas.filtro'), ['lojas' => []])->assertOk();
        $this->assertSame([['L01', 'L02', 'L12'], []], $this->fila($this->ana));
        $this->assertSame([], NotaFiltro::lojasDe($this->ana));
    }

    public function test_link_de_uma_nota_mostra_todas_as_lojas(): void
    {
        NotaFiltro::fixar($this->ana, [1]);

        // O sino leva para a nota com "busca": ela não pode sumir pelo filtro salvo.
        $this->assertSame([['L12'], []], $this->fila($this->ana, ['busca' => 'L12']));
        // E o filtro salvo continua lá.
        $this->assertSame([1], NotaFiltro::lojasDe($this->ana));
    }

    public function test_salvar_confere_as_lojas(): void
    {
        $this->actingAs($this->ana)->postJson(route('notas.filtro'), ['lojas' => [99]])->assertStatus(422);
        $this->actingAs($this->ana)->postJson(route('notas.filtro'), [])->assertStatus(422);
        $this->assertSame(0, NotaFiltro::count());
        $this->app['auth']->forgetGuards(); // sem login
        $this->postJson(route('notas.filtro'), ['lojas' => [1]])->assertUnauthorized();
    }
}
