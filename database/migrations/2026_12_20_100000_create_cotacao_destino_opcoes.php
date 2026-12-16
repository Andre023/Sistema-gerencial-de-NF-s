<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * As opções do passo 5 da cotação (Padaria, Sushi, Restaurante…), que
     * eram fixas no código, passam a morar no banco para o admin cadastrar,
     * renomear, desativar e apagar em Configurações › Destinos da cotação.
     *
     * Tabela NOVA: nada do que já existe muda. O `slug` é o que já está
     * gravado em cotacao_destinos.destino (string de 20) e nunca muda depois
     * de criado — é ele que liga os itens já designados à opção. Nasce com as
     * três de antes, com os mesmos slugs, e com o Açougue.
     */
    public function up(): void
    {
        Schema::create('cotacao_destino_opcoes', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 20)->unique();
            $table->string('nome', 40)->unique();
            $table->string('icone', 16)->nullable();
            $table->unsignedInteger('ordem')->default(0);
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        $opcoes = [
            ['slug' => 'padaria',     'nome' => 'Padaria',     'icone' => '🥖'],
            ['slug' => 'sushi',       'nome' => 'Sushi',       'icone' => '🍣'],
            ['slug' => 'restaurante', 'nome' => 'Restaurante', 'icone' => '🍽️'],
            ['slug' => 'acougue',     'nome' => 'Açougue',     'icone' => '🥩'],
        ];

        $agora = now();
        foreach ($opcoes as $i => $opcao) {
            DB::table('cotacao_destino_opcoes')->insert($opcao + [
                'ordem' => $i + 1, 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cotacao_destino_opcoes');
    }
};
