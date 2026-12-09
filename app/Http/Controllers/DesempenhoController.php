<?php

namespace App\Http\Controllers;

use App\Support\Desempenho\Painel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Configurações › Desempenho (só admin): o painel e os números dele. */
class DesempenhoController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Configuracoes/Desempenho', [
            'dados' => Painel::dados((string) $request->query('periodo', '24h')),
        ]);
    }

    /** Os mesmos números, para trocar de período e atualizar sem recarregar a tela. */
    public function dados(Request $request): JsonResponse
    {
        return response()->json(Painel::dados((string) $request->query('periodo', '24h')));
    }
}
