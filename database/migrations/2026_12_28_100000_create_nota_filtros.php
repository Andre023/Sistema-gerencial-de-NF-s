<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas: o filtro de lojas de cada usuário, guardado na conta (pedido de
 * 18/12/2026, como o da aba Caminhões em caminhao_filtros).
 *
 * Toda vez que a pessoa abre a tela de Notas, vê só as lojas que deixou
 * marcadas, em qualquer computador ou celular. Tabela nova, sem tocar em nada
 * que já existe; uma linha por conta, que some junto com a conta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nota_filtros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->json('lojas');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nota_filtros');
    }
};
