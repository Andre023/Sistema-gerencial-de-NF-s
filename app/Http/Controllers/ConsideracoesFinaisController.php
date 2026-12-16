<?php

namespace App\Http\Controllers;

use App\Models\Cotacao;
use App\Models\CotacaoDestino;
use App\Models\CotacaoDestinoOpcao;
use App\Models\Fornecedor;
use App\Models\FornecedorApelido;
use App\Services\AvisosDeSetor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * O passo 5 da cotação — Considerações finais.
 *
 * O comprador diz qual item é da Padaria, do Sushi, do Restaurante, do
 * Açougue (as opções vêm de Configurações › Destinos da cotação); o
 * sistema acha de qual fornecedor ele foi pedido e avisa a tela de Notas, onde
 * o pré-lote e o recebimento veem qual nota é de cada setor (ver AvisosDeSetor).
 *
 * O resumo e a lista de fornecedores comprados a tela monta sozinha, das
 * folhas que ela já tem ao vivo. Daqui vem só o que depende do banco: os itens
 * designados, o vínculo com o cadastro e a situação das notas.
 */
class ConsideracoesFinaisController extends Controller
{
    /** Os itens designados, a situação de cada fornecedor e a chegada prevista. */
    public function mostrar(Cotacao $cotacao): JsonResponse
    {
        return response()->json(self::estado($cotacao));
    }

    public static function estado(Cotacao $cotacao): array
    {
        return [
            'destinos'   => $cotacao->destinos()->orderBy('id')->get(['id', 'destino', 'loja', 'chave'])->toArray(),
            'situacoes'  => AvisosDeSetor::situacoes($cotacao),
            'chegada'    => $cotacao->chegadaPrevista()->toDateString(),
            'chegadaPadrao' => $cotacao->chegada_prevista === null,
        ];
    }

    /**
     * Designa itens. `texto` é o que o comprador colou — um produto por linha
     * (descrição, GTIN ou código interno); `chaves` é a escolha dele quando a
     * descrição bateu com mais de um produto.
     */
    public function designar(Request $request, Cotacao $cotacao): JsonResponse
    {
        $dados = $request->validate([
            // Só as opções ativas: a desativada some dos botões e não recebe
            // item novo, mas o que já foi designado para ela continua.
            'destino'  => ['required', Rule::in(CotacaoDestinoOpcao::slugsAtivos())],
            'loja'     => ['required', Rule::in(['ambas', ...array_keys(Cotacao::LOJAS)])],
            'texto'    => ['nullable', 'string', 'max:20000'],
            'chaves'   => ['nullable', 'array', 'max:200'],
            'chaves.*' => ['string', 'max:191'],
        ]);

        $linhas = AvisosDeSetor::linhasDaCompra($cotacao);
        $lojas = $dados['loja'] === 'ambas' ? array_keys(Cotacao::LOJAS) : [$dados['loja']];

        $adicionados = 0;
        $naoAchados = [];
        $varios = [];

        $gravar = function (string $k) use ($cotacao, $linhas, $lojas, $dados, $request, &$adicionados) {
            $gravou = false;
            foreach ($lojas as $loja) {
                if (isset($linhas[$loja][$k])) {
                    CotacaoDestino::updateOrCreate(
                        ['cotacao_id' => $cotacao->id, 'loja' => $loja, 'chave' => $k],
                        ['destino' => $dados['destino'], 'criado_por' => $request->user()->id],
                    );
                    $gravou = true;
                }
            }
            $adicionados += $gravou ? 1 : 0;

            return $gravou;
        };

        foreach ($dados['chaves'] ?? [] as $k) {
            $gravar($k);
        }

        foreach (preg_split('/\r\n|\r|\n/', (string) ($dados['texto'] ?? '')) as $texto) {
            // Colado do Excel, a linha vem com as colunas separadas por tab: a
            // primeira coluna não vazia é a que vale.
            $texto = trim(collect(explode("\t", $texto))->map(fn($c) => trim($c))->first(fn($c) => $c !== '') ?? '');
            if ($texto === '') {
                continue;
            }

            $todos = AvisosDeSetor::procurar($linhas, $texto);
            $achados = array_filter($todos, fn($a) => array_intersect($a['lojas'], $lojas) !== []);

            if ($achados === []) {
                // Achado só na outra loja: diz onde, em vez de "não achei".
                $outras = array_values(array_unique(array_merge(...array_values(array_map(fn($a) => $a['lojas'], $todos)))));
                $naoAchados[] = ['texto' => $texto, 'outrasLojas' => array_map(fn($l) => Cotacao::LOJAS[$l]['nome'] ?? $l, $outras)];
            } elseif (count($achados) === 1) {
                $gravar(array_key_first($achados));
            } else {
                $varios[] = ['texto' => $texto, 'opcoes' => array_values(array_slice($achados, 0, 15))];
            }
        }

        if ($adicionados) {
            $cotacao->touch();
            AvisosDeSetor::avisar($cotacao->id);
        }

        return response()->json(self::estado($cotacao) + [
            'adicionados' => $adicionados,
            'naoAchados'  => $naoAchados,
            'varios'      => $varios,
        ]);
    }

