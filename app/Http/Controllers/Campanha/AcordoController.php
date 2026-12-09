<?php

namespace App\Http\Controllers\Campanha;

use App\Http\Controllers\Controller;
use App\Models\CampanhaAcordo;
use App\Models\CampanhaAcordoParcela;
use App\Models\CampanhaFornecedor;
use App\Models\CampanhaNota;
use App\Models\CampanhaPagamento;
use App\Models\Fornecedor;
use App\Models\User;
use App\Support\Campanha\PlanoDePagamento;
use App\Support\Campanha\PosicaoDoAcordo;
use App\Support\Padaria\FornecedorDaPadaria;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Acordos da campanha (valores a receber). Veio do Hiper Compras
 * (receivableController.js): o comprador cadastra quanto o fornecedor vai
 * investir, com o plano de pagamento; as notas da campanha abatem o saldo, e o
 * que entra fora da nota (Pix, desconto em boleto, bonificação) é registrado
 * aqui, inclusive de vários acordos de uma vez. Estornar não apaga nada.
 *
 * Quem usa: quem tem a Campanha (compras e admin, com a campanha ligada).
 * Como no Hiper, qualquer um da campanha mexe em qualquer acordo; estornar um
 * pagamento é de quem o registrou ou do admin.
 */
class AcordoController extends Controller
{
    private const LIMITE_DO_LOTE = 50;

    public function index(Request $request): Response
    {
        return Inertia::render('Campanha/Acordos', [
            'compradores'        => $this->compradores(),
            'percentualSugerido' => \App\Support\CartaCampanha::PERCENTUAL_SUGERIDO,
        ]);
    }

    public function lista(): JsonResponse
    {
        return response()->json(PosicaoDoAcordo::lista($this->comPosicao(CampanhaAcordo::visiveis())->orderByDesc('created_at')->orderByDesc('id')->get()));
    }

    /**
     * Os acordos que podem receber uma nota. Pelo CNPJ/CPF da nota quando ele
     * bate; sem documento (ou sem acordo com ele), a lista toda — e aí a tela
     * pede a confirmação da escolha manual.
     */
    public function opcoes(Request $request): JsonResponse
    {
        $q = $this->comPosicao(CampanhaAcordo::abertos())->orderByDesc('created_at');
        $doc = $this->documento((string) $request->query('cnpj', ''));

        if (! $request->boolean('todos')) {
            if (! $doc) {
                return response()->json([]);
            }
            $q->where('cnpj', $doc);
        }

        return response()->json(collect(PosicaoDoAcordo::lista($q->get()))->map(fn($a) => array_intersect_key($a, array_flip([
            'id', 'fornecedor', 'cnpjFornecedor', 'descricaoAcordo', 'observacoes', 'compradorNome', 'createdAt', 'valorInicial', 'saldo',
        ])))->values());
    }

    public function compradoresJson(): JsonResponse
    {
        return response()->json($this->compradores());
    }

    public function alertas(Request $request): JsonResponse
    {
        return response()->json(PosicaoDoAcordo::avisos(
            $this->comPosicao(CampanhaAcordo::abertos()->where('comprador_id', $request->user()->id))->get(),
        ));
    }

    /** Sugestões de fornecedor: o cadastro do sistema (matrizes) e a base de faturamento da carta. */
    public function fornecedores(Request $request): JsonResponse
    {
        $busca = trim((string) $request->query('q', ''));
        if (mb_strlen($busca) < 2) {
            return response()->json([]);
        }
        $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $busca) . '%';
        $digitos = preg_replace('/\D/', '', $busca);

        $base = CampanhaFornecedor::where('nome', 'like', $termo)->orWhere('chave', 'like', '%' . CampanhaFornecedor::chaveDe($busca) . '%')
            ->orderByDesc('faturamento')->limit(8)->get(['nome', 'chave', 'faturamento'])->keyBy('chave');

