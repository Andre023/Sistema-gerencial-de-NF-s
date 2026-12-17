<?php

namespace App\Http\Controllers;

use App\Events\ChegadasAtualizadas;
use App\Models\CaminhaoFiltro;
use App\Models\ChegadaConferente;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Nota;
use App\Support\Chegadas\ChegadasDoDia;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use App\Support\Chegadas\PlanilhaDasChegadas;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespostaHttp;

/**
 * Chegadas: a planilha de chegada dos caminhões dentro do sistema.
 *
 * Fase 1 (nota pendente, recusada/recolhida, aguardando recebimento) sai
 * sozinha das notas — aqui ninguém mexe nela. Fase 2 (recebimento iniciado,
 * nota recebida) é marcada por quem está no recebimento.
 *
 * Quem vê: quem tem a tela "Chegadas" no perfil de acesso (no começo, só o
 * administrador). Quem marca a Fase 2: o recebimento (e o admin).
 */
class ChegadasController extends Controller
{
    public function index(Request $request): Response
    {
        $data = $this->dia($request);

        return Inertia::render('Chegadas/Index', [
            'data'        => $data,
            'hoje'        => now()->toDateString(),
            'lojas'       => Nota::LOJAS,
            'chegadas'    => ChegadasDoDia::caminhoes($data),
            'conferentes' => ChegadaConferente::paraEscolher(),
            'janela'      => ChegadasDoDia::JANELA_MINUTOS,
            'opcoes'      => OpcoesDosCaminhoes::paraTela(),
            // O filtro de lojas fixado na conta: toda vez que entra, vê só estas.
            'lojasFixas'  => CaminhaoFiltro::lojasDe($request->user()),
        ]);
    }

