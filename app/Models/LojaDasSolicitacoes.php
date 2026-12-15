<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Uma loja que o formulário das Solicitações oferece: só o número (pedido de
 * 15/12/2026). Cadastro só das Solicitações, independente das lojas da Padaria
 * (Loja). O administrador mexe em Solicitações › Lojas.
 */
class LojaDasSolicitacoes extends Model
{
    protected $table = 'solicitacao_lojas_cadastro';

    protected $fillable = ['numero', 'ativa'];

    protected function casts(): array
    {
        return ['numero' => 'integer', 'ativa' => 'boolean'];
    }

    /** Como a loja vai para o pedido e para o formulário: o número é a identidade. */
    public function paraPedido(): array
    {
        return ['id' => $this->numero, 'codigo' => $this->numero, 'nome' => 'Loja ' . $this->numero];
    }
}
