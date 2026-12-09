<?php

namespace App\Http\Controllers\Padaria;

use App\Http\Controllers\Controller;
use App\Models\CampanhaNota;
use App\Models\CompraPadaria;
use App\Models\Loja;
use App\Support\Padaria\FiltroCompras;
use App\Support\Padaria\FornecedorDaPadaria;
use App\Support\Padaria\ProdutoPadaria;
use App\Support\Padaria\RelatorioPadaria;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Notas de compra da Padaria: lançar (à mão ou pela DANFE), editar, excluir e
 * as consultas que alimentam as telas. Veio do Hiper Compras
 * (purchaseController.js / reportController.js).
 *
 * O fornecedor da nota é o cadastro de fornecedores do sistema (o mesmo da
 * fila de notas): pelo CNPJ, depois pelo nome; se não existe, entra um novo
 * (ver FornecedorDaPadaria).
 * A nota guarda também o nome e o CNPJ como vieram.
 */
class CompraPadariaController extends Controller
{
    public function __construct(private RelatorioPadaria $relatorio) {}

    // ─── Páginas ─────────────────────────────────────────────────────────────

    public function nova(): Response
    {
        return Inertia::render('Padaria/Compra', ['compra' => null, 'lojas' => $this->lojas(), 'tipos' => CompraPadaria::TIPOS]);
    }

    public function editar(CompraPadaria $compra): Response
    {
        Gate::authorize('gerenciar-padaria');

        return Inertia::render('Padaria/Compra', [
            'compra' => $compra->load('itens')->paraTela(),
            'lojas'  => $this->lojas(),
            'tipos'  => CompraPadaria::TIPOS,
        ]);
    }

    public function historico(): Response
    {
        return Inertia::render('Padaria/Historico', ['lojas' => $this->lojas(), 'tipos' => CompraPadaria::TIPOS]);
    }

    // ─── Gravação ────────────────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $dados = $this->validar($request);

        if (CompraPadaria::where('numero_nfe', $dados['numero_nfe'])->exists() || CampanhaNota::where('numero_nfe', $dados['numero_nfe'])->exists()) {
            return $this->nfeRepetida($dados['numero_nfe']);
        }

        try {
            $compra = DB::transaction(fn() => $this->gravar(new CompraPadaria(['criado_por' => $request->user()->id]), $dados));
        } catch (QueryException $e) {
            if ($this->violouUnico($e)) {
                return $this->nfeRepetida($dados['numero_nfe']);
            }
            throw $e;
        }

