<?php

namespace Tests\Feature;

use App\Models\Loja;
use App\Models\Solicitacao;
use App\Models\SolicitacaoLojas;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: as lojas do pedido (pedido de 15/12/2026). Quem pede marca uma
 * ou mais lojas do cadastro (Compras › Padaria › Lojas), ou todas; o setor, a
 * conta e o administrador veem as lojas no pedido; o administrador corrige.
 */
class SolicitacoesLojasTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private Loja $centro;
    private Loja $gentil;
    private Loja $wilson;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        // Fora da ordem do código de propósito: o formulário mostra pela ordem do código.
        $this->wilson = Loja::create(['codigo' => 12, 'nome' => 'Wilson Alvarenga']);
        $this->centro = Loja::create(['codigo' => 1, 'nome' => 'Centro']);
        $this->gentil = Loja::create(['codigo' => 2, 'nome' => 'Gentil Bicalho']);
        $this->admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
    }

    private function pedir(array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café 500g.', 'lojas' => [$this->gentil->id],
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function corrigir(Solicitacao $s, array $dados): \Illuminate\Testing\TestResponse
    {
        $s->refresh()->load(['detalhe', 'lojas']);

        return $this->actingAs($this->admin)->put(route('solicitacoes.todas.update', $s), array_merge([
            'tipo' => $s->tipo_id ?? 'outro', 'solicitante' => $s->solicitante_nome, 'descricao' => $s->descricao,
            'prioridade' => $s->prioridade(), 'pessoa_id' => $s->detalhe?->pessoa_id ?? '',
            'lojas' => $s->lojas?->ids() ?? [],
        ], $dados));
    }

    public function test_so_cria_tabela_nova(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_18_100000_create_solicitacao_lojas.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
        $this->assertStringNotContainsString("constrained('lojas')", $arquivo);
        $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
    }

    // ─── Formulário ──────────────────────────────────────────────────────────

    public function test_formulario_mostra_as_lojas_ativas_pela_ordem_do_codigo(): void
    {
        Loja::create(['codigo' => 9, 'nome' => 'Fechada', 'ativa' => false]);

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Publico/Formulario')
                ->where('lojas', [
                    ['id' => $this->centro->id, 'codigo' => 1, 'nome' => 'Centro'],
                    ['id' => $this->gentil->id, 'codigo' => 2, 'nome' => 'Gentil Bicalho'],
                    ['id' => $this->wilson->id, 'codigo' => 12, 'nome' => 'Wilson Alvarenga'],
                ]));
    }

    public function test_pedido_guarda_as_lojas_escolhidas(): void
    {
        $s = $this->pedir(['lojas' => [$this->wilson->id, (string) $this->gentil->id, $this->wilson->id]]);

        $this->assertFalse($s->lojas->todas);
        // Sem repetir, pela ordem do código, com o nome de hoje (o MySQL muda a ordem das chaves do JSON).
        $this->assertEquals([
            ['id' => $this->gentil->id, 'codigo' => 2, 'nome' => 'Gentil Bicalho'],
            ['id' => $this->wilson->id, 'codigo' => 12, 'nome' => 'Wilson Alvarenga'],
        ], $s->lojas->escolhidas);
        // As telas mostram só o número da loja.
        $this->assertSame('Lojas 2, 12', $s->lojas->texto());

        // Quem pediu vê de volta as lojas que escolheu.
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))
            ->assertInertia(fn (Assert $page) => $page->where('solicitacao.lojas.todas', false)
                ->where('solicitacao.lojas.lojas.0.nome', 'Gentil Bicalho')->where('solicitacao.lojas.lojas.1.nome', 'Wilson Alvarenga'));
    }

    public function test_marcar_todas_as_lojas_e_todas_as_lojas(): void
    {
        $s = $this->pedir(['lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id]]);

        $this->assertTrue($s->lojas->todas);
        $this->assertSame('Todas as lojas', $s->lojas->texto());
        $this->assertCount(3, $s->lojas->escolhidas);
    }

    public function test_loja_desativada_nao_conta_para_todas(): void
    {
        $this->wilson->update(['ativa' => false]);

        $s = $this->pedir(['lojas' => [$this->centro->id, $this->gentil->id]]);

        $this->assertTrue($s->lojas->todas);
    }

    public function test_sem_loja_nao_envia_quando_ha_lojas_no_cadastro(): void
    {
        foreach ([[], null, ['abc'], 'tudo'] as $lojas) {
            $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
                'nome' => 'Carlos', 'descricao' => 'Precisa de etiqueta.', 'lojas' => $lojas,
            ])->assertSessionHasErrors('lojas');
        }

        $this->assertSame(0, Solicitacao::count());
        $this->assertSame(0, SolicitacaoLojas::count());
    }

    public function test_tela_aberta_antes_da_publicacao_envia_sem_loja(): void
    {
        // A tela antiga não tem o campo: quem já tinha escrito não perde o pedido.
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carlos', 'descricao' => 'Escrito antes da atualização.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull(Solicitacao::latest('id')->firstOrFail()->lojas);
    }

    public function test_loja_desativada_ou_que_nao_existe_nao_vale(): void
    {
        $this->wilson->update(['ativa' => false]);

        foreach ([[$this->wilson->id], [$this->gentil->id, 999999]] as $lojas) {
            $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
                'nome' => 'Carlos', 'descricao' => 'Precisa de etiqueta.', 'lojas' => $lojas,
            ])->assertSessionHasErrors('lojas');
        }

        $this->assertSame(0, Solicitacao::count());
    }

    public function test_sem_nenhuma_loja_no_cadastro_o_pedido_vai_sem_loja(): void
    {
        Loja::query()->delete();

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))
            ->assertInertia(fn (Assert $page) => $page->where('lojas', []));

        $s = $this->pedir(['lojas' => []]);

        $this->assertNull($s->lojas);
        $this->assertNull($s->paraPublico()['lojas']);
    }

    public function test_o_pedido_guarda_o_nome_da_loja_como_estava(): void
    {
        $s = $this->pedir(['lojas' => [$this->gentil->id]]);
        $this->assertSame('Loja 2', $s->lojas->texto());

        // Mudar o número, renomear ou apagar a loja no cadastro não muda o pedido.
        $this->gentil->update(['nome' => 'GB Supermercado', 'codigo' => 22]);
        $this->assertSame('Loja 2', $s->fresh()->lojas->texto());
        $this->assertSame('Gentil Bicalho', $s->fresh()->lojas->escolhidas[0]['nome']);
        $this->gentil->delete();
        $this->assertSame('Loja 2', $s->fresh()->lojas->texto());
    }

    public function test_pedido_antigo_sem_lojas_continua_igual(): void
    {
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'descricao' => 'Pedido de antes',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);

        $this->assertNull($antigo->paraPublico()['lojas']);
        $this->assertNull($antigo->paraAviso()['lojas']);
    }

    // ─── Quem vê ─────────────────────────────────────────────────────────────

    public function test_o_setor_ve_as_lojas_na_fila_e_no_aviso(): void
    {
        Auth::guard('setor')->login($this->eficiencia);
        $antes = (int) Solicitacao::max('id');
        $this->pedir(['lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id]]);

        $this->get(route('solicitacoes.setor.painel'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Setor/Painel')
                ->where('solicitacoes.dados.0.lojas.todas', true)
                ->has('solicitacoes.dados.0.lojas.lojas', 3));

        $this->getJson(route('solicitacoes.setor.avisos', ['depois' => $antes]))->assertOk()
            ->assertJsonPath('novas.0.lojas', 'Todas as lojas');
    }

    public function test_quem_pediu_com_conta_ve_as_lojas_nos_seus_pedidos(): void
    {
        $conta = User::factory()->create(['name' => 'Carlos Comprador', 'role' => User::ROLE_COMPRAS]);
        $this->actingAs($conta);
        $this->pedir(['lojas' => [$this->wilson->id]]);

        $this->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('pedidos.dados.0.lojas.lojas.0.nome', 'Wilson Alvarenga'));
    }

    // ─── Desfazer e excluir levam as lojas junto ─────────────────────────────

    public function test_desfazer_o_pedido_apaga_as_lojas_junto(): void
    {
        $s = $this->pedir();

        $this->post(route('solicitacoes.publico.desfazer', $s->codigo))->assertRedirect();

        $this->assertDatabaseMissing('solicitacoes', ['id' => $s->id]);
        $this->assertSame(0, SolicitacaoLojas::count());
    }

    public function test_o_administrador_exclui_o_pedido_com_as_lojas(): void
    {
        $s = $this->pedir();

        $this->actingAs($this->admin)->delete(route('solicitacoes.todas.destroy', $s))->assertRedirect();

        $this->assertDatabaseMissing('solicitacoes', ['id' => $s->id]);
        $this->assertSame(0, SolicitacaoLojas::count());
        // A loja do cadastro não é tocada.
        $this->assertDatabaseHas('lojas', ['id' => $this->gentil->id]);
    }

    // ─── Correção do administrador ───────────────────────────────────────────

    public function test_o_administrador_ve_as_lojas_e_corrige(): void
    {
        $s = $this->pedir(['lojas' => [$this->gentil->id]]);

        $this->actingAs($this->admin)->get(route('solicitacoes.todas.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('lojas', 3)->where('solicitacoes.dados.0.lojas.lojas.0.nome', 'Gentil Bicalho'));

        $this->corrigir($s, ['lojas' => [$this->centro->id, $this->wilson->id]])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('Lojas 1, 12', $s->lojas->texto());
        $this->assertSame('Admin Chefe mudou: lojas.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertSame(1, SolicitacaoLojas::count());
    }

    public function test_correcao_pela_tela_antiga_nao_mexe_nas_lojas(): void
    {
        $s = $this->pedir(['lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id]]);
        $dados = ['tipo' => 'outro', 'solicitante' => $s->solicitante_nome, 'descricao' => 'Texto corrigido', 'prioridade' => 'normal', 'pessoa_id' => ''];

        $this->actingAs($this->admin)->put(route('solicitacoes.todas.update', $s), $dados)->assertSessionHasNoErrors();

        $this->assertSame('Admin Chefe mudou: descrição.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertSame('Todas as lojas', $s->fresh()->lojas->texto());
    }

    public function test_correcao_nao_deixa_o_pedido_sem_loja(): void
    {
        $s = $this->pedir();

        $this->corrigir($s, ['lojas' => []])->assertSessionHasErrors('lojas');

        $this->assertSame('Loja 2', $s->fresh()->lojas->texto());
    }

    public function test_todas_as_lojas_continua_todas_mesmo_com_loja_nova_no_cadastro(): void
    {
        $s = $this->pedir(['lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id]]);
        $nova = Loja::create(['codigo' => 18, 'nome' => 'Loja Nova']);

        // A tela marca as lojas de hoje (com a nova): nada mudou.
        $this->corrigir($s, ['lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id, $nova->id]])
            ->assertSessionHas('sucesso', 'Nada mudou no pedido.');
        $this->assertSame(3, count($s->fresh()->lojas->escolhidas));

        // Corrigir só a descrição também não mexe nas lojas.
        $this->corrigir($s, ['descricao' => 'Outro texto', 'lojas' => [$this->centro->id, $this->gentil->id, $this->wilson->id, $nova->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Admin Chefe mudou: descrição.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertTrue($s->fresh()->lojas->todas);
    }

    public function test_loja_desativada_que_o_pedido_ja_tinha_continua_valendo_na_correcao(): void
    {
        $s = $this->pedir(['lojas' => [$this->wilson->id, $this->gentil->id]]);
        $this->wilson->update(['ativa' => false]);

        $this->corrigir($s, ['lojas' => [$this->wilson->id, $this->gentil->id], 'descricao' => 'Texto novo'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Lojas 2, 12', $s->fresh()->lojas->texto());

        // Mas não dá para pôr uma loja desativada que o pedido não tinha.
        $this->centro->update(['ativa' => false]);
        $this->corrigir($s, ['lojas' => [$this->centro->id]])->assertSessionHasErrors('lojas');
    }

    public function test_pedido_antigo_sem_loja_pode_continuar_sem_loja_na_correcao(): void
    {
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'descricao' => 'Pedido de antes',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);

        $this->corrigir($antigo, ['descricao' => 'Pedido de antes, corrigido'])->assertSessionHasNoErrors();
        $this->assertNull($antigo->fresh()->lojas);

        // E o administrador pode pôr a loja nele.
        $this->corrigir($antigo, ['lojas' => [$this->centro->id]])->assertSessionHasNoErrors();
        $this->assertSame('Loja 1', $antigo->fresh()->lojas->texto());
    }
}
