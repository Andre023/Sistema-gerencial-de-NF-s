<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitações: um balcão de pedidos entre setores, no estilo de help desk.
 *
 *   • Quem pede não precisa de conta: abre o link do setor, diz o nome e o que
 *     precisa, e recebe um link para acompanhar.
 *   • Cada setor tem UM perfil (nome + senha), dividido por quem trabalha nele.
 *     Logado nele, o setor vê só as próprias solicitações, diz que está
 *     fazendo (e quem está fazendo) e marca como resolvida.
 *
 * Só tabelas novas. Nenhuma tabela que já existe muda: o perfil do setor NÃO
 * é uma conta de `users` (é outro login, que não abre o resto do sistema).
 */
return new class extends Migration
{
    public function up(): void
    {
        // O perfil do setor: é com ele que se entra no painel do setor.
        Schema::create('solicitacao_setores', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 80)->unique();
            // O endereço público do setor (/solicitar/{slug}). Não muda quando o
            // nome muda: o link já foi passado adiante.
            $table->string('slug', 90)->unique();
            $table->string('password');
            $table->rememberToken();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        // Quem trabalha no setor: a lista para dizer QUEM está fazendo. Ninguém
        // é apagado (sai da lista com ativo = false), para o histórico continuar
        // dizendo quem fez.
        Schema::create('solicitacao_pessoas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setor_id')->constrained('solicitacao_setores')->cascadeOnDelete();
            $table->string('nome', 80);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['setor_id', 'nome']);
        });

        // Os tipos de pedido que o setor oferece ("Acerto de estoque"…).
        Schema::create('solicitacao_tipos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setor_id')->constrained('solicitacao_setores')->cascadeOnDelete();
            $table->string('nome', 80);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['setor_id', 'nome']);
        });

        Schema::create('solicitacoes', function (Blueprint $table) {
            $table->id();
            // O código do link de acompanhamento: sorteado, não sequencial, para
            // ninguém achar o pedido dos outros trocando um número.
            $table->string('codigo', 12)->unique();
            // Setor não se apaga com pedido dentro (só se desativa).
            $table->foreignId('setor_id')->constrained('solicitacao_setores')->restrictOnDelete();
            $table->foreignId('tipo_id')->nullable()->constrained('solicitacao_tipos')->nullOnDelete();
            // O nome do tipo no dia do pedido: renomear o tipo depois não reescreve o passado.
            $table->string('tipo', 80)->nullable();
            $table->text('descricao');
            $table->string('solicitante_nome', 80);
            // Quando quem pede está logado no sistema: o pedido aparece em "Meus pedidos".
            $table->foreignId('solicitante_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('aberta'); // aberta | em_andamento | resolvida | recusada
            $table->foreignId('pessoa_id')->nullable()->constrained('solicitacao_pessoas')->nullOnDelete();
            // O que o setor responde a quem pediu (ao resolver ou ao recusar).
            $table->text('resposta')->nullable();
            $table->timestamp('assumida_em')->nullable();
            $table->timestamp('concluida_em')->nullable();
            $table->timestamps();

            $table->index(['setor_id', 'status']);
            $table->index('solicitante_user_id');
        });

        // O que aconteceu com cada pedido, e com quem: a linha do tempo do setor.
        Schema::create('solicitacao_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->string('tipo', 20); // criada | assumida | trocou | devolvida | resolvida | recusada | reaberta
            $table->foreignId('pessoa_id')->nullable()->constrained('solicitacao_pessoas')->nullOnDelete();
            $table->text('texto')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacao_eventos');
        Schema::dropIfExists('solicitacoes');
        Schema::dropIfExists('solicitacao_tipos');
        Schema::dropIfExists('solicitacao_pessoas');
        Schema::dropIfExists('solicitacao_setores');
    }
};
