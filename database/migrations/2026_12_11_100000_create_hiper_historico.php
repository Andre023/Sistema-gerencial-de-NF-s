<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O histórico de ações do Hiper Compras (quem criou, editou, pagou ou
 * estornou o quê, e quando), trazido pelo hiper:importar. É um arquivo: só se
 * consulta (admin), nada aqui é alterado depois.
 *
 * Tabela nova; a chave para users é nullOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hiper_historico', function (Blueprint $table) {
            $table->id();
            $table->string('acao', 60)->index();
            $table->string('entidade', 60)->default('');
            $table->string('entidade_id', 80)->nullable();
            $table->json('detalhes')->nullable();
            $table->string('usuario_nome', 255)->default('');
            $table->string('usuario_email', 255)->default('');
            // A conta daqui com o mesmo e-mail, quando existe.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('criado_em')->nullable()->index();
            $table->string('importado_de', 64)->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiper_historico');
    }
};
