<?php

namespace App\Support\Solicitacoes;

use App\Models\LojaDasSolicitacoes;
use App\Models\Solicitacao;
use App\Models\SolicitacaoLojas;
use App\Models\SolicitacaoTipo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Os filtros das listas de pedidos, iguais nas três telas que listam: a fila
 * do setor, Solicitações (da conta) e Todas as solicitações (do administrador).
 *
 *   • situação: em aberto, resolvidas, recusadas ou todas;
 *   • tipo: os tipos mais pedidos primeiro, com quantos pedidos cada um tem;
 *   • busca: nome de quem pediu, texto, tipo ou código;
 *   • loja: só com um tipo do ERP no filtro (o Acerto de estoque; pedido de
 *     16/12/2026): os pedidos da loja e os pedidos para todas as lojas. O
 *     .txt para o ERP sai de uma loja só (ver ArquivoDoErp).
 */
class FiltroDaLista
{
    public const ABAS = ['abertas', 'resolvidas', 'recusadas', 'todas'];

    /** O filtro de tipo "Outro assunto": pedidos sem tipo. */
    public const SEM_TIPO = 'outro';

    public function __construct(
        public readonly string $aba,
        public readonly string $busca,
        /** O id do tipo, "outro" (sem tipo) ou null (todos). */
        public readonly int|string|null $tipo,
        /** O número da loja, ou null (todas). Só vale com um tipo do ERP (ver lojaSoNoErp). */
        public readonly ?int $loja = null,
    ) {}

    public static function doPedido(Request $request, string $abaPadrao = 'abertas'): self
    {
        $aba = $request->query('aba');
        $tipo = $request->query('tipo');
        $busca = $request->query('busca');
        $loja = $request->query('loja');

        return new self(
            in_array($aba, self::ABAS, true) ? $aba : $abaPadrao,
            is_string($busca) ? Str::limit(trim($busca), 80, '') : '',
            match (true) {
                $tipo === self::SEM_TIPO                       => self::SEM_TIPO,
                is_string($tipo) && ctype_digit($tipo) && $tipo !== '0' => (int) $tipo,
                default                                        => null,
            },
            is_string($loja) && ctype_digit($loja) && strlen($loja) <= 6 && (int) $loja > 0 ? (int) $loja : null,
        );
    }

    /**
     * O filtro por loja é do tipo do ERP: com outro tipo (ou nenhum), a loja
     * do endereço não vale.
     *
     * @param  list<int>  $setores  os setores da tela (vazio = qualquer setor)
     */
    public function lojaSoNoErp(array $setores = []): self
    {
        return $this->loja !== null && ! $this->tipoEscolhido($setores)?->temFormatoDoErp() ? $this->semLoja() : $this;
    }

    /** O mesmo filtro, de todas as lojas (para contar quantos pedidos cada loja tem). */
    public function semLoja(): self
    {
        return new self($this->aba, $this->busca, $this->tipo, null);
    }

