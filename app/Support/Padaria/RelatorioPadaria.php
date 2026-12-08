<?php

namespace App\Support\Padaria;

use App\Models\CompraPadaria;
use App\Models\Fornecedor;
use App\Support\SqlData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Os números da Padaria. Veio do Hiper Compras (purchaseController.js e
 * reportController.js), com uma diferença de propósito: lá as contas por
 * produto eram feitas lendo todas as notas na memória; aqui quem soma é o
 * MySQL (GROUP BY na chave do produto gravada em cada item). A VM de produção
 * tem 1 GB — trazer 50 mil itens para o PHP a cada tela não caberia.
 *
 * A regra de "mesmo produto" é a do Hiper Compras: a mesma descrição limpa é
 * o mesmo produto, a não ser que ela apareça com códigos de barras diferentes
 * no conjunto consultado — aí cada código é um produto (ver juntarProdutos).
 */
final class RelatorioPadaria
{
    use SqlData;

    // ─── Lista (histórico de compras) ────────────────────────────────────────

    public function lista(array $filtros, int $pagina, int $porPagina): array
    {
        $base = FiltroCompras::aplicar(CompraPadaria::query(), $filtros);

        $resumo = (clone $base)->toBase()
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(valor_total), 0) as valor')->first();

        $linhas = (clone $base)->with('loja:id,nome')->withCount('itens')
            ->orderByDesc('data_compra')->orderByDesc('id')
            ->forPage($pagina, $porPagina)->get()
            ->map(fn(CompraPadaria $c) => [
                'id'               => $c->id,
                'numeroNFe'        => $c->numero_nfe ?? '',
                'fornecedor'       => $c->fornecedor_nome,
                'dataCompra'       => $c->data_compra?->toDateString(),
                'tipoCompra'       => $c->tipo_compra,
                'lojaNome'         => $c->loja?->nome,
                'custoTotalCompra' => $c->valor_total,
                'quantidadeItens'  => $c->itens_count,
            ]);

