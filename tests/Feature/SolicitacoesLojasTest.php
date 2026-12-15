<?php

namespace Tests\Feature;

use App\Models\Loja;
use App\Models\LojaDasSolicitacoes;
use App\Models\Solicitacao;
use App\Models\SolicitacaoLojas;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: as lojas do pedido (pedidos de 15/12/2026). Quem pede marca uma
 * ou mais lojas, pelo número, ou todas; o setor, a conta e o administrador veem
 * as lojas no pedido; o administrador corrige. As lojas vêm de um cadastro só
 * das Solicitações (Solicitações › Lojas), independente da Padaria.
 */
class SolicitacoesLojasTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        // Fora da ordem de propósito: o formulário mostra pela ordem do número.
        foreach ([12, 1, 2] as $n) {
            LojaDasSolicitacoes::create(['numero' => $n]);
        }
        $this->admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
    }

    private function pedir(array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café 500g.', 'lojas_numeros' => [2],
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function corrigir(Solicitacao $s, array $dados): \Illuminate\Testing\TestResponse
    {
        $s->refresh()->load(['detalhe', 'lojas']);

        return $this->actingAs($this->admin)->put(route('solicitacoes.todas.update', $s), array_merge([
            'tipo' => $s->tipo_id ?? 'outro', 'solicitante' => $s->solicitante_nome, 'descricao' => $s->descricao,
            'prioridade' => $s->prioridade(), 'pessoa_id' => $s->detalhe?->pessoa_id ?? '',
            'lojas_numeros' => $s->lojas?->ids() ?? [],
        ], $dados));
    }

    private function desativar(int $numero): void
    {
        LojaDasSolicitacoes::where('numero', $numero)->update(['ativa' => false]);
    }

    public function test_so_cria_tabelas_novas(): void
    {
        foreach (['2026_12_18_100000_create_solicitacao_lojas.php', '2026_12_19_100000_create_solicitacao_lojas_cadastro.php'] as $nome) {
            $arquivo = file_get_contents(database_path('migrations/' . $nome));
            $this->assertStringNotContainsString('Schema::table(', $arquivo);
            $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
            $this->assertStringNotContainsString("constrained('lojas')", $arquivo);
            $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
            // Das lojas da Padaria, o cadastro novo só lê.
            $this->assertDoesNotMatchRegularExpression("/DB::table\\('lojas'\\)[^;]*->(update|insert|delete|truncate)\\(/s", $arquivo);
        }
    }

    // ─── Formulário ──────────────────────────────────────────────────────────

    public function test_formulario_mostra_as_lojas_ativas_pela_ordem_do_numero(): void
    {
        LojaDasSolicitacoes::create(['numero' => 9, 'ativa' => false]);

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Publico/Formulario')
                ->where('lojas', [
                    ['id' => 1, 'codigo' => 1, 'nome' => 'Loja 1'],
                    ['id' => 2, 'codigo' => 2, 'nome' => 'Loja 2'],
                    ['id' => 12, 'codigo' => 12, 'nome' => 'Loja 12'],
                ]));
    }

    public function test_as_lojas_da_padaria_nao_entram_nas_solicitacoes(): void
    {
        Loja::create(['codigo' => 7, 'nome' => 'Loja da Padaria']);

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))
            ->assertInertia(fn (Assert $page) => $page->has('lojas', 3)->where('lojas.0.codigo', 1));
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carlos', 'descricao' => 'Precisa de etiqueta.', 'lojas_numeros' => [7],
        ])->assertSessionHasErrors('lojas_numeros');
    }

    public function test_pedido_guarda_as_lojas_escolhidas_pelo_numero(): void
    {
        $s = $this->pedir(['lojas_numeros' => [12, '2', 12]]);

        $this->assertFalse($s->lojas->todas);
        // Sem repetir, pela ordem do número (o MySQL muda a ordem das chaves do JSON).
        $this->assertEquals([
            ['id' => 2, 'codigo' => 2, 'nome' => 'Loja 2'],
            ['id' => 12, 'codigo' => 12, 'nome' => 'Loja 12'],
        ], $s->lojas->escolhidas);
        $this->assertSame('Lojas 2, 12', $s->lojas->texto());

        // Quem pediu vê de volta as lojas que escolheu.
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))
            ->assertInertia(fn (Assert $page) => $page->where('solicitacao.lojas.todas', false)
                ->where('solicitacao.lojas.lojas.0.codigo', 2)->where('solicitacao.lojas.lojas.1.codigo', 12));
    }

    public function test_marcar_todas_as_lojas_e_todas_as_lojas(): void
    {
        $s = $this->pedir(['lojas_numeros' => [1, 2, 12]]);

        $this->assertTrue($s->lojas->todas);
        $this->assertSame('Todas as lojas', $s->lojas->texto());
        $this->assertCount(3, $s->lojas->escolhidas);
    }

    public function test_loja_desativada_nao_conta_para_todas(): void
    {
        $this->desativar(12);

        $this->assertTrue($this->pedir(['lojas_numeros' => [1, 2]])->lojas->todas);
    }

    public function test_sem_loja_nao_envia_quando_ha_lojas_no_cadastro(): void
    {
        foreach ([[], null, ['abc'], 'tudo'] as $lojas) {
            $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
                'nome' => 'Carlos', 'descricao' => 'Precisa de etiqueta.', 'lojas_numeros' => $lojas,
            ])->assertSessionHasErrors('lojas_numeros');
        }

        $this->assertSame(0, Solicitacao::count());
        $this->assertSame(0, SolicitacaoLojas::count());
    }

    public function test_tela_aberta_antes_da_publicacao_envia_sem_loja(): void
    {
        // Sem o campo, ou com o `lojas` da versão anterior (ids da Padaria): quem já
        // tinha escrito não perde o pedido, e nenhuma loja é adivinhada.
        foreach ([[], ['lojas' => [2]]] as $antigo) {
            $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
                'nome' => 'Carlos', 'descricao' => 'Escrito antes da atualização.', ...$antigo,
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->assertNull(Solicitacao::latest('id')->firstOrFail()->lojas);
        }
    }

    public function test_loja_desativada_ou_que_nao_existe_nao_vale(): void
    {
        $this->desativar(12);

        foreach ([[12], [2, 999]] as $lojas) {
            $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
                'nome' => 'Carlos', 'descricao' => 'Precisa de etiqueta.', 'lojas_numeros' => $lojas,
            ])->assertSessionHasErrors('lojas_numeros');
        }

        $this->assertSame(0, Solicitacao::count());
    }

    public function test_sem_nenhuma_loja_no_cadastro_o_pedido_vai_sem_loja(): void
    {
        LojaDasSolicitacoes::query()->delete();

        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))
            ->assertInertia(fn (Assert $page) => $page->where('lojas', []));

        $s = $this->pedir(['lojas_numeros' => []]);

        $this->assertNull($s->lojas);
        $this->assertNull($s->paraPublico()['lojas']);
    }

    public function test_mexer_no_cadastro_nao_muda_o_pedido(): void
    {
        $s = $this->pedir(['lojas_numeros' => [2]]);

        $this->desativar(2);
        $this->assertSame('Loja 2', $s->fresh()->lojas->texto());
        LojaDasSolicitacoes::where('numero', 2)->delete();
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

    public function test_pedido_da_versao_anterior_mostra_o_numero_da_loja(): void
    {
        // Na versão anterior, `id` era o id da loja da Padaria e `codigo`, o número.
        $s = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'descricao' => 'Pedido do #24',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);
        $s->lojas()->create(['todas' => false, 'escolhidas' => [['id' => 40, 'codigo' => 9, 'nome' => 'Hiper Atacadista']]]);
        $s->refresh();

        $this->assertSame('Loja 9', $s->lojas->texto());
        $this->assertSame([9], $s->lojas->ids());
        $this->assertSame(9, $s->paraPublico()['lojas']['lojas'][0]['id']);

        // Corrigir só a descrição não mexe nas lojas, mesmo a 9 não estando no cadastro novo.
        $this->corrigir($s, ['descricao' => 'Pedido do #24, corrigido'])->assertSessionHasNoErrors();
        $this->assertSame('Admin Chefe mudou: descrição.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertSame('Loja 9', $s->fresh()->lojas->texto());
    }

    // ─── Quem vê ─────────────────────────────────────────────────────────────

    public function test_o_setor_ve_as_lojas_na_fila_e_no_aviso(): void
    {
        Auth::guard('setor')->login($this->eficiencia);
        $antes = (int) Solicitacao::max('id');
        $this->pedir(['lojas_numeros' => [1, 2, 12]]);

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
        $this->pedir(['lojas_numeros' => [12]]);

        $this->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('pedidos.dados.0.lojas.lojas.0.codigo', 12));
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
        // O cadastro de lojas não é tocado.
        $this->assertSame(3, LojaDasSolicitacoes::count());
    }

    // ─── Correção do administrador ───────────────────────────────────────────

    public function test_o_administrador_ve_as_lojas_e_corrige(): void
    {
        $s = $this->pedir(['lojas_numeros' => [2]]);

        $this->actingAs($this->admin)->get(route('solicitacoes.todas.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('lojas', 3)->where('solicitacoes.dados.0.lojas.lojas.0.codigo', 2));

        $this->corrigir($s, ['lojas_numeros' => [1, 12]])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('Lojas 1, 12', $s->lojas->texto());
        $this->assertSame('Admin Chefe mudou: lojas.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertSame(1, SolicitacaoLojas::count());
    }

    public function test_correcao_pela_tela_antiga_nao_mexe_nas_lojas(): void
    {
        $s = $this->pedir(['lojas_numeros' => [1, 2, 12]]);
        $dados = ['tipo' => 'outro', 'solicitante' => $s->solicitante_nome, 'descricao' => 'Texto corrigido', 'prioridade' => 'normal', 'pessoa_id' => '', 'lojas' => [5]];

        $this->actingAs($this->admin)->put(route('solicitacoes.todas.update', $s), $dados)->assertSessionHasNoErrors();

        $this->assertSame('Admin Chefe mudou: descrição.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertSame('Todas as lojas', $s->fresh()->lojas->texto());
    }

    public function test_correcao_nao_deixa_o_pedido_sem_loja(): void
    {
        $s = $this->pedir();

        $this->corrigir($s, ['lojas_numeros' => []])->assertSessionHasErrors('lojas_numeros');

        $this->assertSame('Loja 2', $s->fresh()->lojas->texto());
    }

    public function test_todas_as_lojas_continua_todas_mesmo_com_loja_nova_no_cadastro(): void
    {
        $s = $this->pedir(['lojas_numeros' => [1, 2, 12]]);
        LojaDasSolicitacoes::create(['numero' => 18]);

        // A tela marca as lojas de hoje (com a nova): nada mudou.
        $this->corrigir($s, ['lojas_numeros' => [1, 2, 12, 18]])->assertSessionHas('sucesso', 'Nada mudou no pedido.');
        $this->assertCount(3, $s->fresh()->lojas->escolhidas);

        // Corrigir só a descrição também não mexe nas lojas.
        $this->corrigir($s, ['descricao' => 'Outro texto', 'lojas_numeros' => [1, 2, 12, 18]])->assertSessionHasNoErrors();
        $this->assertSame('Admin Chefe mudou: descrição.', $s->eventos()->where('tipo', 'editada')->value('texto'));
        $this->assertTrue($s->fresh()->lojas->todas);
    }

    public function test_loja_desativada_que_o_pedido_ja_tinha_continua_valendo_na_correcao(): void
    {
        $s = $this->pedir(['lojas_numeros' => [12, 2]]);
        $this->desativar(12);

        $this->corrigir($s, ['lojas_numeros' => [12, 2], 'descricao' => 'Texto novo'])->assertSessionHasNoErrors();
        $this->assertSame('Lojas 2, 12', $s->fresh()->lojas->texto());

        // Mas não dá para pôr uma loja desativada que o pedido não tinha.
        $this->desativar(1);
        $this->corrigir($s, ['lojas_numeros' => [1]])->assertSessionHasErrors('lojas_numeros');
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
        $this->corrigir($antigo, ['lojas_numeros' => [1]])->assertSessionHasNoErrors();
        $this->assertSame('Loja 1', $antigo->fresh()->lojas->texto());
    }

    // ─── Solicitações › Lojas (o cadastro, só do administrador) ──────────────

    public function test_so_o_administrador_mexe_nas_lojas(): void
    {
        $compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);
        $loja = LojaDasSolicitacoes::where('numero', 2)->firstOrFail();

        $this->get(route('solicitacoes.lojas.index'))->assertRedirect(route('login'));
        $this->actingAs($compras)->get(route('solicitacoes.lojas.index'))->assertForbidden();
        $this->actingAs($compras)->post(route('solicitacoes.lojas.store'), ['numero' => 3])->assertForbidden();
        $this->actingAs($compras)->patch(route('solicitacoes.lojas.update', $loja), ['ativa' => false])->assertForbidden();
        $this->actingAs($compras)->delete(route('solicitacoes.lojas.destroy', $loja))->assertForbidden();
        $this->assertSame(3, LojaDasSolicitacoes::where('ativa', true)->count());
    }

    public function test_o_administrador_cadastra_desativa_e_apaga(): void
    {
        $this->actingAs($this->admin)->get(route('solicitacoes.lojas.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Lojas')->has('lojas', 3)->where('lojas.0.numero', 1));

        $this->post(route('solicitacoes.lojas.store'), ['numero' => '3'])->assertSessionHasNoErrors();
        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))
            ->assertInertia(fn (Assert $page) => $page->where('lojas.2.codigo', 3));

        foreach (['3', '', '0', 'abc'] as $ruim) {
            $this->post(route('solicitacoes.lojas.store'), ['numero' => $ruim])->assertSessionHasErrors('numero');
        }

        $loja = LojaDasSolicitacoes::where('numero', 3)->firstOrFail();
        $this->patch(route('solicitacoes.lojas.update', $loja), ['ativa' => false])->assertSessionHasNoErrors();
        $this->assertFalse($loja->fresh()->ativa);
        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))->assertInertia(fn (Assert $page) => $page->has('lojas', 3));

        $this->delete(route('solicitacoes.lojas.destroy', $loja))->assertSessionHasNoErrors();
        $this->assertNull($loja->fresh());
    }

    public function test_o_cadastro_das_solicitacoes_nao_mexe_na_padaria(): void
    {
        $padaria = Loja::create(['codigo' => 3, 'nome' => 'Loja 3 da Padaria']);
        $antes = $padaria->fresh()->toArray();

        $this->actingAs($this->admin)->post(route('solicitacoes.lojas.store'), ['numero' => 3])->assertSessionHasNoErrors();
        $loja = LojaDasSolicitacoes::where('numero', 3)->firstOrFail();
        $this->patch(route('solicitacoes.lojas.update', $loja), ['ativa' => false]);
        $this->delete(route('solicitacoes.lojas.destroy', $loja));

        $this->assertSame(1, Loja::count());
        $this->assertSame($antes, $padaria->fresh()->toArray());
    }
}
