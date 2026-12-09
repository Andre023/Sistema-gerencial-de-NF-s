<?php

namespace App\Http\Controllers\Padaria;

use App\Http\Controllers\Controller;
use App\Models\Loja;
use App\Models\TransferenciaPadaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Transferências de mercadoria entre lojas (Padaria, veio do Hiper Compras). */
class TransferenciaPadariaController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Padaria/Transferencias', ['lojas' => Loja::orderBy('codigo')->get()->map->paraTela()]);
    }

    public function lista(Request $request): JsonResponse
    {
        $pagina = max(1, (int) $request->query('page', 1));
        $porPagina = 10;
        $q = TransferenciaPadaria::query()->with(['origem:id,nome', 'destino:id,nome', 'itens']);
        $total = (clone $q)->count();

        return response()->json([
            'items'      => $q->orderByDesc('data_transferencia')->orderByDesc('id')->forPage($pagina, $porPagina)->get()->map->paraTela(),
            'page'       => $pagina,
            'total'      => $total,
            'totalPages' => (int) ceil($total / $porPagina),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $t = DB::transaction(fn() => $this->gravar(new TransferenciaPadaria(['criado_por' => $request->user()->id]), $this->validar($request)));

        return response()->json($t->load(['origem', 'destino', 'itens'])->paraTela(), 201);
    }

    public function update(Request $request, TransferenciaPadaria $transferencia): JsonResponse
    {
        $dados = $this->validar($request);
        DB::transaction(function () use ($transferencia, $dados) {
            $transferencia->itens()->delete();
            $this->gravar($transferencia, $dados);
        });

        return response()->json($transferencia->fresh(['origem', 'destino', 'itens'])->paraTela());
    }

    public function destroy(TransferenciaPadaria $transferencia): JsonResponse
    {
        $transferencia->delete();

        return response()->json(['ok' => true]);
    }

    private function validar(Request $request): array
    {
        return $request->validate([
            'origem'            => ['required', 'integer', Rule::exists('lojas', 'id')],
            'destino'           => ['required', 'integer', Rule::exists('lojas', 'id'), 'different:origem'],
            'dataTransferencia' => ['required', 'date_format:Y-m-d'],
            'observacao'        => ['nullable', 'string', 'max:1000'],
            'itens'             => ['required', 'array', 'min:1', 'max:300'],
            'itens.*.descricao'  => ['required', 'string', 'max:255'],
            'itens.*.quantidade' => ['required', 'numeric', 'gt:0'],
            'itens.*.gtin'       => ['nullable', 'string', 'max:20'],
        ], ['destino.different' => 'A loja de destino deve ser diferente da origem.']);
    }

    private function gravar(TransferenciaPadaria $t, array $d): TransferenciaPadaria
    {
        $t->fill([
            'loja_origem_id'     => $d['origem'],
            'loja_destino_id'    => $d['destino'],
            'data_transferencia' => $d['dataTransferencia'],
            'observacao'         => $d['observacao'] ?? null,
        ])->save();

        foreach (array_values($d['itens']) as $ordem => $item) {
            $t->itens()->create([
                'ordem' => $ordem, 'descricao' => trim($item['descricao']),
                'quantidade' => (float) $item['quantidade'], 'gtin' => trim((string) ($item['gtin'] ?? '')),
            ]);
        }

        return $t;
    }
}
