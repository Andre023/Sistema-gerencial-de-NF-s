<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campanha de aniversário: o controle dos acordos e as notas que vieram do
 * Hiper Compras.
 *
 * - campanha_acordos: quanto o fornecedor combinou investir, de qual
 *   comprador, com plano de pagamento (campanha_acordo_parcelas) e pagamentos
 *   fora da nota (campanha_pagamentos: Pix, desconto em boleto, bonificação…).
 * - campanha_notas (+ itens): as notas da campanha; o valor de cada uma abate
 *   o saldo do acordo a que está ligada.
 *
 * Só tabelas novas. As da carta (campanha_textos, campanha_fornecedores) e a
 * lista de atendidos (campanha_atendimentos, campanha_parcelas) não mudam: o
 * comando campanha:trazer-atendidos COPIA os atendidos para cá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campanha_acordos', function (Blueprint $table) {
            $table->id();
            $table->string('fornecedor', 160);
            // Nome comparável (CampanhaFornecedor::chaveDe) e CNPJ/CPF só com dígitos.
            $table->string('chave', 200)->index();
            $table->string('cnpj', 14)->default('')->index();
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores')->nullOnDelete();
            $table->string('descricao', 120)->default('');
            $table->text('observacoes')->nullable();
            $table->foreignId('comprador_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('comprador_nome', 255)->default('');
            $table->foreignId('lancado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lancado_por_nome', 255)->default('');
            $table->decimal('valor', 15, 2);
            // O faturamento que valia quando a carta foi feita (base do ERP).
            $table->decimal('faturamento', 15, 2)->nullable();
            // Pagamento integral (sem parcelas): a data combinada.
            $table->date('vencimento')->nullable();
            $table->boolean('ativo')->default(true);
            // Excluir é esconder: o acordo some da lista, o histórico fica.
            $table->timestamp('excluido_em')->nullable();
            // De onde veio: _id do Hiper Compras ou id do atendimento da lista antiga.
            $table->string('importado_de', 64)->nullable()->unique();
            $table->foreignId('atendimento_id')->nullable()->unique()->constrained('campanha_atendimentos')->nullOnDelete();
            $table->timestamps();

            $table->index(['excluido_em', 'created_at']);
            $table->index(['comprador_id', 'excluido_em']);
        });

        Schema::create('campanha_acordo_parcelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('acordo_id')->constrained('campanha_acordos')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->decimal('valor', 15, 2);
            $table->date('vencimento')->nullable();
            $table->string('forma', 20);
            $table->timestamp('recebido_em')->nullable();
            $table->string('importado_de', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['acordo_id', 'ordem']);
        });

        Schema::create('campanha_pagamentos', function (Blueprint $table) {
            $table->id();
            // Gerado na tela: repetir o mesmo formulário nunca lança duas vezes.
            $table->uuid('uuid')->unique();
            $table->foreignId('acordo_id')->constrained('campanha_acordos')->cascadeOnDelete();
            $table->foreignId('parcela_id')->nullable()->constrained('campanha_acordo_parcelas')->nullOnDelete();
            $table->decimal('valor', 15, 2);
            $table->date('data');
            $table->string('forma', 20);
            // Bonificação: o número da nota que veio sem cobrança.
            $table->string('numero_nota', 9)->default('');
            $table->string('observacao', 200)->default('');
            // Pagamento de vários acordos de uma vez: o mesmo lote em todos.
            $table->uuid('lote')->nullable()->index();
            $table->foreignId('registrado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('registrado_por_nome', 255)->default('');
            $table->timestamp('estornado_em')->nullable();
            $table->foreignId('estornado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estornado_por_nome', 255)->default('');
            $table->string('importado_de', 80)->nullable()->unique();
            $table->timestamps();

            $table->index(['acordo_id', 'estornado_em']);
        });

        Schema::create('campanha_notas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('acordo_id')->nullable()->constrained('campanha_acordos')->nullOnDelete();
            $table->foreignId('loja_id')->nullable()->constrained('lojas')->nullOnDelete();
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores')->nullOnDelete();
            $table->string('fornecedor_nome', 255);
            $table->string('fornecedor_cnpj', 14)->default('');
            $table->string('cnpj_destinatario', 14)->default('');
            $table->string('numero_nfe', 9)->nullable()->unique();
            $table->date('data_compra');
            // Soma dos produtos e o total impresso na nota (produtos + impostos).
            $table->decimal('valor_produtos', 15, 2)->default(0);
            $table->decimal('valor_total_nota', 15, 2)->nullable();
            // O que abate o acordo: o total da nota, ou a soma dos produtos sem ele.
            $table->decimal('valor_abatido', 15, 2)->default(0);
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('importado_de', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['data_compra', 'id']);
            $table->index('fornecedor_nome');
        });

        Schema::create('campanha_nota_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_id')->constrained('campanha_notas')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->string('descricao', 255);
            $table->decimal('quantidade', 15, 4);
            $table->decimal('custo_unitario', 15, 4);
            $table->string('gtin', 20)->default('');
            $table->string('referencia_fornecedor', 60)->default('');

            $table->index(['nota_id', 'ordem']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campanha_nota_itens');
        Schema::dropIfExists('campanha_notas');
        Schema::dropIfExists('campanha_pagamentos');
        Schema::dropIfExists('campanha_acordo_parcelas');
        Schema::dropIfExists('campanha_acordos');
    }
};