    /** Fixa o filtro de lojas na conta de quem está usando (vazio = todas). */
    public function filtro(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'lojas'   => ['present', 'array', 'max:' . count(Nota::LOJAS)],
            'lojas.*' => ['integer', Rule::in(Nota::LOJAS)],
        ]);

        return response()->json(['lojas' => CaminhaoFiltro::fixar($request->user(), $dados['lojas'])]);
    }

    /** A lista do dia, para a tela se atualizar sem recarregar a página. */
    public function dados(Request $request): JsonResponse
    {
        return response()->json([
            'chegadas' => ChegadasDoDia::caminhoes($this->dia($request)),
            'opcoes'   => OpcoesDosCaminhoes::paraTela(),
        ]);
    }

    public function excel(Request $request): RespostaHttp
    {
        $data = $this->dia($request);
        $lojas = array_values(array_intersect(
            array_map('intval', (array) $request->input('lojas', [])),
            Nota::LOJAS,
        ));
        sort($lojas);

        $nome = 'Chegadas ' . CarbonImmutable::parse($data)->format('d-m-Y') . '.xlsx';

        return response(PlanilhaDasChegadas::bytes($data, $lojas), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $nome . '"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * "Iniciar recebimento".
     *
     * A tela manda as notas do caminhão. Com a opção "mostrar as notas no
     * Iniciar recebimento" (Configurações › Caminhões), são as que a doca
     * marcou: dá para tirar nota que não veio e juntar notas de outras linhas
     * azuis (outro fornecedor no mesmo caminhão). Cada nota tem que estar no
     * dia, livre (fora de outro recebimento) e, se não foi cancelada, liberada.
     *
     * Com a opção desligada, vale a linha inteira que o sistema montou: se
     * entrou nota nova no caminhão, ou alguém já iniciou, a tela é atualizada
     * e a pessoa vê o que mudou.
     */
    public function iniciar(Request $request): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'data'          => ['required', 'date_format:Y-m-d'],
            'notas'         => ['required', 'array', 'min:1', 'max:50'],
            'notas.*'       => ['integer'],
            // Da lista de Configurações › Conferentes, só os ativos. Opcional.
            'conferente_id' => ['nullable', 'integer', Rule::exists('chegada_conferentes', 'id')->where('ativo', true)],
        ], [
            'conferente_id.exists' => 'Este conferente saiu da lista. A lista foi atualizada: escolha de novo.',
        ]);

        $data = $dados['data'];
        $pedidas = collect($dados['notas'])->map(fn($id) => (int) $id)->unique()->sort()->values()->all();
        $grupos = ChegadasDoDia::montar($data);

        if (OpcoesDosCaminhoes::notasNoInicio()) {
            // As notas livres do dia (linhas que ainda não começaram).
            $livres = collect($grupos)->filter(fn(array $g) => $g['recebimento'] === null)
                ->flatMap(fn(array $g) => $g['notas'])
                ->keyBy(fn(array $x) => $x['nota']->id);

            if (collect($pedidas)->contains(fn($id) => ! $livres->has($id))) {
                return $this->recusar($data, 'Alguma dessas notas mudou enquanto você olhava (já entrou em outro recebimento ou saiu do dia). A tela foi atualizada.');
            }

            $escolhidas = array_map(fn($id) => $livres[$id], $pedidas);
            $ativas = array_filter($escolhidas, fn(array $x) => $x['nota']->cancelada_em === null);

            if ($ativas === []) {
                return $this->recusar($data, 'Escolha pelo menos uma nota que não foi cancelada.');
            }
            foreach ($ativas as $x) {
                if ($x['nota']->liberada_em === null) {
                    return $this->recusar($data, 'Só dá para iniciar o recebimento com todas as notas liberadas pelo pré-lote.');
                }
            }

            $grupo = ['chave' => 'novo', 'recebimento' => null, 'notas' => array_values($escolhidas)];
        } else {
            $grupo = collect($grupos)->first(function (array $g) use ($pedidas) {
                $ids = collect($g['notas'])->map(fn($x) => $x['nota']->id)->sort()->values()->all();

                return $g['recebimento'] === null && $ids === $pedidas;
            });

            if (! $grupo) {
                return $this->recusar($data, 'Esta linha mudou enquanto você olhava (entrou nota nova ou alguém já iniciou). A tela foi atualizada.');
            }

            if (ChegadasDoDia::estado($grupo) !== ChegadasDoDia::AGUARDANDO) {
                return $this->recusar($data, 'Só dá para iniciar o recebimento quando todas as notas do caminhão estão liberadas.');
            }
        }

        $conferente = isset($dados['conferente_id']) ? ChegadaConferente::find($dados['conferente_id']) : null;

        try {
            DB::transaction(function () use ($grupo, $data, $conferente, $request) {
                $recebimento = ChegadaRecebimento::create([
                    'data'          => $data,
                    'iniciado_em'   => now(),
                    'iniciado_por'  => $request->user()->id,
                    'conferente_id' => $conferente?->id,
                    'conferente'    => $conferente?->nome, // o nome do momento
                ]);

                foreach ($grupo['notas'] as $x) {
                    ChegadaRecebimentoNota::create([
                        'recebimento_id' => $recebimento->id,
                        'nota_id'        => $x['nota']->id,
                        'chegou_em'      => $x['chegou_em'],
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return $this->recusar($data, 'Outra pessoa acabou de iniciar o recebimento deste caminhão.');
        }

        return $this->pronto($data, 'Recebimento iniciado: o caminhão passou para a Fase 2.');
    }

    public function receber(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        return $this->mexer($recebimento, function (ChegadaRecebimento $r, string $estado) use ($request) {
            if ($estado === ChegadasDoDia::RECEBIDA) {
                return 'Este caminhão já estava marcado como recebido.';
            }
            if ($estado !== ChegadasDoDia::INICIADO) {
                return 'Uma nota deste caminhão voltou para a fila de Notas. Quando ela for liberada, dá para terminar.';
            }

            $r->update(['recebido_em' => now(), 'recebido_por' => $request->user()->id]);

            return null;
        }, 'Nota recebida.');
    }

    public function desfazer(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        return $this->mexer($recebimento, function (ChegadaRecebimento $r) {
            if ($r->recebido_em) {
                return 'Este caminhão já foi recebido. Reabra antes de desfazer o início.';
            }

            $r->delete(); // as notas presas a ele saem junto (cascade da tabela nova)

            return null;
        }, 'Início desfeito: o caminhão voltou para a Fase 1.');
    }

    public function reabrir(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        return $this->mexer($recebimento, function (ChegadaRecebimento $r) {
            if (! $r->recebido_em) {
                return 'Este caminhão ainda está em recebimento.';
            }

            $r->update(['recebido_em' => null, 'recebido_por' => null]);

            return null;
        }, 'Reaberto: voltou para recebimento iniciado.');
    }

    // ─── Apoio ────────────────────────────────────────────────────────────────

    /**
     * Trava o recebimento, confere a situação atual do caminhão e aplica a
     * mudança. A função devolve null quando fez, ou o motivo de não fazer.
     */
    private function mexer(ChegadaRecebimento $recebimento, callable $mudanca, string $mensagem): JsonResponse
    {
        $data = $recebimento->data->toDateString();

        $recusa = DB::transaction(function () use ($recebimento, $mudanca, $data) {
            $r = ChegadaRecebimento::whereKey($recebimento->id)->lockForUpdate()->first();

            if (! $r) {
                return 'Este recebimento já tinha sido desfeito por outra pessoa.';
            }

            $grupo = collect(ChegadasDoDia::montar($data))->first(fn($g) => $g['recebimento']?->id === $r->id);
            $estado = $grupo ? ChegadasDoDia::estado($grupo) : ChegadasDoDia::CANCELADA;

            return $mudanca($r, $estado);
        });

        return $recusa ? $this->recusar($data, $recusa) : $this->pronto($data, $mensagem);
    }

    private function pronto(string $data, string $mensagem): JsonResponse
    {
        // Sem o Reverb a ação vale do mesmo jeito: quem agiu já recebe a lista
        // nesta resposta, e as outras telas pegam na próxima busca.
        rescue(fn() => event(new ChegadasAtualizadas($data)), report: true);

        return response()->json(['mensagem' => $mensagem, 'chegadas' => ChegadasDoDia::caminhoes($data), 'opcoes' => OpcoesDosCaminhoes::paraTela()]);
    }

    private function recusar(string $data, string $motivo): JsonResponse
    {
        return response()->json(['erro' => $motivo, 'chegadas' => ChegadasDoDia::caminhoes($data), 'opcoes' => OpcoesDosCaminhoes::paraTela()], 409);
    }

    /** O dia pedido (?data=AAAA-MM-DD), ou hoje. */
    private function dia(Request $request): string
    {
        $data = (string) $request->query('data', '');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) && checkdate((int) substr($data, 5, 2), (int) substr($data, 8, 2), (int) substr($data, 0, 4))) {
            return $data;
        }

        return now()->toDateString();
    }
}
