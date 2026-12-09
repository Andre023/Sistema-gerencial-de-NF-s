<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um pedido feito a um setor. O caminho é sempre o mesmo:
 *
 *   aberta ──(alguém do setor assume)──▶ em_andamento ──▶ resolvida
 *      └────────────────(o setor não vai fazer)─────────▶ recusada
 *
 * Quem pede vê a situação pelo link do código. QUEM está fazendo só o setor vê
 * (paraPublico() nunca leva a pessoa).
 */
class Solicitacao extends Model
{
    public const ABERTA = 'aberta';
    public const EM_ANDAMENTO = 'em_andamento';
    public const RESOLVIDA = 'resolvida';
    public const RECUSADA = 'recusada';

    public const STATUS = [self::ABERTA, self::EM_ANDAMENTO, self::RESOLVIDA, self::RECUSADA];

    /** Sem 0/O e 1/I: o código é lido e digitado por gente. */
    private const ALFABETO = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    protected $table = 'solicitacoes';

    protected $fillable = [
        'codigo', 'setor_id', 'tipo_id', 'tipo', 'descricao', 'solicitante_nome', 'solicitante_user_id',
        'status', 'pessoa_id', 'resposta', 'assumida_em', 'concluida_em',
    ];

    protected function casts(): array
    {
        return ['assumida_em' => 'datetime', 'concluida_em' => 'datetime'];
    }

    public function setor(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoSetor::class, 'setor_id');
    }

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(SolicitacaoEvento::class, 'solicitacao_id')->orderBy('id');
    }

    /** 8 caracteres de 32 possíveis: mais de um trilhão de códigos. */
    public static function novoCodigo(): string
    {
        do {
            $codigo = '';
            for ($i = 0; $i < 8; $i++) {
                $codigo .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
            }
        } while (static::where('codigo', $codigo)->exists());

        return $codigo;
    }

    /** O que a pessoa digitou ("abcd-efgh", " ABCDEFGH ") → "ABCDEFGH". */
    public static function normalizarCodigo(?string $codigo): string
    {
        return substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $codigo)), 0, 12);
    }

    public static function codigoLegivel(string $codigo): string
    {
        return strlen($codigo) === 8 ? substr($codigo, 0, 4) . '-' . substr($codigo, 4) : $codigo;
    }

    public function concluida(): bool
    {
        return in_array($this->status, [self::RESOLVIDA, self::RECUSADA], true);
    }

    public function registrar(string $tipo, ?int $pessoaId = null, ?string $texto = null): void
    {
        $this->eventos()->create(['tipo' => $tipo, 'pessoa_id' => $pessoaId, 'texto' => $texto]);
    }

    /** O que quem pediu pode ver: a situação, nunca quem está fazendo. */
    public function paraPublico(): array
    {
        return [
            'codigo'      => $this->codigo,
            'codigoLegivel' => self::codigoLegivel($this->codigo),
            'setor'       => $this->setor?->nome,
            'setorSlug'   => $this->setor?->slug,
            'tipo'        => $this->tipo,
            'descricao'   => $this->descricao,
            'solicitante' => $this->solicitante_nome,
            'status'      => $this->status,
            'resposta'    => $this->concluida() ? $this->resposta : null,
            'criadaEm'    => $this->created_at?->toIso8601String(),
            'assumidaEm'  => $this->assumida_em?->toIso8601String(),
            'concluidaEm' => $this->concluida_em?->toIso8601String(),
        ];
    }

    /** O que o setor vê: tudo, com a pessoa e a linha do tempo. */
    public function paraSetor(): array
    {
        return [
            ...$this->paraPublico(),
            'id'        => $this->id,
            'resposta'  => $this->resposta,
            'daConta'   => $this->solicitante_user_id !== null,
            'pessoa'    => $this->pessoa ? ['id' => $this->pessoa->id, 'nome' => $this->pessoa->nome] : null,
            'eventos'   => $this->eventos->map(fn (SolicitacaoEvento $e) => [
                'tipo'   => $e->tipo,
                'pessoa' => $e->pessoa?->nome,
                'texto'  => $e->texto,
                'em'     => $e->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
