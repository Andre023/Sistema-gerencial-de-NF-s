<?php

namespace Tests\Feature;

use App\Models\Fornecedor;
use App\Models\Loja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * dados:conferir — a fotografia das tabelas antes de mexer e a conferência
 * depois: é o que o deploy.sh usa em volta das migrations para provar que
 * nenhum dado que já existia mudou.
 */
class ConferirDadosTest extends TestCase
{
    use RefreshDatabase;

    private string $arquivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arquivo = storage_path('framework/testing/fotografia-' . uniqid() . '.json');
        Fornecedor::create(['nome' => 'MOINHO BOM TRIGO']);
        Fornecedor::create(['nome' => 'LATICINIOS BOA VISTA']);
    }

    protected function tearDown(): void
    {
        File::delete($this->arquivo);
        parent::tearDown();
    }

    private function salvar(): void
    {
        $this->artisan('dados:conferir', ['--salvar' => $this->arquivo])->assertSuccessful();
    }

    private function comparar(array $opcoes = [])
    {
        return $this->artisan('dados:conferir', ['--comparar' => $this->arquivo] + $opcoes);
    }

    /** Mexe na fotografia guardada, para simular o que um teste não pode fazer (DDL). */
    private function mexerNaFotografia(callable $mexer): void
    {
        $foto = json_decode(File::get($this->arquivo), true);
        $mexer($foto);
        File::put($this->arquivo, json_encode($foto));
    }

    public function test_sem_mudanca_confere_tudo_igual(): void
    {
        $this->salvar();

        $this->comparar()->expectsOutputToContain('Nada do que já existia mudou')->assertSuccessful();
    }

    public function test_linha_nova_numa_tabela_que_ja_existia_e_acusada(): void
    {
        $this->salvar();
        Fornecedor::create(['nome' => 'NOVO']);

        $this->comparar()->expectsOutputToContain('fornecedores: tinha 2 linhas, agora tem 3')->assertFailed();
    }

    public function test_linha_alterada_ou_apagada_e_acusada(): void
    {
        $this->salvar();
        // Direto no banco, sem mexer no updated_at: só o nome muda
        DB::table('fornecedores')->where('nome', 'MOINHO BOM TRIGO')->update(['nome' => 'MOINHO RENOMEADO']);

        $this->comparar()->expectsOutputToContain('o conteúdo mudou')->assertFailed();

        // Desfeito exatamente como era: volta a bater
        DB::table('fornecedores')->where('nome', 'MOINHO RENOMEADO')->update(['nome' => 'MOINHO BOM TRIGO']);
        $this->comparar()->assertSuccessful();

        Fornecedor::where('nome', 'MOINHO BOM TRIGO')->delete();
        $this->comparar()->assertFailed();
    }

    public function test_tabela_que_sumiu_ou_mudou_de_estrutura_e_acusada(): void
    {
        $this->salvar();
        $this->mexerNaFotografia(function (&$foto) {
            $foto['tabelas']['tabela_que_existia'] = ['estrutura' => 'x', 'colunas' => [], 'linhas' => 1, 'digital' => 'x'];
            $foto['tabelas']['fornecedores']['estrutura'] = 'outra';
        });

        $this->comparar()
            ->expectsOutputToContain('tabela_que_existia: a tabela SUMIU')
            ->expectsOutputToContain('fornecedores: a estrutura mudou')
            ->assertFailed();
    }

    public function test_tabela_nova_pode(): void
    {
        $this->salvar();
        $this->mexerNaFotografia(fn (&$foto) => $foto['tabelas'] = array_diff_key($foto['tabelas'], ['lojas' => 1]));

        $this->comparar()->expectsOutputToContain('Tabelas novas (podem): lojas')->assertSuccessful();
    }

    public function test_migration_antiga_que_some_e_acusada_e_nova_pode(): void
    {
        $this->salvar();
        $this->mexerNaFotografia(function (&$foto) {
            $foto['tabelas']['migrations']['migrations'][] = '2020_01_01_000000_que_existia';
        });

        $this->comparar()->expectsOutputToContain('2020_01_01_000000_que_existia')->assertFailed();
    }

    public function test_permitir_libera_so_as_tabelas_dadas_e_as_volateis(): void
    {
        $this->salvar();
        Loja::create(['codigo' => 9, 'nome' => 'Loja do teste', 'ativa' => true]);
        DB::table('cache')->insert(['key' => 'qualquer', 'value' => 'x', 'expiration' => time() + 60]);

        $this->comparar()->expectsOutputToContain('lojas: tinha 0 linhas, agora tem 1')->assertFailed();
        $this->comparar(['--permitir' => 'padaria_*,lojas'])->assertSuccessful();
    }

    public function test_sem_opcao_explica_o_uso(): void
    {
        $this->artisan('dados:conferir')->assertFailed();
        $this->comparar()->assertFailed(); // fotografia que não existe
    }
}
