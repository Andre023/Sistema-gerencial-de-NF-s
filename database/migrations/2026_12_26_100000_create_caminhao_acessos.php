<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quem usa a aba Caminhões, pessoa por pessoa (pedido de 17/12/2026: "quero
 * liberar o caminhão por pessoa, coloque na aba Caminhões das Configurações").
 *
 * Uma linha por conta liberada: `ver` (só vê a aba e baixa a planilha) ou
 * `mexer` (também lança caminhão, inicia/termina o recebimento e comenta).
 * Sem linha = não vê. O administrador vê e mexe sempre, sem linha.
 *
 * Tabela NOVA; nenhuma tabela que já existe é tocada. A conta apagada leva a
 * linha dela junto (como em caminhao_filtros).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caminhao_acessos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('nivel', 10); // ver | mexer
            $table->foreignId('liberado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caminhao_acessos');
    }
};
