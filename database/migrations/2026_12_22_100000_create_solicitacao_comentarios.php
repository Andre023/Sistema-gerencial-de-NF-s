<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Os comentários de cada pedido (pedido do Samuell, 16/12/2026): quem pediu,
 * o setor e o administrador conversam pelo próprio pedido para resolver o que
 * faltar ("qual loja?", "chegou só metade").
 *
 * Só uma tabela nova. Nenhuma tabela que já existe muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_comentarios', function (Blueprint $table) {
            $table->id();
            // O comentário vai junto quando o pedido é apagado (desfeito ou excluído).
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            // De que lado veio: quem_pediu | setor | admin.
            $table->string('lado', 12);
            // O nome de quem escreveu, no dia: a pessoa pode sair da lista e a conta pode ser apagada.
            $table->string('nome', 80);
            // A pessoa da lista de um setor que escreveu (do setor que atende ou do setor que pediu).
            $table->foreignId('pessoa_id')->nullable()->constrained('solicitacao_pessoas')->nullOnDelete();
            // A conta do sistema com que escreveu, quando havia uma aberta.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('texto');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['solicitacao_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_comentarios');
    }
};
