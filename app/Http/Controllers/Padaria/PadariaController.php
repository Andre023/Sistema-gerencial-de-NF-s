<?php

namespace App\Http\Controllers\Padaria;

use App\Http\Controllers\Controller;
use App\Models\CompraPadaria;
use App\Models\Loja;
use App\Support\Padaria\RelatorioPadaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As telas da Padaria que só leem: visão geral, relatórios, fornecedores, uso
 * e consumo, comparador de preços e curva ABC. Veio do Hiper Compras.
 */
class PadariaController extends Controller
{
    public function __construct(private RelatorioPadaria $relatorio) {}

    public function inicio(): Response
    {
        return Inertia::render('Padaria/Inicio');
    }

    public function relatorios(Request $request): Response
    {
        return Inertia::render('Padaria/Relatorios', [
            'visao'  => $request->routeIs('padaria.fornecedores') ? 'fornecedores' : 'compras',
            'lojas'  => Loja::orderBy('codigo')->get()->map->paraTela(),
            'tipos'  => CompraPadaria::TIPOS,
            'inicial' => $request->only(['inicio', 'fim', 'loja', 'tipo', 'fornecedor', 'q']),
        ]);
    }

    public function usoConsumo(): Response
    {
        return Inertia::render('Padaria/UsoConsumo');
    }

    public function usoConsumoDados(): JsonResponse
    {
        return response()->json($this->relatorio->usoEConsumo());
    }

    public function comparador(): Response
    {
        return Inertia::render('Padaria/Comparador');
    }

    public function comparadorDados(Request $request): JsonResponse
    {
        return response()->json($this->relatorio->historico(trim((string) $request->query('q', '')), trim((string) $request->query('chave', ''))));
    }

    public function curvaAbc(): Response
    {
        return Inertia::render('Padaria/CurvaAbc');
    }

    public function curvaAbcDados(Request $request): JsonResponse
    {
        $periodo = in_array($request->query('periodo'), ['3', '6', '12'], true) ? $request->query('periodo') : 'todos';

        return response()->json($this->relatorio->curvaAbc($periodo));
    }
}
