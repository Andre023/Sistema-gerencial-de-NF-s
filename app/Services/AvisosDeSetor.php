<?php

namespace App\Services;

use App\Models\Cotacao;
use App\Models\CotacaoDestino;
use App\Models\Fornecedor;
use App\Models\FornecedorApelido;
use App\Models\Nota;
use App\Support\PlanilhaDaCotacao as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O aviso de setor: o item da cotação que é da Padaria, do Sushi ou do
 * Restaurante, e a nota que vai trazê-lo.
 *
 * ── Quando o aviso some ───────────────────────────────────────────────────────
 * Cada fornecedor de cada loja tem o seu aviso, e a nota dele o baixa quando a
 * MERCADORIA chega:
 *
 *   • a nota já liberada no pré-lote que o caminhão trouxe (recebida_em); ou
 *   • a nota lançada direto no recebimento e liberada lá.
 *
 * A nota liberada só no pré-lote, com a mercadoria ainda na estrada, não baixa.
 * Recebido, o aviso fica até as 23:59 daquele dia — o pessoal ainda está
 * separando as notas. A nota que não chega fica como atrasada por uma semana
 * depois da chegada prevista, e então some.
 *
 * Só contam as notas lançadas a partir do dia da compra (a véspera da chegada
 * prevista): a nota da Oesa da semana passada não baixa o aviso desta.
 */
final class AvisosDeSetor
{
    /** Quantos dias depois da chegada prevista o aviso atrasado ainda aparece. */
    public const DIAS_DE_ATRASO = 7;

    // ─── A planilha de compra ──────────────────────────────────────────────────

    /**
     * As linhas da planilha de compra, por loja e chave do produto.
     *
     * @return array<string, array<string, array{v: array, setor: string}>>
     */
    public static function linhasDaCompra(Cotacao $cotacao): array
    {
        $indice = [];

        foreach ($cotacao->folhas()->where('tipo', 'compra')->get() as $folha) {
            $loja = $folha->meta['loja'] ?? '';

            foreach ($folha->linhas ?? [] as $linha) {
                if (isset($linha['k']) && ! isset($indice[$loja][$linha['k']])) {
                    $indice[$loja][$linha['k']] = ['v' => $linha['v'] ?? [], 'setor' => $folha->meta['setor'] ?? ''];
                }
            }
        }

        return $indice;
    }

    /**
     * Os produtos que batem com o que o comprador colou: o GTIN ou o código
     * interno (só dígitos) ou a descrição. A descrição vale igual; se nenhuma
     * for igual, a que contém o texto.
     *
     * @return array<string, array{k: string, desc: string, gtin: string, produto: string, lojas: list<string>}> por chave
     */
    public static function procurar(array $linhas, string $texto): array
    {
        $termo = P::norm($texto);
        if ($termo === '') {
            return [];
        }

        $digitos = preg_match('/^\d+$/', $termo) ? ltrim($termo, '0') : null;

        $achar = function (callable $bate) use ($linhas): array {
            $achados = [];
            foreach ($linhas as $loja => $daLoja) {
                foreach ($daLoja as $k => $item) {
                    if ($bate($k, $item['v'])) {
                        $achados[$k] ??= [
                            'k'       => $k,
                            'desc'    => (string) ($item['v']['desc'] ?? ''),
                            'gtin'    => (string) ($item['v']['gtin'] ?? ''),
                            'produto' => (string) ($item['v']['produto'] ?? ''),
                            'lojas'   => [],
                        ];
                        $achados[$k]['lojas'][] = $loja;
                    }
                }
            }

            return $achados;
        };

        if ($digitos !== null && $digitos !== '') {
            return $achar(fn($k, $v) => $k === 'g' . $digitos
                || ltrim(P::gtin((string) ($v['gtin'] ?? '')), '0') === $digitos
                || ltrim(trim((string) ($v['produto'] ?? '')), '0') === $digitos);
        }

        return $achar(fn($k, $v) => P::norm($v['desc'] ?? '') === $termo)
            ?: $achar(fn($k, $v) => str_contains(P::norm($v['desc'] ?? ''), $termo));
    }

    // ─── Fornecedores ──────────────────────────────────────────────────────────

    /**
     * O cadastro de cada nome da planilha: o vinculado (apelido gravado ou nome
     * igual ao do cadastro) ou, sem ele, a sugestão do nome mais parecido.
     *
     * @param  list<string>  $nomes
     * @return array<string, array{fornecedor: ?array{id: int, nome: string}, sugestao: ?array{id: int, nome: string}}> pelo nome normalizado
     */
    public static function resolver(array $nomes): array
    {
        $normais = array_values(array_unique(array_filter(array_map(fn($n) => FornecedorApelido::normalizar((string) $n), $nomes))));
        if ($normais === []) {
            return [];
        }

        $apelidos = FornecedorApelido::with('fornecedor:id,nome')->whereIn('apelido', $normais)->get()->keyBy('apelido');
        $cadastro = null;
        $resultado = [];

        foreach ($normais as $nome) {
            $vinculado = $apelidos[$nome]->fornecedor ?? null;

            if ($vinculado === null) {
                $cadastro ??= self::cadastro();
                $igual = $cadastro->first(fn($f) => $f['norm'] === $nome);
                $vinculado = $igual ? (object) ['id' => $igual['id'], 'nome' => $igual['nome']] : null;
            }

            $resultado[$nome] = [
                'fornecedor' => $vinculado ? ['id' => $vinculado->id, 'nome' => $vinculado->nome] : null,
                'sugestao'   => $vinculado ? null : self::sugestao($nome, $cadastro ??= self::cadastro()),
            ];
        }

        return $resultado;
    }

