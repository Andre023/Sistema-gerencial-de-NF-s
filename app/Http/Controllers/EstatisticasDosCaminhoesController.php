<?php

namespace App\Http\Controllers;

use App\Models\Nota;
use App\Support\Chegadas\EstatisticasDosCaminhoes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Estatísticas › Caminhões (pedido de 23/12/2026), só o administrador
 * (28/12/2026): quanto o caminhão espera, quanto demora o recebimento, por
 * conferente, fornecedor, loja e hora. As contas: EstatisticasDosCaminhoes.
 */
class EstatisticasDosCaminhoesController extends Controller
{
    public function index(Request $request): Response
    {
        $periodo = in_array((int) $request->query('periodo'), EstatisticasDosCaminhoes::PERIODOS, true) ? (int) $request->query('periodo') : 30;
        $loja = in_array((int) $request->query('loja'), Nota::LOJAS, true) ? (int) $request->query('loja') : null;

        return Inertia::render('Estatisticas/Caminhoes', [
            'filtros'  => ['periodo' => $periodo, 'loja' => $loja],
            'periodos' => EstatisticasDosCaminhoes::PERIODOS,
            'lojas'    => Nota::LOJAS,
            ...EstatisticasDosCaminhoes::montar($periodo, $loja),
        ]);
    }
}
