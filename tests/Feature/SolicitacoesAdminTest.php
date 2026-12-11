<?php

namespace Tests\Feature;

use App\Models\Solicitacao;
use App\Models\SolicitacaoEvento;
use App\Models\SolicitacaoDetalhe;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações › Todas as solicitações: o administrador vê os pedidos de todos
 * os setores, corrige (com registro no histórico) e exclui.
 */
class SolicitacoesAdminTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoPessoa $maria;
    private SolicitacaoPessoa $joao;
    private SolicitacaoTipo $estoque;
    private SolicitacaoTipo $etiqueta;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $this->estoque = $this->eficiencia->tipos()->create(['nome' => 'Acerto de estoque']);
        $this->etiqueta = $this->eficiencia->tipos()->create(['nome' => 'Etiqueta']);
        $this->admin = User::factory()->create(['name' => 'Admin Chefe', 'role' => User::ROLE_ADMIN]);
    }

    private function pedir(SolicitacaoSetor $setor, array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $setor->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Acertar o estoque do café 500g na loja 02.',
            'tipo' => $setor->is($this->eficiencia) ? $this->estoque->id : null,
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function corrigir(Solicitacao $s, array $dados): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->put(route('solicitacoes.todas.update', $s), array_merge([
            'tipo' => $s->tipo_id ?? 'outro', 'solicitante' => $s->solicitante_nome, 'descricao' => $s->descricao,
            'prioridade' => $s->prioridade(), 'pessoa_id' => $s->detalhe?->pessoa_id ?? '',
        ], $dados));
    }

    public function test_so_o_administrador(): void
    {
        $s = $this->pedir($this->eficiencia);
        $compras = User::factory()->create(['role' => User::ROLE_COMPRAS]);

        $this->get(route('solicitacoes.todas.index'))->assertRedirect(route('login'));
        $this->actingAs($compras)->get(route('solicitacoes.todas.index'))->assertForbidden();
        $this->actingAs($compras)->put(route('solicitacoes.todas.update', $s), ['descricao' => 'x'])->assertForbidden();
        $this->actingAs($compras)->delete(route('solicitacoes.todas.destroy', $s))->assertForbidden();
        $this->assertDatabaseHas('solicitacoes', ['id' => $s->id]);
    }

    public function test_lista_os_pedidos_de_todos_os_setores_com_filtros(): void
    {
        $doSetor = $this->pedir($this->eficiencia, ['descricao' => 'Etiqueta errada no café.']);
        $doComercial = $this->pedir($this->comercial, ['descricao' => 'Rever o preço do arroz.']);
        $doComercial->update(['status' => Solicitacao::RESOLVIDA]);

        $this->actingAs($this->admin)->get(route('solicitacoes.todas.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Solicitacoes/Todas')
                ->where('solicitacoes.total', 2)
                ->where('setores', fn ($setores) => collect($setores)->pluck('nome')->all() === ['Comercial', 'Eficiência Operacional']));

        $codigos = fn (array $q) => collect($this->actingAs($this->admin)->get(route('solicitacoes.todas.index', $q))
            ->viewData('page')['props']['solicitacoes']['dados'])->pluck('codigo')->all();

        $this->assertSame([$doSetor->codigo], $codigos(['setor' => $this->eficiencia->id]));
        $this->assertSame([$doSetor->codigo], $codigos(['aba' => 'abertas']));
        $this->assertSame([$doComercial->codigo], $codigos(['aba' => 'resolvidas']));
        $this->assertSame([$doComercial->codigo], $codigos(['busca' => 'arroz']));
    }

    public function test_corrige_o_pedido_e_registra_no_historico(): void
    {
        $s = $this->pedir($this->eficiencia);

        $this->corrigir($s, [
            'tipo' => $this->etiqueta->id, 'solicitante' => 'Carlos Mendes', 'descricao' => 'Trocar a etiqueta do café 500g.',
            'prioridade' => 'urgente', 'pessoa_id' => $this->maria->id,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('sucesso');

        $s->refresh();
        $this->assertSame($this->etiqueta->id, $s->tipo_id);
        $this->assertSame('Etiqueta', $s->tipo);
        $this->assertSame('Carlos Mendes', $s->solicitante_nome);
        $this->assertSame('Trocar a etiqueta do café 500g.', $s->descricao);
        $this->assertSame('urgente', $s->detalhe->prioridade);
        $this->assertSame($this->maria->id, $s->detalhe->pessoa_id);
        $this->assertSame(Solicitacao::ABERTA, $s->status); // a situação é do setor

        $evento = $s->eventos()->where('tipo', 'editada')->sole();
        $this->assertSame('Admin Chefe mudou: tipo, descrição, quem pediu, prioridade, para quem.', $evento->texto);
    }

    public function test_corrigir_sem_mudar_nada_nao_registra(): void
    {
        $s = $this->pedir($this->eficiencia, ['pessoa_id' => $this->joao->id, 'prioridade' => 'alta']);

        $this->corrigir($s, [])->assertSessionHas('sucesso', 'Nada mudou no pedido.');
        $this->assertSame(0, $s->eventos()->where('tipo', 'editada')->count());
    }

    public function test_correcao_de_pedido_antigo_sem_detalhe(): void
    {
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->comercial->id, 'descricao' => 'Pedido de antes',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);

        $this->corrigir($antigo, ['prioridade' => 'baixa'])->assertSessionHasNoErrors();
        $this->assertSame('baixa', $antigo->fresh()->detalhe->prioridade);
    }

    public function test_o_que_saiu_da_lista_continua_valendo_para_o_proprio_pedido(): void
    {
        $s = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id]);
        $this->maria->update(['ativo' => false]);
        $this->estoque->update(['ativo' => false]);

        // Corrige só a descrição: o tipo e a pessoa que saíram das listas ficam.
        $this->corrigir($s->fresh(), ['descricao' => 'Descrição corrigida.'])->assertSessionHasNoErrors();
        $this->assertSame($this->estoque->id, $s->fresh()->tipo_id);
        $this->assertSame($this->maria->id, $s->fresh()->detalhe->pessoa_id);

        // Mas não dá para escolher de novo quem saiu, em outro pedido.
        $outro = $this->pedir($this->eficiencia, ['tipo' => $this->etiqueta->id]);
        $this->corrigir($outro, ['pessoa_id' => $this->maria->id])->assertSessionHasErrors('pessoa_id');
    }

    public function test_recusa_correcao_invalida(): void
    {
        $s = $this->pedir($this->eficiencia);
        $ana = $this->comercial->pessoas()->create(['nome' => 'Ana']);

        $this->corrigir($s, ['descricao' => '  '])->assertSessionHasErrors('descricao');
        $this->corrigir($s, ['solicitante' => ''])->assertSessionHasErrors('solicitante');
        $this->corrigir($s, ['prioridade' => 'altissima'])->assertSessionHasErrors('prioridade');
        $this->corrigir($s, ['pessoa_id' => $ana->id])->assertSessionHasErrors('pessoa_id');
        $this->corrigir($s, ['tipo' => 999])->assertSessionHasErrors('tipo');

        $this->assertSame('Acertar o estoque do café 500g na loja 02.', $s->fresh()->descricao);
    }

    public function test_exclui_o_pedido_com_o_historico_e_deixa_registro_no_log(): void
    {
        $s = $this->pedir($this->eficiencia, ['prioridade' => 'urgente', 'pessoa_id' => $this->maria->id]);
        $outro = $this->pedir($this->eficiencia);
        Log::spy();

        $this->actingAs($this->admin)->delete(route('solicitacoes.todas.destroy', $s))
            ->assertRedirect()->assertSessionHas('sucesso', 'Pedido ' . Solicitacao::codigoLegivel($s->codigo) . ' excluído.');

        $this->assertDatabaseMissing('solicitacoes', ['id' => $s->id]);
        $this->assertSame(0, SolicitacaoEvento::where('solicitacao_id', $s->id)->count());
        $this->assertSame(0, SolicitacaoDetalhe::where('solicitacao_id', $s->id)->count());
        $this->assertDatabaseHas('solicitacoes', ['id' => $outro->id]);
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Solicitação excluída pelo administrador'
            && $ctx['codigo'] === $s->codigo && str_contains($ctx['por'], 'Admin Chefe'))->once();

        // Quem pediu: o link do pedido diz que ele não existe.
        $this->get(route('solicitacoes.publico.acompanhar', $s->codigo))->assertNotFound();
    }

    public function test_exclui_pedido_antigo_sem_detalhe(): void
    {
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->comercial->id, 'descricao' => 'Pedido de antes',
            'solicitante_nome' => 'Fulano', 'status' => Solicitacao::RESOLVIDA,
        ]);
        $antigo->registrar('criada');

        $this->actingAs($this->admin)->delete(route('solicitacoes.todas.destroy', $antigo))->assertRedirect();
        $this->assertDatabaseMissing('solicitacoes', ['id' => $antigo->id]);
    }
}
