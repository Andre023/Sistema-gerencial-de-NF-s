<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caminhões › Histórico (pedido de 23/12/2026, só o administrador vê): cada
 * ação feita na aba Caminhões, com quem fez e quando. Só tabela NOVA; nenhuma
 * tabela que já existe é tocada.
 *
 *   • caminhao_historico — uma linha por ação (iniciou, marcou recebido,
 *     desfez, reabriu, lançou à mão, excluiu, recusado / recolhido,
 *     comentário, começar do zero). O caminhão fica guardado como estava na
 *     hora (fornecedor, lojas, notas): se ele mudar ou for desfeito depois,
 *     a linha continua contando o que aconteceu. `ref` diz de que registro a
 *     ação veio (r:<recebimento>, m:<lançado à mão>, x:<marcação de recusa>,
 *     c:<comentário>). `reconstituido`: a linha foi montada depois, a partir
 *     do que já estava gravado antes do histórico existir (ver o comando
 *     caminhoes:historico-de-antes). Nada aqui se apaga nem se edita.
 *
 * Chave estrangeira só para users, com nullOnDelete: nada daqui trava ou
 * apaga o que já existe. As outras referências ficam sem chave estrangeira
 * de propósito: o recebimento desfeito é apagado, e a linha do histórico tem
 * de continuar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caminhao_historico', function (Blueprint $table) {
            $table->id();
            $table->string('acao', 30);
            // O dia do caminhão (o da tela em que ele chegou).
            $table->date('data');
            $table->string('ref', 60)->nullable();
            $table->string('fornecedor', 255)->nullable();
            $table->json('lojas')->nullable();
            $table->json('notas')->nullable();
            $table->text('detalhe')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // O nome de quem fez naquele momento: renomear ou apagar a conta não muda o que foi feito.
            $table->string('autor', 100)->nullable();
            $table->boolean('reconstituido')->default(false);
            $table->timestamps();

            $table->index('created_at');
            $table->index('data');
            $table->index(['acao', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caminhao_historico');
    }
};
