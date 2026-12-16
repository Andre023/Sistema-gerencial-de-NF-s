<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: de que setor (e de quem do setor) veio cada pedido (pedido do
 * Samuell, 16/12/2026). É o que alimenta a lista "Feitos pelo setor" no painel
 * do setor.
 *
 * Tabela nova, uma linha por pedido, em vez de colunas novas em `solicitacoes`:
 * nada do que já existe no banco muda. Grava-se ao fazer o pedido:
 *
 *   • no computador conectado com a senha de um setor: esse setor e a pessoa
 *     que o formulário pede ("Quem está pedindo?");
 *   • com a conta do sistema ligada a uma pessoa de um setor: o setor e a
 *     pessoa da conta.
 *
 * Pedido sem linha aqui (os de antes, e os feitos sem conta e sem a senha de
 * setor) conta pela conta de quem pediu, se ela estiver ligada a uma pessoa do
 * setor (ver FeitosPeloSetor).
 *
 * As chaves apagam em cascata, ao contrário de solicitacao_lojas: nenhum jeito
 * que já existe de apagar um pedido, uma pessoa ou um setor fica travado por
 * esta tabela. Pedido apagado leva a linha junto; pessoa apagada deixa só o
 * setor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_origens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->unique()->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('setor_id')->constrained('solicitacao_setores')->cascadeOnDelete();
            $table->foreignId('pessoa_id')->nullable()->constrained('solicitacao_pessoas')->nullOnDelete();
            $table->timestamps();

            $table->index(['setor_id', 'pessoa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_origens');
    }
};
