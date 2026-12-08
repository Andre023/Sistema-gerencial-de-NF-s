<?php

namespace App\Http\Controllers\Padaria;

use App\Http\Controllers\Controller;
use App\Models\CompraPadaria;
use App\Models\Loja;
use App\Models\TransferenciaPadaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lojas da Padaria: nome, código e CNPJ (o CNPJ liga a DANFE importada à loja).
 * Loja com compra ou transferência não é apagada: é desativada.
 */
class LojaController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Padaria/Lojas', ['lojas' => Loja::orderBy('codigo')->get()->map->paraTela()]);
    }

    public function store(Request $request): JsonResponse
    {
        $loja = Loja::create($this->validar($request));

        return response()->json($loja->paraTela(), 201);
    }

    public function update(Request $request, Loja $loja): JsonResponse
    {
        $loja->update($this->validar($request, $loja));

        return response()->json($loja->paraTela());
    }

    public function alternar(Loja $loja): JsonResponse
    {
        $loja->update(['ativa' => ! $loja->ativa]);

        return response()->json($loja->paraTela());
    }

    public function destroy(Loja $loja): JsonResponse
    {
        $usada = CompraPadaria::where('loja_id', $loja->id)->exists()
            || TransferenciaPadaria::where('loja_origem_id', $loja->id)->orWhere('loja_destino_id', $loja->id)->exists();

        if ($usada) {
            return response()->json(['message' => 'Esta loja tem compras ou transferências e não pode ser apagada. Desative-a para tirá-la das listas.'], 422);
        }

        $loja->delete();

        return response()->json(['ok' => true]);
    }

    private function validar(Request $request, ?Loja $loja = null): array
    {
        $request->merge(['cnpj' => preg_replace('/\D/', '', (string) $request->input('cnpj', '')) ?: null]);

        return $request->validate([
            'nome'   => ['required', 'string', 'max:80', Rule::unique('lojas', 'nome')->ignore($loja?->id)],
            'codigo' => ['required', 'integer', 'min:1', 'max:99999', Rule::unique('lojas', 'codigo')->ignore($loja?->id)],
            'cnpj'   => ['nullable', 'digits:14'],
        ], ['cnpj.digits' => 'O CNPJ da loja deve conter 14 dígitos.']);
    }
}
