<?php

namespace App\Models;

use App\Support\Telas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Um perfil de acesso: o nome de um setor (Compras, Recebimento, Padaria...) e
 * as telas que quem tem esse perfil vê. Mudar o perfil muda para todos que o
 * usam, na próxima tela que abrirem.
 *
 * O perfil não vale para o administrador, que vê tudo, nem para o Solicitante,
 * que só vê as Solicitações. Conta sem perfil também só vê as Solicitações
 * (ver User::pelaTela).
 */
class PerfilAcesso extends Model
{
    protected $table = 'perfis_acesso';

    /**
     * O perfil de cada papel igual ao que o papel via antes dos perfis: nome e
     * telas. É o que a migration `perfis_iniciais` deu às contas que já
     * existiam (lá a lista está repetida de propósito, para a migration não
     * mudar se esta mudar) e o que a fábrica de contas dos testes usa.
     */
    public const PADRAO_DOS_PAPEIS = [
        User::ROLE_RECEBIMENTO => ['Recebimento', [Telas::NOTAS, Telas::DEVOLUCOES, Telas::SOLICITACOES]],
        User::ROLE_PRE_LOTE    => ['Pré-lote', [Telas::NOTAS, Telas::DEVOLUCOES, Telas::SOLICITACOES]],
        User::ROLE_COMPRAS     => ['Compras', [Telas::NOTAS, Telas::CAMPANHA, Telas::SOLICITACOES, Telas::ESTATISTICAS, Telas::DOSSIE, Telas::COTACAO]],
        User::ROLE_VISITANTE   => ['Visitante', [Telas::NOTAS, Telas::SOLICITACOES]],
    ];

    /** O perfil-padrão do papel (criado na primeira vez), ou null se o papel não usa perfil. */
    public static function padraoDoPapel(string $papel): ?self
    {
        [$nome, $telas] = self::PADRAO_DOS_PAPEIS[$papel] ?? [null, null];

        return $nome ? self::firstOrCreate(['nome' => $nome], ['telas' => $telas]) : null;
    }

    protected $fillable = ['nome', 'telas'];

    protected $casts = [
        'telas' => 'array',
    ];

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'usuario_perfil_acesso', 'perfil_acesso_id', 'user_id')
            ->withTimestamps();
    }

    public function libera(string $tela): bool
    {
        return in_array($tela, $this->telas ?? [], true);
    }
}
