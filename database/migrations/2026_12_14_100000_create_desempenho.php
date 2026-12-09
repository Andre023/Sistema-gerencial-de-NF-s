<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Painel de desempenho: o que ele guarda para mostrar se o sistema está lento.
 *
 * Só tabelas novas, e nenhuma com dado de ninguém: são medidas.
 *
 *   • desempenho_requisicoes — a cada 5 minutos, por tela: quantos acessos,
 *     quanto tempo levaram (em faixas, para estimar o "típico" e os 5% mais
 *     lentos), erros, consultas ao banco e memória. Uma linha por tela e por
 *     5 minutos, e não uma por acesso: a VM tem 1 GB e disco pequeno.
 *   • desempenho_consultas_lentas — consultas ao banco que passaram do limite
 *     (só o SQL com "?", nunca os valores).
 *   • desempenho_servidor — a cada 5 minutos: memória, carga, disco, tamanho
 *     do banco e a fila de tarefas.
 *
 * A faxina diária (desempenho:limpar) apaga o que passou de 30 dias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desempenho_requisicoes', function (Blueprint $table) {
            $table->id();
            $table->dateTime('periodo');                 // início da janela de 5 minutos
            $table->string('rota', 150);                 // nome da rota (ou o caminho, sem ids)
            $table->string('metodo', 8);
            $table->unsignedInteger('acessos')->default(0);
            $table->unsignedBigInteger('soma_ms')->default(0);
            $table->unsignedInteger('max_ms')->default(0);
            $table->unsignedInteger('erros')->default(0); // respostas 5xx
            // Quantos acessos em cada faixa de tempo (até 50 ms, até 100 ms...).
            // A lista está aqui por extenso, e não lida do código, de propósito:
            // a migration não pode mudar depois (ver App\Support\Desempenho\Faixas).
            foreach (['ate_50', 'ate_100', 'ate_200', 'ate_300', 'ate_500', 'ate_800', 'ate_1200', 'ate_2000', 'ate_3000', 'ate_5000', 'acima_5000'] as $coluna) {
                $table->unsignedInteger($coluna)->default(0);
            }
            $table->unsignedBigInteger('consultas')->default(0);
            $table->unsignedBigInteger('consultas_ms')->default(0);
            $table->unsignedSmallInteger('memoria_max_mb')->default(0);
            $table->unique(['periodo', 'rota', 'metodo']);
        });

        Schema::create('desempenho_consultas_lentas', function (Blueprint $table) {
            $table->id();
            $table->dateTime('criado_em')->index();
            $table->unsignedInteger('ms');
            $table->string('rota', 150);
            $table->text('consulta');   // o SQL com "?", sem os valores
        });

        Schema::create('desempenho_servidor', function (Blueprint $table) {
            $table->id();
            $table->dateTime('medido_em')->unique();
            $table->decimal('carga', 6, 2)->nullable();          // load average de 1 minuto
            $table->unsignedTinyInteger('cpus')->nullable();
            $table->unsignedInteger('memoria_total_mb')->nullable();
            $table->unsignedInteger('memoria_usada_mb')->nullable();
            $table->unsignedInteger('swap_total_mb')->nullable();
            $table->unsignedInteger('swap_usada_mb')->nullable();
            $table->decimal('disco_total_gb', 8, 1)->nullable();
            $table->decimal('disco_usado_gb', 8, 1)->nullable();
            $table->decimal('banco_mb', 10, 1)->nullable();
            $table->unsignedInteger('fila_pendentes')->nullable();
            $table->unsignedInteger('fila_mais_antiga_min')->nullable();
            $table->unsignedInteger('fila_falhas')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desempenho_servidor');
        Schema::dropIfExists('desempenho_consultas_lentas');
        Schema::dropIfExists('desempenho_requisicoes');
    }
};
