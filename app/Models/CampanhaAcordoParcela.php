<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Parcela do plano de pagamento de um acordo (valor, vencimento e forma combinados). */
class CampanhaAcordoParcela extends Model
{
    protected $table = 'campanha_acordo_parcelas';

    public const FORMAS = ['pix', 'transferencia', 'boleto', 'dinheiro', 'bonificacao', 'outro'];

    protected $fillable = ['acordo_id', 'ordem', 'valor', 'vencimento', 'forma', 'recebido_em', 'importado_de'];

    protected $casts = [
        'valor'       => 'float',
        'vencimento'  => 'date:Y-m-d',
        'recebido_em' => 'datetime',
    ];

    public function centavos(): int
    {
        return (int) round($this->valor * 100);
    }
}
