<?php

namespace Tests\Feature;

use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: ligar quem está na lista do setor à conta dele no sistema.
 * Ao digitar o nome aparecem as contas com nome parecido; conta que já está
 * em algum setor não aparece (uma conta, um setor); quem sai da lista solta
 * a conta.
 *
 * Desde 14/12/2026 a lista é só do administrador do sistema (os Ajustes de
 * cada setor e Configurações › Pessoas dos setores, com as mesmas rotas):
 * quem entra com a senha do setor não vê nem mexe.
 */
class SolicitacoesContasTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private User $mariana;
    private User $marianna;
    private User $joao;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);

        $this->mariana = User::factory()->create(['name' => 'Mariana Souza', 'email' => 'mariana.souza@hiper.com', 'role' => User::ROLE_COMPRAS]);
        $this->marianna = User::factory()->create(['name' => 'Marianna Lopes', 'email' => 'marianna@hiper.com', 'role' => User::ROLE_PRE_LOTE]);
        User::factory()->create(['name' => 'Maria da Silva', 'email' => 'maria@hiper.com']);
        $this->joao = User::factory()->create(['name' => 'João Pedro Alves', 'email' => 'joao.pedro@hiper.com', 'role' => User::ROLE_SOLICITANTE]);
        User::factory()->create(['name' => 'Carlos Comprador', 'email' => 'carlos@hiper.com', 'role' => User::ROLE_COMPRAS]);
        // Nome que não lembra nenhum dos procurados abaixo (o administrador também é uma conta livre).
        $this->admin = User::factory()->create(['name' => 'Admin Geral', 'email' => 'admin@hiper.com', 'role' => User::ROLE_ADMIN]);
    }

    /** Entra como setor (e sai do anterior: a sessão guarda a marca de um setor só). */
    private function comoSetor(SolicitacaoSetor $setor): static
    {
        $this->flushSession();
        Auth::guard('setor')->login($setor);

        return $this;
    }

    private function comoAdmin(): static
    {
        return $this->actingAs($this->admin);
    }

    private function novaPessoa(SolicitacaoSetor $setor, array $dados): TestResponse
    {
        return $this->post(route('configuracoes.pessoas-setores.pessoas.store', $setor), $dados);
    }

    /** @return list<string> os nomes sugeridos, na ordem */
    private function sugestoes(string $nome): array
    {
        return array_column($this->getJson(route('configuracoes.pessoas-setores.contas', ['nome' => $nome]))->assertOk()->json('contas'), 'nome');
    }

    public function test_so_cria_tabela_nova(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_15_100000_create_solicitacao_pessoa_contas.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
        $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
    }

    public function test_so_o_administrador_ve_as_contas(): void
    {
        $url = route('configuracoes.pessoas-setores.contas', ['nome' => 'mariana']);
        $this->getJson($url)->assertUnauthorized();
        // Com a senha do setor não: as sugestões mostram as contas do sistema.
        $this->comoSetor($this->eficiencia)->getJson($url)->assertUnauthorized();
        $this->getJson('/setor/contas?nome=mariana')->assertNotFound();
        // Conta que não é de administrador, nem com o setor aberto junto.
        $this->actingAs($this->mariana)->getJson($url)->assertForbidden();
        $this->comoAdmin()->getJson($url)->assertOk();
    }

    public function test_sugere_as_contas_com_nome_parecido(): void
    {
        $this->comoAdmin();

        // Igual primeiro; uma letra a mais ("Marianna") também é parecido; "Maria" não.
        $this->assertSame(['Mariana Souza', 'Marianna Lopes'], $this->sugestoes('mariana'));
        // Ainda digitando, sem acento, maiúscula ou espaço a mais.
        $this->assertSame(['Maria da Silva', 'Mariana Souza', 'Marianna Lopes'], $this->sugestoes('mari'));
        $this->assertSame(['João Pedro Alves'], $this->sugestoes('  JOAO   pedro '));
        $this->assertSame(['João Pedro Alves'], $this->sugestoes('Luiz Pedro'));
        // Muito curto ou só "da": nada.
        $this->assertSame([], $this->sugestoes('m'));
        $this->assertSame([], $this->sugestoes('da'));
        $this->assertSame([], $this->sugestoes('Fernanda'));

        // A tela recebe o nome e o e-mail só em parte, nada mais da conta.
        $conta = $this->getJson(route('configuracoes.pessoas-setores.contas', ['nome' => 'mariana souza']))->json('contas.0');
        $this->assertSame(['id' => $this->mariana->id, 'nome' => 'Mariana Souza', 'email' => 'ma•••@hiper.com'], $conta);
    }

    public function test_a_conta_do_hipermon_nunca_aparece_nem_se_liga(): void
    {
        $robo = User::hipermon();
        $this->assertNotNull($robo);
        $this->comoAdmin();

        $this->assertSame([], $this->sugestoes($robo->name));
        $this->novaPessoa($this->eficiencia, ['pessoa' => 'Hipermon', 'user_id' => $robo->id])->assertSessionHasErrors('user_id');
        $this->assertSame(0, $this->eficiencia->pessoas()->count());
    }

    public function test_pessoa_nova_ja_entra_ligada_a_conta_escolhida(): void
    {
        $this->comoAdmin();
        $this->novaPessoa($this->eficiencia, ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $pessoa = $this->eficiencia->pessoas()->sole();
        $this->assertSame($this->mariana->id, $pessoa->vinculo->user_id);

        $this->get(route('solicitacoes.setores.ajustes', $this->eficiencia))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Solicitacoes/AjustesDoSetor')
            ->where('pessoas.0.nome', 'Mariana Souza')
            ->where('pessoas.0.conta', ['id' => $this->mariana->id, 'nome' => 'Mariana Souza', 'email' => 'ma•••@hiper.com']));

        // Sem conta escolhida continua como antes: só o nome.
        $this->novaPessoa($this->eficiencia, ['pessoa' => 'Zé da Limpeza'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->eficiencia->pessoas()->where('nome', 'Zé da Limpeza')->sole()->vinculo);
    }

    public function test_conta_que_ja_esta_num_setor_nao_aparece_nem_entra_em_outro(): void
    {
        $this->comoAdmin()
            ->novaPessoa($this->comercial, ['pessoa' => 'Mariana', 'user_id' => $this->mariana->id])->assertSessionHasNoErrors();

        // Nem no mesmo setor, nem em outro: a conta já tem lugar.
        $this->assertSame(['Marianna Lopes'], $this->sugestoes('mariana'));

        // Mandando assim mesmo (tela antiga aberta): recusa e não põe a pessoa na lista.
        $this->novaPessoa($this->eficiencia, ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])
            ->assertSessionHasErrors(['user_id' => 'A conta de Mariana Souza já está no setor Comercial. Uma conta fica em um setor só.']);
        $this->assertSame(0, $this->eficiencia->pessoas()->count());

        // Nem ligando alguém que já está na lista.
        $mari = $this->eficiencia->pessoas()->create(['nome' => 'Mari']);
        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $mari), ['user_id' => $this->mariana->id])->assertSessionHasErrors('user_id');
        $this->assertNull($mari->fresh()->vinculo);
        $this->assertSame(1, SolicitacaoPessoaConta::where('user_id', $this->mariana->id)->count());
    }

    public function test_quem_sai_da_lista_solta_a_conta(): void
    {
        $this->comoAdmin()
            ->novaPessoa($this->comercial, ['pessoa' => 'Mariana', 'user_id' => $this->mariana->id]);
        $pessoa = $this->comercial->pessoas()->sole();

        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $pessoa), ['ativo' => false])->assertRedirect();
        $this->assertNull($pessoa->fresh()->vinculo);

        // Agora pode entrar em outro setor.
        $this->assertContains('Mariana Souza', $this->sugestoes('mariana'));
        $this->novaPessoa($this->eficiencia, ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])->assertSessionHasNoErrors();

        // E quem volta para a lista do Comercial volta sem a conta (ela está na Eficiência agora).
        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $pessoa), ['ativo' => true])->assertRedirect();
        $this->assertTrue($pessoa->fresh()->ativo);
        $this->assertNull($pessoa->fresh()->vinculo);

        // Renomear não mexe na conta.
        $mari = $this->eficiencia->pessoas()->sole();
        $this->patch(route('configuracoes.pessoas-setores.pessoas.update', $mari), ['nome' => 'Mari'])->assertRedirect();
        $this->assertSame($this->mariana->id, $mari->fresh()->vinculo->user_id);

        // A regra é da pessoa, não da tela: saindo da lista por qualquer caminho, a conta fica livre.
        $mari->fresh()->update(['ativo' => false]);
        $this->assertNull($mari->fresh()->vinculo);
    }

    public function test_ligar_e_soltar_quem_ja_esta_na_lista(): void
    {
        $joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $outra = $this->eficiencia->pessoas()->create(['nome' => 'Jota']);
        $saiu = $this->eficiencia->pessoas()->create(['nome' => 'Joana', 'ativo' => false]);
        $this->comoAdmin();

        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $joao), ['user_id' => $this->joao->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->joao->id, $joao->fresh()->vinculo->user_id);
        $this->assertSame([], $this->sugestoes('joao'));

        // A mesma conta em outra pessoa do mesmo setor: não.
        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $outra), ['user_id' => $this->joao->id])
            ->assertSessionHasErrors(['user_id' => 'A conta de João Pedro Alves já está na lista deste setor, com João.']);

        // Trocar a conta de quem já tem uma solta a anterior.
        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $joao), ['user_id' => $this->marianna->id])->assertSessionHasNoErrors();
        $this->assertSame($this->marianna->id, $joao->fresh()->vinculo->user_id);
        $this->assertSame(['João Pedro Alves'], $this->sugestoes('joao'));

        $this->delete(route('configuracoes.pessoas-setores.pessoas.conta.destroy', $joao))->assertRedirect();
        $this->assertNull($joao->fresh()->vinculo);
        $this->assertTrue($joao->fresh()->ativo);

        // Quem saiu da lista precisa voltar antes.
        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $saiu), ['user_id' => $this->joao->id])
            ->assertSessionHasErrors(['user_id' => 'Volte a pessoa para a lista antes de ligar a conta.']);
        $this->put(route('configuracoes.pessoas-setores.pessoas.conta', $joao), ['user_id' => 999999])->assertSessionHasErrors('user_id');
        $this->assertSame(0, SolicitacaoPessoaConta::count());
    }

    public function test_o_banco_nao_deixa_a_mesma_conta_em_dois_lugares(): void
    {
        $uma = $this->eficiencia->pessoas()->create(['nome' => 'Mariana']);
        $outra = $this->comercial->pessoas()->create(['nome' => 'Mariana S.']);
        SolicitacaoPessoaConta::create(['pessoa_id' => $uma->id, 'user_id' => $this->mariana->id]);

        $this->expectException(QueryException::class);
        SolicitacaoPessoaConta::create(['pessoa_id' => $outra->id, 'user_id' => $this->mariana->id]);
    }

    public function test_conta_apagada_so_deixa_a_pessoa_sem_conta(): void
    {
        $pessoa = $this->eficiencia->pessoas()->create(['nome' => 'Carlos']);
        $carlos = User::where('email', 'carlos@hiper.com')->sole();
        SolicitacaoPessoaConta::create(['pessoa_id' => $pessoa->id, 'user_id' => $carlos->id]);

        $carlos->delete();

        $this->assertTrue(SolicitacaoPessoa::whereKey($pessoa->id)->exists());
        $this->assertNull($pessoa->fresh()->vinculo->user_id);
        $this->comoAdmin()->get(route('solicitacoes.setores.ajustes', $this->eficiencia))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pessoas.0.nome', 'Carlos')->where('pessoas.0.conta', null));
    }
}
