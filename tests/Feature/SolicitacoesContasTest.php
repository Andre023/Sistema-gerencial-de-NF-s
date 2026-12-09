<?php

namespace Tests\Feature;

use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Solicitações: ligar quem está na lista do setor à conta dele no sistema.
 * Ao digitar o nome aparecem as contas com nome parecido; conta que já está
 * em algum setor não aparece (uma conta, um setor); quem sai da lista solta
 * a conta.
 */
class SolicitacoesContasTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private User $mariana;
    private User $marianna;
    private User $joao;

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
    }

    /** Entra como setor (e sai do anterior: a sessão guarda a marca de um setor só). */
    private function comoSetor(SolicitacaoSetor $setor): static
    {
        $this->flushSession();
        Auth::guard('setor')->login($setor);

        return $this;
    }

    /** @return list<string> os nomes sugeridos, na ordem */
    private function sugestoes(string $nome): array
    {
        return array_column($this->getJson(route('solicitacoes.setor.contas', ['nome' => $nome]))->assertOk()->json('contas'), 'nome');
    }

    public function test_so_cria_tabela_nova(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_15_100000_create_solicitacao_pessoa_contas.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
        $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
    }

    public function test_so_o_setor_logado_ve_as_contas(): void
    {
        $this->getJson(route('solicitacoes.setor.contas', ['nome' => 'mariana']))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->getJson(route('solicitacoes.setor.contas', ['nome' => 'mariana']))->assertUnauthorized();
    }

    public function test_sugere_as_contas_com_nome_parecido(): void
    {
        $this->comoSetor($this->eficiencia);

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
        $conta = $this->getJson(route('solicitacoes.setor.contas', ['nome' => 'mariana souza']))->json('contas.0');
        $this->assertSame(['id' => $this->mariana->id, 'nome' => 'Mariana Souza', 'email' => 'ma•••@hiper.com'], $conta);
    }

    public function test_a_conta_do_hipermon_nunca_aparece_nem_se_liga(): void
    {
        $robo = User::hipermon();
        $this->assertNotNull($robo);
        $this->comoSetor($this->eficiencia);

        $this->assertSame([], $this->sugestoes($robo->name));
        $this->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Hipermon', 'user_id' => $robo->id])->assertSessionHasErrors('user_id');
        $this->assertSame(0, $this->eficiencia->pessoas()->count());
    }

    public function test_pessoa_nova_ja_entra_ligada_a_conta_escolhida(): void
    {
        $this->comoSetor($this->eficiencia);
        $this->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $pessoa = $this->eficiencia->pessoas()->sole();
        $this->assertSame($this->mariana->id, $pessoa->vinculo->user_id);

        $this->get(route('solicitacoes.setor.ajustes'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Solicitacoes/Setor/Ajustes')
            ->where('pessoas.0.nome', 'Mariana Souza')
            ->where('pessoas.0.conta', ['id' => $this->mariana->id, 'nome' => 'Mariana Souza', 'email' => 'ma•••@hiper.com']));

        // Sem conta escolhida continua como antes: só o nome.
        $this->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Zé da Limpeza'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->eficiencia->pessoas()->where('nome', 'Zé da Limpeza')->sole()->vinculo);
    }

    public function test_conta_que_ja_esta_num_setor_nao_aparece_nem_entra_em_outro(): void
    {
        $this->comoSetor($this->comercial)
            ->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Mariana', 'user_id' => $this->mariana->id])->assertSessionHasNoErrors();

        // Nem no próprio setor, nem em outro: a conta já tem lugar.
        $this->assertSame(['Marianna Lopes'], $this->sugestoes('mariana'));
        $this->comoSetor($this->eficiencia);
        $this->assertSame(['Marianna Lopes'], $this->sugestoes('mariana'));

        // Mandando assim mesmo (tela antiga aberta): recusa e não põe a pessoa na lista.
        $this->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])
            ->assertSessionHasErrors(['user_id' => 'A conta de Mariana Souza já está no setor Comercial. Uma conta fica em um setor só.']);
        $this->assertSame(0, $this->eficiencia->pessoas()->count());

        // Nem ligando alguém que já está na lista.
        $mari = $this->eficiencia->pessoas()->create(['nome' => 'Mari']);
        $this->put(route('solicitacoes.setor.pessoas.conta', $mari), ['user_id' => $this->mariana->id])->assertSessionHasErrors('user_id');
        $this->assertNull($mari->fresh()->vinculo);
        $this->assertSame(1, SolicitacaoPessoaConta::where('user_id', $this->mariana->id)->count());
    }

    public function test_quem_sai_da_lista_solta_a_conta(): void
    {
        $this->comoSetor($this->comercial)
            ->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Mariana', 'user_id' => $this->mariana->id]);
        $pessoa = $this->comercial->pessoas()->sole();

        $this->patch(route('solicitacoes.setor.pessoas.update', $pessoa), ['ativo' => false])->assertRedirect();
        $this->assertNull($pessoa->fresh()->vinculo);

        // Agora pode entrar em outro setor.
        $this->comoSetor($this->eficiencia);
        $this->assertContains('Mariana Souza', $this->sugestoes('mariana'));
        $this->post(route('solicitacoes.setor.pessoas.store'), ['pessoa' => 'Mariana Souza', 'user_id' => $this->mariana->id])->assertSessionHasNoErrors();

        // E quem volta para a lista do Comercial volta sem a conta (ela está na Eficiência agora).
        $this->comoSetor($this->comercial)->patch(route('solicitacoes.setor.pessoas.update', $pessoa), ['ativo' => true])->assertRedirect();
        $this->assertTrue($pessoa->fresh()->ativo);
        $this->assertNull($pessoa->fresh()->vinculo);

        // Renomear não mexe na conta.
        $mari = $this->eficiencia->pessoas()->sole();
        $this->comoSetor($this->eficiencia)->patch(route('solicitacoes.setor.pessoas.update', $mari), ['nome' => 'Mari'])->assertRedirect();
        $this->assertSame($this->mariana->id, $mari->fresh()->vinculo->user_id);

        // A regra é da pessoa, não da tela: saindo da lista por qualquer caminho, a conta fica livre.
        $mari->fresh()->update(['ativo' => false]);
        $this->assertNull($mari->fresh()->vinculo);
    }

    public function test_ligar_e_soltar_quem_ja_esta_na_lista(): void
    {
        $joao = $this->eficiencia->pessoas()->create(['nome' => 'João']);
        $outra = $this->eficiencia->pessoas()->create(['nome' => 'Jota']);
        $doComercial = $this->comercial->pessoas()->create(['nome' => 'Pedro']);
        $saiu = $this->eficiencia->pessoas()->create(['nome' => 'Joana', 'ativo' => false]);
        $this->comoSetor($this->eficiencia);

        $this->put(route('solicitacoes.setor.pessoas.conta', $joao), ['user_id' => $this->joao->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->joao->id, $joao->fresh()->vinculo->user_id);
        $this->assertSame([], $this->sugestoes('joao'));

        // A mesma conta em outra pessoa do mesmo setor: não.
        $this->put(route('solicitacoes.setor.pessoas.conta', $outra), ['user_id' => $this->joao->id])
            ->assertSessionHasErrors(['user_id' => 'A conta de João Pedro Alves já está na lista deste setor, com João.']);

        // Trocar a conta de quem já tem uma solta a anterior.
        $this->put(route('solicitacoes.setor.pessoas.conta', $joao), ['user_id' => $this->marianna->id])->assertSessionHasNoErrors();
        $this->assertSame($this->marianna->id, $joao->fresh()->vinculo->user_id);
        $this->assertSame(['João Pedro Alves'], $this->sugestoes('joao'));

        $this->delete(route('solicitacoes.setor.pessoas.conta.destroy', $joao))->assertRedirect();
        $this->assertNull($joao->fresh()->vinculo);
        $this->assertTrue($joao->fresh()->ativo);

        // Gente de outro setor não se mexe daqui; quem saiu da lista precisa voltar antes.
        $this->put(route('solicitacoes.setor.pessoas.conta', $doComercial), ['user_id' => $this->joao->id])->assertNotFound();
        $this->delete(route('solicitacoes.setor.pessoas.conta.destroy', $doComercial))->assertNotFound();
        $this->put(route('solicitacoes.setor.pessoas.conta', $saiu), ['user_id' => $this->joao->id])
            ->assertSessionHasErrors(['user_id' => 'Volte a pessoa para a lista antes de ligar a conta.']);
        $this->put(route('solicitacoes.setor.pessoas.conta', $joao), ['user_id' => 999999])->assertSessionHasErrors('user_id');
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
        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.ajustes'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pessoas.0.nome', 'Carlos')->where('pessoas.0.conta', null));
    }
}