        return ['rows' => $linhas, 'total' => (int) $resumo->total, 'amount' => (float) $resumo->valor, 'page' => $pagina, 'limit' => $porPagina];
    }

    // ─── Relatório (notas com itens, página a página) ────────────────────────

    public const PAGINA_RELATORIO = 1000;

    /**
     * Notas com os itens, em páginas de 1.000 (do mais recente ao mais
     * antigo). O navegador monta as cinco visões do relatório e os arquivos.
     * O cursor é a última nota da página anterior (data + id).
     */
    public function paginaRelatorio(array $filtros, ?string $depoisData, ?int $depoisId): array
    {
        $q = FiltroCompras::aplicar(CompraPadaria::query(), $filtros)->toBase()
            ->leftJoin('lojas', 'lojas.id', '=', 'padaria_compras.loja_id')
            ->select('padaria_compras.id', 'numero_nfe', 'fornecedor_nome', 'fornecedor_cnpj', 'data_compra',
                'tipo_compra', 'valor_total', 'lojas.nome as loja_nome');

        if ($depoisData !== null && $depoisId !== null) {
            $q->where(fn($w) => $w->where('data_compra', '<', $depoisData)
                ->orWhere(fn($e) => $e->where('data_compra', $depoisData)->where('padaria_compras.id', '<', $depoisId)));
        }

        $notas = $q->orderByDesc('data_compra')->orderByDesc('padaria_compras.id')->limit(self::PAGINA_RELATORIO + 1)->get();
        $temMais = $notas->count() > self::PAGINA_RELATORIO;
        $notas = $notas->take(self::PAGINA_RELATORIO);

        $ambiguas = $this->chavesAmbiguas();
        $itens = DB::table('padaria_compra_itens')
            ->whereIn('compra_id', $notas->pluck('id'))
            ->orderBy('ordem')->orderBy('id')
            ->get(['compra_id', 'descricao', 'quantidade', 'custo_unitario', 'gtin', 'referencia_fornecedor', 'produto_chave', 'produto_gtin'])
            ->groupBy('compra_id');

        $linhas = $notas->map(fn($n) => [
            'id'               => $n->id,
            'numeroNFe'        => $n->numero_nfe ?? '',
            'fornecedor'       => $n->fornecedor_nome,
            'cnpjFornecedor'   => $n->fornecedor_cnpj,
            'dataCompra'       => substr((string) $n->data_compra, 0, 10),
            'tipoCompra'       => $n->tipo_compra,
            'lojaDestino'      => ['nome' => $n->loja_nome],
            'custoTotalCompra' => (float) $n->valor_total,
            'itens'            => ($itens[$n->id] ?? collect())->map(fn($i) => [
                'descricao'            => $i->descricao,
                'quantidade'           => (float) $i->quantidade,
                'custoUnitario'        => (float) $i->custo_unitario,
                'gtin'                 => $i->gtin,
                'referenciaFornecedor' => $i->referencia_fornecedor,
                'chaveProduto'         => ProdutoPadaria::chaveCompleta($i->produto_chave, $i->produto_gtin, isset($ambiguas[$i->produto_chave])),
                'descricaoCatalogo'    => ProdutoPadaria::limparDescricao($i->descricao),
            ])->values(),
        ])->values();

        $ultima = $notas->last();

        return [
            'rows'       => $linhas,
            'nextCursor' => $temMais && $ultima ? ['data' => substr((string) $ultima->data_compra, 0, 10), 'id' => $ultima->id] : null,
        ];
    }

    // ─── Visão geral ─────────────────────────────────────────────────────────

    /**
     * Resumo da visão geral: total, notas, fornecedores, série por dia (ou por
     * mês), principais fornecedores, lojas e tipos. Em "mes", traz o total do
     * mês anterior para a comparação.
     */
    public function resumo(string $periodo, ?int $ano, ?int $mes, ?string $inicio, ?string $fim): array
    {
        $base = CompraPadaria::query()->toBase();
        $anterior = null;
        $porMes = $periodo === 'todos';

        if ($periodo === 'mes') {
            $comeco = CarbonImmutable::create($ano, $mes, 1);
            $base->whereBetween('data_compra', [$comeco->toDateString(), $comeco->endOfMonth()->toDateString()]);
            $anterior = (float) CompraPadaria::query()
                ->whereBetween('data_compra', [$comeco->subMonth()->toDateString(), $comeco->subMonth()->endOfMonth()->toDateString()])
                ->sum('valor_total');
        } elseif ($periodo === 'intervalo') {
            FiltroCompras::aplicar($q = CompraPadaria::query(), ['inicio' => $inicio, 'fim' => $fim]);
            $base = $q->toBase();
            $porMes = CarbonImmutable::parse($inicio)->diffInDays(CarbonImmutable::parse($fim)) > 92;
        }

        $geral = (clone $base)->selectRaw('COUNT(*) as n, COALESCE(SUM(valor_total), 0) as total, COUNT(DISTINCT fornecedor_nome) as fornecedores')->first();
        $serie = $porMes ? $this->anoMes('data_compra') : 'data_compra';

        return [
            'total'         => (float) $geral->total,
            'count'         => (int) $geral->n,
            'supplierCount' => (int) $geral->fornecedores,
            'previousTotal' => $anterior,
            'suppliers'     => (clone $base)->selectRaw('fornecedor_nome as _id, SUM(valor_total) as total, COUNT(*) as count')
                ->groupBy('fornecedor_nome')->orderByDesc('total')->limit(8)->get()->map(fn($r) => $this->numeros($r)),
            'days'          => (clone $base)->selectRaw("$serie as _id, SUM(valor_total) as total, COUNT(*) as count")
                ->groupByRaw($serie)->orderBy('_id')->get()->map(fn($r) => ['_id' => substr((string) $r->_id, 0, $porMes ? 7 : 10)] + $this->numeros($r)),
            'stores'        => (clone $base)->join('lojas', 'lojas.id', '=', 'padaria_compras.loja_id')
                ->selectRaw('lojas.id as _id, lojas.nome as nome, SUM(valor_total) as total, COUNT(*) as count')
                ->groupBy('lojas.id', 'lojas.nome')->orderByDesc('total')->get()->map(fn($r) => $this->numeros($r)),
            'types'         => (clone $base)->selectRaw('tipo_compra as _id, SUM(valor_total) as total, COUNT(*) as count')
                ->groupBy('tipo_compra')->orderByDesc('total')->get()->map(fn($r) => $this->numeros($r)),
            'seriesGranularity' => $porMes ? 'mes' : 'dia',
        ];
    }

    // ─── Produtos: curva ABC e uso e consumo ─────────────────────────────────

    /** Curva ABC: classe A até 80% do gasto acumulado, B até 95%, C o resto. */
    public function curvaAbc(string $periodo): array
    {
        $q = CompraPadaria::query();
        if (in_array((int) $periodo, [3, 6, 12], true)) {
            $q->where('data_compra', '>=', now()->subMonths((int) $periodo)->toDateString());
        }

        $produtos = $this->produtos($q, somenteComValor: true)->sortByDesc('totalGasto')->values();
        $total = $produtos->sum('totalGasto');
        $acumulado = 0.0;

        $curva = $produtos->map(function (array $p, int $i) use ($total, &$acumulado) {
            $antes = $total > 0 ? $acumulado / $total * 100 : 0;
            $acumulado += $p['totalGasto'];

            return $p + [
                'precoMedioPonderado'  => $p['quantidadeTotal'] > 0 ? $p['totalGasto'] / $p['quantidadeTotal'] : 0,
                'ranking'              => $i + 1,
                'classe'               => $antes < 80 ? 'A' : ($antes < 95 ? 'B' : 'C'),
                'percentualIndividual' => $total > 0 ? $p['totalGasto'] / $total * 100 : 0,
                'percentualAcumulado'  => $total > 0 ? $acumulado / $total * 100 : 0,
            ];
        });

        return ['totalGastoGeral' => $total, 'curvaABC' => $curva, 'periodo' => $periodo];
    }

    /** Uso e consumo: os produtos das notas desse tipo, pelo gasto acumulado. */
    public function usoEConsumo(): Collection
    {
        return $this->produtos(CompraPadaria::query()->where('tipo_compra', 'Uso e consumo'), somenteComValor: false)
            ->map(fn(array $p) => [
                'descricao'       => $p['descricao'],
                'gtin'            => $p['gtin'] !== '' ? $p['gtin'] : 'N/A',
                'quantidadeTotal' => $p['quantidadeTotal'],
                'gastoTotal'      => $p['totalGasto'],
                'vezesComprado'   => $p['numeroCompras'],
                'ultimaCompra'    => $p['ultimaCompra'],
                'fornecedores'    => $p['fornecedores'],
            ])
            ->sortByDesc('gastoTotal')->values();
    }

    /**
     * Soma por produto das notas que a consulta seleciona.
     *
     * @return Collection<int, array{chaveProduto:string, descricao:string, gtin:string, quantidadeTotal:float, totalGasto:float, numeroCompras:int, ultimaCompra:?string, fornecedores:array}>
     */
    public function produtos(Builder $compras, bool $somenteComValor): Collection
    {
        $base = (clone $compras)->toBase()
            ->join('padaria_compra_itens', 'padaria_compra_itens.compra_id', '=', 'padaria_compras.id')
            ->when($somenteComValor, fn($q) => $q->where('padaria_compra_itens.quantidade', '>', 0)->where('padaria_compra_itens.custo_unitario', '>', 0));

        $linhas = (clone $base)
            ->selectRaw('padaria_compra_itens.produto_chave as chave, padaria_compra_itens.produto_gtin as gtin,
                SUM(padaria_compra_itens.quantidade) as quantidade,
                SUM(padaria_compra_itens.quantidade * padaria_compra_itens.custo_unitario) as gasto,
                COUNT(*) as compras, MAX(padaria_compras.data_compra) as ultima, MAX(padaria_compra_itens.descricao) as descricao')
            ->groupBy('padaria_compra_itens.produto_chave', 'padaria_compra_itens.produto_gtin')
            ->get();

        $fornecedores = (clone $base)
            ->select('padaria_compra_itens.produto_chave as chave', 'padaria_compra_itens.produto_gtin as gtin', 'padaria_compras.fornecedor_nome as nome')
            ->distinct()->get();

        return $this->juntarProdutos($linhas, $fornecedores);
    }

    /** Junta as linhas (chave, gtin) pela regra do Hiper Compras. */
    private function juntarProdutos(Collection $linhas, Collection $fornecedores): Collection
    {
        $ambiguas = $linhas->groupBy('chave')
            ->filter(fn($g) => $g->pluck('gtin')->filter()->unique()->count() > 1)
            ->keys()->flip();

        $chaveDe = fn($chave, $gtin) => ProdutoPadaria::chaveCompleta((string) $chave, (string) $gtin, isset($ambiguas[$chave]));

        $fornPorChave = [];
        foreach ($fornecedores as $f) {
            $fornPorChave[$chaveDe($f->chave, $f->gtin)][$f->nome] = true;
        }

        $produtos = [];
        foreach ($linhas as $l) {
            $k = $chaveDe($l->chave, $l->gtin);
            $p = $produtos[$k] ?? [
                'chaveProduto' => $k, 'descricao' => ProdutoPadaria::limparDescricao($l->descricao), 'gtin' => '',
                'quantidadeTotal' => 0.0, 'totalGasto' => 0.0, 'numeroCompras' => 0, 'ultimaCompra' => null,
            ];
            $p['quantidadeTotal'] += (float) $l->quantidade;
            $p['totalGasto'] += (float) $l->gasto;
            $p['numeroCompras'] += (int) $l->compras;
            if ($l->gtin !== '') {
                $p['gtin'] = $l->gtin;
            }
            $ultima = substr((string) $l->ultima, 0, 10);
            if (! $p['ultimaCompra'] || $ultima > $p['ultimaCompra']) {
                $p['ultimaCompra'] = $ultima;
                $p['descricao'] = ProdutoPadaria::limparDescricao($l->descricao);
            }
            $produtos[$k] = $p;
        }

        return collect($produtos)->map(fn(array $p) => $p + ['fornecedores' => array_keys($fornPorChave[$p['chaveProduto']] ?? [])])->values();
    }

    // ─── Comparador e sugestões ──────────────────────────────────────────────

    public const LIMITE_HISTORICO = 3000;

    /**
     * Histórico de compras de um produto (comparador de preços). Com a chave
     * escolhida nas sugestões, só aquele produto; só com o texto, tudo o que
     * bate — a tela avisa quando são produtos diferentes.
     */
    public function historico(string $busca, string $chave): Collection
    {
        $q = DB::table('padaria_compra_itens')
            ->join('padaria_compras', 'padaria_compras.id', '=', 'padaria_compra_itens.compra_id')
            ->select('padaria_compras.data_compra', 'padaria_compras.fornecedor_nome', 'padaria_compra_itens.descricao',
                'padaria_compra_itens.gtin', 'padaria_compra_itens.referencia_fornecedor', 'padaria_compra_itens.quantidade',
                'padaria_compra_itens.custo_unitario', 'padaria_compra_itens.produto_chave', 'padaria_compra_itens.produto_gtin');

        if (str_starts_with($chave, 'DESC:')) {
            [$desc, $gtin] = array_pad(explode('|GTIN:', substr($chave, 5), 2), 2, null);
            $q->where('padaria_compra_itens.produto_chave', $desc);
            if ($gtin !== null) {
                $q->where('padaria_compra_itens.produto_gtin', $gtin === 'UNKNOWN' ? '' : $gtin);
            }
        } elseif (mb_strlen($busca) >= 2) {
            FiltroCompras::itensQueBatem($q, $busca);
        } else {
            return collect();
        }

        $linhas = $q->orderByDesc('padaria_compras.data_compra')->limit(self::LIMITE_HISTORICO)->get();
        $ambiguas = $this->chavesAmbiguas($linhas->pluck('produto_chave')->unique()->all());

        return $linhas->map(fn($l) => [
            'dataCompra'           => substr((string) $l->data_compra, 0, 10),
            'fornecedor'           => $l->fornecedor_nome ?: 'Fornecedor não informado',
            'descricao'            => ProdutoPadaria::limparDescricao($l->descricao),
            'descricaoOriginal'    => $l->descricao,
            'gtin'                 => $l->produto_gtin,
            'referenciaFornecedor' => $l->referencia_fornecedor,
            'quantidade'           => (float) $l->quantidade,
            'custoUnitario'        => (float) $l->custo_unitario,
            'chaveProduto'         => ProdutoPadaria::chaveCompleta($l->produto_chave, $l->produto_gtin, isset($ambiguas[$l->produto_chave])),
        ]);
    }

    /** Sugestões de produto (formulário de compra e comparador): até 15. */
    public function sugestoesProduto(string $busca): Collection
    {
        if (mb_strlen(trim($busca)) < 2) {
            return collect();
        }

        $linhas = FiltroCompras::itensQueBatem(DB::table('padaria_compra_itens'), $busca)
            ->join('padaria_compras', 'padaria_compras.id', '=', 'padaria_compra_itens.compra_id')
            ->where('padaria_compra_itens.produto_chave', '<>', '')
            ->orderByDesc('padaria_compras.data_compra')->orderByDesc('padaria_compras.id')
            ->limit(2000)
            ->get(['padaria_compra_itens.descricao', 'padaria_compra_itens.custo_unitario', 'padaria_compra_itens.referencia_fornecedor',
                'padaria_compra_itens.produto_chave', 'padaria_compra_itens.produto_gtin',
                'padaria_compras.fornecedor_nome', 'padaria_compras.fornecedor_cnpj', 'padaria_compras.data_compra']);

        $ambiguas = $this->chavesAmbiguas($linhas->pluck('produto_chave')->unique()->all());
        $buscaTexto = ProdutoPadaria::texto($busca);
        $buscaGtin = ProdutoPadaria::gtin($busca);
        $achados = [];

        foreach ($linhas as $l) {
            $k = ProdutoPadaria::chaveCompleta($l->produto_chave, $l->produto_gtin, isset($ambiguas[$l->produto_chave]));
            if (isset($achados[$k])) {
                $achados[$k]['ocorrencias']++;
                if ($l->fornecedor_nome && ! in_array($l->fornecedor_nome, $achados[$k]['fornecedores'], true)) {
                    $achados[$k]['fornecedores'][] = $l->fornecedor_nome;
                }
                continue;
            }
            $desc = ProdutoPadaria::texto($l->descricao);
            $score = $buscaGtin !== '' && $l->produto_gtin === $buscaGtin ? 100
                : ($desc === $buscaTexto ? 90 : (str_starts_with($desc, $buscaTexto) ? 80 : 60));
            $achados[$k] = [
                'chaveProduto' => $k, 'descricao' => ProdutoPadaria::limparDescricao($l->descricao), 'gtin' => $l->produto_gtin,
                'custoUnitario' => (float) $l->custo_unitario, 'referenciaFornecedor' => (string) $l->referencia_fornecedor,
                'fornecedor' => $l->fornecedor_nome ?: 'Fornecedor não informado', 'fornecedores' => $l->fornecedor_nome ? [$l->fornecedor_nome] : [],
                'cnpjFornecedor' => (string) $l->fornecedor_cnpj, 'ultimaCompra' => substr((string) $l->data_compra, 0, 10),
                'ocorrencias' => 1, 'score' => $score,
            ];
        }

        return collect($achados)
            ->sort(fn($a, $b) => $b['score'] <=> $a['score'] ?: $b['ocorrencias'] <=> $a['ocorrencias'] ?: strcmp($a['descricao'], $b['descricao']))
            ->take(15)
            ->map(function (array $a) {
                unset($a['score']);

                return $a;
            })
            ->values();
    }

    /**
     * Sugestões de fornecedor: o cadastro de fornecedores do sistema (o mesmo
     * da fila de notas) e os nomes que já apareceram em notas da Padaria.
     */
    public function sugestoesFornecedor(string $busca): Collection
    {
        $busca = trim($busca);
        if (mb_strlen($busca) < 2) {
            return collect();
        }
        $termo = FiltroCompras::contem($busca);
        $digitos = preg_replace('/\D/', '', $busca);

        // Como nas listas de escolha do sistema: só matrizes, mas o nome de uma
        // filial também acha a matriz dela (Fornecedor::scopeComNome).
        $cadastro = Fornecedor::matrizes()
            ->where(fn($w) => $w->where('nome', 'like', $termo)
                ->orWhereHas('filiais', fn($f) => $f->where('nome', 'like', $termo))
                ->when(strlen($digitos) >= 3, fn($q) => $q->orWhere(fn($c) => FornecedorDaPadaria::comCnpj($c, $digitos, parcial: true))))
            ->orderBy('nome')->limit(8)->get(['id', 'nome', 'cnpj'])
            ->map(fn(Fornecedor $f) => ['fornecedor' => $f->nome, 'cnpj' => (string) $f->cnpj, 'fornecedorId' => $f->id]);

        $notas = CompraPadaria::query()->toBase()
            ->where(fn($w) => $w->where('fornecedor_nome', 'like', $termo)->when(strlen($digitos) >= 3, fn($q) => $q->orWhere('fornecedor_cnpj', 'like', '%' . $digitos . '%')))
            ->select('fornecedor_nome', 'fornecedor_cnpj', 'fornecedor_id')->distinct()->limit(10)->get()
            ->map(fn($r) => ['fornecedor' => $r->fornecedor_nome, 'cnpj' => (string) $r->fornecedor_cnpj, 'fornecedorId' => $r->fornecedor_id]);

        return $cadastro->concat($notas)
            ->unique(fn($s) => $s['cnpj'] !== '' ? 'CNPJ:' . preg_replace('/\D/', '', $s['cnpj']) : 'NOME:' . ProdutoPadaria::texto($s['fornecedor']))
            ->take(10)->values();
    }

    /** O código de barras da última compra de um produto com essa descrição. */
    public function gtinPorDescricao(string $descricao): ?array
    {
        if (mb_strlen($descricao) < 2) {
            return null;
        }

        $linha = DB::table('padaria_compra_itens')
            ->join('padaria_compras', 'padaria_compras.id', '=', 'padaria_compra_itens.compra_id')
            ->where('padaria_compra_itens.descricao', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($descricao, 0, 100)) . '%')
            ->where('padaria_compra_itens.gtin', '<>', '')
            ->orderByDesc('padaria_compras.data_compra')
            ->first(['padaria_compra_itens.descricao', 'padaria_compra_itens.gtin', 'padaria_compra_itens.custo_unitario',
                'padaria_compra_itens.referencia_fornecedor', 'padaria_compras.fornecedor_nome']);

        return $linha ? [
            'descricao' => $linha->descricao, 'gtin' => $linha->gtin, 'custoUnitario' => (float) $linha->custo_unitario,
            'referenciaFornecedor' => $linha->referencia_fornecedor, 'fornecedor' => $linha->fornecedor_nome,
        ] : null;
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    /**
     * Descrições que aparecem com mais de um código de barras (cada código é
     * um produto). Sem lista, olha todos os itens.
     *
     * @return array<string, true>
     */
    private function chavesAmbiguas(?array $chaves = null): array
    {
        if ($chaves === []) {
            return [];
        }

        return DB::table('padaria_compra_itens')
            ->where('produto_gtin', '<>', '')
            ->when($chaves !== null, fn($q) => $q->whereIn('produto_chave', $chaves))
            ->groupBy('produto_chave')
            ->havingRaw('COUNT(DISTINCT produto_gtin) > 1')
            ->pluck('produto_chave')
            ->flip()->map(fn() => true)->all();
    }

    private function numeros(object $r): array
    {
        $saida = (array) $r;
        $saida['total'] = (float) $r->total;
        $saida['count'] = (int) $r->count;

        return $saida;
    }
}
