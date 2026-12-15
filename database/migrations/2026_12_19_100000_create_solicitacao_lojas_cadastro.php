<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: as lojas que o formulário oferece, num cadastro só delas
 * (pedido do Samuell, 15/12/2026: independente da Padaria). Cada loja é o
 * número dela; o administrador cadastra, desativa ou apaga em Solicitações ›
 * Lojas. As lojas da Padaria (tabela `lojas`) não mudam e não aparecem mais aqui.
 *
 * Tabela nova: nada do que já existe no banco muda. Para o formulário continuar
 * igual na hora da troca, ela começa com os números das lojas ativas da Padaria
 * (só lidos de `lojas`, que fica como está).
 *
 * Os pedidos guardam o número de cada loja como estava (solicitacao_lojas), por
 * isso não há chave entre as tabelas: desativar ou apagar uma loja daqui não
 * mexe em pedido nenhum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_lojas_cadastro', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('numero')->unique();
            $table->boolean('ativa')->default(true);
            $table->timestamps();
        });

        $agora = now();
        $numeros = DB::table('lojas')->where('ativa', true)->orderBy('codigo')->pluck('codigo');
        foreach ($numeros as $numero) {
            DB::table('solicitacao_lojas_cadastro')->insert(['numero' => (int) $numero, 'ativa' => true, 'created_at' => $agora, 'updated_at' => $agora]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_lojas_cadastro');
    }
};
