<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perfis de acesso: quais telas cada setor vê.
 *
 * O administrador monta perfis (Compras, Recebimento, Padaria...) marcando as
 * telas de cada um, e cada conta recebe um perfil. O papel da conta
 * (recebimento, pré-lote, compras...) continua mandando no que a pessoa FAZ na
 * fila de notas; o perfil diz quais telas ela VÊ.
 *
 * Só tabelas novas: nada do que já existe no banco muda. Conta sem perfil só
 * vê as Solicitações; para o deploy não tirar acesso de ninguém, a migration
 * seguinte (`perfis_iniciais`) dá a cada conta um perfil igual ao de hoje.
 *
 * As chaves seguem a regra de `usuario_acessos`: a permissão vai junto com a
 * conta (cascade) porque é dela; já o perfil em uso não pode ser apagado
 * (restrict), e a tela de perfis explica o motivo em vez de dar erro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perfis_acesso', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 60)->unique();
            // As chaves das telas liberadas (App\Support\Telas::LISTA).
            $table->json('telas');
            $table->timestamps();
        });

        Schema::create('usuario_perfil_acesso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('perfil_acesso_id')->constrained('perfis_acesso')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usuario_perfil_acesso');
        Schema::dropIfExists('perfis_acesso');
    }
};
