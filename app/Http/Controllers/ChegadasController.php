<?php

namespace App\Http\Controllers;

use App\Events\ChegadasAtualizadas;
use App\Models\CaminhaoComentario;
use App\Models\CaminhaoFiltro;
use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\ChegadaConferente;
use App\Models\ChegadaRecebimento;
use App\Models\ChegadaRecebimentoNota;
use App\Models\Fornecedor;
use App\Models\Nota;
use App\Support\Chegadas\ChegadasDoDia;
use App\Support\Chegadas\HistoricoDosCaminhoes as Historico;
use App\Support\Chegadas\ListaDosCaminhoes;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use App\Support\Chegadas\PlanilhaDasChegadas;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
 * Quem vê e quem mexe (Fase 2, lançar caminhão à mão, comentar): liberado
 * pessoa por pessoa em Configurações › Caminhões ("Só vê" / "Pode mexer");
 * o admin vê e mexe sempre.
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
            // A mesma conta para todas as telas abertas (ver ListaDosCaminhoes).
            'chegadas'    => ListaDosCaminhoes::do($data),
            'conferentes' => ChegadaConferente::paraEscolher(),
            'janela'      => ChegadasDoDia::JANELA_MINUTOS,
            'opcoes'      => OpcoesDosCaminhoes::paraTela(),
            // O filtro de lojas fixado na conta: toda vez que entra, vê só estas.
            'lojasFixas'  => CaminhaoFiltro::lojasDe($request->user()),
            // A lista de fornecedores só quando o "Lançar caminhão" abre (como
            // em Notas: ~2.800 nomes que não precisam ir em toda resposta).
            'fornecedores' => Inertia::optional(
                fn() => Fornecedor::matrizes()->with('filiais:id,nome,matriz_id')
                    ->orderBy('nome')->get(['id', 'nome'])
                    ->map(fn(Fornecedor $f) => [
                        'id'      => $f->id,
                        'nome'    => $f->nome,
                        'filiais' => $f->filiais->pluck('nome')->values(),
                    ])
            ),
        ]);
    }

    // ─── Caminhão lançado à mão (pedido de 17/12/2026) ───────────────────────

    /**
     * "Lançar caminhão": como "Lançar nota", mas do caminhão, sem nota.
     * Fornecedor da lista (ou escrito à mão, sem cadastrar), lojas, hora da
     * chegada (de hoje, até agora) e observação. Entra como aguardando
     * recebimento.
     */
    public function lancar(Request $request): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $foraDaLista = $request->boolean('fornecedor_novo');
        $dados = $request->validate([
            'fornecedor_id'   => [Rule::requiredIf(! $foraDaLista), 'nullable', 'integer', 'exists:fornecedores,id'],
            'fornecedor_nome' => [Rule::requiredIf($foraDaLista), 'nullable', 'string', 'max:255'],
            'lojas'           => ['required', 'array', 'min:1', 'max:' . count(Nota::LOJAS)],
            'lojas.*'         => ['integer', Rule::in(Nota::LOJAS)],
            'hora'            => ['nullable', 'date_format:H:i'],
            'observacao'      => ['nullable', 'string', 'max:500'],
        ], [
            'fornecedor_id.required'   => 'Escolha o fornecedor.',
            'fornecedor_nome.required' => 'Escreva o nome do fornecedor.',
            'lojas.required'           => 'Marque pelo menos uma loja.',
            'lojas.min'                => 'Marque pelo menos uma loja.',
        ]);

        $chegou = now()->startOfMinute();
        if (! empty($dados['hora'])) {
            [$h, $m] = array_map('intval', explode(':', $dados['hora']));
            $chegou = now()->setTime($h, $m);
            if ($chegou->gt(now())) {
                throw ValidationException::withMessages(['hora' => 'A hora da chegada não pode ser depois de agora.']);
            }
        }

        $nome = $foraDaLista
            ? mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $dados['fornecedor_nome'])))
            : Fornecedor::whereKey($dados['fornecedor_id'])->value('nome');

        if ($nome === '' || $nome === null) {
            throw ValidationException::withMessages(['fornecedor_nome' => 'Escreva o nome do fornecedor.']);
        }

        $lojas = array_values(array_unique(array_map('intval', $dados['lojas'])));
        sort($lojas);

        $manual = CaminhaoManual::create([
            'data'          => now()->toDateString(),
            'chegou_em'     => $chegou,
            'fornecedor_id' => $foraDaLista ? null : $dados['fornecedor_id'],
            'fornecedor'    => $nome,
            'lojas'         => $lojas,
            'observacao'    => filled($dados['observacao'] ?? null) ? trim($dados['observacao']) : null,
            'lancado_por'   => $request->user()->id,
        ]);
        Historico::registrar(Historico::LANCADO, $manual->data->toDateString(), Historico::doManual($manual), 'm:' . $manual->id,
            'Chegou às ' . $chegou->format('H:i') . ($manual->observacao ? ' · ' . $manual->observacao : ''), $request->user());

        return $this->pronto(now()->toDateString(), 'Caminhão lançado: entrou como aguardando recebimento.');
    }

    /** "Iniciar recebimento" do caminhão lançado à mão: escolhe o conferente, como os outros. */
    public function iniciarManual(Request $request, CaminhaoManual $manual): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'conferente_id' => ['nullable', 'integer', Rule::exists('chegada_conferentes', 'id')->where('ativo', true)],
        ], [
            'conferente_id.exists' => 'Este conferente saiu da lista. A lista foi atualizada: escolha de novo.',
        ]);

        $data = $this->diaDaTela($request, $manual->data->toDateString());
        $conferente = isset($dados['conferente_id']) ? ChegadaConferente::find($dados['conferente_id']) : null;

        $recusa = DB::transaction(function () use ($manual, $conferente, $request) {
            $m = CaminhaoManual::whereKey($manual->id)->lockForUpdate()->first();

            if (! $m || $m->excluido_em) {
                return 'Este caminhão foi excluído por outra pessoa. A tela foi atualizada.';
            }
            if ($m->recebimento_id) {
                return 'Outra pessoa acabou de iniciar o recebimento deste caminhão.';
            }
            if (CaminhaoRecusa::where('caminhao_manual_id', $m->id)->whereNull('desfeita_em')->exists()) {
                return 'Este caminhão foi marcado como recusado / recolhido. Desfaça a marca antes de iniciar.';
            }

            $recebimento = ChegadaRecebimento::create([
                'data'          => $m->data->toDateString(),
                'iniciado_em'   => now(),
                'iniciado_por'  => $request->user()->id,
                'conferente_id' => $conferente?->id,
                'conferente'    => $conferente?->nome,
            ]);
            $m->update(['recebimento_id' => $recebimento->id]);
            Historico::registrar(Historico::INICIADO, $m->data->toDateString(), Historico::doManual($m), 'r:' . $recebimento->id,
                $conferente ? 'Conferente: ' . $conferente->nome : null, $request->user());

            return null;
        });

        return $recusa ? $this->recusar($data, $recusa) : $this->pronto($data, 'Recebimento iniciado: o caminhão passou para a Fase 2.');
    }

    /** Excluir o caminhão lançado à mão (engano). Só antes de começar a receber; nada se apaga. */
    public function excluirManual(Request $request, CaminhaoManual $manual): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $data = $this->diaDaTela($request, $manual->data->toDateString());

        $recusa = DB::transaction(function () use ($manual, $request) {
            $m = CaminhaoManual::whereKey($manual->id)->lockForUpdate()->first();

            if (! $m || $m->excluido_em) {
                return 'Este caminhão já tinha sido excluído.';
            }
            if ($m->recebimento_id) {
                return 'Este caminhão já começou a ser recebido. Desfaça o início antes de excluir.';
            }

            $m->update(['excluido_em' => now(), 'excluido_por' => $request->user()->id]);
            Historico::registrar(Historico::EXCLUIDO, $m->data->toDateString(), Historico::doManual($m), 'm:' . $m->id, null, $request->user());

            return null;
        });

        return $recusa ? $this->recusar($data, $recusa) : $this->pronto($data, 'Caminhão excluído.');
    }

    // ─── Comentários (pedido de 17/12/2026) ──────────────────────────────────

    /**
     * Comentar num caminhão do dia. O das notas fica preso a uma nota dele
     * (vai junto com ela se a linha mudar); o lançado à mão, a ele.
     */
    public function comentar(Request $request): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'data'               => ['required', 'date_format:Y-m-d'],
            'nota_id'            => ['nullable', 'integer', 'required_without:caminhao_manual_id'],
            'caminhao_manual_id' => ['nullable', 'integer', 'required_without:nota_id'],
            'texto'              => ['required', 'string', 'max:1000'],
        ], [
            'texto.required' => 'Escreva o comentário.',
            'texto.max'      => 'O comentário pode ter até 1.000 letras.',
        ]);

        $data = $dados['data'];
        $texto = trim($dados['texto']);
        if ($texto === '') {
            throw ValidationException::withMessages(['texto' => 'Escreva o comentário.']);
        }

        // O caminhão tem que estar na lista daquele dia.
        $grupo = $this->caminhaoDoAlvo($data, $dados);

        if (! $grupo) {
            return $this->recusar($data, 'Este caminhão não está mais na lista do dia. A tela foi atualizada.');
        }

        $comentario = CaminhaoComentario::create([
            'data'               => $data,
            'nota_id'            => isset($dados['caminhao_manual_id']) ? null : (int) $dados['nota_id'],
            'caminhao_manual_id' => isset($dados['caminhao_manual_id']) ? (int) $dados['caminhao_manual_id'] : null,
            'user_id'            => $request->user()->id,
            'autor'              => mb_substr(trim((string) $request->user()->name), 0, 100),
            'texto'              => $texto,
        ]);
        Historico::registrar(Historico::COMENTOU, $data, Historico::doGrupo($grupo), 'c:' . $comentario->id, $texto, $request->user());

        return $this->pronto($data, 'Comentário salvo.');
    }

    /** Apagar um comentário: só quem escreveu (ou o admin). Só marca como apagado. */
    public function excluirComentario(Request $request, CaminhaoComentario $comentario): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $data = $this->diaDaTela($request, $comentario->data->toDateString());

        if ($comentario->user_id !== $request->user()->id && ! $request->user()->isAdmin()) {
            return $this->recusar($data, 'Só quem escreveu pode apagar o comentário.');
        }

        if (! $comentario->excluido_em) {
            $comentario->update(['excluido_em' => now()]);
            $manual = $comentario->caminhao_manual_id ? CaminhaoManual::find($comentario->caminhao_manual_id) : null;
            Historico::registrar(Historico::COMENTARIO_APAGADO, $comentario->data->toDateString(),
                $manual ? Historico::doManual($manual) : Historico::deNotas(array_filter([$comentario->nota_id])),
                'c:' . $comentario->id, $comentario->texto, $request->user());
        }

        return $this->pronto($data, 'Comentário apagado.');
    }

    // ─── "Recusado / recolhido" (pedido de 18/12/2026) ───────────────────────

    /**
     * Marca o caminhão como recusado ou recolhido (vermelho), com o motivo.
     * Só o caminhão: a nota na tela de Notas não muda (decisão dele). Só antes
     * de começar a receber; vale para o caminhão das notas e o lançado à mão.
     */
    public function marcarRecusa(Request $request): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'data'               => ['required', 'date_format:Y-m-d'],
            'nota_id'            => ['nullable', 'integer', 'required_without:caminhao_manual_id'],
            'caminhao_manual_id' => ['nullable', 'integer', 'required_without:nota_id'],
            'motivo'             => ['required', 'string', 'max:500'],
        ], [
            'motivo.required' => 'Escreva o motivo.',
            'motivo.max'      => 'O motivo pode ter até 500 letras.',
        ]);

        $data = $dados['data'];
        $motivo = trim($dados['motivo']);
        if ($motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Escreva o motivo.']);
        }

        $grupo = $this->caminhaoDoAlvo($data, $dados);
        if (! $grupo) {
            return $this->recusar($data, 'Este caminhão não está mais na lista do dia. A tela foi atualizada.');
        }
        if ($grupo['recebimento'] !== null) {
            return $this->recusar($data, 'Este caminhão já começou a ser recebido. Desfaça o início antes.');
        }
        if ($grupo['recusa'] ?? null) {
            return $this->recusar($data, 'Outra pessoa acabou de marcar este caminhão como recusado / recolhido.');
        }
        if (ChegadasDoDia::estado($grupo) === ChegadasDoDia::CANCELADA) {
            return $this->recusar($data, 'Este caminhão já está vermelho pela tela de Notas.');
        }

        $base = [
            'marcacao' => (string) Str::uuid(),
            'data'     => $data,
            'motivo'   => $motivo,
            'user_id'  => $request->user()->id,
            'autor'    => mb_substr(trim((string) $request->user()->name), 0, 100),
        ];

        DB::transaction(function () use ($grupo, $base, $data, $request) {
            Historico::registrar(Historico::RECUSADO, $data, Historico::doGrupo($grupo), 'x:' . $base['marcacao'], $base['motivo'], $request->user());

            if ($grupo['manual']) {
                CaminhaoRecusa::create($base + ['caminhao_manual_id' => $grupo['manual']->id]);

                return;
            }
            foreach ($grupo['notas'] as $x) {
                CaminhaoRecusa::create($base + ['nota_id' => $x['nota']->id]);
            }
        });

        return $this->pronto($data, 'Caminhão marcado como recusado / recolhido.');
    }

    /** Desfaz o "Recusado / recolhido" (engano): o caminhão volta à cor de antes. Nada se apaga. */
    public function desfazerRecusa(Request $request): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'data'               => ['required', 'date_format:Y-m-d'],
            'nota_id'            => ['nullable', 'integer', 'required_without:caminhao_manual_id'],
            'caminhao_manual_id' => ['nullable', 'integer', 'required_without:nota_id'],
        ]);

        $data = $dados['data'];
        $grupo = $this->caminhaoDoAlvo($data, $dados);
        $marcas = $grupo ? ChegadasDoDia::recusasDe($grupo) : collect();

        if ($marcas->isEmpty()) {
            return $this->recusar($data, 'Este caminhão não está mais marcado como recusado / recolhido. A tela foi atualizada.');
        }

        CaminhaoRecusa::whereIn('id', $marcas->pluck('id'))->whereNull('desfeita_em')
            ->update(['desfeita_em' => now(), 'desfeita_por' => $request->user()->id]);
        foreach ($marcas->unique('marcacao') as $marca) {
            Historico::registrar(Historico::RECUSA_DESFEITA, $data, Historico::doGrupo($grupo), 'x:' . $marca->marcacao,
                'Motivo que estava: ' . $marca->motivo, $request->user());
        }

        return $this->pronto($data, 'Desfeito: o caminhão voltou à cor de antes.');
    }

    /** O caminhão da lista do dia que tem a nota (ou que é o lançado à mão) pedido. */
    private function caminhaoDoAlvo(string $data, array $dados): ?array
    {
        return collect(ChegadasDoDia::montar($data))->first(fn($g) => isset($dados['caminhao_manual_id'])
            ? $g['manual']?->id === (int) $dados['caminhao_manual_id']
            : collect($g['notas'])->contains(fn($x) => $x['nota']->id === (int) $dados['nota_id']));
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
            'chegadas' => ListaDosCaminhoes::do($this->dia($request)),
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

        // Nota de caminhão marcado "Recusado / recolhido" não entra em recebimento.
        $recusadas = collect($grupos)->filter(fn(array $g) => $g['recebimento'] === null && ($g['recusa'] ?? null))
            ->flatMap(fn(array $g) => array_map(fn($x) => $x['nota']->id, $g['notas']))->flip();
        if (collect($pedidas)->contains(fn($id) => $recusadas->has($id))) {
            return $this->recusar($data, 'Este caminhão foi marcado como recusado / recolhido. Desfaça a marca antes de iniciar.');
        }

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

                Historico::registrar(Historico::INICIADO, $data, Historico::doGrupo($grupo), 'r:' . $recebimento->id,
                    $conferente ? 'Conferente: ' . $conferente->nome : null, $request->user());
            });
        } catch (UniqueConstraintViolationException) {
            return $this->recusar($data, 'Outra pessoa acabou de iniciar o recebimento deste caminhão.');
        }

        return $this->pronto($data, 'Recebimento iniciado: o caminhão passou para a Fase 2.');
    }

    /**
     * Terminar o recebimento. Sem `recebido_em`, termina agora.
     *
     * Com `recebido_em` (AAAA-MM-DD HH:MM), vale o dia e a hora informados:
     * pedido de 23/12/2026, para o caminhão que ficou de um dia para o outro
     * "recebendo" porque ninguém marcou o fim na hora. Não pode ser antes do
     * início nem depois de agora.
     */
    public function receber(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        $dados = $request->validate([
            'recebido_em' => ['nullable', 'date_format:Y-m-d H:i'],
        ], [
            'recebido_em.date_format' => 'Escolha o dia e a hora em que o recebimento terminou.',
        ]);
        $quando = isset($dados['recebido_em'])
            ? CarbonImmutable::createFromFormat('Y-m-d H:i', $dados['recebido_em'], config('app.timezone'))->startOfMinute()
            : null;

        return $this->mexer($request, $recebimento, function (ChegadaRecebimento $r, string $estado) use ($request, $quando) {
            if ($estado === ChegadasDoDia::RECEBIDA) {
                return 'Este caminhão já estava marcado como recebido.';
            }
            if ($estado !== ChegadasDoDia::INICIADO) {
                return 'Uma nota deste caminhão voltou para a fila de Notas. Quando ela for liberada, dá para terminar.';
            }
            if ($quando && $quando->gt(now())) {
                return 'O fim do recebimento não pode ser depois de agora.';
            }
            // Comparado pelo minuto: a tela escolhe hora e minuto, sem segundos.
            if ($quando && $quando->lt(CarbonImmutable::instance($r->iniciado_em)->startOfMinute())) {
                return 'O fim do recebimento não pode ser antes do início (' . $r->iniciado_em->format('d/m') . ' às ' . $r->iniciado_em->format('H:i') . ').';
            }

            $r->update(['recebido_em' => $quando ?? now(), 'recebido_por' => $request->user()->id]);
            Historico::registrar(Historico::RECEBIDO, $r->data->toDateString(), Historico::doRecebimento($r), 'r:' . $r->id,
                $quando ? 'Fim informado: ' . Historico::quando($quando) . ' (o início foi ' . Historico::quando($r->iniciado_em) . ')' : null,
                $request->user());

            return null;
        }, $quando ? 'Nota recebida, com o fim em ' . $quando->format('d/m') . ' às ' . $quando->format('H:i') . '.' : 'Nota recebida.');
    }

    public function desfazer(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        return $this->mexer($request, $recebimento, function (ChegadaRecebimento $r) use ($request) {
            if ($r->recebido_em) {
                return 'Este caminhão já foi recebido. Reabra antes de desfazer o início.';
            }

            // Antes de apagar: as notas presas a ele saem junto.
            Historico::registrar(Historico::INICIO_DESFEITO, $r->data->toDateString(), Historico::doRecebimento($r), 'r:' . $r->id,
                'Tinha começado ' . Historico::quando($r->iniciado_em) . ($r->conferente ? ' · conferente: ' . $r->conferente : ''), $request->user());
            $r->delete(); // as notas presas a ele saem junto (cascade da tabela nova)

            return null;
        }, 'Início desfeito: o caminhão voltou para a Fase 1.');
    }

    public function reabrir(Request $request, ChegadaRecebimento $recebimento): JsonResponse
    {
        Gate::authorize('marcar-chegadas');

        return $this->mexer($request, $recebimento, function (ChegadaRecebimento $r) use ($request) {
            if (! $r->recebido_em) {
                return 'Este caminhão ainda está em recebimento.';
            }

            Historico::registrar(Historico::REABERTO, $r->data->toDateString(), Historico::doRecebimento($r), 'r:' . $r->id,
                'Estava recebido ' . Historico::quando($r->recebido_em), $request->user());

            $r->update(['recebido_em' => null, 'recebido_por' => null]);

            return null;
        }, 'Reaberto: voltou para recebimento iniciado.');
    }

    // ─── Apoio ────────────────────────────────────────────────────────────────

    /**
     * Trava o recebimento, confere a situação atual do caminhão e aplica a
     * mudança. A função devolve null quando fez, ou o motivo de não fazer.
     */
    private function mexer(Request $request, ChegadaRecebimento $recebimento, callable $mudanca, string $mensagem): JsonResponse
    {
        $data = $recebimento->data->toDateString();
        $tela = $this->diaDaTela($request, $data);

        $recusa = DB::transaction(function () use ($recebimento, $mudanca) {
            $r = ChegadaRecebimento::whereKey($recebimento->id)->lockForUpdate()->first();

            if (! $r) {
                return 'Este recebimento já tinha sido desfeito por outra pessoa.';
            }

            // Só o caminhão deste recebimento: montar o dia inteiro aqui segurava
            // a trava por segundos (ver ChegadasDoDia::estadoDoRecebimento).
            return $mudanca($r, ChegadasDoDia::estadoDoRecebimento($r));
        });

        return $recusa ? $this->recusar($tela, $recusa) : $this->pronto($tela, $mensagem);
    }

    /**
     * O dia da tela de onde veio a ação (a tela manda `data`). O caminhão de
     * ontem que passou para hoje é mexido pela tela de hoje: a resposta tem de
     * ser a lista de hoje, não a do dia em que ele chegou.
     */
    private function diaDaTela(Request $request, string $padrao): string
    {
        $data = (string) $request->input('data', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) && checkdate((int) substr($data, 5, 2), (int) substr($data, 8, 2), (int) substr($data, 0, 4))
            ? $data
            : $padrao;
    }

    private function pronto(string $data, string $mensagem): JsonResponse
    {
        // A lista guardada deixa de valer já, mesmo se o aviso em tempo real
        // falhar (sem o Reverb o evento para antes de chegar ao ouvinte que
        // faz isso).
        ListaDosCaminhoes::mudou();

        // Sem o Reverb a ação vale do mesmo jeito: quem agiu já recebe a lista
        // nesta resposta, e as outras telas pegam na próxima busca.
        rescue(fn() => event(new ChegadasAtualizadas($data)), report: true);

        // A mesma conta que as outras telas vão pedir agora, por causa do
        // aviso: quem agiu e elas esperam UMA conta (pedido de 23/12/2026; antes
        // a resposta fazia a sua e as telas, outra). É a lista nova: a versão
        // acabou de mudar, então ninguém recebe a de antes da ação.
        return response()->json(['mensagem' => $mensagem, 'chegadas' => ListaDosCaminhoes::do($data), 'opcoes' => OpcoesDosCaminhoes::paraTela()]);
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
