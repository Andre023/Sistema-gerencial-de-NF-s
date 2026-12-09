<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A configuração do formulário público da ficha (título, textos e campos).
 * Uma linha só; `revision` impede que dois administradores salvem um por
 * cima do outro. Sem linha, vale o padrão (App\Support\Cadastro\FormularioFicha).
 */
class FichaFormulario extends Model
{
    protected $table = 'ficha_formulario';

    protected $fillable = ['revision', 'config', 'alterado_por'];

    protected $casts = [
        'revision' => 'integer',
        'config'   => 'array',
    ];
}