    public function removerDestino(Cotacao $cotacao, CotacaoDestino $destino): JsonResponse
    {
        $destino->delete();
        AvisosDeSetor::avisar($cotacao->id);

        return response()->json(self::estado($cotacao));
    }

    public function chegada(Request $request, Cotacao $cotacao): JsonResponse
    {
        $dados = $request->validate(['chegada' => ['nullable', 'date_format:Y-m-d']]);

        $cotacao->update(['chegada_prevista' => $dados['chegada'] ?? null]);
        AvisosDeSetor::avisar($cotacao->id);

        return response()->json(self::estado($cotacao));
    }

    // ─── Vínculo com o cadastro ────────────────────────────────────────────────

    /** O cadastro (ou a sugestão) de cada nome da coluna Fornecedor. */
    public function resolver(Request $request): JsonResponse
    {
        $dados = $request->validate(['nomes' => ['present', 'array', 'max:300'], 'nomes.*' => ['nullable', 'string', 'max:191']]);

        return response()->json(['cadastros' => (object) AvisosDeSetor::resolver($dados['nomes'])]);
    }

    public function vincular(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'nome'          => ['required', 'string', 'max:191'],
            'fornecedor_id' => ['required', 'integer', 'exists:fornecedores,id'],
            'cotacao'       => ['nullable', 'integer'],
        ]);

        AvisosDeSetor::vincular($dados['nome'], $dados['fornecedor_id']);
        AvisosDeSetor::avisar($dados['cotacao'] ?? null);

        return response()->json(['cadastros' => (object) AvisosDeSetor::resolver([$dados['nome']])]);
    }

    /** ".", "Chega hoje": não é fornecedor — sai da lista e não vira aviso. */
    public function ignorar(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'nome'    => ['required', 'string', 'max:191'],
            'ignorar' => ['required', 'boolean'],
            'cotacao' => ['nullable', 'integer'],
        ]);

        AvisosDeSetor::ignorar($dados['nome'], $dados['ignorar']);
        AvisosDeSetor::avisar($dados['cotacao'] ?? null);

        return response()->json(['cadastros' => (object) AvisosDeSetor::resolver([$dados['nome']])]);
    }

    public function desvincular(Request $request): JsonResponse
    {
        $dados = $request->validate(['nome' => ['required', 'string', 'max:191'], 'cotacao' => ['nullable', 'integer']]);

        FornecedorApelido::where('apelido', FornecedorApelido::normalizar($dados['nome']))->delete();
        AvisosDeSetor::avisar($dados['cotacao'] ?? null);

        return response()->json(['cadastros' => (object) AvisosDeSetor::resolver([$dados['nome']])]);
    }

    /** A busca do "Não, escolher outro": só matrizes, achadas também pelo nome da filial. */
    public function buscarFornecedor(Request $request): JsonResponse
    {
        $termo = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);

        return response()->json([
            'fornecedores' => Fornecedor::matrizes()->comNome($termo)->orderBy('nome')->limit(20)->get(['id', 'nome', 'cnpj']),
        ]);
    }
}
