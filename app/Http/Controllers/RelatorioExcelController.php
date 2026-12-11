<?php

namespace App\Http\Controllers;

use App\Services\PlanilhaExcel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as RespostaHttp;

/**
 * Excel do relatório que a tela montou (linhas e colunas escolhidas no painel
 * de relatório, Components/padaria/PainelRelatorio). Quem gera o arquivo é o
 * mesmo PlanilhaExcel das outras exportações do sistema. Cada linha chega como
 * lista de valores, na ordem das colunas.
 *
 * O arquivo só tem o que a própria tela já mostrou à pessoa, então cada área
 * que usa o painel tem a SUA rota, dentro do grupo dela (padaria.exportar.excel,
 * campanha.exportar.excel): quem pode ver os relatórios da área pode baixá-los.
 * Antes, a Campanha usava a rota da Padaria, e quem tinha só a Campanha levava
 * 403 ao clicar em "Baixar Excel" (11/12/2026).
 */
class RelatorioExcelController extends Controller
{
    /**
     * Teto de linhas por arquivo. O Excel é montado na memória do PHP (128 MB
     * na VM); 30 mil linhas de 12 colunas ficam bem abaixo disso. Mais que
     * isso, a tela pede para filtrar por período (lib/padaria/reports.js).
     */
    public const LIMITE_LINHAS = 30000;

    public function __invoke(Request $request): RespostaHttp
    {
        $dados = $request->validate([
            'titulo'          => ['required', 'string', 'max:120'],
            'colunas'         => ['required', 'array', 'min:1', 'max:40'],
            'colunas.*.key'   => ['required', 'string', 'max:60'],
            'colunas.*.label' => ['required', 'string', 'max:120'],
            'linhas'          => ['present', 'array', 'max:' . self::LIMITE_LINHAS],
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
