<?php

namespace App\Models;

use App\Support\PlanilhaDaCotacao;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O nome que o comprador escreve na planilha ("Oesa") ligado ao fornecedor do
 * cadastro — o mesmo que a nota aponta. Gravado uma vez, vale para todas as
 * cotações.
 */
class FornecedorApelido extends Model
{
    protected $table = 'fornecedor_apelidos';

    protected $fillable = ['apelido', 'fornecedor_id'];

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    public static function normalizar(string $nome): string
    {
        return mb_substr(PlanilhaDaCotacao::norm($nome), 0, 191);
    }
}
