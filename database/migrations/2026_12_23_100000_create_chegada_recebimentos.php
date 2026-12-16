<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chegadas: a Fase 2 da planilha de chegada dos caminhões (o recebimento).
 *
 * A Fase 1 (nota pendente, recusada/recolhida, aguardando recebimento) não
 * grava nada: sai inteira da tabela `notas`, que esta migration não toca. Aqui
 * fica só o que a doca marca à mão: quando o recebimento de um caminhão
 * começou, quem conferiu e quando terminou.
 *
 *   • chegada_recebimentos — um por caminhão recebido (data do dia, início,
 *     conferente da lista de Configurações › Conferentes, fim e quem marcou
 *     cada coisa).
 *   • chegada_recebimento_notas — as notas daquele caminhão. Cada nota entra
 *     em um caminhão só (nota_id único): é o que impede duas pessoas de
 *     iniciarem o mesmo caminhão ao mesmo tempo.
 *
 * nota_id NÃO tem chave estrangeira para `notas`, de propósito: nenhum jeito
 * de apagar ou limpar notas que já existe pode ficar travado por esta tabela.
 * Nota que some é ignorada na tela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chegada_recebimentos', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->timestamp('iniciado_em');
            $table->foreignId('iniciado_por')->nullable()->constrained('users')->nullOnDelete();
            // O conferente escolhido na lista (Configurações › Conferentes) e o
            // nome dele naquele momento: renomear ou apagar da lista depois não
            // muda o que já foi recebido.
            $table->foreignId('conferente_id')->nullable()->constrained('chegada_conferentes')->nullOnDelete();
            $table->string('conferente', 60)->nullable();
            $table->timestamp('recebido_em')->nullable();
            $table->foreignId('recebido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('data');
        });

        Schema::create('chegada_recebimento_notas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recebimento_id')->constrained('chegada_recebimentos')->cascadeOnDelete();
            $table->unsignedBigInteger('nota_id')->unique();
            // A hora em que o caminhão chegou com esta nota, guardada quando o
            // recebimento começa: se depois a nota for mexida na fila, a linha
            // continua no dia e na hora certos.
            $table->timestamp('chegou_em');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chegada_recebimento_notas');
        Schema::dropIfExists('chegada_recebimentos');
    }
};
