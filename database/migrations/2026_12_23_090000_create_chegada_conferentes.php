<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chegadas: a lista de conferentes (quem recebe os caminhões na doca).
 *
 * O administrador cuida dela em Configurações › Conferentes; o "Iniciar
 * recebimento" da tela de Chegadas escolhe daqui. Tabela nova, sem tocar em
 * nada que já existe. Nasce vazia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chegada_conferentes', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 60)->unique();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chegada_conferentes');
    }
};
