<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Foto que o fornecedor mandou junto com a ficha (até duas, já reduzidas no
 * navegador para WebP).
 *
 * O arquivo mora no disco 'privado', fora de public/, e só sai por uma rota
 * com login. Enquanto a ficha está em aberto a foto não expira; resolvida a
 * ficha (cadastrada ou rejeitada), começam os 14 dias até ela sair do disco
 * (`prazo_desde` e o comando cadastro:limpar-fotos).
 */
class FichaFoto extends Model
{
    protected $table = 'ficha_fotos';

    public const DISCO = 'privado';
    public const DIAS_DE_VALIDADE = 14;

    protected $fillable = ['ficha_id', 'ordem', 'mime', 'tamanho', 'caminho', 'prazo_desde'];

    protected $casts = [
        'ordem'       => 'integer',
        'tamanho'     => 'integer',
        'prazo_desde' => 'datetime',
    ];

    public function ficha(): BelongsTo
    {
        return $this->belongsTo(FichaCadastro::class, 'ficha_id');
    }

    /** Apaga o arquivo e a linha. Arquivo que já não existe não é erro. */
    public function apagarComArquivo(): void
    {
        Storage::disk(self::DISCO)->delete($this->caminho);
        $this->delete();
    }
}