    /**
     * Aplica a situação (com a ordem de cada uma), a busca e o tipo.
     *
     * Em aberto: primeiro o que ninguém pegou, depois o que está sendo feito;
     * em cada grupo, urgente primeiro e, na mesma prioridade, o mais antigo.
     */
    public function aplicar(Builder $consulta): Builder
    {
        match ($this->aba) {
            'abertas'    => $consulta->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Solicitacao::ABERTA])
                ->orderByRaw(Solicitacao::ordemDaPrioridade())->orderBy('id'),
            'resolvidas' => $consulta->where('status', Solicitacao::RESOLVIDA)->orderByDesc('concluida_em')->orderByDesc('id'),
            'recusadas'  => $consulta->where('status', Solicitacao::RECUSADA)->orderByDesc('concluida_em')->orderByDesc('id'),
            'todas'      => $consulta->orderByDesc('id'),
        };

        if ($this->busca !== '') {
            $busca = $this->busca;
            $consulta->where(function (Builder $w) use ($busca) {
                $like = '%' . $busca . '%';
                $w->where('solicitante_nome', 'like', $like)
                    ->orWhere('descricao', 'like', $like)
                    ->orWhere('tipo', 'like', $like)
                    ->orWhere('codigo', Solicitacao::normalizarCodigo($busca));
            });
        }

        return $this->soDaLoja($this->soDoTipo($consulta));
    }

    /**
     * Os pedidos da loja: os que têm a loja entre as escolhidas e os pedidos
     * para todas as lojas. Pedido sem loja (de antes da escolha de lojas) fica
     * de fora. O número da loja está em `codigo` (no pedido muito antigo, em
     * `id`: ver SolicitacaoLojas::numero).
     */
    public function soDaLoja(Builder $consulta): Builder
    {
        if ($this->loja === null) {
            return $consulta;
        }
        $n = (string) $this->loja;

        return $consulta->whereHas('lojas', fn (Builder $l) => $l->where(fn (Builder $w) => $w
            ->where('todas', true)
            ->orWhereRaw("JSON_CONTAINS(JSON_EXTRACT(escolhidas, '$[*].codigo'), CAST(? AS JSON))", [$n])
            ->orWhereRaw("JSON_CONTAINS(JSON_EXTRACT(escolhidas, '$[*].codigo'), JSON_QUOTE(?))", [$n])
            ->orWhereRaw("JSON_CONTAINS(escolhidas, JSON_OBJECT('id', CAST(? AS UNSIGNED), 'codigo', NULL))", [$n])));
    }

    /**
     * As lojas do filtro por loja: as do cadastro (ativas) e as que aparecem
     * nos pedidos da lista, cada uma com quantos pedidos da lista são dela (o
     * pedido para todas as lojas conta em cada uma). Vazio quando não há loja
     * nenhuma (sem lojas no cadastro, o .txt sai como antes, sem escolher loja).
     *
     * @param  Builder  $semLoja  a lista com todos os filtros menos a loja
     * @return list<array{numero: int, n: int}>
     */
    public static function lojasDoFiltro(Builder $semLoja): array
    {
        $ids = (clone $semLoja)->setEagerLoads([])->reorder()->limit(5000)->toBase()->pluck('solicitacoes.id');
        $conta = [];
        $todas = 0;
        foreach (SolicitacaoLojas::whereIn('solicitacao_id', $ids)->get(['todas', 'escolhidas']) as $linha) {
            if ($linha->todas) {
                $todas++;
                continue;
            }
            foreach (array_unique($linha->ids()) as $numero) {
                $conta[$numero] = ($conta[$numero] ?? 0) + 1;
            }
        }

        $numeros = collect(LojaDasSolicitacoes::where('ativa', true)->pluck('numero'))
            ->map(fn ($n) => (int) $n)->merge(array_keys($conta))->unique()->sort()->values();

        return $numeros->map(fn (int $n) => ['numero' => $n, 'n' => ($conta[$n] ?? 0) + $todas])->all();
    }

    public function soDoTipo(Builder $consulta): Builder
    {
        return match (true) {
            $this->tipo === self::SEM_TIPO => $consulta->whereNull('tipo_id'),
            is_int($this->tipo)            => $consulta->where('tipo_id', $this->tipo),
            default                        => $consulta,
        };
    }

    /** Para a tela: o que está escolhido. */
    public function paraTela(): array
    {
        return ['aba' => $this->aba, 'busca' => $this->busca, 'tipo' => $this->tipo, 'loja' => $this->loja];
    }

    /**
     * O tipo escolhido no filtro, quando é um tipo de verdade (e não "todos"
     * nem "outro") de um dos setores da tela (vazio = qualquer setor).
     *
     * @param  list<int>  $setores
     */
    public function tipoEscolhido(array $setores = []): ?SolicitacaoTipo
    {
        if (! is_int($this->tipo)) {
            return null;
        }

        return SolicitacaoTipo::with('formato')->when($setores !== [], fn (Builder $q) => $q->whereIn('setor_id', $setores))->find($this->tipo);
    }

    /**
     * Os tipos que aparecem no filtro, do mais pedido para o menos pedido, com
     * quantos pedidos cada um tem (de qualquer situação, sem a busca).
     * `$base` é a lista inteira da tela, antes de qualquer filtro.
     *
     * Entram os tipos que já têm pedido e os que estão no formulário agora
     * (com 0); "Outro assunto" só quando há pedido sem tipo.
     *
     * @param  list<int>  $setores  os setores da tela, para os tipos ainda sem pedido
     * @return list<array{id: int|string, nome: string, setor: ?string, n: int, erp: bool}>
     */
    public static function tiposFrequentes(Builder $base, array $setores): array
    {
        $contagem = (clone $base)->reorder()->toBase()
            ->selectRaw('tipo_id, count(*) as n')->groupBy('tipo_id')
            ->pluck('n', 'tipo_id');

        $ids = $contagem->keys()->filter(fn ($id) => $id !== '' && $id !== null)->map(fn ($id) => (int) $id)->all();
        $tipos = SolicitacaoTipo::with(['formato', 'setor:id,nome'])
            ->where(fn (Builder $q) => $q->whereIn('id', $ids)
                ->orWhere(fn (Builder $a) => $a->where('ativo', true)->whereIn('setor_id', $setores)))
            ->get();

        // Nome repetido em setores diferentes (só na tela de quem pede a vários setores): diz o setor.
        $repetidos = $tipos->countBy(fn (SolicitacaoTipo $t) => mb_strtolower($t->nome))->filter(fn ($n) => $n > 1);

        $lista = $tipos->map(fn (SolicitacaoTipo $t) => [
            'id'    => $t->id,
            'nome'  => $t->nome,
            'setor' => $repetidos->has(mb_strtolower($t->nome)) ? $t->setor?->nome : null,
            'n'     => (int) ($contagem[$t->id] ?? 0),
            'erp'   => $t->temFormatoDoErp(),
        ]);

        $semTipo = (int) ($contagem[''] ?? 0);
        if ($semTipo > 0) {
            $lista->push(['id' => self::SEM_TIPO, 'nome' => 'Outro assunto', 'setor' => null, 'n' => $semTipo, 'erp' => false]);
        }

        return $lista->sortBy([['n', 'desc'], ['nome', 'asc']])->values()->all();
    }

    /** Quantos pedidos há em cada situação (para os números das abas). */
    public static function contagens(Builder $base): array
    {
        $n = (clone $base)->reorder()->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect(Solicitacao::STATUS)->mapWithKeys(fn ($s) => [$s => (int) ($n[$s] ?? 0)])->all();
    }
}
