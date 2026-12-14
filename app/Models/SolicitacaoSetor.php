<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * O perfil de um setor no balcão de solicitações. É um login à parte (guard
 * `setor`), dividido por todo mundo do setor: não é conta de `users` e não abre
 * nenhuma outra tela do sistema.
 */
class SolicitacaoSetor extends Authenticatable
{
    protected $table = 'solicitacao_setores';

    protected $fillable = ['nome', 'slug', 'password', 'ativo'];

    protected $hidden = ['password', 'remember_token'];

    /** O mesmo padrão do banco, para o objeto recém-criado não parecer desativado. */
    protected $attributes = ['ativo' => true];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'ativo' => 'boolean'];
    }

    public function pessoas(): HasMany
    {
        return $this->hasMany(SolicitacaoPessoa::class, 'setor_id');
    }

    public function tipos(): HasMany
    {
        return $this->hasMany(SolicitacaoTipo::class, 'setor_id');
    }

    public function solicitacoes(): HasMany
    {
        return $this->hasMany(Solicitacao::class, 'setor_id');
    }

    /** O endereço público: "Eficiência Operacional" → "eficiencia-operacional". */
    public static function slugLivre(string $nome): string
    {
        $base = Str::slug($nome) ?: 'setor';
        $slug = $base;
        for ($n = 2; static::where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    public function linkPublico(): string
    {
        return route('solicitacoes.publico.formulario', $this->slug);
    }

    /** As pessoas da lista, em ordem alfabética: id e nome. */
    public function pessoasAtivas(): array
    {
        return $this->pessoas()->where('ativo', true)->orderBy('nome')->get(['id', 'nome'])
            ->map(fn ($p) => ['id' => $p->id, 'nome' => $p->nome])->all();
    }

    /**
     * Os tipos de pedido oferecidos no formulário. `erp`: a descrição desse
     * tipo vai no formato do ERP (ver FormatoDoErp).
     */
    public function tiposAtivos(): array
    {
        return $this->tipos()->with('formato')->where('ativo', true)->orderBy('nome')->get(['id', 'nome'])
            ->map(fn (SolicitacaoTipo $t) => ['id' => $t->id, 'nome' => $t->nome, 'erp' => $t->temFormatoDoErp()])->all();
    }
}
