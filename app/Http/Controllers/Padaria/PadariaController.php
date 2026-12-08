<?php

namespace App\Http\Controllers\Padaria;

use App\Http\Controllers\Controller;
use App\Models\CompraPadaria;
use App\Models\Loja;
use App\Services\PlanilhaExcel;
use App\Support\Padaria\RelatorioPadaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespostaHttp;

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

    /**
     * Teto de linhas por arquivo. O Excel é montado na memória do PHP (128 MB
     * na VM); 30 mil linhas de 12 colunas ficam bem abaixo disso. Mais que
     * isso, a tela pede para filtrar por período (lib/padaria/reports.js).
     */
    public const LIMITE_LINHAS_EXCEL = 30000;

    /**
     * Excel do relatório que a tela montou (linhas e colunas escolhidas). Quem
     * gera o arquivo é o mesmo PlanilhaExcel das outras exportações do sistema.
     * Cada linha chega como lista de valores, na ordem das colunas.
     */
    public function excel(Request $request): RespostaHttp
    {
        $dados = $request->validate([
            'titulo'          => ['required', 'string', 'max:120'],
            'colunas'         => ['required', 'array', 'min:1', 'max:40'],
            'colunas.*.key'   => ['required', 'string', 'max:60'],
            'colunas.*.label' => ['required', 'string', 'max:120'],
            'linhas'          => ['present', 'array', 'max:' . self::LIMITE_LINHAS_EXCEL],
        ], ['linhas.max' => 'O Excel aceita até 30.000 linhas por vez. Filtre por período e baixe em partes.']);

        $quantas = count($dados['colunas']);
        $linhas = array_map(
            fn($linha) => array_map(
                fn($v) => is_int($v) || is_float($v) ? $v : (is_scalar($v) ? (string) $v : ''),
                array_slice(array_pad(is_array($linha) ? array_values($linha) : [], $quantas, ''), 0, $quantas),
            ),
            $dados['linhas'],
        );

        $nome = preg_replace('/[^A-Za-z0-9_-]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $dados['titulo']) ?: 'relatorio');

        return response(PlanilhaExcel::montar(array_column($dados['colunas'], 'label'), $linhas, 'Relatório'), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . trim($nome, '-') . '.xlsx"',
        ]);
    }
}
