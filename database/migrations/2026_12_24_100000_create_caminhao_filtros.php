<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caminhões: o filtro de lojas de cada usuário, guardado na conta.
 *
 * Toda vez que a pessoa abre a tela de Caminhões, vê só as lojas que deixou
 * marcadas, em qualquer computador (antes ficava só no navegador). Tabela
 * nova, sem tocar em nada que já existe; uma linha por conta, que some junto
 * com a conta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caminhao_filtros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->json('lojas');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caminhao_filtros');
    }
};
