<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Os tipos de card saem do código e vão para o banco, para o admin criar e
     * configurar em Configurações › Tipos de card.
     *
     * Só ACRESCENTA: a tabela nova nasce com os onze tipos de hoje, cada um
     * configurado para fazer exatamente o que o código fazia — quem abre, quem
     * resolve, quem é avisado. Os cards que já existem não mudam: a coluna
     * cards.tipo continua guardando o mesmo slug.
     *
     * Junto, users.notificacoes_desligadas: os avisos do sino que a pessoa
     * escolheu não receber (vazio = recebe todos).
     */
    public function up(): void
    {
        Schema::create('tipos_card', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('nome', 60);
            // Cor escolhida pelo admin (#rrggbb). Vazio: as cores do sistema.
            $table->string('cor', 7)->nullable();
            $table->boolean('ativo')->default(true);
            $table->unsignedSmallInteger('ordem')->default(0);
            // compras  — compras corrige no ERP e a nota vai para Reconferir
            // direto   — quem resolve marca como feito
            // reconferir — o pedido de reconferência (só o tipo do sistema)
            $table->string('caminho', 12)->default('compras');
            $table->json('abrem');      // papéis que abrem
            $table->json('resolvem');   // papéis que marcam como corrigido/feito
            $table->boolean('avisa')->default(true);   // o sino cobra quem resolve
            $table->boolean('so_ceasa')->default(false);
            // Tipo que já existia: não pode ser apagado (as notas antigas o citam).
            $table->boolean('sistema')->default(false);
            $table->timestamps();
        });

        $todos = ['recebimento', 'pre_lote', 'compras'];
        $tipos = [
            ['cadastro',      'Cadastro',      'compras',    ['pre_lote', 'recebimento', 'compras'], ['compras'], true,  false],
            ['regra',         'Regra',         'direto',     ['pre_lote', 'compras'],                ['pre_lote'], true, false],
            ['bluesoft',      'Bluesoft',      'direto',     ['pre_lote', 'compras'],                ['pre_lote'], true, false],
            ['custo',         'Custo',         'compras',    ['pre_lote'],                           ['compras'], true,  false],
            ['quantidade',    'Quantidade',    'compras',    ['pre_lote'],                           ['compras'], true,  false],
            ['sem_pedido',    'Sem pedido',    'compras',    ['pre_lote'],                           ['compras'], true,  false],
            ['item_n_pedido', 'Item n pedido', 'compras',    ['pre_lote'],                           ['compras'], true,  false],
            ['importar_nf',   'Importar NF',   'direto',     $todos,                                 $todos,      false, false],
            ['reconferir',    'Reconferir',    'reconferir', ['pre_lote'],                           [],          false, true],
            ['recusa',        'Recusa',        'direto',     $todos,                                 ['pre_lote', 'recebimento'], true, false],
            ['devolucao',     'Devolução',     'direto',     $todos,                                 ['pre_lote', 'recebimento'], true, false],
        ];

        foreach ($tipos as $i => [$slug, $nome, $caminho, $abrem, $resolvem, $avisa, $soCeasa]) {
            DB::table('tipos_card')->insert([
                'slug'       => $slug,
                'nome'       => $nome,
                'ativo'      => true,
                'ordem'      => $i + 1,
                'caminho'    => $caminho,
                'abrem'      => json_encode($abrem),
                'resolvem'   => json_encode($resolvem),
                'avisa'      => $avisa,
                'so_ceasa'   => $soCeasa,
                'sistema'    => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->json('notificacoes_desligadas')->nullable()->after('notificacoes_ativas');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notificacoes_desligadas');
        });
        Schema::dropIfExists('tipos_card');
    }
};