    /** "Oesa" → o fornecedor 123. A filial vira a matriz, que é para onde vão as notas. */
    public static function vincular(string $nome, int $fornecedorId): FornecedorApelido
    {
        $fornecedor = Fornecedor::findOrFail($fornecedorId)->efetivo();

        return FornecedorApelido::updateOrCreate(
            ['apelido' => FornecedorApelido::normalizar($nome)],
            ['fornecedor_id' => $fornecedor->id],
        );
    }

    /** Matrizes e filiais, com o nome normalizado. A filial aponta para a matriz. */
    private static function cadastro(): Collection
    {
        return Fornecedor::query()->with('matriz:id,nome')->get(['id', 'nome', 'matriz_id'])
            ->map(fn(Fornecedor $f) => [
                'id'   => $f->matriz?->id ?? $f->id,
                'nome' => $f->matriz?->nome ?? $f->nome,
                'norm' => P::norm($f->nome),
            ]);
    }

    /**
     * O cadastro mais parecido com o nome da planilha. "Oesa" acha "OESA
     * COMERCIO E VAREJO" porque o nome começa com ele; "Oeza" ainda acha pela
     * semelhança do começo do nome.
     */
    private static function sugestao(string $nome, Collection $cadastro): ?array
    {
        $palavras = explode(' ', $nome);
        $melhor = null;
        $nota = 0.0;

        foreach ($cadastro as $f) {
            $n = $f['norm'];

            if (str_starts_with($n . ' ', $nome . ' ')) {
                $pontos = 100 - min(20, (mb_strlen($n) - mb_strlen($nome)) / 5);
            } elseif (array_diff($palavras, explode(' ', $n)) === []) {
                $pontos = 80;
            } else {
                similar_text($nome, mb_substr($n, 0, max(mb_strlen($nome), mb_strlen(explode(' ', $n)[0]))), $pct);
                $pontos = $pct * 0.75;
            }

            if ($pontos > $nota) {
                [$melhor, $nota] = [$f, $pontos];
            }
        }

        return $melhor && $nota >= 55 ? ['id' => $melhor['id'], 'nome' => $melhor['nome']] : null;
    }

    // ─── Situação de cada fornecedor ───────────────────────────────────────────

    /**
     * A situação da entrega de cada fornecedor comprado nesta cotação, por loja.
     *
     * @return list<array{loja: string, fornecedor: string, cadastro: ?array, estado: string, recebido_em: ?string, notas: list<string>}>
     */
    public static function situacoes(Cotacao $cotacao, ?CarbonImmutable $hoje = null, ?array $linhas = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $linhas ??= self::linhasDaCompra($cotacao);

        $pares = [];
        foreach ($linhas as $loja => $daLoja) {
            foreach ($daLoja as $item) {
                $nome = trim((string) ($item['v']['fornecedor'] ?? ''));
                if ($nome !== '') {
                    $pares[$loja . '|' . FornecedorApelido::normalizar($nome)] ??= ['loja' => $loja, 'nome' => $nome];
                }
            }
        }

        $cadastros = self::resolver(array_column($pares, 'nome'));
        $chegada = $cotacao->chegadaPrevista();

        return array_values(array_map(function ($par) use ($cadastros, $cotacao, $chegada, $hoje) {
            $cadastro = $cadastros[FornecedorApelido::normalizar($par['nome'])]['fornecedor'] ?? null;

            return ['loja' => $par['loja'], 'fornecedor' => $par['nome'], 'cadastro' => $cadastro]
                + self::entrega($cotacao, $par['loja'], $cadastro['id'] ?? null, $chegada, $hoje);
        }, $pares));
    }

