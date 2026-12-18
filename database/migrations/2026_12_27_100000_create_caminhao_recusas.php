<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caminhões (pedido de 18/12/2026): botão "Recusado / recolhido" na linha do
 * caminhão. Marca SÓ o caminhão (decisão dele: "no modo só o caminhão"): a
 * nota na tela de Notas não muda. Só tabela NOVA; nenhuma tabela que já
 * existe é tocada.
 *
 *   • caminhao_recusas — uma linha por nota do caminhão marcado (nota_id, sem
 *     chave estrangeira para `notas`, como em caminhao_comentarios), ou uma
 *     para o caminhão lançado à mão (caminhao_manual_id). As linhas da mesma
 *     marcação têm o mesmo `marcacao`. "Desfazer" só preenche desfeita_em:
 *     nada se apaga.
 *
 * Chaves estrangeiras para tabelas que já existem (users) só com
 * nullOnDelete: nada daqui trava ou apaga o que já existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caminhao_recusas', function (Blueprint $table) {
            $table->id();
            $table->uuid('marcacao')->index();
            // O dia da tela em que foi marcado.
            $table->date('data');
            $table->unsignedBigInteger('nota_id')->nullable()->index();
            $table->foreignId('caminhao_manual_id')->nullable()->constrained('caminhoes_manuais')->cascadeOnDelete();
            $table->string('motivo', 500);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // O nome de quem marcou naquele momento.
            $table->string('autor', 100)->nullable();
            $table->timestamp('desfeita_em')->nullable();
            $table->foreignId('desfeita_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caminhao_recusas');
    }
};
