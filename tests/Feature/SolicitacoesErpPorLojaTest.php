<?php

namespace Tests\Feature;

use App\Models\LojaDasSolicitacoes;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pedido de 16/12/2026: no Acerto de estoque (tipo do ERP), o filtro por loja,
 * e o .txt para o ERP só sai com uma loja escolhida, com os pedidos dela e os
 * pedidos para todas as lojas.
 */
class SolicitacoesErpPorLojaTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoTipo $acerto;
    private SolicitacaoTipo $etiqueta;
    private User $contaMaria;
    private User $admin;
    /** @var array<string, Solicitacao> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->acerto = $this->eficiencia->tipos()->create(['nome' => 'Acerto de estoque']);
        $this->acerto->usarFormatoDoErp(true);
        $this->etiqueta = $this->eficiencia->tipos()->create(['nome' => 'Etiqueta']);
        $maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->contaMaria = User::factory()->create(['name' => 'Maria Souza', 'role' => User::ROLE_COMPRAS]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $maria->id, 'user_id' => $this->contaMaria->id]);
        $this->admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
        foreach ([1, 2, 3] as $n) {
            LojaDasSolicitacoes::create(['numero' => $n]);
        }

        $this->p['loja2'] = $this->acerto('111;1', [2]);
        $this->p['lojas2e3'] = $this->acerto("222;2\n2222;1", [2, 3]);
        $this->p['loja3'] = $this->acerto('333;3', [3]);
        $this->p['todas'] = $this->acerto('444;4', [1, 2, 3]);
        // De antes da escolha de lojas: sem loja, não entra em arquivo de loja nenhuma.
        $this->p['semLoja'] = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'tipo_id' => $this->acerto->id, 'tipo' => 'Acerto de estoque',
            'descricao' => '00000000000555;0000005.000', 'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);
        $this->p['etiqueta'] = $this->pedir(['tipo' => $this->etiqueta->id, 'descricao' => 'Etiqueta do café.', 'lojas_numeros' => [2]]);
    }

    private function pedir(array $dados): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), array_merge(['nome' => 'Carlos'], $dados))
            ->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function acerto(string $itens, array $lojas): Solicitacao
    {
        return $this->pedir(['tipo' => $this->acerto->id, 'descricao' => $itens, 'lojas_numeros' => $lojas]);
    }

    private function comoSetor(): static
    {
        $this->flushSession();
        Auth::guard('setor')->login($this->eficiencia);

        return $this;
    }

    public function test_o_txt_so_sai_com_uma_loja_escolhida(): void
    {
        $this->assertTrue($this->p['todas']->lojas->todas);

        // Filtrada pelo Acerto: aparecem as lojas, cada uma com os pedidos dela e os de todas as lojas.
        $this->comoSetor()->get(route('solicitacoes.setor.painel', ['tipo' => $this->acerto->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('loja', null)
                ->where('lojasDoFiltro', [['numero' => 1, 'n' => 1], ['numero' => 2, 'n' => 3], ['numero' => 3, 'n' => 3]])
                ->where('erp.exigeLoja', true)->where('erp.loja', null)->where('erp.linhas', 0)
                ->where('solicitacoes.total', 5));

        // Sem loja, o arquivo não sai.
        $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id]))->assertStatus(422);

        // Loja 2: os pedidos da loja 2 e o de todas as lojas, na ordem da fila.
        $r = $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'loja' => 2]))->assertOk();
        $this->assertSame(
            "00000000000111;0000001.000\r\n00000000000222;0000002.000\r\n00000000002222;0000001.000\r\n00000000000444;0000004.000\r\n",
            $r->getContent(),
        );
        $this->assertMatchesRegularExpression('/filename="acerto-de-estoque-loja-2-\d{4}-\d{2}-\d{2}-\d{6}\.txt"/', $r->headers->get('Content-Disposition'));

        // Loja 1: só o de todas as lojas.
        $this->assertSame("00000000000444;0000004.000\r\n", $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'loja' => 1]))->getContent());
    }

    public function test_a_lista_e_o_resumo_seguem_a_loja(): void
    {
        $this->comoSetor()->get(route('solicitacoes.setor.painel', ['tipo' => $this->acerto->id, 'loja' => 3]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('loja', 3)
                ->where('solicitacoes.total', 3)
                ->where('solicitacoes.dados', fn ($dados) => collect($dados)->pluck('codigo')->sort()->values()->all()
                    === collect([$this->p['lojas2e3'], $this->p['loja3'], $this->p['todas']])->pluck('codigo')->sort()->values()->all())
                ->where('erp.loja', 3)->where('erp.pedidos', 3)->where('erp.linhas', 4)
                // As contagens das lojas não mudam com a loja escolhida.
                ->where('lojasDoFiltro.1', ['numero' => 2, 'n' => 3]));

        // Loja sem pedido próprio: só o pedido para todas as lojas.
        $this->assertSame("00000000000444;0000004.000\r\n", $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'loja' => 99]))->getContent());
        // Na aba "Resolvidas" não há nada: o arquivo não sai.
        $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'loja' => 2, 'aba' => 'resolvidas']))->assertNotFound();
    }

    public function test_a_loja_so_vale_com_o_tipo_do_erp(): void
    {
        $this->comoSetor()->get(route('solicitacoes.setor.painel', ['tipo' => $this->etiqueta->id, 'loja' => 3]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('loja', null)->where('lojasDoFiltro', null)->where('solicitacoes.total', 1));
        $this->get(route('solicitacoes.setor.painel', ['loja' => 3]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('loja', null)->where('lojasDoFiltro', null)->where('solicitacoes.total', 6));
    }

    public function test_na_conta_e_em_todas_as_solicitacoes_tambem(): void
    {
        // A conta de quem está no setor ("Fila do setor").
        $this->actingAs($this->contaMaria)->get(route('solicitacoes.index', ['ver' => 'fila', 'tipo' => $this->acerto->id, 'loja' => 1]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filtros.loja', 1)->where('pedidos.total', 1)->has('lojasDoFiltro', 3));
        $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id]))->assertStatus(422);
        $this->assertSame("00000000000444;0000004.000\r\n", $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id, 'loja' => 1]))->getContent());

        // O administrador (aba "Todas", do mais novo).
        Auth::guard('web')->logout();
        $this->actingAs($this->admin)->get(route('solicitacoes.todas.index', ['tipo' => $this->acerto->id, 'loja' => 3]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filtros.loja', 3)->where('solicitacoes.total', 3)->has('lojasDoFiltro', 3));
        $this->get(route('solicitacoes.todas.erp', ['tipo' => $this->acerto->id]))->assertStatus(422);
        $this->assertSame(
            "00000000000444;0000004.000\r\n00000000000333;0000003.000\r\n00000000000222;0000002.000\r\n00000000002222;0000001.000\r\n",
            $this->get(route('solicitacoes.todas.erp', ['tipo' => $this->acerto->id, 'loja' => 3]))->getContent(),
        );
    }
}
