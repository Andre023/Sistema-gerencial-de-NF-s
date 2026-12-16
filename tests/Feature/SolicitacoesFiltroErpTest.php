<?php

namespace Tests\Feature;

use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Models\User;
use App\Support\Solicitacoes\FormatoDoErp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pedido do Samuell (14/12/2026):
 *
 *   • quem pede vê os pedidos que fez, os que são para ele e a fila do setor dele;
 *   • um tipo da Eficiência Operacional ("Acerto de estoque") tem a descrição no
 *     formato 00000000000000;0000000.000, completada com zeros;
 *   • as listas filtram pelos tipos mais pedidos;
 *   • filtrada por esse tipo, a lista baixa um .txt com os itens, um por linha,
 *     para o setor mandar ao ERP.
 */
class SolicitacoesFiltroErpTest extends TestCase
{
    use RefreshDatabase;

    private SolicitacaoSetor $eficiencia;
    private SolicitacaoSetor $comercial;
    private SolicitacaoTipo $acerto;
    private SolicitacaoTipo $etiqueta;
    private SolicitacaoPessoa $maria;
    private User $contaMaria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eficiencia = SolicitacaoSetor::create(['nome' => 'Eficiência Operacional', 'slug' => 'eficiencia-operacional', 'password' => 'senha-eo']);
        $this->comercial = SolicitacaoSetor::create(['nome' => 'Comercial', 'slug' => 'comercial', 'password' => 'senha-com']);
        $this->acerto = $this->eficiencia->tipos()->create(['nome' => 'Acerto de estoque']);
        $this->acerto->usarFormatoDoErp(true);
        $this->etiqueta = $this->eficiencia->tipos()->create(['nome' => 'Etiqueta']);
        $this->maria = $this->eficiencia->pessoas()->create(['nome' => 'Maria']);
        $this->contaMaria = User::factory()->create(['name' => 'Maria Souza', 'role' => User::ROLE_SOLICITANTE]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $this->maria->id, 'user_id' => $this->contaMaria->id]);
    }

    private function pedir(SolicitacaoSetor $setor, array $dados = []): Solicitacao
    {
        $this->post(route('solicitacoes.publico.enviar', $setor->slug), array_merge([
            'nome' => 'Carlos Comprador', 'descricao' => 'Trocar a etiqueta do café.', 'tipo' => 'outro',
        ], $dados))->assertRedirect()->assertSessionHasNoErrors();

        return Solicitacao::latest('id')->firstOrFail();
    }

    private function acerto(string $itens, array $dados = []): Solicitacao
    {
        return $this->pedir($this->eficiencia, ['tipo' => $this->acerto->id, 'descricao' => $itens, ...$dados]);
    }

    private function comoSetor(SolicitacaoSetor $setor): static
    {
        $this->flushSession();
        Auth::guard('setor')->login($setor);

        return $this;
    }

    public function test_so_cria_tabela_nova(): void
    {
        $arquivo = file_get_contents(database_path('migrations/2026_12_17_100000_create_solicitacao_tipo_formatos.php'));
        $this->assertStringNotContainsString('Schema::table(', $arquivo);
        $this->assertStringNotContainsString('cascadeOnDelete', $arquivo);
        $this->assertSame(1, substr_count($arquivo, 'Schema::create('));
    }

    // ─── O formato do ERP ────────────────────────────────────────────────────

    public function test_formato_completa_com_zeros(): void
    {
        $casos = [
            '7891234567890;12'        => '07891234567890;0000012.000',
            '7891234567890;12,5'      => '07891234567890;0000012.500',
            '7891234567890;12.5'      => '07891234567890;0000012.500',
            '00000000000001;0000001.000' => '00000000000001;0000001.000',
            '123;0,125'               => '00000000000123;0000000.125',
            '123;,5'                  => '00000000000123;0000000.500',
            '123;1.234,5'             => '00000000000123;0001234.500',
            '123;1.234.567'           => '00000000000123;1234567.000',
            '123;9999999,999'         => '00000000000123;9999999.999',
            '123;1,5000'              => '00000000000123;0000001.500',
            '  123 ; 4  '             => '00000000000123;0000004.000',
            "123\t4"                  => '00000000000123;0000004.000',
            '123 4'                   => '00000000000123;0000004.000',
            '789 1234 567890;2'       => '07891234567890;0000002.000',
            '123;4;'                  => '00000000000123;0000004.000',
            '12345678901234;0'        => '12345678901234;0000000.000',
        ];
        foreach ($casos as $entrada => $esperado) {
            $this->assertSame([$esperado, null], FormatoDoErp::linha($entrada), "Entrada: {$entrada}");
        }
    }

    public function test_formato_recusa_o_que_nao_cabe_em_vez_de_cortar(): void
    {
        $erros = [
            '123'                  => 'falta a quantidade',
            ';4'                   => 'falta o código',
            '123;'                 => 'falta a quantidade',
            'ABC;4'                => 'só pode ter números',
            '123456789012345;1'    => 'o código tem 15 números',
            '123;-4'               => 'não pode ser negativa',
            '123;10000000'         => 'passa de 9.999.999',
            '123;1,2345'           => 'até 3 casas',
            '123;4 un'             => 'só pode ter números',
            '123;1.2.3'            => 'não deu para entender',
            '123;4;5'              => 'um item por linha',
        ];
        foreach ($erros as $entrada => $trecho) {
            [$linha, $erro] = FormatoDoErp::linha($entrada);
            $this->assertNull($linha, "Entrada: {$entrada}");
            $this->assertStringContainsString($trecho, (string) $erro, "Entrada: {$entrada}");
        }
    }

    public function test_formato_ignora_linha_em_branco_e_diz_a_linha_do_erro(): void
    {
        $r = FormatoDoErp::normalizar("123;4\r\n\r\n  \nABC;1\n456;2,5");

        $this->assertSame(['00000000000123;0000004.000', '00000000000456;0000002.500'], $r['linhas']);
        $this->assertCount(1, $r['erros']);
        $this->assertStringStartsWith('Linha 4:', $r['erros'][0]);
        $this->assertSame(['Digite pelo menos um item, no formato código;quantidade.'], FormatoDoErp::normalizar("\n \n")['erros']);
    }

    // ─── O pedido de um tipo do ERP ──────────────────────────────────────────

    public function test_formulario_diz_qual_tipo_e_do_erp(): void
    {
        $this->get(route('solicitacoes.publico.formulario', $this->eficiencia->slug))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tipos', [
                ['id' => $this->acerto->id, 'nome' => 'Acerto de estoque', 'erp' => true],
                ['id' => $this->etiqueta->id, 'nome' => 'Etiqueta', 'erp' => false],
            ]));
    }

    public function test_pedido_do_tipo_do_erp_guarda_os_itens_no_formato(): void
    {
        $s = $this->acerto("7891234567890;12,5\n\n123;4");

        $this->assertSame("07891234567890;0000012.500\n00000000000123;0000004.000", $s->descricao);
        $this->assertSame('Acerto de estoque', $s->tipo);
    }

    public function test_pedido_do_tipo_do_erp_fora_do_formato_volta_com_a_linha(): void
    {
        $antes = Solicitacao::count();

        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carlos', 'tipo' => $this->acerto->id, 'descricao' => "123;4\nacertar o café da loja 2",
        ])->assertSessionHasErrors(['descricao' => 'Linha 2: escreva no formato código;quantidade, um item por linha.']);

        $this->assertSame($antes, Solicitacao::count());
    }

    public function test_outros_tipos_continuam_com_texto_livre(): void
    {
        $s = $this->pedir($this->eficiencia, ['tipo' => $this->etiqueta->id, 'descricao' => '123;4 trocar etiqueta']);
        $this->assertSame('123;4 trocar etiqueta', $s->descricao);

        // O texto livre continua com o limite de 2.000; a lista do ERP pode ser maior.
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carlos', 'tipo' => $this->etiqueta->id, 'descricao' => str_repeat('a', 2001),
        ])->assertSessionHasErrors('descricao');
        $s = $this->acerto(str_repeat("7891234567890;1\n", 150));
        $this->assertSame(150, substr_count($s->descricao, "\n") + 1);
    }

    public function test_tipo_do_erp_de_outro_setor_nao_vale(): void
    {
        $doComercial = $this->comercial->tipos()->create(['nome' => 'Acerto']);
        $doComercial->usarFormatoDoErp(true);

        // Mandar o id do tipo de outro setor não liga o formato aqui (e o tipo é recusado).
        $this->post(route('solicitacoes.publico.enviar', $this->eficiencia->slug), [
            'nome' => 'Carlos', 'tipo' => $doComercial->id, 'descricao' => '123;4',
        ])->assertSessionHasErrors(['tipo' => 'Escolha o tipo do pedido.']);
    }

    // ─── Ajustes do setor (só o administrador): ligar e desligar o formato ──

    public function test_administrador_liga_e_desliga_o_formato_do_tipo(): void
    {
        // Com a senha do setor, ou conta que não é de administrador: não liga nem desliga.
        $this->comoSetor($this->eficiencia)->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $this->etiqueta]), ['erp' => true])
            ->assertRedirect(route('login'));
        $this->actingAs($this->contaMaria)->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $this->etiqueta]), ['erp' => true])
            ->assertForbidden();
        $this->assertFalse($this->etiqueta->fresh()->temFormatoDoErp());

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->get(route('solicitacoes.setores.ajustes', $this->eficiencia))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tipos.0.nome', 'Acerto de estoque')->where('tipos.0.erp', true)->where('tipos.1.erp', false));

        $this->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $this->etiqueta]), ['erp' => true])->assertRedirect();
        $this->assertTrue($this->etiqueta->fresh()->temFormatoDoErp());

        $this->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $this->acerto]), ['erp' => false])->assertRedirect();
        $this->assertFalse($this->acerto->fresh()->temFormatoDoErp());
        $this->assertSame('Acerto de estoque', $this->acerto->fresh()->nome);

        // Tipo de outro setor pelo endereço deste: 404, como se não existisse.
        $doComercial = $this->comercial->tipos()->create(['nome' => 'Outro']);
        $this->patch(route('solicitacoes.setores.tipos.update', [$this->eficiencia, $doComercial]), ['erp' => true])->assertNotFound();
        $this->assertFalse($doComercial->fresh()->temFormatoDoErp());
    }

    public function test_desligar_o_formato_nao_muda_os_pedidos(): void
    {
        $s = $this->acerto('123;4');
        $this->acerto->usarFormatoDoErp(false);

        $this->assertSame('00000000000123;0000004.000', $s->fresh()->descricao);
        $this->assertSame(2, SolicitacaoTipo::count()); // nenhum tipo some
    }

    // ─── Filtro por tipo e o .txt, na fila do setor ──────────────────────────

    public function test_fila_filtra_pelos_tipos_mais_pedidos(): void
    {
        $this->acerto('1;1');
        $this->acerto('2;2');
        $this->pedir($this->eficiencia, ['tipo' => $this->etiqueta->id]);
        $this->pedir($this->eficiencia); // outro assunto
        $this->pedir($this->eficiencia);
        $this->pedir($this->eficiencia);

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tipo', null)
                ->where('erp', null)
                ->where('tipos', [
                    ['id' => 'outro', 'nome' => 'Outro assunto', 'setor' => null, 'n' => 3, 'erp' => false],
                    ['id' => $this->acerto->id, 'nome' => 'Acerto de estoque', 'setor' => null, 'n' => 2, 'erp' => true],
                    ['id' => $this->etiqueta->id, 'nome' => 'Etiqueta', 'setor' => null, 'n' => 1, 'erp' => false],
                ])
                ->where('solicitacoes.total', 6));

        $this->get(route('solicitacoes.setor.painel', ['tipo' => $this->etiqueta->id]))
            ->assertInertia(fn (Assert $page) => $page->where('tipo', $this->etiqueta->id)->where('solicitacoes.total', 1)->where('erp', null));
        $this->get(route('solicitacoes.setor.painel', ['tipo' => 'outro']))
            ->assertInertia(fn (Assert $page) => $page->where('tipo', 'outro')->where('solicitacoes.total', 3));
    }

    public function test_fila_filtrada_pelo_tipo_do_erp_baixa_o_txt(): void
    {
        $um = $this->acerto("7891234567890;12,5\n123;4");
        // Desde 14/12/2026 todo Acerto de estoque é urgente (a prioridade mandada não vale).
        $urgente = $this->acerto('555;1', ['prioridade' => 'baixa']);
        $resolvido = $this->acerto('999;9');
        $resolvido->update(['status' => Solicitacao::RESOLVIDA]);
        $this->pedir($this->eficiencia, ['tipo' => $this->etiqueta->id]);
        // Pedido de antes do formato, com texto livre: fica de fora e a tela diz qual.
        $antigo = Solicitacao::create([
            'codigo' => Solicitacao::novoCodigo(), 'setor_id' => $this->eficiencia->id, 'tipo_id' => $this->acerto->id, 'tipo' => 'Acerto de estoque',
            'descricao' => 'acertar o café', 'solicitante_nome' => 'Fulano', 'status' => Solicitacao::ABERTA,
        ]);

        $this->comoSetor($this->eficiencia)->get(route('solicitacoes.setor.painel', ['tipo' => $this->acerto->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('solicitacoes.total', 3)
                ->where('erp', [
                    'tipo' => 'Acerto de estoque', 'loja' => null, 'exigeLoja' => false, 'pedidos' => 2, 'linhas' => 3,
                    'foraDoFormato' => [Solicitacao::codigoLegivel($antigo->codigo)], 'totalForaDoFormato' => 1,
                ])
                // Sem lojas no cadastro (nem nos pedidos), o filtro por loja fica vazio e o .txt sai como antes.
                ->where('lojasDoFiltro', []));

        // Em aberto (a aba padrão), na ordem da fila: todos urgentes, o mais antigo primeiro. CRLF no fim de cada linha.
        $this->assertSame('urgente', $urgente->prioridade());
        $resposta = $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id]))->assertOk();
        $this->assertSame("07891234567890;0000012.500\r\n00000000000123;0000004.000\r\n00000000000555;0000001.000\r\n", $resposta->getContent());
        $this->assertStringStartsWith('text/plain', $resposta->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/attachment; filename="acerto-de-estoque-\d{4}-\d{2}-\d{2}-\d{6}\.txt"/', $resposta->headers->get('Content-Disposition'));

        // Baixar não muda nada nos pedidos.
        $this->assertSame(Solicitacao::ABERTA, $um->fresh()->status);
        $this->assertSame(Solicitacao::ABERTA, $urgente->fresh()->status);

        // Na aba "Todas", o resolvido também vai; com a busca, só o que ela acha.
        $todas = $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'aba' => 'todas']))->getContent();
        $this->assertStringContainsString('00000000000999;0000009.000', $todas);
        $this->assertSame("00000000000555;0000001.000\r\n", $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id, 'busca' => $urgente->codigo]))->getContent());
    }

    public function test_txt_so_para_tipo_do_erp_e_so_para_o_proprio_setor(): void
    {
        $this->acerto('123;4');
        $doComercial = $this->comercial->tipos()->create(['nome' => 'Acerto']);
        $doComercial->usarFormatoDoErp(true);
        $this->pedir($this->comercial, ['tipo' => $doComercial->id, 'descricao' => '777;7']);

        // Sem entrar como setor: vai para a tela de entrar.
        $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->acerto->id]))->assertRedirect(route('solicitacoes.setor.entrar'));

        $this->comoSetor($this->eficiencia);
        $this->get(route('solicitacoes.setor.erp', ['tipo' => $this->etiqueta->id]))->assertNotFound();
        $this->get(route('solicitacoes.setor.erp'))->assertNotFound();
        // O tipo do ERP do Comercial não abre os pedidos do Comercial para a Eficiência.
        $this->get(route('solicitacoes.setor.erp', ['tipo' => $doComercial->id]))->assertNotFound();
        $this->get(route('solicitacoes.setor.painel', ['tipo' => $doComercial->id]))
            ->assertInertia(fn (Assert $page) => $page->where('erp', null)->where('solicitacoes.total', 0));
    }

    // ─── Solicitações da conta: feitos por mim, para mim e a fila do setor ───

    public function test_conta_no_setor_ve_as_tres_listas(): void
    {
        $outraConta = User::factory()->create(['role' => User::ROLE_SOLICITANTE]);
        $this->actingAs($this->contaMaria);
        $feitoPorMaria = $this->pedir($this->comercial, ['nome' => 'Maria Souza']);
        auth()->logout();
        $paraMaria = $this->pedir($this->eficiencia, ['pessoa_id' => $this->maria->id]);
        $doSetor = $this->acerto('123;4');

        $this->actingAs($this->contaMaria)->get(route('solicitacoes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ver', 'meus')
                ->where('visoes', [['id' => 'meus', 'abertas' => 1], ['id' => 'para-mim', 'abertas' => 1], ['id' => 'fila', 'abertas' => 2]])
                ->where('pedidos.dados.0.codigo', $feitoPorMaria->codigo)
                ->has('pedidos.dados', 1)
                // "Ver detalhes" dos próprios pedidos: sem quem está fazendo e sem o histórico.
                ->missing('pedidos.dados.0.eventos')
                ->missing('pedidos.dados.0.pessoa')
                ->where('erp', null));

        $this->get(route('solicitacoes.index', ['ver' => 'fila']))
            ->assertInertia(fn (Assert $page) => $page->where('ver', 'fila')
                // Nas listas do setor, "Ver detalhes" mostra o histórico.
                ->where('pedidos.dados.0.eventos.0.tipo', 'criada')
                ->where('pedidos.dados', fn ($d) => collect($d)->pluck('codigo')->sort()->values()->all() === collect([$paraMaria->codigo, $doSetor->codigo])->sort()->values()->all())
                ->where('tipos.0.id', $this->acerto->id));

        // Filtrada pelo tipo do ERP, a fila da conta também baixa o .txt (sem a senha do setor).
        $this->get(route('solicitacoes.index', ['ver' => 'fila', 'tipo' => $this->acerto->id]))
            ->assertInertia(fn (Assert $page) => $page->where('erp.linhas', 1)->where('pedidos.total', 1));
        $this->assertSame("00000000000123;0000004.000\r\n", $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id]))->assertOk()->getContent());
        // Os próprios pedidos não baixam o .txt.
        $this->get(route('solicitacoes.erp', ['tipo' => $this->acerto->id]))->assertNotFound();

        // Conta fora dos setores: só "Feitos por mim", e o ?ver=fila não abre fila nenhuma.
        $this->actingAs($outraConta)->get(route('solicitacoes.index', ['ver' => 'fila']))
            ->assertInertia(fn (Assert $page) => $page->where('ver', 'meus')->where('visoes', [['id' => 'meus', 'abertas' => 0]])->has('pedidos.dados', 0));
        $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id]))->assertNotFound();
    }

    public function test_fila_da_conta_e_so_do_setor_dela(): void
    {
        $joana = $this->comercial->pessoas()->create(['nome' => 'Joana']);
        $contaJoana = User::factory()->create(['role' => User::ROLE_SOLICITANTE]);
        SolicitacaoPessoaConta::create(['pessoa_id' => $joana->id, 'user_id' => $contaJoana->id]);
        $this->acerto('123;4');
        $doComercial = $this->pedir($this->comercial);

        $this->actingAs($contaJoana)->get(route('solicitacoes.index', ['ver' => 'fila', 'tipo' => $this->acerto->id]))
            ->assertInertia(fn (Assert $page) => $page->where('noSetor.setor', 'Comercial')->where('pedidos.total', 0)->where('erp', null));
        $this->get(route('solicitacoes.index', ['ver' => 'fila']))
            ->assertInertia(fn (Assert $page) => $page->where('pedidos.total', 1)->where('pedidos.dados.0.codigo', $doComercial->codigo));
        $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id]))->assertNotFound();
    }

    public function test_conta_sem_a_tela_de_solicitacoes_nao_baixa(): void
    {
        $this->get(route('solicitacoes.erp', ['ver' => 'fila', 'tipo' => $this->acerto->id]))->assertRedirect(route('login'));
    }

    // ─── Todas as solicitações (administrador) ───────────────────────────────

    public function test_administrador_filtra_por_tipo_baixa_e_corrige_no_formato(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $s = $this->acerto('123;4');
        $this->pedir($this->eficiencia, ['tipo' => $this->etiqueta->id]);

        $this->actingAs($admin)->get(route('solicitacoes.todas.index', ['setor' => $this->eficiencia->id, 'tipo' => $this->acerto->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtros.tipo', $this->acerto->id)
                ->where('solicitacoes.total', 1)
                ->where('erp.linhas', 1)
                ->where('setores.1.tipos.0.erp', true));
        $this->assertSame("00000000000123;0000004.000\r\n", $this->get(route('solicitacoes.todas.erp', ['setor' => $this->eficiencia->id, 'tipo' => $this->acerto->id]))->assertOk()->getContent());

        $this->put(route('solicitacoes.todas.update', $s), [
            'tipo' => $this->acerto->id, 'solicitante' => 'Carlos Comprador', 'prioridade' => 'normal', 'descricao' => "123;4\n9;1,5",
        ])->assertSessionHasNoErrors();
        $this->assertSame("00000000000123;0000004.000\n00000000000009;0000001.500", $s->fresh()->descricao);

        $this->put(route('solicitacoes.todas.update', $s), [
            'tipo' => $this->acerto->id, 'solicitante' => 'Carlos Comprador', 'prioridade' => 'normal', 'descricao' => 'café',
        ])->assertSessionHasErrors('descricao');

        $this->actingAs($this->contaMaria)->get(route('solicitacoes.todas.erp', ['tipo' => $this->acerto->id]))->assertForbidden();
    }
}
