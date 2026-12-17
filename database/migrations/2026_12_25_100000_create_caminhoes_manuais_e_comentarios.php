<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caminhões (pedido de 17/12/2026): lançar um caminhão à mão e comentar nos
 * caminhões. Só tabelas NOVAS; nenhuma tabela que já existe é tocada.
 *
 *   • caminhoes_manuais — o caminhão lançado à mão na aba Caminhões, sem nota
 *     (como "Lançar nota", mas do caminhão): fornecedor, lojas, hora da
 *     chegada e observação. Entra como "aguardando recebimento" e segue a
 *     Fase 2 de sempre: quando o recebimento começa, aponta para o
 *     chegada_recebimentos dele (recebimento_id). "Desfazer início" apaga o
 *     recebimento e o caminhão volta a esperar (nullOnDelete). Excluir só
 *     marca excluido_em: nada se apaga.
 *   • caminhao_comentarios — os comentários de cada caminhão do dia. O
 *     caminhão das notas é uma dedução (não tem id fixo), então o comentário
 *     fica preso a uma nota dele (nota_id, sem chave estrangeira para `notas`,
 *     como em chegada_recebimento_notas) e vai junto com ela; o do caminhão
 *     lançado à mão, ao caminhao_manual_id. Apagar só marca excluido_em.
 *
 * Chaves estrangeiras para tabelas que já existem (users, fornecedores,
 * chegada_recebimentos) só com nullOnDelete: nada daqui trava ou apaga o que
 * já existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caminhoes_manuais', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->timestamp('chegou_em');
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores')->nullOnDelete();
            // O nome como apareceu na tela (da lista ou escrito à mão).
            $table->string('fornecedor', 255);
            $table->json('lojas');
            $table->string('observacao', 500)->nullable();
            $table->foreignId('lancado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recebimento_id')->nullable()->unique()->constrained('chegada_recebimentos')->nullOnDelete();
            $table->timestamp('excluido_em')->nullable();
            $table->foreignId('excluido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('data');
        });

        Schema::create('caminhao_comentarios', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->unsignedBigInteger('nota_id')->nullable()->index();
            $table->foreignId('caminhao_manual_id')->nullable()->constrained('caminhoes_manuais')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // O nome de quem escreveu naquele momento: renomear ou apagar a conta não muda o que foi dito.
            $table->string('autor', 100)->nullable();
            $table->text('texto');
            $table->timestamp('excluido_em')->nullable();
            $table->timestamps();

            $table->index('data');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caminhao_comentarios');
        Schema::dropIfExists('caminhoes_manuais');
    }
};
