<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Padaria — as compras da padaria, trazidas do Hiper Compras para dentro
 * deste sistema: notas com itens, lojas e transferências entre lojas.
 *
 * SÓ TABELAS NOVAS. O fornecedor da compra é o mesmo cadastro de fornecedores
 * que a fila de notas já usa (`fornecedores`): a compra aponta para ele e
 * guarda, ao lado, o nome e o CNPJ como vieram na nota — se o fornecedor for
 * renomeado ou apagado, a compra continua legível.
 *
 * As chaves para tabelas que já existem (users, fornecedores) nunca apagam a
 * compra: viram nulo (nullOnDelete).
 *
 * `produto_chave` em cada item é a identidade do produto (descrição limpa, sem
 * acento, sem o código de barras grudado no fim), calculada na gravação. É ela
 * que deixa o MySQL somar curva ABC, uso e consumo e relatórios por produto
 * sem trazer os itens para a memória do PHP (a VM tem 1 GB).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lojas', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('codigo')->unique();
            $table->string('nome', 80)->unique();
            $table->string('cnpj', 14)->nullable();
            $table->boolean('ativa')->default(true);
            $table->string('importado_de', 40)->nullable()->unique();   // id no Hiper Compras
            $table->timestamps();
        });

        Schema::create('padaria_compras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loja_id')->constrained('lojas')->restrictOnDelete();
            $table->string('tipo_compra', 20)->default('Para venda');
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores')->nullOnDelete();
            $table->string('fornecedor_nome', 255);
            $table->string('fornecedor_cnpj', 14)->default('');
            $table->string('cnpj_destinatario', 14)->default('');
            // Único entre as compras: a mesma NF-e não entra duas vezes. Sem
            // número fica nulo (o MySQL aceita vários nulos num índice único).
            $table->string('numero_nfe', 9)->nullable()->unique();
            $table->date('data_compra');
            $table->decimal('valor_total', 14, 2)->default(0);
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('importado_de', 40)->nullable()->unique();
            $table->timestamps();

            $table->index(['data_compra', 'id']);
            $table->index(['loja_id', 'data_compra']);
            $table->index(['tipo_compra', 'data_compra']);
            $table->index('fornecedor_nome');
        });

        Schema::create('padaria_compra_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('padaria_compras')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->string('descricao', 255);
            $table->decimal('quantidade', 14, 4);
            $table->decimal('custo_unitario', 14, 4);
            $table->string('gtin', 20)->default('');
            $table->string('referencia_fornecedor', 60)->default('');
            $table->string('produto_chave', 255)->default('');   // descrição normalizada
            $table->string('produto_gtin', 14)->default('');     // GTIN só com dígitos, sem zeros à esquerda

            $table->index(['compra_id', 'ordem']);
            $table->index('produto_chave');
            $table->index('produto_gtin');
        });

        Schema::create('padaria_transferencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loja_origem_id')->constrained('lojas')->restrictOnDelete();
            $table->foreignId('loja_destino_id')->constrained('lojas')->restrictOnDelete();
            $table->date('data_transferencia');
            $table->text('observacao')->nullable();
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('importado_de', 40)->nullable()->unique();
            $table->timestamps();
            $table->index(['data_transferencia', 'id']);
        });

        Schema::create('padaria_transferencia_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transferencia_id')->constrained('padaria_transferencias')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->string('descricao', 255);
            $table->decimal('quantidade', 14, 4);
            $table->string('gtin', 20)->default('');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('padaria_transferencia_itens');
        Schema::dropIfExists('padaria_transferencias');
        Schema::dropIfExists('padaria_compra_itens');
        Schema::dropIfExists('padaria_compras');
        Schema::dropIfExists('lojas');
    }
};