    /**
     * @return array{estado: string, recebido_em: ?string, notas: list<string>}
     *   estado: recebido | nota_chegou | aguardando | atrasado
     */
    private static function entrega(Cotacao $cotacao, string $loja, ?int $fornecedorId, CarbonImmutable $chegada, CarbonImmutable $hoje): array
    {
        $notas = collect();

        if ($fornecedorId !== null) {
            $ids = Fornecedor::where('matriz_id', $fornecedorId)->pluck('id')->push($fornecedorId);

            $notas = Nota::query()
                ->whereIn('fornecedor_id', $ids)
                ->whereIn('loja', Cotacao::LOJAS_DAS_NOTAS[$loja] ?? [])
                ->whereNull('cancelada_em')
                ->where('created_at', '>=', $chegada->subDay()->startOfDay())
                ->get(['id', 'numero_nota', 'origem', 'liberada_em', 'recebida_em', 'created_at']);
        }

        $recebido = $notas
            ->map(fn(Nota $n) => $n->recebida_em ?? ($n->origem === 'recebimento' ? $n->liberada_em : null))
            ->filter()
            ->min();

        $estado = match (true) {
            $recebido !== null    => 'recebido',
            $notas->isNotEmpty()  => 'nota_chegou',
            $hoje->gt($chegada)   => 'atrasado',
            default               => 'aguardando',
        };

        return [
            'estado'      => $estado,
            'recebido_em' => $recebido?->toIso8601String(),
            'notas'       => $notas->pluck('numero_nota')->map(fn($n) => (string) $n)->values()->all(),
        ];
    }

    // ─── O aviso na tela de Notas ──────────────────────────────────────────────

    /**
     * Os cards Padaria / Sushi / Restaurante: só os fornecedores que ainda
     * valem hoje, separados por loja.
     *
     * @return list<array{destino: string, nome: string, lojas: list<array>}>
     */
    public static function paraNotas(?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();

        $cotacoes = Cotacao::query()
            ->whereHas('destinos')
            ->where('created_at', '>=', $hoje->subDays(30))
            ->with('destinos')
            ->get()
            ->filter(fn(Cotacao $c) => $c->chegadaPrevista()->addDays(self::DIAS_DE_ATRASO)->gte($hoje));

        $grupos = [];

        foreach ($cotacoes as $cotacao) {
            $linhas = self::linhasDaCompra($cotacao);
            $situacoes = collect(self::situacoes($cotacao, $hoje, $linhas))
                ->keyBy(fn($s) => $s['loja'] . '|' . FornecedorApelido::normalizar($s['fornecedor']));
            $chegada = $cotacao->chegadaPrevista();

            foreach ($cotacao->destinos as $destino) {
                $item = $linhas[$destino->loja][$destino->chave] ?? null;
                $fornecedor = trim((string) ($item['v']['fornecedor'] ?? ''));

                // Sem fornecedor ainda não foi comprado — não há nota a esperar.
                if ($item === null || $fornecedor === '') {
                    continue;
                }

                $situacao = $situacoes[$destino->loja . '|' . FornecedorApelido::normalizar($fornecedor)] ?? null;
                if ($situacao === null || ! self::aindaVale($situacao, $chegada, $hoje)) {
                    continue;
                }

                $chave = $destino->destino . '|' . $destino->loja . '|' . $cotacao->id . '|' . FornecedorApelido::normalizar($fornecedor);
                $grupos[$chave] ??= [
                    'destino' => $destino->destino,
                    'loja'    => $destino->loja,
                    'grupo'   => [
                        'fornecedor'  => $fornecedor,
                        'cadastro'    => $situacao['cadastro']['nome'] ?? null,
                        'estado'      => $situacao['estado'],
                        'recebido_em' => $situacao['recebido_em'],
                        'notas'       => $situacao['notas'],
                        'chegada'     => $chegada->toDateString(),
                        'cotacao'     => $cotacao->titulo,
                        'itens'       => [],
                    ],
                ];

                $grupos[$chave]['grupo']['itens'][] = [
                    'desc'       => (string) ($item['v']['desc'] ?? ''),
                    'gtin'       => (string) ($item['v']['gtin'] ?? ''),
                    'quantidade' => $item['v']['quantidade'] ?? null,
                ];
            }
        }

        $cards = [];
        foreach (CotacaoDestino::DESTINOS as $destino => $nome) {
            $lojas = [];
            foreach (Cotacao::LOJAS as $loja => $dadosDaLoja) {
                $fornecedores = array_values(array_map(fn($g) => $g['grupo'], array_filter($grupos,
                    fn($g) => $g['destino'] === $destino && $g['loja'] === $loja)));

                usort($fornecedores, fn($a, $b) => strcasecmp($a['fornecedor'], $b['fornecedor']));

                if ($fornecedores !== []) {
                    $lojas[] = ['loja' => $loja, 'nome' => $dadosDaLoja['nome'], 'fornecedores' => $fornecedores];
                }
            }

            if ($lojas !== []) {
                $cards[] = ['destino' => $destino, 'nome' => $nome, 'lojas' => $lojas];
            }
        }

        return $cards;
    }

    /** Recebido: até as 23:59 do dia. Sem nota: até uma semana depois da chegada prevista. */
    private static function aindaVale(array $situacao, CarbonImmutable $chegada, CarbonImmutable $hoje): bool
    {
        if ($situacao['estado'] === 'recebido') {
            return CarbonImmutable::parse($situacao['recebido_em'])->isSameDay($hoje);
        }

        return $hoje->lte($chegada->addDays(self::DIAS_DE_ATRASO));
    }
}
