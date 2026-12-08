<?php

namespace App\Http\Controllers\Campanha;

use App\Http\Controllers\Controller;
use App\Models\CampanhaAcordo;
use App\Models\CampanhaNota;
use App\Models\CompraPadaria;
use App\Models\Loja;
use App\Support\Padaria\FornecedorDaPadaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Notas da campanha de aniversário. Veio do Hiper Compras (PurchaseForm com
 * campaign, ImportarNFe, CampaignAgreementLink): a nota é lançada à mão ou
 * pela DANFE e o valor dela — o total impresso (produtos + impostos), ou a
 * soma dos produtos sem ele — abate o acordo do fornecedor.
 *
 * O acordo é achado pelo CNPJ/CPF da nota. Nome e filial não bastam para um
 * abatimento automático: sem documento igual, a escolha é manual e
 * confirmada. O número da NF-e não se repete, nem com as notas da Padaria.
 */
class NotaCampanhaController extends Controller
{
    public function nova(): Response
    {
        return Inertia::render('Campanha/Nota', ['nota' => null] + $this->apoio());
    }

    public function editar(CampanhaNota $nota): Response
    {
        Gate::authorize('gerenciar-campanha');

        return Inertia::render('Campanha/Nota', ['nota' => $nota->load('itens')->paraTela()] + $this->apoio());
    }

    public function historico(): Response
    {
        return Inertia::render('Campanha/Historico');
    }

    public function lista(Request $request): JsonResponse
    {
        Gate::authorize('gerenciar-campanha');
        $pagina = max(1, (int) $request->query('page', 1));
        $porPagina = max(1, min(100, (int) $request->query('limit', 25)));
        $q = CampanhaNota::query();

        if ($inicio = $request->query('inicio')) {
            $q->where('data_compra', '>=', $inicio);
        }
        if ($fim = $request->query('fim')) {
            $q->where('data_compra', '<=', $fim);
        }
        if (($busca = trim((string) $request->query('q', ''))) !== '') {
            $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $busca) . '%';
            $digitos = ltrim(preg_replace('/\D/', '', $busca), '0');
            $q->where(fn($w) => $w->where('fornecedor_nome', 'like', $termo)
                ->when($digitos !== '', fn($d) => $d->orWhere('numero_nfe', $digitos)->orWhere('fornecedor_cnpj', 'like', "%{$digitos}%"))
                ->orWhereExists(fn($e) => $e->selectRaw('1')->from('campanha_nota_itens')
                    ->whereColumn('campanha_nota_itens.nota_id', 'campanha_notas.id')->where('campanha_nota_itens.descricao', 'like', $termo)));
        }

        $resumo = (clone $q)->toBase()->selectRaw('COUNT(*) as total, COALESCE(SUM(valor_abatido), 0) as valor')->first();
        $linhas = $q->with(['loja:id,nome', 'acordo:id,fornecedor'])->withCount('itens')
            ->orderByDesc('data_compra')->orderByDesc('id')->forPage($pagina, $porPagina)->get()
            ->map(fn(CampanhaNota $n) => [
                'id' => $n->id, 'numeroNFe' => $n->numero_nfe ?? '', 'fornecedor' => $n->fornecedor_nome,
                'dataCompra' => $n->data_compra?->toDateString(), 'lojaNome' => $n->loja?->nome,
                'valorAbatido' => $n->valor_abatido, 'valorProdutos' => $n->valor_produtos, 'valorTotalNota' => $n->valor_total_nota,
                'quantidadeItens' => $n->itens_count, 'acordoId' => $n->acordo_id, 'acordoFornecedor' => $n->acordo?->fornecedor,
            ]);

