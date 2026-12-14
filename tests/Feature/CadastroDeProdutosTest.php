<?php

namespace Tests\Feature;

use App\Models\FichaCadastro;
use App\Models\FichaFoto;
use App\Models\User;
use App\Models\UsuarioAcesso;
use App\Support\Cadastro\FormularioFicha;
use App\Support\Cadastro\FotosDaFicha;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Cadastro de produtos — as fichas que vieram do Hiper Compras.
 *
 * Cobre a ficha pública (sem login), quem vê o quê, o parecer do comprador, a
 * situação da ficha, as fotos (prazo e teto de espaço), os comentários, o
 * editor do formulário e as áreas na tela de usuários.
 */
class CadastroDeProdutosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $auxiliar;
    private User $compradora;
    private User $outroComprador;
    private User $semArea;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FichaFoto::DISCO);

        $this->admin          = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Admin']);
        $this->auxiliar       = $this->comArea(User::factory()->create(['role' => User::ROLE_PRE_LOTE, 'name' => 'Paula Auxiliar']), 'auxiliar');
        $this->compradora     = $this->comArea(User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Marina Compradora']), 'comprador');
        $this->outroComprador = $this->comArea(User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Carlos Comprador']), 'comprador');
        $this->semArea        = User::factory()->create(['role' => User::ROLE_COMPRAS, 'name' => 'Sem Area']);
    }

    private function comArea(User $user, string $perfil): User
    {
        UsuarioAcesso::create(['user_id' => $user->id, 'perfil_cadastro' => $perfil]);

        return $this->comTelas($user, ['cadastro']);
    }

    /** Uma ficha válida, como a página pública manda (campos padrão). */
    private function envio(array $extra = []): array
    {
        $config = FormularioFicha::atual();

        return array_merge([
            'razao' => 'Laticínios Boa Vista Ltda', 'cnpj' => '11.222.333/0001-81',
            'descricao' => 'Queijo minas frescal 500g', 'marca' => 'Boa Vista', 'peso' => '500 g',
            'ean' => '7891234567895', 'dun' => '', 'compra' => 'Caixa', 'qtd' => '12', 'ncm' => '0406.10.10',
            'codforn' => 'QM500', 'custo' => '12,50', 'gestor' => '', 'observacao' => '',
            'website' => '', 'formRevision' => $config['revision'], 'formSchemaVersion' => $config['schemaVersion'],
        ], $extra);
    }

    /**
     * Envia a ficha como a página pública: multipart, com uma foto (desde
     * 09/12/2026 a foto é obrigatória). Passe 'fotos' => [] para mandar sem.
     */
    private function enviarFicha(array $dados)
    {
        $dados += ['fotos' => [UploadedFile::fake()->createWithContent('foto-1.webp', $this->webp())]];

        return $this->post(route('ficha-publica.receber'), $dados, ['Accept' => 'application/json']);
    }

    private function ficha(array $dados = []): FichaCadastro
    {
        return FichaCadastro::create(array_merge([
            'razao' => 'Fornecedor X', 'descricao' => 'Produto X', 'status' => 'pendente', 'parecer' => '',
            'campos_snapshot' => FormularioFicha::atual()['campos'],
        ], $dados));
    }

    private function webp(): string
    {
        $corpo = 'WEBPVP8 ' . str_repeat("\0", 40);

        return 'RIFF' . pack('V', strlen($corpo)) . $corpo;
    }

    // ── Ficha pública ────────────────────────────────────────────────────────

    public function test_ficha_publica_abre_sem_login(): void
    {
        $this->get(route('ficha-publica.mostrar'))
            ->assertOk()
            ->assertInertia(fn($page) => $page->component('Cadastro/FichaPublica')->has('config.campos'));

        $this->get(route('ficha-publica.guia'))->assertOk();
    }

    public function test_fornecedor_envia_ficha_valida(): void
    {
        $this->enviarFicha($this->envio())->assertCreated()->assertExactJson(['ok' => true]);

        $ficha = FichaCadastro::sole();
        $this->assertSame('pendente', $ficha->status);
        $this->assertSame('11222333000181', $ficha->cnpj);
        $this->assertSame('04061010', $ficha->ncm);
        $this->assertSame(12.5, $ficha->custo);
        $this->assertNotEmpty($ficha->campos_snapshot);
        $this->assertSame(64, strlen((string) $ficha->origem_hash), 'guarda só o hash do IP');
        $this->assertNotSame('127.0.0.1', $ficha->origem_hash);
    }

    public function test_campo_isca_finge_que_recebeu_e_nao_grava(): void
    {
        $this->enviarFicha($this->envio(['website' => 'http://spam']))->assertCreated();
        $this->assertSame(0, FichaCadastro::count());
    }

    public function test_campos_invalidos_voltam_destacados(): void
    {
        $this->enviarFicha($this->envio(['cnpj' => '11.222.333/0001-00', 'ncm' => '123', 'ean' => '789 123', 'qtd' => '']))
            ->assertStatus(422)
            ->assertJsonStructure(['error', 'errors' => ['cnpj', 'ncm', 'qtd']]);

        $this->assertSame(0, FichaCadastro::count());
    }

    public function test_formulario_mudou_com_a_pagina_aberta(): void
    {
        $this->enviarFicha($this->envio(['formRevision' => 99]))->assertStatus(409);
    }

    public function test_limite_de_envios_por_hora(): void
    {
        $hash = hash('sha256', '127.0.0.1');
        for ($i = 0; $i < 20; $i++) {
            $this->ficha(['origem_hash' => $hash]);
        }

        $this->enviarFicha($this->envio())->assertStatus(429);
        $this->assertSame(20, FichaCadastro::count());
    }

    public function test_fotos_validas_ficam_no_disco_privado_e_falsas_sao_recusadas(): void
    {
        $foto = UploadedFile::fake()->createWithContent('foto.webp', $this->webp());
        $this->enviarFicha($this->envio(['fotos' => [$foto]]))->assertCreated();

        $ficha = FichaCadastro::sole();
        $this->assertSame(1, $ficha->qtd_fotos);
        Storage::disk(FichaFoto::DISCO)->assertExists($ficha->fotos->first()->caminho);
        $this->assertNull($ficha->fotos->first()->prazo_desde, 'ficha em aberto: foto sem prazo');

        $falsa = UploadedFile::fake()->createWithContent('foto.webp', 'isto não é imagem');
        $this->enviarFicha($this->envio(['fotos' => [$falsa]]))->assertStatus(422);
    }

    /**
     * O Safari (Mac, iPhone e iPad) não grava WebP: desde 14/12/2026 a ficha
     * pública manda a foto em JPEG nesse caso, e ela tem de entrar igual.
     */
    public function test_foto_em_jpeg_do_safari_entra_e_fica_como_jpeg(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00" . str_repeat("\x00", 200) . "\xFF\xD9";
        $foto = UploadedFile::fake()->createWithContent('foto-1.jpg', $jpeg);
        $this->enviarFicha($this->envio(['fotos' => [$foto]]))->assertCreated();

        $guardada = FichaCadastro::sole()->fotos->first();
        $this->assertSame('image/jpeg', $guardada->mime);
        $this->assertStringEndsWith('.jpg', $guardada->caminho);
        Storage::disk(FichaFoto::DISCO)->assertExists($guardada->caminho);
    }

    public function test_sem_foto_a_ficha_nao_entra(): void
    {
        $this->enviarFicha($this->envio(['fotos' => []]))
            ->assertStatus(422)
            ->assertJsonPath('errors.fotos', 'Envie pelo menos uma foto do produto.');
        $this->assertSame(0, FichaCadastro::count());

        // Com outros erros, a falta da foto vem junto (o fornecedor corrige tudo de uma vez)
        $this->enviarFicha($this->envio(['fotos' => [], 'ncm' => '123']))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['ncm', 'fotos']]);
        $this->assertSame(0, FichaCadastro::count());
    }

    public function test_foto_obrigatoria_mesmo_com_formulario_antigo_sem_fotos(): void
    {
        $config = FormularioFicha::atual();
        $config['fotosAtivas'] = false;
        $this->actingAs($this->admin)->putJson(route('cadastro.formulario.salvar'), $config)->assertOk();

        $this->get(route('ficha-publica.mostrar'))->assertInertia(fn($page) => $page
            ->where('config.fotosAtivas', true)
            ->where('config.fotosObrigatorias', true));

        $this->enviarFicha($this->envio(['fotos' => []]))->assertStatus(422)->assertJsonPath('errors.fotos', 'Envie pelo menos uma foto do produto.');
        $this->enviarFicha($this->envio())->assertCreated();
        $this->assertSame(1, FichaCadastro::sole()->qtd_fotos);
    }

    public function test_campo_de_comprador_vira_lista_e_liga_a_ficha_ao_comprador(): void
    {
        $this->get(route('ficha-publica.mostrar'))->assertInertia(fn($page) => $page
            ->where('config.campos', fn($campos) => collect($campos)->firstWhere('id', 'gestor')['type'] === 'select'));

        $this->enviarFicha($this->envio(['gestor' => 'Marina Compradora']))->assertCreated();
        $this->assertSame($this->compradora->id, FichaCadastro::sole()->responsavel_id);

        $this->enviarFicha($this->envio(['gestor' => 'Fulano Inventado']))
            ->assertStatus(422)->assertJsonPath('errors.gestor', 'Selecione um comprador da lista.');
    }

    // ── Acesso e visibilidade ────────────────────────────────────────────────

    public function test_so_quem_tem_a_area_entra(): void
    {
        $this->actingAs($this->semArea)->get(route('cadastro.fichas'))->assertForbidden();
        $this->actingAs($this->auxiliar)->get(route('cadastro.fichas'))->assertOk();
        $this->actingAs($this->admin)->get(route('cadastro.fichas'))->assertOk();
        $this->actingAs($this->auxiliar)->get(route('cadastro.painel'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('cadastro.painel'))->assertOk();
    }

    public function test_comprador_ve_so_as_suas_em_aberto(): void
    {
        $minha = $this->ficha(['responsavel_id' => $this->compradora->id, 'descricao' => 'Minha']);
        $outra = $this->ficha(['responsavel_id' => $this->outroComprador->id, 'descricao' => 'Do Carlos']);
        $antiga = $this->ficha(['gestor' => 'marina', 'descricao' => 'Antiga digitada']);
        $cadastrada = $this->ficha(['responsavel_id' => $this->outroComprador->id, 'status' => 'cadastrado', 'descricao' => 'Já cadastrada']);

        $ids = fn(User $u, string $status) => collect($this->actingAs($u)->getJson(route('cadastro.fichas.lista', ['status' => $status]))->json('items'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$minha->id, $antiga->id], $ids($this->compradora, 'pendente'));
        $this->assertSame([$cadastrada->id], $ids($this->compradora, 'cadastrado'));
        $this->assertCount(3, $ids($this->auxiliar, 'pendente'));

        // A ficha do outro comprador não existe para ela
        $this->actingAs($this->compradora)->patchJson(route('cadastro.fichas.parecer', $outra), ['parecer' => 'pode'])->assertNotFound();
        $this->actingAs($this->compradora)->postJson(route('cadastro.fichas.comentar', $outra), ['texto' => 'oi'])->assertNotFound();
    }

    public function test_contador_do_menu(): void
    {
        $this->ficha(['responsavel_id' => $this->compradora->id]);
        $this->ficha(['responsavel_id' => $this->compradora->id, 'parecer' => 'pode']);
        $this->ficha(['responsavel_id' => $this->outroComprador->id]);

        $this->actingAs($this->compradora)->getJson(route('cadastro.fichas.pendentes'))->assertJsonPath('pendentes', 1);
        $this->actingAs($this->auxiliar)->getJson(route('cadastro.fichas.pendentes'))->assertJsonPath('pendentes', 3);
    }

    // ── Parecer, situação e fotos ────────────────────────────────────────────

    public function test_parecer_e_do_comprador_e_a_situacao_de_quem_cadastra(): void
    {
        $ficha = $this->ficha(['responsavel_id' => $this->compradora->id]);

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.parecer', $ficha), ['parecer' => 'pode'])->assertForbidden();
        $this->actingAs($this->compradora)->patchJson(route('cadastro.fichas.status', $ficha), ['status' => 'cadastrado'])->assertForbidden();

        $this->actingAs($this->compradora)->patchJson(route('cadastro.fichas.parecer', $ficha), ['parecer' => 'pode'])
            ->assertOk()->assertJsonPath('parecer', 'pode')->assertJsonPath('parecerPor', 'Marina Compradora');

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.status', $ficha), ['status' => 'cadastrado'])
            ->assertOk()->assertJsonPath('status', 'cadastrado')->assertJsonPath('tratadoPor', 'Paula Auxiliar');
    }

    public function test_prazo_das_fotos_comeca_ao_resolver_e_para_ao_reabrir(): void
    {
        $ficha = $this->ficha(['qtd_fotos' => 1]);
        $foto = FichaFoto::create(['ficha_id' => $ficha->id, 'mime' => 'image/webp', 'tamanho' => 10, 'caminho' => 'fichas/x.webp']);

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.status', $ficha), ['status' => 'rejeitado'])->assertOk();
        $this->assertNotNull($foto->fresh()->prazo_desde);

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.status', $ficha), ['status' => 'pendente'])->assertOk();
        $this->assertNull($foto->fresh()->prazo_desde);
        $this->assertNull($ficha->fresh()->tratado_em);
    }

    public function test_limpeza_apaga_so_fotos_vencidas(): void
    {
        $disco = Storage::disk(FichaFoto::DISCO);
        $resolvida = $this->ficha(['status' => 'cadastrado', 'qtd_fotos' => 1]);
        $aberta = $this->ficha(['qtd_fotos' => 1]);
        $disco->put('fichas/velha.webp', 'x');
        $disco->put('fichas/aberta.webp', 'x');
        FichaFoto::create(['ficha_id' => $resolvida->id, 'mime' => 'image/webp', 'tamanho' => 1, 'caminho' => 'fichas/velha.webp', 'prazo_desde' => now()->subDays(15)]);
        FichaFoto::create(['ficha_id' => $aberta->id, 'mime' => 'image/webp', 'tamanho' => 1, 'caminho' => 'fichas/aberta.webp']);

        $this->artisan('cadastro:limpar-fotos')->assertSuccessful();

        $disco->assertMissing('fichas/velha.webp');
        $disco->assertExists('fichas/aberta.webp');
        $this->assertNotNull($resolvida->fresh(), 'a ficha fica; só a imagem sai');
    }

    public function test_teto_de_espaco_libera_fotos_de_fichas_resolvidas(): void
    {
        config(['cadastro.fotos_limite_mb' => 1]);
        $disco = Storage::disk(FichaFoto::DISCO);
        $resolvida = $this->ficha(['status' => 'cadastrado', 'tratado_em' => now()->subDay(), 'qtd_fotos' => 1, 'bytes_fotos' => 900 * 1024]);
        $disco->put('fichas/antiga.webp', 'x');
        FichaFoto::create(['ficha_id' => $resolvida->id, 'mime' => 'image/webp', 'tamanho' => 900 * 1024, 'caminho' => 'fichas/antiga.webp', 'prazo_desde' => now()->subDay()]);

        $this->assertTrue(FotosDaFicha::abrirEspaco(300 * 1024));
        $disco->assertMissing('fichas/antiga.webp');
        $this->assertSame(0, $resolvida->fresh()->bytes_fotos);

        // Só fichas em aberto ocupando: não cabe, e nada delas é apagado
        $aberta = $this->ficha(['qtd_fotos' => 2, 'bytes_fotos' => 1000 * 1024]);
        $this->assertFalse(FotosDaFicha::abrirEspaco(300 * 1024));
        $this->assertSame(1000 * 1024, $aberta->fresh()->bytes_fotos);
    }

    // ── Edição, comentários, exclusão ────────────────────────────────────────

    public function test_edicao_valida_como_a_ficha_publica(): void
    {
        $ficha = $this->ficha(['ean' => '7891234567895', 'ncm' => '04061010', 'compra' => 'Unidade', 'custo' => 1.0]);

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.editar', $ficha), array_merge($ficha->paraTela(), ['ncm' => '12']))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['ncm']]);

        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.editar', $ficha), array_merge($ficha->paraTela(), [
            'marca' => 'Nova Marca', 'peso' => '1 kg', 'codforn' => 'A1', 'razao' => 'Fornecedor X', 'cnpj' => '', 'custo' => '3,75',
        ]))->assertStatus(422)->assertJsonPath('errors.cnpj', 'Campo obrigatório.');

        // Quem cadastra não esvazia campo obrigatório; com o CNPJ preenchido, salva
        $this->actingAs($this->auxiliar)->patchJson(route('cadastro.fichas.editar', $ficha), array_merge($ficha->paraTela(), [
            'marca' => 'Nova Marca', 'peso' => '1 kg', 'codforn' => 'A1', 'razao' => 'Fornecedor X', 'cnpj' => '11.222.333/0001-81', 'custo' => '3,75',
        ]))->assertOk()->assertJsonPath('marca', 'Nova Marca');

        $this->assertSame(3.75, $ficha->fresh()->custo);
    }

    public function test_comentarios_so_o_autor_ou_admin_apaga(): void
    {
        // Da compradora: ela vê a ficha (senão o 404 da visibilidade viria antes)
        $ficha = $this->ficha(['responsavel_id' => $this->compradora->id]);
        $this->actingAs($this->auxiliar)->postJson(route('cadastro.fichas.comentar', $ficha), ['texto' => 'Liguei pro fornecedor'])
            ->assertCreated()->assertJsonCount(1, 'comentarios');
        $comentario = $ficha->comentarios()->sole();

        $this->actingAs($this->compradora)->deleteJson(route('cadastro.fichas.comentarios.excluir', [$ficha, $comentario]))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson(route('cadastro.fichas.comentarios.excluir', [$ficha, $comentario]))->assertOk();
        $this->assertSame(0, $ficha->comentarios()->count());
    }

    public function test_so_admin_exclui_e_as_fotos_saem_do_disco(): void
    {
        $ficha = $this->ficha(['qtd_fotos' => 1]);
        Storage::disk(FichaFoto::DISCO)->put('fichas/1.webp', 'x');
        FichaFoto::create(['ficha_id' => $ficha->id, 'mime' => 'image/webp', 'tamanho' => 1, 'caminho' => 'fichas/1.webp']);

        $this->actingAs($this->auxiliar)->deleteJson(route('cadastro.fichas.excluir', $ficha))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson(route('cadastro.fichas.excluir', $ficha))->assertOk();

        $this->assertNull($ficha->fresh());
        Storage::disk(FichaFoto::DISCO)->assertMissing('fichas/1.webp');
    }

    // ── Formulário e painel ──────────────────────────────────────────────────

    public function test_editor_do_formulario_com_trava_de_revisao(): void
    {
        $config = FormularioFicha::atual();
        $config['titulo'] = 'Ficha do Hiper';

        $this->actingAs($this->auxiliar)->putJson(route('cadastro.formulario.salvar'), $config)->assertForbidden();
        $this->actingAs($this->admin)->putJson(route('cadastro.formulario.salvar'), $config)
            ->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('titulo', 'Ficha do Hiper');

        // Salvar de novo com a revisão velha: outra pessoa já salvou
        $this->actingAs($this->admin)->putJson(route('cadastro.formulario.salvar'), $config)->assertStatus(409);

        // Envio com a revisão velha também é recusado
        $this->enviarFicha($this->envio(['formRevision' => 1]))->assertStatus(409);
    }

    public function test_painel_calcula_os_numeros(): void
    {
        $this->ficha();
        $this->ficha(['status' => 'cadastrado', 'tratado_em' => now(), 'tratado_por' => 'Paula Auxiliar', 'created_at' => now()->subHours(2)]);

        $this->actingAs($this->admin)->getJson(route('cadastro.painel.dados', ['dias' => 30]))
            ->assertOk()
            ->assertJsonPath('kpis.total', 2)
            ->assertJsonPath('kpis.pendentes', 1)
            ->assertJsonPath('kpis.cadastradas', 1)
            ->assertJsonPath('porResponsavel.0.nome', 'Paula Auxiliar')
            ->assertJsonStructure(['fotos' => ['bytes', 'limiteBytes']]);
    }

    // ── Áreas na tela de usuários (pelo perfil de acesso) ───────────────────

    public function test_admin_libera_as_areas_na_tela_de_usuarios(): void
    {
        $perfil = \App\Models\PerfilAcesso::create(['nome' => 'Compras com áreas', 'telas' => ['notas', 'padaria', 'cadastro', 'solicitacoes']]);

        $this->actingAs($this->admin)->patch(route('usuarios.update', $this->semArea), [
            'perfil_acesso_id' => $perfil->id, 'perfil_cadastro' => 'comprador',
        ])->assertSessionHasNoErrors();

        $semArea = $this->semArea->fresh();
        $this->assertSame('comprador', $semArea->acesso->perfil_cadastro);
        $this->assertTrue($semArea->podeUsarPadaria());
        $this->assertTrue($semArea->ehCompradorDoCadastro());

        // Tirou o Cadastro do perfil da pessoa: a função some junto
        $semCadastro = \App\Models\PerfilAcesso::create(['nome' => 'Compras só Padaria', 'telas' => ['notas', 'padaria', 'solicitacoes']]);
        $this->actingAs($this->admin)->patch(route('usuarios.update', $this->semArea), ['perfil_acesso_id' => $semCadastro->id]);
        $this->assertNull($this->semArea->fresh()->acesso->perfil_cadastro);
        $this->assertFalse($this->semArea->fresh()->podeUsarCadastro());
    }

    public function test_visitante_nao_entra_mesmo_com_a_marca(): void
    {
        $visitante = $this->comTelas(User::factory()->create(['role' => User::ROLE_VISITANTE]), ['cadastro', 'padaria']);

        $this->assertFalse($visitante->podeUsarCadastro());
        $this->actingAs($visitante)->get(route('cadastro.fichas'))->assertForbidden();
    }
}
