<?php

namespace App\Http\Controllers\Cadastro;

use App\Http\Controllers\Controller;
use App\Models\FichaCadastro;
use App\Support\Cadastro\CompradoresDaFicha;
use App\Support\Cadastro\FormularioFicha;
use App\Support\Cadastro\FotosDaFicha;
use App\Support\Cadastro\ValidacaoFicha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * A ficha pública: a ÚNICA página do sistema aberta sem login.
 *
 * O fornecedor recebe o link, preenche os dados do produto e envia. Não vê
 * nada do sistema e não recebe nada de volta além de "recebida" — nem quando
 * as fotos não couberam no espaço (a equipe é que vê esse aviso).
 *
 * Defesas, as mesmas do Hiper Compras:
 *   • campo-isca ("website"): robô que preenche recebe "ok" e nada é gravado;
 *   • limite de envios por hora: no middleware (throttle) e de novo aqui, pelo
 *     hash do IP — o IP em si nunca é guardado;
 *   • a versão do formulário vai junto: formulário mudou com a página aberta,
 *     o envio é recusado e o fornecedor recarrega.
 */
class FichaPublicaController extends Controller
{
    public const FOTO_OBRIGATORIA = 'Envie pelo menos uma foto do produto.';

    public function mostrar(): Response
    {
        return Inertia::render('Cadastro/FichaPublica', [
            'config' => self::configPublica(),
        ]);
    }

    public function guia(): Response
    {
        return Inertia::render('Cadastro/GuiaFichaPublica');
    }

    /** O formulário como o fornecedor vê: campos de comprador viram lista. */
    public static function configPublica(): array
    {
        $config = FormularioFicha::atual();
        $nomes = CompradoresDaFicha::cadastrados()->pluck('name')->all();
        $config['campos'] = CompradoresDaFicha::comOpcoes(FormularioFicha::comDadosDaEmpresa($config['campos']), $nomes);
        // Foto é obrigatória: a área de fotos aparece sempre, mesmo que um
        // formulário antigo tenha "Permitir fotos" desmarcado.
        $config['fotosAtivas'] = true;
        $config['fotosObrigatorias'] = true;

        return $config;
    }

    public function receber(Request $request): JsonResponse
    {
        // Campo-isca: invisível para pessoas; robô costuma preencher.
        if (trim((string) $request->input('website', '')) !== '') {
            return response()->json(['ok' => true], 201);
        }

        $config = FormularioFicha::atual();

        if ((int) $request->input('formRevision') !== (int) $config['revision']
            || (int) $request->input('formSchemaVersion') !== (int) $config['schemaVersion']) {
            return response()->json(['error' => 'O formulário foi atualizado. Recarregue a página antes de enviar.'], 409);
        }

        $compradores = CompradoresDaFicha::cadastrados();
        $nomes = $compradores->pluck('name')->all();
        $camposDoEnvio = CompradoresDaFicha::comOpcoes($config['campos'], $nomes);
        $opcoesCompra = collect($config['campos'])->firstWhere('id', 'compra')['options'] ?? FormularioFicha::OPCOES_COMPRA;

        [$dados, $erros] = ValidacaoFicha::validar($request->all(), $config['campos'], $opcoesCompra);
        if (! ($config['observacaoAtiva'] ?? true)) {
            $dados['observacao'] = '';
        }
        [$extras, $errosExtras] = FormularioFicha::validarExtras($request->all(), $camposDoEnvio);
        $erros += $errosExtras;
        $erros += CompradoresDaFicha::erros($config['campos'], $dados, $extras, $nomes);

        // Foto obrigatória para todo fornecedor (decisão de 09/12/2026). Vai
        // junto dos outros erros, para o fornecedor corrigir tudo de uma vez.
        if (array_filter((array) $request->file('fotos', [])) === []) {
            $erros['fotos'] = self::FOTO_OBRIGATORIA;
        }

        if ($erros) {
            return response()->json(['error' => 'Confira os campos destacados.', 'errors' => $erros], 422);
        }

        $origem = hash('sha256', (string) ($request->ip() ?? 'desconhecido'));
        $limite = (int) config('cadastro.envios_por_hora', 20);
        $umaHora = now()->subHour();

        if (FichaCadastro::where('origem_hash', $origem)->where('created_at', '>=', $umaHora)->count() >= $limite) {
            return response()->json(['error' => 'Muitos envios em pouco tempo. Tente novamente mais tarde.'], 429);
        }

        [$fotos, $erroFoto] = FotosDaFicha::ler((array) $request->file('fotos', []));
        if ($erroFoto) {
            return response()->json(['error' => $erroFoto, 'errors' => ['fotos' => $erroFoto]], 422);
        }
        if (! $fotos) {
            return response()->json(['error' => self::FOTO_OBRIGATORIA, 'errors' => ['fotos' => self::FOTO_OBRIGATORIA]], 422);
        }

        $bytes = array_sum(array_map(fn($f) => strlen($f['conteudo']), $fotos));
        $semEspaco = 0;
        if ($bytes > 0 && ! FotosDaFicha::abrirEspaco($bytes)) {
            Log::warning('Ficha recebida sem as fotos: o espaço das fotos está ocupado só por fichas em aberto.');
            $semEspaco = count($fotos);
            $fotos = [];
            $bytes = 0;
        }

        $comprador = CompradoresDaFicha::escolhido($config['campos'], $dados, $extras, $compradores);

        try {
            $ficha = DB::transaction(function () use ($dados, $extras, $config, $fotos, $bytes, $semEspaco, $origem, $comprador) {
                $ficha = FichaCadastro::create($dados + [
                    'extras'           => $extras,
                    'campos_snapshot'  => $config['campos'],
                    'qtd_fotos'        => count($fotos),
                    'bytes_fotos'      => $fotos ? $bytes : null,
                    'fotos_sem_espaco' => $semEspaco ?: null,
                    'status'           => 'pendente',
                    'origem_hash'      => $origem,
                    'responsavel_id'   => $comprador?->id,
                ]);

                FotosDaFicha::gravar($ficha, $fotos);

                return $ficha;
            });
        } catch (Throwable $e) {
            Log::error('Falha ao receber ficha de cadastro: ' . $e->getMessage());

            return response()->json(['error' => 'Não foi possível enviar a ficha agora. Tente novamente em instantes.'], 500);
        }

        // Dois envios simultâneos podem ter passado juntos pela conferência
        // lá de cima: confere de novo, já com a ficha gravada.
        if (FichaCadastro::where('origem_hash', $origem)->where('created_at', '>=', $umaHora)->count() > $limite) {
            $ficha->fotos->each->apagarComArquivo();
            $ficha->delete();

            return response()->json(['error' => 'Muitos envios em pouco tempo. Tente novamente mais tarde.'], 429);
        }

        return response()->json(['ok' => true], 201);
    }
}
