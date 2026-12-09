<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perfis iniciais: ninguém perde acesso no deploy dos perfis.
 *
 * A regra nova (pedido do Samuell em 09/12/2026) é que conta SEM perfil de
 * acesso só vê as Solicitações. Sem esta migration, no dia do deploy todas as
 * contas que já existem perderiam a fila de notas.
 *
 * Então, para cada conta que já existe (menos o admin, que vê tudo, e o
 * Hipermon), cria um perfil com exatamente as telas que ela via antes dos
 * perfis, pelas regras de então:
 *
 *   • todos: a fila de notas e as Solicitações;
 *   • recebimento e pré-lote: + Devoluções;
 *   • compras: + Campanha, Estatísticas, Fornecedores (dossiê) e Cotação;
 *   • quem tinha Padaria / Cadastro marcados em `usuario_acessos` (e não é
 *     visitante): + Padaria / Cadastro.
 *
 * Um perfil por papel (e por combinação de Padaria/Cadastro, se houver), com o
 * nome do papel: "Recebimento", "Compras", "Pré-lote + Padaria"... O admin
 * pode renomear e juntar depois, em Configurações › Perfis de acesso.
 *
 * Só lê `users` e `usuario_acessos` e só escreve nas tabelas novas dos perfis.
 * Conta que já tem perfil fica como está. A lista das regras está aqui, e não
 * no código do sistema, de propósito: a migration não pode mudar depois.
 */
return new class extends Migration
{
    private const NOMES = [
        'recebimento' => 'Recebimento',
        'pre_lote'    => 'Pré-lote',
        'compras'     => 'Compras',
        'visitante'   => 'Visitante',
    ];

    /** A ordem oficial das telas (App\Support\Telas::LISTA em 09/12/2026). */
    private const ORDEM = ['notas', 'devolucoes', 'padaria', 'campanha', 'cadastro', 'solicitacoes', 'estatisticas', 'dossie', 'cotacao'];

    public function up(): void
    {
        $acessos = Schema::hasTable('usuario_acessos')
            ? DB::table('usuario_acessos')->get()->keyBy('user_id')
            : collect();

        $jaTem = DB::table('usuario_perfil_acesso')->pluck('user_id')->flip();

        $usuarios = DB::table('users')
            ->whereNotIn('role', ['admin', 'sistema', 'solicitante'])
            ->orderBy('id')
            ->get(['id', 'role']);

        $perfis = [];   // nome => id

        foreach ($usuarios as $u) {
            if ($jaTem->has($u->id)) {
                continue;
            }

            $telas = ['notas', 'solicitacoes'];

            if (in_array($u->role, ['recebimento', 'pre_lote'], true)) {
                $telas[] = 'devolucoes';
            }
            if ($u->role === 'compras') {
                array_push($telas, 'campanha', 'estatisticas', 'dossie', 'cotacao');
            }

            $nome = self::NOMES[$u->role] ?? ucfirst(str_replace('_', ' ', (string) $u->role));
            $acesso = $acessos->get($u->id);

            if ($acesso && $u->role !== 'visitante') {
                if ($acesso->padaria) {
                    $telas[] = 'padaria';
                    $nome .= ' + Padaria';
                }
                if ($acesso->cadastro) {
                    $telas[] = 'cadastro';
                    $nome .= ' + Cadastro';
                }
            }

            $telas = array_values(array_intersect(self::ORDEM, $telas));

            if (! isset($perfis[$nome])) {
                $perfis[$nome] = $this->perfil($nome, $telas);
            }

            DB::table('usuario_perfil_acesso')->insert([
                'user_id'          => $u->id,
                'perfil_acesso_id' => $perfis[$nome],
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }
    }

    /**
     * O id do perfil com esse nome e essas telas: reaproveita um igual que já
     * exista; se o nome já for de um perfil diferente (criado à mão, só num
     * banco de testes), não mexe nele e cria outro ao lado.
     */
    private function perfil(string $nome, array $telas): int
    {
        $existente = DB::table('perfis_acesso')->where('nome', $nome)->first();

        if ($existente) {
            $dele = array_values(array_intersect(self::ORDEM, (array) json_decode($existente->telas, true)));
            if ($dele === $telas) {
                return $existente->id;
            }
            $nome = "{$nome} (do papel)";
        }

        return DB::table('perfis_acesso')->insertGetId([
            'nome'       => $nome,
            'telas'      => json_encode($telas),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Voltar não apaga nada: os perfis podem ter sido mudados à mão depois.
     * Quem desfaz os perfis de vez é a migration das tabelas.
     */
    public function down(): void
    {
    }
};
