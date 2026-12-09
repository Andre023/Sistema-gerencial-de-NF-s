<?php

namespace App\Http\Controllers\Cadastro;

use App\Http\Controllers\Controller;
use App\Models\FichaCadastro;
use App\Support\Cadastro\EstatisticasFichas;
use App\Support\Cadastro\FotosDaFicha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Painel das fichas (só admin): como o Cadastro está andando — quantas
 * chegaram, quanto demoram para ser tratadas, quem trata, de que fornecedor
 * — e o espaço das fotos. Veio do Hiper Compras (FichasPainel).
 */
class FichaPainelController extends Controller
{
    public const PERIODOS = [7, 30, 90, 365];
    private const LIMITE = 20000;

    public function index(): Response
    {
        return Inertia::render('Cadastro/Painel', ['periodos' => self::PERIODOS]);
    }

    public function dados(Request $request): JsonResponse
    {
        $dias = (int) $request->query('dias', 30);
        $agora = now();
        $inicio = in_array($dias, self::PERIODOS, true) ? $agora->copy()->subDays($dias) : null;

        $fichas = FichaCadastro::query()
            ->when($inicio, fn($q) => $q->where('created_at', '>=', $inicio))
            ->orderBy('created_at')
            ->limit(self::LIMITE)
            ->toBase()
            ->get(['razao', 'cnpj', 'status', 'created_at', 'tratado_em', 'tratado_por']);

        return response()->json(EstatisticasFichas::calcular($fichas, $agora, $inicio) + [
            'truncado' => $fichas->count() >= self::LIMITE,
            'fotos'    => FotosDaFicha::uso($agora, comContagem: true),
        ]);
    }
}
