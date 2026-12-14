<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: o tipo de pedido que tem um formato fixo na descrição.
 *
 * Hoje há um formato só, o do ERP ("erp"): cada linha da descrição vira
 * 00000000000000;0000000.000 (código com 14 números; quantidade com 7 números,
 * ponto e 3 casas), completando com zeros o que vier mais curto. Os pedidos
 * desse tipo saem num .txt, um item por linha, para o setor mandar direto ao
 * ERP da empresa. O próprio setor liga e desliga o formato em Ajustes do setor.
 *
 * Tabela nova, uma linha por tipo com formato, em vez de coluna nova em
 * `solicitacao_tipos`: nada do que já existe no banco muda. Tipo sem linha
 * aqui é texto livre, como sempre foi.
 *
 * A chave para a tabela que já existe não apaga nada em cascata (tipo de pedido
 * não se apaga; sai do formulário com ativo = false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_tipo_formatos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tipo_id')->unique()->constrained('solicitacao_tipos')->restrictOnDelete();
            $table->string('formato', 20); // erp
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_tipo_formatos');
    }
};
