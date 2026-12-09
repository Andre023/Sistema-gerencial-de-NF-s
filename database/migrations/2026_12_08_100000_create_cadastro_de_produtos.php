<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cadastro de produtos — as fichas que os fornecedores enviam por um link
 * público, trazidas do Hiper Compras para dentro deste sistema.
 *
 * SÓ TABELAS NOVAS, de propósito. Nenhuma tabela existente ganha coluna,
 * índice ou dado: o acesso por área (Cadastro, e depois Padaria) mora em
 * `usuario_acessos`, ao lado de `users`, em vez de virar colunas lá.
 *
 * As chaves para `users` seguem duas regras:
 *   • permissão (usuario_acessos) vai junto com a conta (cascade) — é dela;
 *   • autoria (quem tratou, quem comentou) vira nulo se a conta sair
 *     (nullOnDelete) — a ficha e o comentário são da empresa, e o nome de quem
 *     agiu fica guardado em texto ao lado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuario_acessos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('padaria')->default(false);
            $table->boolean('cadastro')->default(false);
            // No Cadastro: 'comprador' dá o parecer; 'auxiliar' cadastra no ERP.
            $table->string('perfil_cadastro', 12)->nullable();
            $table->timestamps();
        });

        Schema::create('fichas_cadastro', function (Blueprint $table) {
            $table->id();
            $table->string('razao', 160)->default('');
            $table->string('cnpj', 14)->default('');
            $table->string('descricao', 200)->default('');
            $table->string('marca', 100)->default('');
            $table->string('peso', 60)->default('');
            $table->string('ean', 700)->default('');
            $table->string('dun', 700)->default('');
            $table->string('compra', 10)->default('');
            $table->decimal('qtd', 12, 4)->nullable();
            $table->string('ncm', 8)->default('');
            $table->string('codforn', 60)->default('');
            $table->decimal('custo', 14, 4)->nullable();
            $table->string('gestor', 100)->default('');
            $table->text('observacao')->nullable();
            $table->json('extras')->nullable();
            // Os campos do formulário no momento do envio: a ficha antiga
            // continua legível mesmo depois que o formulário mudar.
            $table->json('campos_snapshot')->nullable();

            $table->unsignedTinyInteger('qtd_fotos')->default(0);
            $table->unsignedInteger('bytes_fotos')->nullable();
            $table->unsignedTinyInteger('fotos_sem_espaco')->nullable();

            $table->string('status', 12)->default('pendente');   // pendente | espera | cadastrado | rejeitado
            $table->string('parecer', 4)->default('');           // '' | pode | nao
            $table->string('parecer_por', 255)->nullable();
            $table->timestamp('parecer_em')->nullable();
            $table->foreignId('responsavel_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tratado_por', 255)->nullable();
            $table->foreignId('tratado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('tratado_em')->nullable();

            // Hash do IP de quem enviou: só para o limite de envios por hora.
            // O IP em si nunca é guardado.
            $table->string('origem_hash', 64)->nullable()->index();
            // Id da ficha no Hiper Compras, quando ela veio pela importação.
            $table->string('origem_id', 40)->nullable()->unique();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'fichas_status_data');
            $table->index(['responsavel_id', 'status', 'created_at'], 'fichas_responsavel_status');
        });

        Schema::create('ficha_fotos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ficha_id')->constrained('fichas_cadastro')->cascadeOnDelete();
            $table->unsignedTinyInteger('ordem')->default(0);
            $table->string('mime', 20);
            $table->unsignedInteger('tamanho');
            $table->string('caminho')->unique();   // relativo ao disco 'privado'
            // Início dos 14 dias até a foto sair do disco. Vazio enquanto a
            // ficha está em aberto: foto de ficha em aberto nunca expira.
            $table->timestamp('prazo_desde')->nullable()->index();
            $table->timestamps();
            $table->index(['ficha_id', 'ordem']);
        });

        Schema::create('ficha_comentarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ficha_id')->constrained('fichas_cadastro')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('autor', 255)->default('');
            $table->text('texto');
            $table->timestamps();
            $table->index(['ficha_id', 'created_at']);
        });

        // O formulário público: uma linha só, com o número da revisão para
        // dois administradores não salvarem um por cima do outro.
        Schema::create('ficha_formulario', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('revision')->default(1);
            $table->json('config');
            $table->foreignId('alterado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ficha_formulario');
        Schema::dropIfExists('ficha_comentarios');
        Schema::dropIfExists('ficha_fotos');
        Schema::dropIfExists('fichas_cadastro');
        Schema::dropIfExists('usuario_acessos');
    }
};