        return response()->json(['rows' => $linhas, 'total' => (int) $resumo->total, 'amount' => (float) $resumo->valor]);
    }

    public function show(CampanhaNota $nota): JsonResponse
    {
        return response()->json($nota->load(['itens', 'loja'])->paraTela());
    }

    /** A NF-e já existe? Diz onde e se a da campanha já tem acordo (para oferecer o vínculo). */
    public function existe(Request $request): JsonResponse
    {
        $numero = ltrim(preg_replace('/\D/', '', (string) $request->query('numero', '')), '0');
        if ($numero === '') {
            return response()->json(['existe' => false]);
        }
        if ($nota = CampanhaNota::where('numero_nfe', $numero)->first()) {
            return response()->json(['existe' => true, 'onde' => 'campanha', 'notaId' => $nota->id, 'temAcordo' => $nota->acordo_id !== null]);
        }

        return response()->json(['existe' => CompraPadaria::where('numero_nfe', $numero)->exists(), 'onde' => 'padaria']);
    }

    public function store(Request $request): JsonResponse
    {
        $dados = $this->validar($request);
        if ($resposta = $this->numeroUsado($dados['numero_nfe'])) {
            return $resposta;
        }
        [$acordoId, $erro] = $this->acordo($dados['fornecedor_cnpj'], $request);
        if ($erro) {
            return $erro;
        }

        $nota = DB::transaction(fn() => $this->gravar(new CampanhaNota(['criado_por' => $request->user()->id]), $dados, $acordoId));

        return response()->json($nota->load('itens')->paraTela(), 201);
    }

    public function update(Request $request, CampanhaNota $nota): JsonResponse
    {
        Gate::authorize('gerenciar-campanha');
        $dados = $this->validar($request);
        if ($resposta = $this->numeroUsado($dados['numero_nfe'], $nota->id)) {
            return $resposta;
        }
        // O acordo só é refeito quando a tela manda outro ou quando o fornecedor mudou.
        $acordoId = $nota->acordo_id;
        if ($request->has('acordoId') || ! $acordoId || $dados['fornecedor_cnpj'] !== $nota->fornecedor_cnpj) {
            [$acordoId, $erro] = $this->acordo($dados['fornecedor_cnpj'], $request);
            if ($erro) {
                return $erro;
            }
        }

        DB::transaction(function () use ($nota, $dados, $acordoId) {
            $nota->itens()->delete();
            $this->gravar($nota, $dados, $acordoId);
        });

        return response()->json($nota->fresh('itens')->paraTela());
    }

    public function destroy(CampanhaNota $nota): JsonResponse
    {
        Gate::authorize('gerenciar-campanha');
        $nota->delete();

        return response()->json(['ok' => true]);
    }

    /** A tela que liga uma nota já gravada a um acordo (vinda da DANFE repetida ou do histórico). */
    public function telaVincular(CampanhaNota $nota): Response
    {
        return Inertia::render('Campanha/Vincular', ['nota' => $nota->load('loja')->paraTela()]);
    }

    /** Liga (ou troca) o acordo de uma nota já gravada. Não mexe em mais nada da nota. */
    public function vincular(Request $request, CampanhaNota $nota): JsonResponse
    {
        $request->validate(['acordoId' => ['required', 'integer']], ['acordoId.required' => 'Selecione um acordo válido.']);
        [$acordoId, $erro] = $this->acordo($nota->fornecedor_cnpj, $request);
        if ($erro) {
            return $erro;
        }
        if ($nota->acordo_id === $acordoId) {
            return response()->json(['message' => 'Esta nota já está vinculada ao acordo selecionado.', 'acordoId' => $acordoId]);
        }
        $nota->update(['acordo_id' => $acordoId]);

        return response()->json(['message' => 'Nota vinculada ao acordo. O saldo foi atualizado.', 'acordoId' => $acordoId]);
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private function apoio(): array
    {
        return [
            'lojas'       => Loja::orderBy('codigo')->get()->map->paraTela()->all(),
            'compradores' => AcordoController::compradores(),
        ];
    }

    /**
     * O acordo que a nota vai abater.
     * - acordoId ausente: o único acordo aberto com o CNPJ/CPF da nota (dois ou mais: a tela escolhe);
     * - acordoId vazio/nulo: sem acordo;
     * - acordoId informado: ele, desde que aberto; com documento diferente, só confirmado.
     *
     * @return array{0:?int,1:?JsonResponse}
     */
    private function acordo(string $cnpj, Request $request): array
    {
        $doc = in_array(strlen($cnpj), [11, 14], true) ? $cnpj : '';

        if (! $request->has('acordoId')) {
            if (! $doc) {
                return [null, null];
            }
            $candidatos = CampanhaAcordo::abertos()->where('cnpj', $doc)->limit(2)->pluck('id');
            if ($candidatos->count() > 1) {
                return [null, response()->json(['message' => 'Há mais de um acordo para este fornecedor. Selecione o acordo que esta nota deve abater.'], 409)];
            }

            return [$candidatos->first(), null];
        }

        $id = $request->input('acordoId');
        if ($id === null || $id === '') {
            return [null, null];
        }
        $acordo = CampanhaAcordo::abertos()->find((int) $id);
        if (! $acordo) {
            return [null, response()->json(['message' => 'O acordo selecionado não está ativo.'], 422)];
        }
        if ((! $doc || $acordo->cnpj !== $doc) && $request->input('confirmarAcordoDiferente') !== true) {
            return [null, response()->json(['message' => 'O CNPJ da nota não corresponde ao acordo. Confirme a escolha manual antes de salvar.'], 422)];
        }

        return [$acordo->id, null];
    }

    private function numeroUsado(string $numero, ?int $menos = null): ?JsonResponse
    {
        $naCampanha = CampanhaNota::where('numero_nfe', $numero)->when($menos, fn($q) => $q->whereKeyNot($menos))->exists();
        if ($naCampanha || CompraPadaria::where('numero_nfe', $numero)->exists()) {
            return response()->json(['message' => "A NF-e número {$numero} já está cadastrada" . ($naCampanha ? '' : ' nas notas da Padaria')
                . '. Cada número de nota fiscal pode ser usado somente uma vez.'], 409);
        }

        return null;
    }

    private function validar(Request $request): array
    {
        $temLojas = Loja::where('ativa', true)->exists();
        $dados = $request->validate([
            'numeroNFe'        => ['required'],
            'dataCompra'       => ['required', 'date_format:Y-m-d'],
            'fornecedor'       => ['required', 'string', 'min:2', 'max:255'],
            'cnpjFornecedor'   => ['nullable', 'string', 'max:20'],
            'cnpjDestinatario' => ['nullable', 'string', 'max:20'],
            'lojaDestino'      => [$temLojas ? 'required' : 'nullable', 'integer', Rule::exists('lojas', 'id')],
            'valorTotalNota'   => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'itens'            => ['required', 'array', 'min:1', 'max:500'],
            'itens.*.descricao'            => ['required', 'string', 'max:255'],
            'itens.*.quantidade'           => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'itens.*.custoUnitario'        => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'itens.*.gtin'                 => ['nullable', 'string', 'max:20'],
            'itens.*.referenciaFornecedor' => ['nullable', 'string', 'max:60'],
        ], [
            'itens.required' => 'Inclua pelo menos um item na nota.',
            'itens.*.quantidade.gt' => 'A quantidade deve ser maior que zero.',
            'valorTotalNota.gt' => 'Informe o valor total da nota (produtos + impostos), maior que zero.',
        ]);

        $numero = ltrim(trim((string) $dados['numeroNFe']), '0');
        if (! preg_match('/^\d{1,9}$/', $numero)) {
            throw ValidationException::withMessages(['numeroNFe' => 'O número da NF-e é obrigatório e deve conter de 1 a 9 dígitos.']);
        }
        $cnpj = preg_replace('/\D/', '', (string) ($dados['cnpjFornecedor'] ?? ''));
        if ($cnpj !== '' && ! in_array(strlen($cnpj), [11, 14], true)) {
            throw ValidationException::withMessages(['cnpjFornecedor' => 'Informe um CNPJ (14 dígitos) ou CPF (11 dígitos).']);
        }

        $itens = array_map(fn($i) => [
            'descricao' => trim($i['descricao']), 'quantidade' => (float) $i['quantidade'], 'custo_unitario' => (float) $i['custoUnitario'],
            'gtin' => trim((string) ($i['gtin'] ?? '')), 'referencia_fornecedor' => trim((string) ($i['referenciaFornecedor'] ?? '')),
        ], $dados['itens']);
        $produtos = round(array_sum(array_map(fn($i) => $i['quantidade'] * $i['custo_unitario'], $itens)), 2);
        $total = isset($dados['valorTotalNota']) ? round((float) $dados['valorTotalNota'], 2) : null;

        return [
            'numero_nfe' => $numero, 'data_compra' => $dados['dataCompra'], 'fornecedor_nome' => trim($dados['fornecedor']),
            'fornecedor_cnpj' => $cnpj, 'cnpj_destinatario' => preg_replace('/\D/', '', (string) ($dados['cnpjDestinatario'] ?? '')),
            'loja_id' => isset($dados['lojaDestino']) ? (int) $dados['lojaDestino'] : null,
            'valor_produtos' => $produtos, 'valor_total_nota' => $total, 'valor_abatido' => $total ?: $produtos,
            'itens' => $itens,
        ];
    }

    private function gravar(CampanhaNota $nota, array $dados, ?int $acordoId): CampanhaNota
    {
        $itens = $dados['itens'];
        unset($dados['itens']);

        $nota->fill($dados + [
            'acordo_id' => $acordoId,
            'fornecedor_id' => FornecedorDaPadaria::resolver($dados['fornecedor_nome'], $dados['fornecedor_cnpj'])->id,
        ])->save();

        foreach (array_values($itens) as $ordem => $item) {
            $nota->itens()->create($item + ['ordem' => $ordem]);
        }

        return $nota;
    }
}