        $cadastro = Fornecedor::matrizes()
            ->where(fn($w) => $w->where('nome', 'like', $termo)
                ->orWhereHas('filiais', fn($f) => $f->where('nome', 'like', $termo))
                ->when(strlen($digitos) >= 3, fn($q) => $q->orWhere(fn($c) => FornecedorDaPadaria::comCnpj($c, $digitos, parcial: true))))
            ->orderBy('nome')->limit(8)->get(['id', 'nome', 'cnpj'])
            ->map(fn(Fornecedor $f) => [
                'fornecedor' => $f->nome, 'cnpj' => preg_replace('/\D/', '', (string) $f->cnpj), 'fornecedorId' => $f->id,
                'faturamento' => $base[CampanhaFornecedor::chaveDe($f->nome)]->faturamento ?? null,
            ]);

        $daBase = $base->reject(fn($b) => $cadastro->contains(fn($c) => CampanhaFornecedor::chaveDe($c['fornecedor']) === $b->chave))
            ->map(fn($b) => ['fornecedor' => $b->nome, 'cnpj' => '', 'fornecedorId' => null, 'faturamento' => (float) $b->faturamento]);

        return response()->json($cadastro->concat($daBase->values())->take(12)->values());
    }

    // ─── Cadastrar, ajustar, excluir ─────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'fornecedor'     => ['required', 'string', 'min:2', 'max:160'],
            'cnpjFornecedor' => ['nullable', 'string', 'max:20'],
            'fornecedorId'   => ['nullable', 'integer', 'exists:fornecedores,id'],
            'valorInicial'   => ['required'],
            'faturamento'    => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'compradorId'    => ['nullable', 'integer'],
            'vencimentoNota' => ['nullable', 'string'],
            'descricaoAcordo' => ['nullable', 'string', 'max:120'],
            'observacoes'    => ['nullable', 'string', 'max:1000'],
            'parcelasPagamento' => ['nullable', 'array'],
        ], ['observacoes.max' => 'As observações devem ter até 1000 caracteres.']);

        $valor = PlanoDePagamento::centavosExatos($dados['valorInicial']) ?? $this->erro('valorInicial', 'Informe um valor positivo válido.');
        $plano = PlanoDePagamento::validar($dados['parcelasPagamento'] ?? [], $valor, collect());
        $vencimento = $this->vencimento($dados['vencimentoNota'] ?? '', count($plano));
        $cnpj = $this->documentoOuErro($dados['cnpjFornecedor'] ?? '');
        $comprador = $this->comprador($dados['compradorId'] ?? null, $request->user());
        $nome = trim(preg_replace('/\s+/', ' ', $dados['fornecedor']));

        $acordo = DB::transaction(function () use ($dados, $valor, $plano, $vencimento, $cnpj, $comprador, $nome, $request) {
            $acordo = CampanhaAcordo::create([
                'fornecedor' => $nome, 'chave' => CampanhaFornecedor::chaveDe($nome), 'cnpj' => $cnpj,
                'fornecedor_id' => $dados['fornecedorId'] ?? null,
                'descricao' => trim((string) ($dados['descricaoAcordo'] ?? '')), 'observacoes' => trim((string) ($dados['observacoes'] ?? '')) ?: null,
                'comprador_id' => $comprador->id, 'comprador_nome' => $comprador->name,
                'lancado_por_id' => $request->user()->id, 'lancado_por_nome' => $request->user()->name,
                'valor' => $valor / 100, 'faturamento' => $dados['faturamento'] ?? null, 'vencimento' => $vencimento,
            ]);
            PlanoDePagamento::gravar($acordo, $plano);

            return $acordo;
        });

        return response()->json($this->umaPosicao($acordo), 201);
    }

    public function update(Request $request, CampanhaAcordo $acordo): JsonResponse
    {
        abort_if($acordo->excluido_em, 404);
        $dados = $request->validate([
            'valorInicial'    => ['required'],
            'compradorId'     => ['sometimes', 'nullable', 'integer'],
            'vencimentoNota'  => ['sometimes', 'nullable', 'string'],
            'descricaoAcordo' => ['sometimes', 'nullable', 'string', 'max:120'],
            'observacoes'     => ['sometimes', 'nullable', 'string', 'max:1000'],
            'parcelasPagamento' => ['sometimes', 'array'],
            'ativo'           => ['sometimes', 'boolean'],
        ], ['observacoes.max' => 'As observações devem ter até 1000 caracteres.']);

        $valor = PlanoDePagamento::centavosExatos($dados['valorInicial']) ?? $this->erro('valorInicial', 'Informe um valor positivo válido.');

        return DB::transaction(function () use ($request, $acordo, $dados, $valor) {
            $acordo = $this->travar($acordo);
            $plano = array_key_exists('parcelasPagamento', $dados) ? PlanoDePagamento::validar($dados['parcelasPagamento'], $valor, $acordo->parcelas) : null;

            // Parcela com pagamento fora da nota ligado não muda (estorne antes).
            if ($plano !== null) {
                $alocado = PosicaoDoAcordo::alocacao($acordo);
                foreach ($acordo->parcelas->values() as $i => $antiga) {
                    $nova = collect($plano)->firstWhere('id', $antiga->id);
                    if ($alocado[$i] > 0 && (! $nova || $nova['valor_centavos'] !== $antiga->centavos()
                        || $nova['vencimento'] !== $antiga->vencimento?->toDateString() || $nova['forma'] !== $antiga->forma)) {
                        return response()->json(['error' => 'Uma parcela com pagamento externo vinculado não pode ser alterada ou excluída. Estorne o pagamento primeiro.'], 409);
                    }
                }
            }

            $vencimento = array_key_exists('vencimentoNota', $dados)
                ? $this->vencimento($dados['vencimentoNota'] ?? '', count($plano ?? $acordo->parcelas))
                : $acordo->vencimento?->toDateString();
            if ($vencimento && count($plano ?? $acordo->parcelas)) {
                $this->erro('vencimentoNota', 'Informe uma data válida para o pagamento integral, sem parcelas.');
            }
            if ($plano === null && $acordo->parcelas->sum(fn($p) => $p->centavos()) > $valor) {
                $this->erro('valorInicial', 'Ajuste as parcelas antes de reduzir o valor do acordo.');
            }
            if (PosicaoDoAcordo::abatidoEmNotas($acordo->id) + PosicaoDoAcordo::recebido($acordo) > $valor) {
                $this->erro('valorInicial', 'O valor não pode ser menor que o total já abatido em notas e pagamentos.');
            }

            $mudar = ['valor' => $valor / 100, 'vencimento' => $vencimento];
            if (array_key_exists('compradorId', $dados) && $dados['compradorId'] !== null && $dados['compradorId'] !== $acordo->comprador_id) {
                $comprador = $this->comprador($dados['compradorId'], $request->user());
                $mudar += ['comprador_id' => $comprador->id, 'comprador_nome' => $comprador->name];
            }
            if (array_key_exists('descricaoAcordo', $dados)) {
                $mudar['descricao'] = trim((string) $dados['descricaoAcordo']);
            }
            if (array_key_exists('observacoes', $dados)) {
                $mudar['observacoes'] = trim((string) $dados['observacoes']) ?: null;
            }
            if (array_key_exists('ativo', $dados)) {
                $mudar['ativo'] = $dados['ativo'];
            }
            $acordo->update($mudar);
            if ($plano !== null) {
                PlanoDePagamento::gravar($acordo, $plano);
            }

            return response()->json($this->umaPosicao($acordo));
        });
    }

    /** Excluir é esconder, e só sem nota ligada nem pagamento ativo. */
    public function destroy(CampanhaAcordo $acordo): JsonResponse
    {
        return DB::transaction(function () use ($acordo) {
            $acordo = $this->travar($acordo);
            abort_if($acordo->excluido_em, 404);
            if (CampanhaNota::where('acordo_id', $acordo->id)->exists()) {
                return response()->json(['error' => 'Este acordo já tem notas vinculadas. Para preservar o histórico, ajuste o valor em vez de excluir.'], 409);
            }
            if (PosicaoDoAcordo::recebido($acordo) > 0) {
                return response()->json(['error' => 'Este acordo ainda tem pagamentos recebidos. Estorne-os antes de excluir.'], 409);
            }
            $acordo->update(['ativo' => false, 'excluido_em' => now()]);

            return response()->json(['message' => 'Acordo excluído.']);
        });
    }

    // ─── Pagamentos ──────────────────────────────────────────────────────────

    /** Marca (ou desmarca) uma parcela do plano como recebida. */
    public function receberParcela(Request $request, CampanhaAcordo $acordo, CampanhaAcordoParcela $parcela): JsonResponse
    {
        abort_if($parcela->acordo_id !== $acordo->id, 404);
        $recebido = $request->validate(['recebido' => ['required', 'boolean']])['recebido'];

        return DB::transaction(function () use ($acordo, $parcela, $recebido) {
            $acordo = $this->travar($acordo);
            abort_if($acordo->excluido_em, 404);
            $parcela = $acordo->parcelas->firstWhere('id', $parcela->id);
            $indice = $acordo->parcelas->values()->search(fn($p) => $p->id === $parcela->id);

            if ($recebido && $parcela->forma === 'bonificacao') {
                return response()->json(['error' => 'Parcela em bonificação: registre a nota em “Registrar pagamento”, informando o número da nota.'], 409);
            }
            if ($recebido && PosicaoDoAcordo::alocacao($acordo)[$indice] > 0) {
                return response()->json(['error' => 'Esta parcela já tem pagamento externo vinculado. Use o formulário de pagamentos para completar o valor.'], 409);
            }
            if ((bool) $parcela->recebido_em === $recebido) {
                return response()->json(['error' => 'Esta parcela já está nessa situação. Atualize a lista.'], 409);
            }
            if ($recebido && PosicaoDoAcordo::abatidoEmNotas($acordo->id) + PosicaoDoAcordo::recebido($acordo) + $parcela->centavos() > $acordo->centavos()) {
                return response()->json(['error' => 'O pagamento ultrapassaria o saldo após o abatimento das notas. Ajuste o plano antes de confirmar.'], 409);
            }
            $parcela->update(['recebido_em' => $recebido ? now() : null]);

            return response()->json(['message' => $recebido ? 'Pagamento registrado.' : 'Pagamento estornado.']);
        });
    }

    /** Pagamento fora da nota fiscal, num acordo. */
    public function pagamento(Request $request, CampanhaAcordo $acordo): JsonResponse
    {
        $p = $this->dadosDoPagamento($request);
        $parcelaId = $request->input('parcelaId');
        if ($parcelaId !== null && ! is_int($parcelaId) && ! ctype_digit((string) $parcelaId)) {
            $this->erro('parcelaId', 'Confira a parcela escolhida.');
        }

        return DB::transaction(function () use ($request, $acordo, $p, $parcelaId) {
            $acordo = $this->travar($acordo);
            if ($acordo->excluido_em || ! $acordo->ativo) {
                return response()->json(['error' => 'Acordo não encontrado ou inativo.'], 404);
            }
            if ($ja = CampanhaPagamento::where('uuid', $p['uuid'])->first()) {
                return $this->repetido($ja, $acordo->id, $p, $parcelaId !== null ? (int) $parcelaId : null, null);
            }
            if ($resposta = $this->bonificacaoRepetida($acordo, $p['numero_nota'])) {
                return $resposta;
            }
            if ($parcelaId !== null) {
                $indice = $acordo->parcelas->values()->search(fn($x) => $x->id === (int) $parcelaId);
                $parcela = $indice === false ? null : $acordo->parcelas->values()[$indice];
                if (! $parcela || $parcela->recebido_em) {
                    return response()->json(['error' => 'A parcela escolhida não está disponível para receber pagamentos.'], 409);
                }
                if (PosicaoDoAcordo::alocacao($acordo)[$indice] >= $parcela->centavos()) {
                    return response()->json(['error' => 'Esta parcela já está quitada. Escolha uma parcela em aberto.'], 409);
                }
            }
            if (PosicaoDoAcordo::abatidoEmNotas($acordo->id) + PosicaoDoAcordo::recebido($acordo) + $p['centavos'] > $acordo->centavos()) {
                return response()->json(['error' => 'O pagamento ultrapassaria o saldo disponível. Atualize a lista.'], 409);
            }

            $acordo->pagamentos()->create($this->linhaDoPagamento($request, $p) + ['parcela_id' => $parcelaId !== null ? (int) $parcelaId : null]);

            return response()->json(['message' => 'Pagamento registrado e abatido do saldo.'], 201);
        });
    }

    /**
     * Um pagamento que quita vários acordos (o mesmo Pix para três acordos,
     * por exemplo). Tudo ou nada: se um acordo não puder receber, nenhum recebe.
     */
    public function lote(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'loteId'     => ['required', 'uuid'],
            'forma'      => ['required', 'in:' . implode(',', CampanhaPagamento::FORMAS)],
            'observacao' => ['nullable', 'string', 'max:200'],
            'numeroNota' => ['nullable'],
            'itens'      => ['required', 'array', 'min:1', 'max:' . self::LIMITE_DO_LOTE],
            'itens.*.acordoId'      => ['required', 'integer'],
            'itens.*.requestId'     => ['required', 'uuid'],
            'itens.*.valor'         => ['required'],
            'itens.*.dataPagamento' => ['required', 'string'],
        ], ['itens.max' => 'Selecione de 1 a ' . self::LIMITE_DO_LOTE . ' acordos para registrar o pagamento.']);

        $nota = $this->numeroDaBonificacao($dados['forma'], $dados['numeroNota'] ?? null);
        $hoje = CarbonImmutable::today()->toDateString();
        $itens = [];
        foreach ($dados['itens'] as $item) {
            $centavos = PlanoDePagamento::centavosExatos($item['valor']);
            if (! PlanoDePagamento::dataValida($item['dataPagamento']) || $item['dataPagamento'] > $hoje) {
                $this->erro('itens', 'Informe a data do pagamento de cada fornecedor, sem data futura.');
            }
            if (! $centavos) {
                $this->erro('itens', 'Confira o valor de cada acordo: positivo e com até duas casas decimais.');
            }
            $itens[] = ['acordo' => (int) $item['acordoId'], 'uuid' => strtolower($item['requestId']), 'centavos' => $centavos, 'data' => $item['dataPagamento']];
        }
        if (count(array_unique(array_column($itens, 'acordo'))) !== count($itens) || count(array_unique(array_column($itens, 'uuid'))) !== count($itens)) {
            $this->erro('itens', 'Cada acordo só pode aparecer uma vez no pagamento.');
        }

        return DB::transaction(function () use ($request, $dados, $nota, $itens) {
            $acordos = $this->comPosicao(CampanhaAcordo::abertos()->whereIn('id', array_column($itens, 'acordo')))
                ->lockForUpdate()->get()->keyBy('id');
            $novos = 0;
            $total = 0;

            foreach ($itens as $item) {
                $acordo = $acordos[$item['acordo']] ?? null;
                if (! $acordo) {
                    return $this->desfazer(response()->json(['error' => "O acordo #{$item['acordo']} não foi encontrado ou está inativo. Atualize a lista."], 404));
                }
                $p = ['uuid' => $item['uuid'], 'centavos' => $item['centavos'], 'data' => $item['data'], 'forma' => $dados['forma'],
                    'numero_nota' => $nota, 'observacao' => trim((string) ($dados['observacao'] ?? ''))];
                if ($ja = CampanhaPagamento::where('uuid', $item['uuid'])->first()) {
                    $resposta = $this->repetido($ja, $acordo->id, $p, null, $dados['loteId']);
                    if ($resposta->getStatusCode() !== 200) {
                        return $this->desfazer($resposta);
                    }
                    $total += $item['centavos'];
                    continue;
                }
                if ($resposta = $this->bonificacaoRepetida($acordo, $nota)) {
                    return $this->desfazer($resposta);
                }
                if (PosicaoDoAcordo::abatidoEmNotas($acordo->id) + PosicaoDoAcordo::recebido($acordo) + $item['centavos'] > $acordo->centavos()) {
                    return $this->desfazer(response()->json(['error' => "O valor de {$acordo->fornecedor} (#{$acordo->id}) ultrapassaria o saldo disponível. Atualize a lista."], 409));
                }
                $acordo->pagamentos()->create($this->linhaDoPagamento($request, $p) + ['lote' => strtolower($dados['loteId'])]);
                $novos++;
                $total += $item['centavos'];
            }

            $n = count($itens);

            return response()->json([
                'message' => "Pagamento registrado em {$n} " . ($n === 1 ? 'acordo' : 'acordos') . ' e abatido de cada saldo.',
                'acordos' => $n, 'registrados' => $novos, 'valorTotal' => $total / 100,
            ], $novos ? 201 : 200);
        });
    }

    /** Estorna um pagamento fora da nota: ele fica no histórico, marcado. */
    public function estornar(Request $request, CampanhaAcordo $acordo, string $pagamento): JsonResponse
    {
        return DB::transaction(function () use ($request, $acordo, $pagamento) {
            $acordo = $this->travar($acordo);
            $pg = CampanhaPagamento::where('acordo_id', $acordo->id)->where('uuid', $pagamento)->lockForUpdate()->first();
            if (! $pg) {
                return response()->json(['error' => 'Pagamento não encontrado.'], 404);
            }
            if ($pg->estornado_em) {
                return response()->json(['error' => 'Pagamento já estornado.'], 409);
            }
            $eu = $request->user();
            if (! $eu->isAdmin() && $pg->registrado_por_id !== $eu->id) {
                return response()->json(['error' => 'Somente quem lançou o pagamento ou um administrador pode estorná-lo.'], 403);
            }
            $pg->update(['estornado_em' => now(), 'estornado_por_id' => $eu->id, 'estornado_por_nome' => $eu->name]);

            return response()->json(['message' => 'Pagamento estornado; o saldo foi atualizado.']);
        });
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    /** Compradores da campanha: quem é de compras, e o admin. */
    public static function compradores(): array
    {
        return User::whereIn('role', [User::ROLE_COMPRAS, User::ROLE_ADMIN])->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn(User $u) => ['id' => $u->id, 'nome' => $u->name, 'email' => $u->email])->all();
    }

    private function comprador(mixed $id, User $eu): User
    {
        if ($id === null || (int) $id === $eu->id) {
            return $eu;
        }

        return User::whereKey((int) $id)->whereIn('role', [User::ROLE_COMPRAS, User::ROLE_ADMIN])->first()
            ?? $this->erro('compradorId', 'Selecione um comprador da campanha.');
    }

    private function comPosicao($q)
    {
        return $q->with(['parcelas', 'pagamentos']);
    }

    private function travar(CampanhaAcordo $acordo): CampanhaAcordo
    {
        return CampanhaAcordo::whereKey($acordo->id)->lockForUpdate()->with(['parcelas', 'pagamentos'])->firstOrFail();
    }

    private function umaPosicao(CampanhaAcordo $acordo): array
    {
        return PosicaoDoAcordo::lista(CampanhaAcordo::whereKey($acordo->id)->with(['parcelas', 'pagamentos'])->get())[0];
    }

    private function dadosDoPagamento(Request $request): array
    {
        $dados = $request->validate([
            'requestId'     => ['required', 'uuid'],
            'valor'         => ['required'],
            'dataPagamento' => ['required', 'string'],
            'forma'         => ['required', 'in:' . implode(',', CampanhaPagamento::FORMAS)],
            'observacao'    => ['nullable', 'string', 'max:200'],
            'numeroNota'    => ['nullable'],
        ]);
        $centavos = PlanoDePagamento::centavosExatos($dados['valor']);
        if (! $centavos || ! PlanoDePagamento::dataValida($dados['dataPagamento']) || $dados['dataPagamento'] > CarbonImmutable::today()->toDateString()) {
            $this->erro('valor', 'Confira a data, o valor e a forma do pagamento.');
        }

        return ['uuid' => strtolower($dados['requestId']), 'centavos' => $centavos, 'data' => $dados['dataPagamento'], 'forma' => $dados['forma'],
            'numero_nota' => $this->numeroDaBonificacao($dados['forma'], $dados['numeroNota'] ?? null), 'observacao' => trim((string) ($dados['observacao'] ?? ''))];
    }

    private function linhaDoPagamento(Request $request, array $p): array
    {
        return ['uuid' => $p['uuid'], 'valor' => $p['centavos'] / 100, 'data' => $p['data'], 'forma' => $p['forma'],
            'numero_nota' => $p['numero_nota'], 'observacao' => $p['observacao'],
            'registrado_por_id' => $request->user()->id, 'registrado_por_nome' => $request->user()->name];
    }

    /** Número da nota de bonificação: só dígitos, até 9, sem zeros à esquerda. Só na bonificação. */
    private function numeroDaBonificacao(string $forma, mixed $valor): string
    {
        $tem = $valor !== null && $valor !== '';
        if ($forma !== 'bonificacao') {
            return $tem ? $this->erro('numeroNota', 'O número da nota só é usado em pagamentos por bonificação.') : '';
        }
        $digitos = preg_replace('/[\s.\/-]/', '', trim((string) $valor));
        $numero = preg_match('/^\d{1,15}$/', $digitos) ? ltrim($digitos, '0') ?: '0' : '';
        if ($numero === '' || strlen($numero) > 9) {
            $this->erro('numeroNota', 'Informe o número da nota de bonificação (até 9 dígitos).');
        }

        return $numero;
    }

    /** A mesma nota de bonificação não abate o acordo duas vezes, nem se já entrou como nota da campanha. */
    private function bonificacaoRepetida(CampanhaAcordo $acordo, string $nota): ?JsonResponse
    {
        if ($nota === '') {
            return null;
        }
        if ($acordo->pagamentos->contains(fn($p) => ! $p->estornado_em && $p->forma === 'bonificacao' && $p->numero_nota === $nota)) {
            return response()->json(['error' => "A nota de bonificação {$nota} já foi abatida em {$acordo->fornecedor} (#{$acordo->id})."], 409);
        }
        if (CampanhaNota::where('acordo_id', $acordo->id)->where('numero_nfe', $nota)->exists()) {
            return response()->json(['error' => "A NF-e {$nota} já está vinculada a {$acordo->fornecedor} (#{$acordo->id}) como nota da campanha e já abate o saldo."], 409);
        }

        return null;
    }

    /** O mesmo formulário enviado de novo: confirma sem lançar outra vez. */
    private function repetido(CampanhaPagamento $ja, int $acordoId, array $p, ?int $parcelaId, ?string $lote): JsonResponse
    {
        $igual = $ja->acordo_id === $acordoId && $ja->centavos() === $p['centavos'] && $ja->data?->toDateString() === $p['data']
            && $ja->forma === $p['forma'] && $ja->observacao === $p['observacao'] && $ja->numero_nota === $p['numero_nota']
            && $ja->parcela_id === $parcelaId && ($lote === null || $ja->lote === strtolower($lote));

        return $igual
            ? response()->json(['message' => 'Pagamento já registrado.', 'alreadyRecorded' => true])
            : response()->json(['error' => 'Este identificador já foi usado para outro pagamento.'], 409);
    }

    /** Dentro da transação do lote: desfaz tudo antes de responder com o erro. */
    private function desfazer(JsonResponse $resposta): JsonResponse
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException($resposta);
    }

    private function vencimento(?string $data, int $parcelas): ?string
    {
        $data = trim((string) $data);
        if ($data === '') {
            return null;
        }
        if (! PlanoDePagamento::dataValida($data) || $parcelas > 0) {
            $this->erro('vencimentoNota', 'Informe uma data válida para o pagamento integral, sem parcelas.');
        }

        return $data;
    }

    private function documento(string $valor): string
    {
        $d = preg_replace('/\D/', '', $valor);

        return in_array(strlen($d), [11, 14], true) ? $d : '';
    }

    private function documentoOuErro(string $valor): string
    {
        $d = preg_replace('/\D/', '', $valor);
        if ($d !== '' && ! in_array(strlen($d), [11, 14], true)) {
            $this->erro('cnpjFornecedor', 'O CNPJ deve ter 14 dígitos ou o CPF, 11.');
        }

        return $d;
    }

    private function erro(string $campo, string $mensagem): never
    {
        throw ValidationException::withMessages([$campo => $mensagem]);
    }
}
