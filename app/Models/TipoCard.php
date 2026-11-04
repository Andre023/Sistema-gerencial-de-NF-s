<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Um tipo de card de divergência (Cadastro, Custo, Regra, Recusa…).
 *
 * Mora no banco para o admin criar e configurar em Configurações › Tipos de
 * card. Cada tipo diz:
 *
 *   • quem ABRE          — papéis (recebimento, pré-lote, compras)
 *   • quem RESOLVE       — papéis que marcam "Corrigido ✓" / feito
 *   • o CAMINHO          — "compras": compras corrige no ERP e a nota vai para
 *                          Reconferir (como Custo); "direto": quem resolve
 *                          marca como feito (como Regra e Recusa)
 *   • se AVISA           — o sino cobra quem resolve
 *   • se é SÓ DE CEASA
 *
 * Duas regras ficam fora da configuração, porque são do fluxo e não do tipo:
 * o pré-lote resolve, reabre e exclui qualquer card (é quem confere), e o
 * admin pode tudo. Em nota de CEASA compras também abre qualquer tipo.
 *
 * Lido a cada tela de Notas: fica em cache e é limpo quando o admin salva.
 */
class TipoCard extends Model
{
    protected $table = 'tipos_card';

    protected $fillable = ['slug', 'nome', 'cor', 'ativo', 'ordem', 'caminho', 'abrem', 'resolvem', 'avisa', 'so_ceasa', 'sistema'];

    protected $casts = [
        'ativo'    => 'boolean',
        'avisa'    => 'boolean',
        'so_ceasa' => 'boolean',
        'sistema'  => 'boolean',
        'abrem'    => 'array',
        'resolvem' => 'array',
        'ordem'    => 'integer',
    ];

    public const CAMINHO_COMPRAS = 'compras';
    public const CAMINHO_DIRETO = 'direto';
    /** O pedido de reconferência: a nota vai direto para o status Reconferir. */
    public const CAMINHO_RECONFERIR = 'reconferir';

    /** Os caminhos que o admin escolhe ao criar um tipo. */
    public const CAMINHOS = [self::CAMINHO_COMPRAS, self::CAMINHO_DIRETO];

    /** Os papéis que entram na configuração. Admin e visitante ficam de fora. */
    public const PAPEIS = [User::ROLE_RECEBIMENTO, User::ROLE_PRE_LOTE, User::ROLE_COMPRAS];

    private const CACHE = 'tipos_card';

    protected static function booted(): void
    {
        $limpar = fn() => Cache::forget(self::CACHE);
        static::saved($limpar);
        static::deleted($limpar);
    }

    // ─── Leitura (em cache) ────────────────────────────────────────────────────

    /** @return Collection<string, TipoCard> todos, pela ordem, indexados pelo slug */
    public static function todos(): Collection
    {
        $linhas = Cache::rememberForever(self::CACHE, fn() => static::query()
            ->orderBy('ordem')->orderBy('id')->get()->map->getAttributes()->all());

        return collect($linhas)
            ->map(fn(array $a) => (new static())->newFromBuilder($a))
            ->keyBy('slug');
    }

    public static function porSlug(?string $slug): ?self
    {
        return $slug === null ? null : static::todos()->get($slug);
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return static::todos()->keys()->all();
    }

    /** @return list<string> os que aparecem para abrir */
    public static function slugsAtivos(): array
    {
        return static::todos()->filter->ativo->keys()->values()->all();
    }

    /**
     * Os slugs de um conjunto de tipos.
     *
     * @return list<string>
     */
    public static function onde(callable $filtro): array
    {
        return static::todos()->filter($filtro)->keys()->values()->all();
    }

    // ─── Regras de um tipo ─────────────────────────────────────────────────────

    public function abertoPor(User $user): bool
    {
        return in_array($user->role, $this->abrem ?? [], true);
    }

    public function resolvidoPor(User $user): bool
    {
        return in_array($user->role, $this->resolvem ?? [], true);
    }

    public function ehReconferir(): bool
    {
        return $this->caminho === self::CAMINHO_RECONFERIR;
    }

    /** O que a tela precisa (Notas, sino, Dossiê). */
    public function paraTela(): array
    {
        return [
            'slug'     => $this->slug,
            'nome'     => $this->nome,
            'cor'      => $this->cor,
            'ativo'    => $this->ativo,
            'caminho'  => $this->caminho,
            'abrem'    => array_values($this->abrem ?? []),
            'resolvem' => array_values($this->resolvem ?? []),
            'avisa'    => $this->avisa,
            'so_ceasa' => $this->so_ceasa,
            'sistema'  => $this->sistema,
        ];
    }

    /** @return list<array> */
    public static function paraTelaTodos(): array
    {
        return static::todos()->map->paraTela()->values()->all();
    }
}
