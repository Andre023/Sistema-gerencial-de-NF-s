<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: as lojas que quem pediu escolheu (uma, várias ou todas).
 *
 * Tabela nova, uma linha por pedido, em vez de colunas novas em `solicitacoes`:
 * nada do que já existe no banco muda. Pedido antigo, sem linha aqui, é pedido
 * sem loja escolhida.
 *
 * As lojas são as do cadastro de Compras › Padaria › Lojas (tabela `lojas`).
 * `escolhidas` guarda cada loja como estava na hora do pedido (id, código e
 * nome): se a loja for renomeada, desativada ou apagada depois, o pedido
 * continua dizendo para qual loja era. Por isso não há chave para `lojas`, e
 * apagar uma loja não mexe em pedido nenhum.
 *
 * `todas`: quem pediu marcou todas as lojas que existiam naquela hora (a tela
 * mostra "Todas as lojas").
 *
 * A chave para a tabela que já existe não apaga nada em cascata: quem exclui ou
 * desfaz um pedido apaga esta linha antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_lojas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->unique()->constrained('solicitacoes')->restrictOnDelete();
            $table->boolean('todas')->default(false);
            $table->json('escolhidas'); // [{"id": 3, "codigo": 2, "nome": "Gentil Bicalho"}, …]
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_lojas');
    }
};
