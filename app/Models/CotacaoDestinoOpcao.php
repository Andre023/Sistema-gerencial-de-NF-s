<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Uma opção do passo 5 da cotação: Padaria, Sushi, Restaurante, Açougue…
 *
 * O admin cadastra, renomeia, troca o ícone, muda a ordem, desativa e apaga
 * em Configurações › Destinos da cotação. O `slug` é o que fica gravado em
 * cotacao_destinos.destino e nunca muda: renomear não solta os itens já
 * designados.
 *
 * Desativada, some dos botões do passo 5, mas o que já foi designado para
 * ela continua aparecendo (no passo 5 e no aviso da tela de Notas) com o nome
 * dela. Apagar só vale para a opção que nunca foi usada — como os tipos de
 * card.
 *
 * Lida a cada tela de Notas (os cards): fica em cache e é limpa quando o
 * admin salva.
 */
class CotacaoDestinoOpcao extends Model
{
    protected $table = 'cotacao_destino_opcoes';

    protected $fillable = ['slug', 'nome', 'icone', 'ordem', 'ativo'];

    protected $casts = [
        'ativo' => 'boolean',
        'ordem' => 'integer',
    ];

    /** O ícone de quem não escolheu nenhum. */
    public const ICONE_PADRAO = '📦';

    private const CACHE = 'cotacao_destino_opcoes';

    protected static function booted(): void
    {
        $limpar = fn() => Cache::forget(self::CACHE);
        static::saved($limpar);
        static::deleted($limpar);
    }

    /** @return Collection<string, CotacaoDestinoOpcao> todas, pela ordem, indexadas pelo slug */
    public static function todas(): Collection
    {
        $linhas = Cache::rememberForever(self::CACHE, fn() => static::query()
            ->orderBy('ordem')->orderBy('id')->get()->map->getAttributes()->all());

        return collect($linhas)
            ->map(fn(array $a) => (new static())->newFromBuilder($a))
            ->keyBy('slug');
    }

    /** @return list<string> as que aparecem nos botões do passo 5 */
    public static function slugsAtivos(): array
    {
        return static::todas()->filter->ativo->keys()->values()->all();
    }

    /** O nome da opção. O item gravado com um slug sem opção (não deveria haver) mostra o próprio slug. */
    public static function nomeDe(string $slug): string
    {
        return static::todas()->get($slug)?->nome ?? ucfirst(str_replace('_', ' ', $slug));
    }

    public static function iconeDe(string $slug): string
    {
        return static::todas()->get($slug)?->icone ?: self::ICONE_PADRAO;
    }

    /** O que o passo 5 precisa: `id` é o slug, como o `destino` gravado no item. */
    public function paraTela(): array
    {
        return [
            'id'    => $this->slug,
            'nome'  => $this->nome,
            'icone' => $this->icone ?: self::ICONE_PADRAO,
            'ativo' => $this->ativo,
        ];
    }

    /** @return list<array> */
    public static function paraTelaTodas(): array
    {
        return static::todas()->map->paraTela()->values()->all();
    }
}
