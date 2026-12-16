<?php

namespace App\Services;

use App\Events\AvisosDeSetorAlterados;
use App\Models\Configuracao;
use App\Models\Cotacao;
use App\Models\CotacaoDestinoOpcao;
use App\Models\Fornecedor;
use App\Models\FornecedorApelido;
use App\Models\Nota;
use App\Support\PlanilhaDaCotacao as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * O aviso de setor: o item da cotação que é da Padaria, do Sushi, do
 * Restaurante, do Açougue… (Configurações › Destinos da cotação), e a nota que
 * vai trazê-lo.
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

    /**
     * Os nomes da coluna Fornecedor que não são fornecedor — ".", "Chega hoje":
     * anotação do comprador. Saem da lista de fornecedores e não viram aviso.
     * Valem para todas as cotações, como o vínculo.
     */
    private const CHAVE_IGNORADOS = 'cotacao_fornecedores_ignorados';

    /**
     * ── Desempenho ────────────────────────────────────────────────────────────
     * Os cards ficam em cache: a tela de Notas fica aberta em muitos PCs ao
     * mesmo tempo, e montar os cards lê as planilhas de compra inteiras. Quem
     * muda alguma coisa que aparece neles chama avisar(), que limpa o cache e
     * avisa as telas — e só então elas buscam de novo, pelo endereço leve
     * notas.avisos-setor (nunca recarregando a tela de Notas inteira).
     */
    private const CACHE_CARDS = 'avisos_setor_cards';
    private const CACHE_CADASTRO = 'avisos_setor_cadastro';

    /** Alguma coisa dos cards mudou: limpa o cache e avisa as telas abertas. */
    public static function avisar(?int $cotacaoId = null): void
    {
        Cache::forget(self::CACHE_CARDS);

        try {
            broadcast(new AvisosDeSetorAlterados($cotacaoId));
        } catch (Throwable $e) {
            // Sem o Reverb as telas só não atualizam sozinhas; quem chamou
            // (lançar nota, liberar) não pode falhar por isso.
            report($e);
        }
    }

    /**
     * Uma nota mudou. Só interessa aos cards se ela é de um fornecedor com
     * aviso e de uma loja da cotação, e se mudou o que diz se a mercadoria
     * chegou. O 🙋 de quem está olhando a nota, por exemplo, não interessa.
     */
    public static function notaMudou(Nota $nota, bool $criadaOuApagada = false): void
    {
        $lojas = array_merge(...array_values(Cotacao::LOJAS_DAS_NOTAS));
        if (! in_array((int) $nota->loja, $lojas, true) && ! in_array((int) $nota->getOriginal('loja'), $lojas, true)) {
            return;
        }

        // Não usar wasRecentlyCreated: ele continua verdadeiro nas edições
        // seguintes da mesma nota no mesmo pedido.
        $relevante = $criadaOuApagada
            || $nota->wasChanged(['recebida_em', 'liberada_em', 'cancelada_em', 'origem', 'loja', 'fornecedor_id', 'deleted_at']);
        if (! $relevante) {
            return;
        }

        $comAviso = self::montarCards()['fornecedores'];
        if (in_array((int) $nota->fornecedor_id, $comAviso, true) || in_array((int) $nota->getOriginal('fornecedor_id'), $comAviso, true)) {
            self::avisar();
        }
    }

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
                $k = self::chaveDaLinha($linha);
                if ($k !== null && ! isset($indice[$loja][$k])) {
                    $indice[$loja][$k] = ['v' => $linha['v'] ?? [], 'setor' => $folha->meta['setor'] ?? ''];
                }
            }
        }

        return $indice;
    }

    /**
     * A identidade da linha na planilha de compra. A gerada tem a chave do
     * produto (`k`); a digitada à mão pelo comprador — o item que não veio da
     * lista do ERP, como o "ACUCAR UNIAO DOCUCAR 1KG (PADARIA)" — não tem, e
     * vale o id da linha, que não muda quando a planilha é gerada de novo.
     * Linha em branco não conta. Espelho de chaveDaLinha() na tela.
     */
    public static function chaveDaLinha(array $linha): ?string
    {
        if (isset($linha['k']) && $linha['k'] !== '') {
            return $linha['k'];
        }

        $v = $linha['v'] ?? [];
        if (trim((string) ($v['desc'] ?? '')) === '' && trim((string) ($v['gtin'] ?? '')) === '') {
            return null;
        }

        return isset($linha['id']) ? 'l:' . $linha['id'] : null;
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
        // Copiado do Excel ou do WhatsApp, o texto às vezes traz espaço que não
        // é espaço (o "não separável", U+00A0) ou caractere invisível de largura
        // zero grudado no número. trim() não tira nenhum dos dois, e o GTIN
        // deixava de ser reconhecido como número.
        $texto = preg_replace('/[\p{Cf}]+/u', '', $texto) ?? $texto;
        $texto = preg_replace('/\p{Z}+/u', ' ', $texto) ?? $texto;

        $termo = P::norm($texto);
        if ($termo === '') {
            return [];
        }

        // Número com espaço, ponto ou traço no meio ("7891000 100103") também é código.
        $soNumero = preg_replace('/[\s.\-]+/', '', $termo) ?? $termo;
        $digitos = preg_match('/^\d+$/', $soNumero) ? ltrim($soNumero, '0') : null;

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
     * @return array<string, array{fornecedor: ?array{id: int, nome: string}, sugestao: ?array{id: int, nome: string}, ignorado: bool}> pelo nome normalizado
     */
    public static function resolver(array $nomes, bool $comSugestao = true): array
    {
        $normais = array_values(array_unique(array_filter(array_map(fn($n) => FornecedorApelido::normalizar((string) $n), $nomes))));
        if ($normais === []) {
            return [];
        }

        $apelidos = FornecedorApelido::with('fornecedor:id,nome')->whereIn('apelido', $normais)->get()->keyBy('apelido');
        $ignorados = array_flip(self::ignorados());
        $cadastro = null;
        $resultado = [];

        foreach ($normais as $nome) {
            if (isset($ignorados[$nome])) {
                $resultado[$nome] = ['fornecedor' => null, 'sugestao' => null, 'ignorado' => true];
                continue;
            }

            $vinculado = $apelidos[$nome]->fornecedor ?? null;

            if ($vinculado === null) {
                $cadastro ??= self::cadastro();
                $igual = $cadastro['porNome'][$nome] ?? null;
                $vinculado = $igual ? (object) ['id' => $igual['id'], 'nome' => $igual['nome']] : null;
            }

            $resultado[$nome] = [
                'fornecedor' => $vinculado ? ['id' => $vinculado->id, 'nome' => $vinculado->nome] : null,
                // A sugestão compara o nome com o cadastro inteiro (~2.800):
                // só para a tela da cotação, que pergunta "é este?".
                'sugestao'   => $vinculado || ! $comSugestao ? null : self::sugestao($nome, ($cadastro ??= self::cadastro())['lista']),
                'ignorado'   => false,
            ];
        }

        return $resultado;
    }

    /** @return list<string> os nomes normalizados */
    public static function ignorados(): array
    {
        $lista = json_decode((string) Configuracao::obter(self::CHAVE_IGNORADOS), true);

        return is_array($lista) ? array_values(array_filter($lista, 'is_string')) : [];
    }

    /** Marca (ou desmarca) um nome da coluna Fornecedor como "não é fornecedor". */
    public static function ignorar(string $nome, bool $ignorar = true): void
    {
        $nome = FornecedorApelido::normalizar($nome);
        $lista = array_values(array_diff(self::ignorados(), [$nome]));

        if ($ignorar && $nome !== '') {
            $lista[] = $nome;
        }

        Configuracao::definir(self::CHAVE_IGNORADOS, json_encode($lista, JSON_UNESCAPED_UNICODE));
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

    /**
     * Matrizes e filiais, com o nome normalizado. A filial aponta para a
     * matriz. Em cache por 10 minutos: são ~2.800 linhas, e fornecedor novo
     * esperar alguns minutos para virar sugestão não atrapalha ninguém.
     *
     * @return array{lista: Collection, porNome: array<string, array>}
     */
    private static function cadastro(): array
    {
        $lista = collect(Cache::remember(self::CACHE_CADASTRO, 600, fn() => Fornecedor::query()
            ->with('matriz:id,nome')->get(['id', 'nome', 'matriz_id'])
            ->map(fn(Fornecedor $f) => [
                'id'   => $f->matriz?->id ?? $f->id,
                'nome' => $f->matriz?->nome ?? $f->nome,
                'norm' => P::norm($f->nome),
            ])->all()));

        return ['lista' => $lista, 'porNome' => $lista->keyBy('norm')->all()];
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

        $ignorados = array_flip(self::ignorados());
        $pares = [];
        foreach ($linhas as $loja => $daLoja) {
            foreach ($daLoja as $item) {
                $nome = trim((string) ($item['v']['fornecedor'] ?? ''));
                if ($nome !== '' && ! isset($ignorados[FornecedorApelido::normalizar($nome)])) {
                    $pares[$loja . '|' . FornecedorApelido::normalizar($nome)] ??= ['loja' => $loja, 'nome' => $nome];
                }
            }
        }

        $cadastros = self::resolver(array_column($pares, 'nome'), comSugestao: false);
        $chegada = $cotacao->chegadaPrevista();

        foreach ($pares as $i => $par) {
            $pares[$i]['cadastro'] = $cadastros[FornecedorApelido::normalizar($par['nome'])]['fornecedor'] ?? null;
        }

        // As notas de todos os fornecedores de uma vez — uma consulta, e não
        // duas por fornecedor.
        $ids = array_values(array_unique(array_filter(array_map(fn($p) => $p['cadastro']['id'] ?? null, $pares))));
        $filiais = $ids ? Fornecedor::whereIn('matriz_id', $ids)->pluck('matriz_id', 'id')->all() : [];
        $notas = $ids ? Nota::query()
            ->whereIn('fornecedor_id', array_merge($ids, array_keys($filiais)))
            ->whereIn('loja', array_merge(...array_values(Cotacao::LOJAS_DAS_NOTAS)))
            ->whereNull('cancelada_em')
            ->where('created_at', '>=', $chegada->subDay()->startOfDay())
            ->get(['id', 'fornecedor_id', 'loja', 'numero_nota', 'origem', 'liberada_em', 'recebida_em', 'created_at'])
            ->groupBy(fn(Nota $n) => $filiais[$n->fornecedor_id] ?? $n->fornecedor_id) : collect();

        return array_values(array_map(function ($par) use ($notas, $chegada, $hoje) {
            $daLoja = collect($notas->get($par['cadastro']['id'] ?? 0, []))
                ->filter(fn(Nota $n) => in_array((int) $n->loja, Cotacao::LOJAS_DAS_NOTAS[$par['loja']] ?? [], true));

            return ['loja' => $par['loja'], 'fornecedor' => $par['nome'], 'cadastro' => $par['cadastro']]
                + self::entrega($daLoja, $chegada, $hoje);
        }, $pares));
    }

    /**
     * @return array{estado: string, recebido_em: ?string, notas: list<string>}
     *   estado: recebido | nota_chegou | aguardando | atrasado
     */
    private static function entrega(Collection $notas, CarbonImmutable $chegada, CarbonImmutable $hoje): array
    {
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
     * Os cards Padaria / Sushi / Restaurante / Açougue…: só os fornecedores
     * que ainda valem hoje, separados por loja, na ordem das opções.
     *
     * @return list<array{destino: string, nome: string, icone: string, lojas: list<array>}>
     */
    public static function paraNotas(?CarbonImmutable $hoje = null): array
    {
        return $hoje === null ? self::montarCards()['cards'] : self::calcular($hoje)['cards'];
    }

    /**
     * Os cards de hoje, em cache. Dez minutos no máximo, mesmo sem ninguém
     * avisar: é o que garante que o recebido de ontem sai depois da meia-noite.
     *
     * @return array{cards: list<array>, fornecedores: list<int>}
     */
    private static function montarCards(): array
    {
        $hoje = CarbonImmutable::today();
        $guardado = Cache::get(self::CACHE_CARDS);

        if (is_array($guardado) && ($guardado['dia'] ?? null) === $hoje->toDateString()) {
            return $guardado;
        }

        $calculado = ['dia' => $hoje->toDateString()] + self::calcular($hoje);
        Cache::put(self::CACHE_CARDS, $calculado, 600);

        return $calculado;
    }

    /** @return array{cards: list<array>, fornecedores: list<int>} */
    private static function calcular(CarbonImmutable $hoje): array
    {
        $cotacoes = Cotacao::query()
            ->whereHas('destinos')
            ->where('created_at', '>=', $hoje->subDays(30))
            ->with('destinos')
            ->get()
            ->filter(fn(Cotacao $c) => $c->chegadaPrevista()->addDays(self::DIAS_DE_ATRASO)->gte($hoje));

        $grupos = [];
        $comAviso = [];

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

                if (isset($situacao['cadastro']['id'])) {
                    $comAviso[$situacao['cadastro']['id']] = true;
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

        // Na ordem das opções. A desativada continua: o que já foi designado
        // para ela ainda vale até a mercadoria chegar.
        $destinos = array_unique(array_map('strval', [
            ...CotacaoDestinoOpcao::todas()->keys()->all(),
            ...array_map(fn($g) => $g['destino'], array_values($grupos)),
        ]));

        $cards = [];
        foreach ($destinos as $destino) {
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
                $cards[] = [
                    'destino' => $destino,
                    'nome'    => CotacaoDestinoOpcao::nomeDe($destino),
                    'icone'   => CotacaoDestinoOpcao::iconeDe($destino),
                    'lojas'   => $lojas,
                ];
            }
        }

        return ['cards' => $cards, 'fornecedores' => array_map('intval', array_keys($comAviso))];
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