        return response()->json($compra->load('itens')->paraTela(), 201);
    }

    public function update(Request $request, CompraPadaria $compra): JsonResponse
    {
        Gate::authorize('gerenciar-padaria');
        $dados = $this->validar($request);

        if (CompraPadaria::where('numero_nfe', $dados['numero_nfe'])->whereKeyNot($compra->id)->exists() || CampanhaNota::where('numero_nfe', $dados['numero_nfe'])->exists()) {
            return $this->nfeRepetida($dados['numero_nfe']);
        }

        DB::transaction(function () use ($compra, $dados) {
            $compra->itens()->delete();
            $this->gravar($compra, $dados);
        });

        return response()->json($compra->fresh('itens')->paraTela());
    }

    public function destroy(CompraPadaria $compra): JsonResponse
    {
        Gate::authorize('gerenciar-padaria');
        $compra->delete();

        return response()->json(['ok' => true]);
    }

    public function show(CompraPadaria $compra): JsonResponse
    {
        return response()->json($compra->load(['itens', 'loja'])->paraTela());
    }

    /** A DANFE lida no navegador: o número já existe? (antes de abrir o formulário) */
    public function existeNfe(Request $request): JsonResponse
    {
        $numero = ltrim(preg_replace('/\D/', '', (string) $request->query('numero', '')), '0');

        // A NF-e não se repete nem com as notas da Campanha de aniversário.
        return response()->json(['existe' => $numero !== '' && (CompraPadaria::where('numero_nfe', $numero)->exists() || CampanhaNota::where('numero_nfe', $numero)->exists())]);
    }

    // ─── Consultas ───────────────────────────────────────────────────────────

    public function lista(Request $request): JsonResponse
    {
        Gate::authorize('gerenciar-padaria');

        return $this->comFiltros(fn() => $this->relatorio->lista(
            $request->query(),
            max(1, min(100000, (int) $request->query('page', 1))),
            max(1, min(100, (int) $request->query('limit', 25))),
        ));
    }

    public function relatorio(Request $request): JsonResponse
    {
        $data = $request->query('depoisData');
        $id = $request->query('depoisId');
        if (($data === null) !== ($id === null) || ($data !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || ! ctype_digit((string) $id)))) {
            return response()->json(['message' => 'Cursor de relatório inválido.'], 422);
        }

        return $this->comFiltros(fn() => $this->relatorio->paginaRelatorio($request->query(), $data, $id !== null ? (int) $id : null));
    }

    public function resumo(Request $request): JsonResponse
    {
        $periodo = $request->query('periodo', 'mes');
        if (! in_array($periodo, ['mes', 'todos', 'intervalo'], true)) {
            return response()->json(['message' => 'Período inválido.'], 422);
        }
        $ano = (int) $request->query('ano', now()->year);
        $mes = (int) $request->query('mes', now()->month);
        if ($periodo === 'mes' && ($ano < 2000 || $ano > 2200 || $mes < 1 || $mes > 12)) {
            return response()->json(['message' => 'Período inválido.'], 422);
        }
        if ($periodo === 'intervalo' && (! $request->query('inicio') || ! $request->query('fim'))) {
            return response()->json(['message' => 'Informe as duas datas do intervalo.'], 422);
        }

        return $this->comFiltros(fn() => $this->relatorio->resumo($periodo, $ano, $mes, $request->query('inicio'), $request->query('fim')));
    }

    public function sugestoes(Request $request): JsonResponse
    {
        $q = (string) $request->query('q', '');

        return match ($request->query('tipo')) {
            'fornecedor' => response()->json($this->relatorio->sugestoesFornecedor($q)),
            'produto'    => response()->json($this->relatorio->sugestoesProduto($q)),
            default      => response()->json(['message' => 'Tipo de sugestão inválido.'], 422),
        };
    }

    public function gtin(Request $request): JsonResponse
    {
        return response()->json($this->relatorio->gtinPorDescricao((string) $request->query('descricao', '')));
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private function lojas(): array
    {
        return Loja::orderBy('codigo')->get()->map->paraTela()->all();
    }

    private function validar(Request $request): array
    {
        $dados = $request->validate([
            'numeroNFe'        => ['required'],
            'dataCompra'       => ['required', 'date_format:Y-m-d'],
            'fornecedor'       => ['required', 'string', 'min:2', 'max:255'],
            'cnpjFornecedor'   => ['nullable', 'string', 'max:20'],
            'cnpjDestinatario' => ['nullable', 'string', 'max:20'],
            'lojaDestino'      => ['required', 'integer', Rule::exists('lojas', 'id')],
            'tipoCompra'       => ['required', Rule::in(CompraPadaria::TIPOS)],
            'itens'            => ['required', 'array', 'min:1', 'max:500'],
            'itens.*.descricao'            => ['required', 'string', 'max:255'],
            'itens.*.quantidade'           => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'itens.*.custoUnitario'        => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'itens.*.gtin'                 => ['nullable', 'string', 'max:20'],
            'itens.*.referenciaFornecedor' => ['nullable', 'string', 'max:60'],
        ], [
            'itens.required' => 'Inclua pelo menos um item na nota.',
            'itens.*.quantidade.gt' => 'A quantidade deve ser maior que zero.',
        ]);

        // NF-e: de 1 a 9 dígitos, sem zeros à esquerda (como no Hiper Compras)
        $numero = ltrim(trim((string) $dados['numeroNFe']), '0');
        if (! preg_match('/^\d{1,9}$/', $numero)) {
            throw ValidationException::withMessages(['numeroNFe' => 'O número da NF-e é obrigatório e deve conter de 1 a 9 dígitos.']);
        }

        $cnpj = preg_replace('/\D/', '', (string) ($dados['cnpjFornecedor'] ?? ''));
        if ($cnpj !== '' && ! in_array(strlen($cnpj), [11, 14], true)) {
            throw ValidationException::withMessages(['cnpjFornecedor' => 'Informe um CNPJ (14 dígitos) ou CPF (11 dígitos).']);
        }

        return [
            'numero_nfe'        => $numero,
            'data_compra'       => $dados['dataCompra'],
            'fornecedor_nome'   => trim($dados['fornecedor']),
            'fornecedor_cnpj'   => $cnpj,
            'cnpj_destinatario' => preg_replace('/\D/', '', (string) ($dados['cnpjDestinatario'] ?? '')),
            'loja_id'           => (int) $dados['lojaDestino'],
            'tipo_compra'       => $dados['tipoCompra'],
            'itens'             => array_map(fn($i) => [
                'descricao'             => trim($i['descricao']),
                'quantidade'            => (float) $i['quantidade'],
                'custo_unitario'        => (float) $i['custoUnitario'],
                'gtin'                  => trim((string) ($i['gtin'] ?? '')),
                'referencia_fornecedor' => trim((string) ($i['referenciaFornecedor'] ?? '')),
            ], $dados['itens']),
        ];
    }

    private function gravar(CompraPadaria $compra, array $dados): CompraPadaria
    {
        $itens = $dados['itens'];
        unset($dados['itens']);

        $compra->fill($dados + [
            'fornecedor_id' => FornecedorDaPadaria::resolver($dados['fornecedor_nome'], $dados['fornecedor_cnpj'])->id,
            'valor_total'   => round(array_sum(array_map(fn($i) => $i['quantidade'] * $i['custo_unitario'], $itens)), 2),
        ])->save();

        foreach (array_values($itens) as $ordem => $item) {
            $compra->itens()->create($item + ['ordem' => $ordem]);
        }

        return $compra;
    }

    private function nfeRepetida(string $numero): JsonResponse
    {
        return response()->json(['message' => "A NF-e número {$numero} já está cadastrada. Cada número de nota fiscal pode ser usado somente uma vez."], 409);
    }

    private function violouUnico(QueryException $e): bool
    {
        return in_array($e->errorInfo[1] ?? null, [1062, 19], true) || str_contains($e->getMessage(), 'UNIQUE');
    }

    private function comFiltros(callable $consulta): JsonResponse
    {
        try {
            return response()->json($consulta());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
