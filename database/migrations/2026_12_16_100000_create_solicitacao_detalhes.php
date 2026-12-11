<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: a prioridade de cada pedido e a pessoa do setor que quem pediu
 * escolheu para atender.
 *
 * Tabela nova, uma linha por pedido, em vez de colunas novas em `solicitacoes`:
 * nada do que já existe no banco muda. Pedido antigo, sem linha aqui, conta
 * como prioridade normal e sem pessoa escolhida.
 *
 * `pessoa_id` é quem quem pediu escolheu ("Para: Maria"), e não quem está
 * fazendo (essa continua em solicitacoes.pessoa_id, escolhida pelo setor).
 *
 * As chaves para as tabelas que já existem não apagam nada em cascata: o pedido
 * não se apaga com a linha daqui, e a pessoa que sair do banco só deixa o campo
 * vazio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_detalhes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->unique()->constrained('solicitacoes')->restrictOnDelete();
            $table->string('prioridade', 10)->default('normal'); // baixa | normal | alta | urgente
            $table->foreignId('pessoa_id')->nullable()->constrained('solicitacao_pessoas')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_detalhes');
    }
};
