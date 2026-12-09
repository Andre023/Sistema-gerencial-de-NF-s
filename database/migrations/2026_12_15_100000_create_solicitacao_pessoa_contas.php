<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: a conta do sistema de quem está na lista de pessoas do setor.
 *
 * Ao pôr alguém na lista, o setor vê as contas com nome parecido e liga a
 * pessoa à conta dela. Uma conta fica em UM setor só: por isso user_id é
 * único aqui. O vínculo só existe enquanto a pessoa está na lista (quem sai
 * da lista solta a conta, que pode entrar em outro setor).
 *
 * Só tabela nova: solicitacao_pessoas e users não mudam. Nenhuma das chaves
 * apaga em cascata: pessoa da lista não se apaga, e conta apagada só deixa o
 * vínculo vazio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacao_pessoa_contas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pessoa_id')->unique()->constrained('solicitacao_pessoas')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_pessoa_contas');
    }
};
