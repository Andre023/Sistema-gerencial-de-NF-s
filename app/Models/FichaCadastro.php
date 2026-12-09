<?php

namespace App\Models;

use App\Support\Cadastro\CompradoresDaFicha;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ficha de cadastro de produto, enviada pelo fornecedor pelo link público.
 *
 * Ciclo: pendente → (em espera) → cadastrado | rejeitado. O comprador
 * escolhido pelo fornecedor dá o parecer (pode / não cadastrar); quem cadastra
 * no ERP marca a situação. Veio do Hiper Compras (FichaCadastro), com as
 * mesmas regras.
 */
class FichaCadastro extends Model
{
    protected $table = 'fichas_cadastro';

    public const STATUS = ['pendente', 'espera', 'cadastrado', 'rejeitado'];
    public const ABERTAS = ['pendente', 'espera'];
    public const RESOLVIDAS = ['cadastrado', 'rejeitado'];
    public const PARECERES = ['', 'pode', 'nao'];

    /** Colunas de texto do formulário (o resto é número, extras ou controle). */
    public const CAMPOS_TEXTO = ['razao', 'cnpj', 'descricao', 'marca', 'peso', 'ean', 'dun', 'compra', 'ncm', 'codforn', 'gestor'];

    protected $fillable = [
        'razao', 'cnpj', 'descricao', 'marca', 'peso', 'ean', 'dun', 'compra', 'qtd', 'ncm',
        'codforn', 'custo', 'gestor', 'observacao', 'extras', 'campos_snapshot',
        'qtd_fotos', 'bytes_fotos', 'fotos_sem_espaco',
        'status', 'parecer', 'parecer_por', 'parecer_em', 'responsavel_id',
        'tratado_por', 'tratado_por_id', 'tratado_em', 'origem_hash', 'origem_id',
        'created_at', 'updated_at',
    ];

    protected $hidden = ['origem_hash'];

    protected $casts = [
        'extras'           => 'array',
        'campos_snapshot'  => 'array',
        'qtd'              => 'float',
        'custo'            => 'float',
        'qtd_fotos'        => 'integer',
        'bytes_fotos'      => 'integer',
        'fotos_sem_espaco' => 'integer',
        'parecer_em'       => 'datetime',
        'tratado_em'       => 'datetime',
    ];

    public function fotos(): HasMany
    {
        return $this->hasMany(FichaFoto::class, 'ficha_id')->orderBy('ordem');
    }

    public function comentarios(): HasMany
    {
        return $this->hasMany(FichaComentario::class, 'ficha_id')->orderBy('created_at')->orderBy('id');
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    public function scopeAbertas(Builder $q): Builder
    {
        return $q->whereIn('status', self::ABERTAS);
    }

    public function estaAberta(): bool
    {
        return in_array($this->status, self::ABERTAS, true);
    }

    /** Os campos com que a ficha foi enviada (as antigas sem cópia usam o padrão). */
    public function campos(): array
    {
        return $this->campos_snapshot ?: \App\Support\Cadastro\FormularioFicha::camposPadraoSemCnpj();
    }

    /**
     * A ficha como a tela de fichas recebidas usa.
     *
     * As chaves seguem o desenho do Hiper Compras (camelCase), de onde veio a
     * tela, para a lógica de lá funcionar igual aqui.
     */
    public function paraTela(?string $nomeComprador = null): array
    {
        return [
            'id'              => $this->id,
            'razao'           => $this->razao,
            'cnpj'            => $this->cnpj,
            'descricao'       => $this->descricao,
            'marca'           => $this->marca,
            'peso'            => $this->peso,
            'ean'             => $this->ean,
            'dun'             => $this->dun,
            'compra'          => $this->compra,
            'qtd'             => $this->qtd,
            'ncm'             => $this->ncm,
            'codforn'         => $this->codforn,
            'custo'           => $this->custo,
            'gestor'          => $this->gestor,
            'observacao'      => $this->observacao ?? '',
            'extras'          => (object) ($this->extras ?? []),
            'camposSnapshot'  => $this->campos_snapshot,
            'qtdFotos'        => $this->qtd_fotos,
            'fotosSemEspaco'  => $this->fotos_sem_espaco,
            'fotos'           => $this->relationLoaded('fotos') ? $this->fotos->pluck('id')->values() : [],
            'status'          => $this->status,
            'parecer'         => $this->parecer,
            'parecerPor'      => $this->parecer_por,
            'parecerEm'       => $this->parecer_em?->toIso8601String(),
            'responsavel'     => $this->responsavel_id,
            'compradorNome'   => $nomeComprador ?? CompradoresDaFicha::indicados($this)[0] ?? '',
            'tratadoPor'      => $this->tratado_por,
            'tratadoEm'       => $this->tratado_em?->toIso8601String(),
            'createdAt'       => $this->created_at?->toIso8601String(),
            'comentarios'     => $this->relationLoaded('comentarios')
                ? $this->comentarios->map->paraTela()->values()
                : [],
        ];
    }
}
