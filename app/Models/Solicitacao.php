<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Um pedido feito a um setor. O caminho é sempre o mesmo:
 *
 *   aberta ──(alguém do setor assume)──▶ em_andamento ──▶ resolvida
 *      └────────────────(o setor não vai fazer)─────────▶ recusada
 *
 * Quem pede vê a situação pelo link do código. QUEM está fazendo só o setor vê
 * (paraPublico() nunca leva a pessoa).
 *
 * Quem pede também diz a prioridade e pode escolher a pessoa do setor que
 * precisa atender ("Para: Maria"). Isso mora em solicitacao_detalhes (ver
 * SolicitacaoDetalhe); pedido sem essa linha é prioridade normal, sem pessoa.
 *
 * E escolhe as lojas do pedido (uma, várias ou todas), que moram em
 * solicitacao_lojas (ver SolicitacaoLojas); pedido sem essa linha é pedido sem
 * loja escolhida.
 *
 * Quem pediu, o setor e o administrador conversam pelo pedido: os comentários
 * moram em solicitacao_comentarios (ver SolicitacaoComentario e ConversaDoPedido).
 */
class Solicitacao extends Model
{
    public const ABERTA = 'aberta';
    public const EM_ANDAMENTO = 'em_andamento';
    public const RESOLVIDA = 'resolvida';
    public const RECUSADA = 'recusada';

    public const STATUS = [self::ABERTA, self::EM_ANDAMENTO, self::RESOLVIDA, self::RECUSADA];

    /** Da mais leve para a mais urgente. */
    public const PRIORIDADES = ['baixa', 'normal', 'alta', 'urgente'];

    public const PRIORIDADE_PADRAO = 'normal';

    /**
     * Pedido de um tipo com o formato do ERP (o "Acerto de estoque") é sempre
     * da prioridade mais alta: o formulário nem pergunta (pedido de 14/12/2026).
     */
    public const PRIORIDADE_DO_ERP = 'urgente';

    /**
     * A cor da demora de um pedido em aberto (pedido de 14/12/2026): amarelo
     * no primeiro dia, laranja a partir de 1 dia, vermelho a partir de 3 dias.
     * As mesmas horas estão em resources/js/lib/solicitacoes.ts (DEMORA).
     */
    public const DEMORA_LARANJA_HORAS = 24;

    public const DEMORA_VERMELHO_HORAS = 72;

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

    /** Prioridade e pessoa escolhida por quem pediu. */
    public function detalhe(): HasOne
    {
        return $this->hasOne(SolicitacaoDetalhe::class, 'solicitacao_id');
    }

    /** As lojas que quem pediu escolheu (uma, várias ou todas). */
    public function lojas(): HasOne
    {
        return $this->hasOne(SolicitacaoLojas::class, 'solicitacao_id');
    }

    /** De que setor (e de quem do setor) veio o pedido. Pedido sem: ver FeitosPeloSetor. */
    public function origem(): HasOne
    {
        return $this->hasOne(SolicitacaoOrigem::class, 'solicitacao_id');
    }

    /** Os comentários do pedido, do mais antigo. */
    public function comentarios(): HasMany
    {
        return $this->hasMany(SolicitacaoComentario::class, 'solicitacao_id')->orderBy('id');
    }

    /**
     * Para os cartões das listas: quantos comentários o pedido tem e de que
     * lado é o último (quem pediu, setor ou administrador). Vai em paraPublico().
     */
    public function scopeComResumoDaConversa(Builder $consulta): Builder
    {
        return $consulta->withCount('comentarios')->addSelect([
            'ultimo_comentario_lado' => SolicitacaoComentario::select('lado')
                ->whereColumn('solicitacao_id', 'solicitacoes.id')->orderByDesc('id')->limit(1),
        ]);
    }

    /** Apaga o pedido de vez, com o que mora nas tabelas ao lado (o histórico vai em cascata). */
    public function apagar(): void
    {
        $this->detalhe()->delete();
        $this->lojas()->delete();
        $this->origem()->delete();
        $this->comentarios()->delete();
        $this->delete(); // o histórico (solicitacao_eventos) vai junto, em cascata
    }

    public function prioridade(): string
    {
        return $this->detalhe?->prioridade ?? self::PRIORIDADE_PADRAO;
    }

    /**
     * Para ordenar a fila: urgente 0, alta 1, normal 2, baixa 3. Pedido sem
     * detalhe (anterior à prioridade) conta como normal.
     */
    public static function ordemDaPrioridade(): string
    {
        return "COALESCE((SELECT CASE d.prioridade WHEN 'urgente' THEN 0 WHEN 'alta' THEN 1 WHEN 'baixa' THEN 3 ELSE 2 END"
            . ' FROM solicitacao_detalhes d WHERE d.solicitacao_id = solicitacoes.id), 2)';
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
            // O que quem pediu escolheu: pode ver de volta. Quem está FAZENDO não vem.
            'prioridade'  => $this->prioridade(),
            'paraQuem'    => $this->detalhe?->pessoa?->nome,
            // As lojas escolhidas: {todas, lojas: [{id, codigo, nome}]}, ou nulo no pedido sem loja.
            'lojas'       => $this->lojas?->paraTela(),
            'resposta'    => $this->concluida() ? $this->resposta : null,
            'criadaEm'    => $this->created_at?->toIso8601String(),
            'assumidaEm'  => $this->assumida_em?->toIso8601String(),
            'concluidaEm' => $this->concluida_em?->toIso8601String(),
            // Só nas listas que pedem (scopeComResumoDaConversa): {total, ultimoLado}.
            'conversa'    => $this->comentarios_count === null ? null : [
                'total'      => (int) $this->comentarios_count,
                'ultimoLado' => $this->ultimo_comentario_lado,
            ],
        ];
    }

    /** O cartão de aviso de pedido novo (para o setor e para a conta de quem está nele). */
    public function paraAviso(): array
    {
        return [
            'id'          => $this->id,
            'codigo'      => $this->codigo,
            'tipo'        => $this->tipo,
            'solicitante' => $this->solicitante_nome,
            'resumo'      => \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $this->descricao), 120),
            'status'      => $this->status,
            'prioridade'  => $this->prioridade(),
            'paraQuem'    => $this->detalhe?->pessoa?->nome,
            'lojas'       => $this->lojas?->texto(),
        ];
    }

    /** O que o setor vê: tudo, com a pessoa e a linha do tempo. */
    public function paraSetor(): array
    {
        return [
            ...$this->paraPublico(),
            'id'        => $this->id,
            'tipoId'    => $this->tipo_id,
            'resposta'  => $this->resposta,
            'daConta'   => $this->solicitante_user_id !== null,
            'pessoa'    => $this->pessoa ? ['id' => $this->pessoa->id, 'nome' => $this->pessoa->nome] : null,
            'paraPessoaId' => $this->detalhe?->pessoa_id,
            'eventos'   => $this->eventosParaTela(),
        ];
    }

    /**
     * O histórico do pedido para a tela, do mais antigo. O comentário do setor
     * deixa uma linha no histórico (para o aviso de quem pediu); a conversa já
     * mostra o comentário, então o histórico não repete.
     */
    public function eventosParaTela(): array
    {
        return $this->eventos->reject(fn (SolicitacaoEvento $e) => $e->tipo === 'comentario')->values()->map(fn (SolicitacaoEvento $e) => [
            'tipo'   => $e->tipo,
            'pessoa' => $e->pessoa?->nome,
            'texto'  => $e->texto,
            'em'     => $e->created_at?->toIso8601String(),
        ])->all();
    }
}
