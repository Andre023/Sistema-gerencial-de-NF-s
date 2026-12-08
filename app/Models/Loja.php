<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Loja da rede, para as compras e transferências da Padaria (veio do Hiper
 * Compras). O CNPJ é o que liga a DANFE importada à loja certa: o destinatário
 * da nota escolhe a loja sozinho.
 *
 * Os números de loja da fila de notas (Nota::LOJAS) continuam como estão; esta
 * tabela é só da Padaria.
 */
class Loja extends Model
{
    protected $table = 'lojas';

    protected $fillable = ['codigo', 'nome', 'cnpj', 'ativa', 'importado_de', 'created_at', 'updated_at'];

    protected $casts = [
        'codigo' => 'integer',
        'ativa'  => 'boolean',
    ];

    public function paraTela(): array
    {
        return ['id' => $this->id, 'codigo' => $this->codigo, 'nome' => $this->nome, 'cnpj' => $this->cnpj ?? '', 'ativa' => $this->ativa];
    }
}
