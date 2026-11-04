<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O passo 5 da cotação (Considerações finais) e o aviso de setor na tela de
     * Notas.
     *
     *   • cotacao_destinos — o item da planilha de compra que é da Padaria, do
     *     Sushi ou do Restaurante. Guarda só a loja e a chave do produto (`k`):
     *     o fornecedor e a quantidade são lidos da planilha na hora, para o
     *     aviso acompanhar o que o comprador corrigir nela;
     *   • fornecedor_apelidos — "Oesa" (o que o comprador escreve na coluna
     *     Fornecedor) é o fornecedor 123 do cadastro. É o que liga a planilha
     *     à nota, e vale para todas as cotações;
     *   • cotacoes.chegada_prevista — quando a mercadoria deveria chegar. Vazio
     *     é o dia seguinte ao da cotação.
     */
    public function up(): void
    {
        Schema::create('cotacao_destinos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotacao_id')->constrained('cotacoes')->cascadeOnDelete();
            $table->string('destino', 20);   // padaria | sushi | restaurante
            $table->string('loja', 4);       // gb | wa
            $table->string('chave', 191);    // o `k` da linha na planilha de compra
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['cotacao_id', 'loja', 'chave']);
        });

        Schema::create('fornecedor_apelidos', function (Blueprint $table) {
            $table->id();
            $table->string('apelido', 191)->unique();   // normalizado: sem acento, minúsculo
            $table->foreignId('fornecedor_id')->constrained('fornecedores')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::table('cotacoes', function (Blueprint $table) {
            $table->date('chegada_prevista')->nullable()->after('titulo');
        });
    }

    public function down(): void
    {
        Schema::table('cotacoes', function (Blueprint $table) {
            $table->dropColumn('chegada_prevista');
        });
        Schema::dropIfExists('fornecedor_apelidos');
        Schema::dropIfExists('cotacao_destinos');
    }
};
