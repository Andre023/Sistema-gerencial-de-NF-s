<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisoDoSetor;
use App\Support\Solicitacoes\EscolhasDoPedido;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Solicitações › Todas as solicitações (só o administrador): os pedidos de
 * todos os setores, para corrigir ou excluir.
 *
 *   • Editar: tipo, descrição, nome de quem pediu, prioridade e para quem é.
 *     A situação (na fila, fazendo, resolvida…) continua sendo do setor. A
 *     correção fica no histórico do pedido: quem mudou e o quê.
 *   • Excluir: some o pedido e o histórico dele, para quem pediu e para o
 *     setor. Não tem volta; o log do sistema guarda o que foi excluído e por
 *     quem.
 *
 * A fila do setor aberta recarrega sozinha nos dois casos (aviso ao vivo).
 */
class TodasAsSolicitacoesController extends Controller
{
    private const ABAS = ['abertas', 'resolvidas', 'recusadas', 'todas'];

    public function index(Request $request): Response
    {
        $aba = in_array($request->query('aba'), self::ABAS, true) ? $request->query('aba') : 'todas';
        $setorId = $request->filled('setor') ? (int) $request->query('setor') : null;
        $busca = Str::limit(trim((string) $request->query('busca', '')), 80, '');

        $consulta = Solicitacao::with(['setor:id,nome,slug', 'pessoa:id,nome', 'eventos.pessoa:id,nome', 'detalhe.pessoa:id,nome'])
            ->when($setorId, fn ($q) => $q->where('setor_id', $setorId));
        match ($aba) {
            'abertas'    => $consulta->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Solicitacao::ABERTA])
                ->orderByRaw(Solicitacao::ordemDaPrioridade())->orderBy('id'),
            'resolvidas' => $consulta->where('status', Solicitacao::RESOLVIDA)->orderByDesc('concluida_em')->orderByDesc('id'),
            'recusadas'  => $consulta->where('status', Solicitacao::RECUSADA)->orderByDesc('concluida_em')->orderByDesc('id'),
            'todas'      => $consulta->orderByDesc('id'),
        };
        if ($busca !== '') {
            $consulta->where(function ($w) use ($busca) {
                $like = '%' . $busca . '%';
                $w->where('solicitante_nome', 'like', $like)
                    ->orWhere('descricao', 'like', $like)
                    ->orWhere('tipo', 'like', $like)
                    ->orWhere('codigo', Solicitacao::normalizarCodigo($busca));
            });
        }

        $pagina = $consulta->paginate(25)->withQueryString();

        return Inertia::render('Solicitacoes/Todas', [
            // Para os filtros e para o formulário de correção: as listas de cada setor.
            'setores' => SolicitacaoSetor::with([
                'pessoas' => fn ($q) => $q->where('ativo', true)->orderBy('nome'),
                'tipos'   => fn ($q) => $q->where('ativo', true)->orderBy('nome'),
            ])->orderByDesc('ativo')->orderBy('nome')->get()
                ->map(fn (SolicitacaoSetor $s) => [
                    'id'      => $s->id,
                    'nome'    => $s->nome,
                    'ativo'   => $s->ativo,
                    'pessoas' => $s->pessoas->map(fn ($x) => ['id' => $x->id, 'nome' => $x->nome])->values(),
                    'tipos'   => $s->tipos->map(fn ($x) => ['id' => $x->id, 'nome' => $x->nome])->values(),
                ]),
            'filtros' => ['aba' => $aba, 'setor' => $setorId, 'busca' => $busca],
            'solicitacoes' => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => $s->paraSetor() + [
                    'setorId' => $s->setor_id,
                    'tipoId'  => $s->tipo_id,
                ])->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
        ]);
    }

    public function update(Request $request, Solicitacao $solicitacao): RedirectResponse
    {
        $solicitacao->loadMissing(['setor', 'detalhe.pessoa:id,nome']);
        $dados = $request->validate([
            'solicitante' => ['required', 'string', 'max:80'],
            'descricao'   => ['required', 'string', 'max:2000'],
            'prioridade'  => ['required', 'string', 'in:' . implode(',', Solicitacao::PRIORIDADES)],
        ], [
            'solicitante.required' => 'Diga o nome de quem pediu.',
            'solicitante.max'      => 'O nome pode ter até 80 caracteres.',
            'descricao.required'   => 'O pedido precisa da descrição.',
            'descricao.max'        => 'A descrição pode ter até 2.000 caracteres.',
            'prioridade.required'  => 'Escolha a prioridade.',
            'prioridade.in'        => 'Escolha a prioridade.',
        ]);

        $nome = trim(preg_replace('/\s+/u', ' ', $dados['solicitante']));
        $descricao = trim($dados['descricao']);
        if ($nome === '') {
            throw ValidationException::withMessages(['solicitante' => 'Diga o nome de quem pediu.']);
        }
        if ($descricao === '') {
            throw ValidationException::withMessages(['descricao' => 'O pedido precisa da descrição.']);
        }

        $setor = $solicitacao->setor;
        [$tipoId, $tipoNome] = EscolhasDoPedido::tipo($setor, $request->input('tipo'), $solicitacao->tipo_id ? (int) $solicitacao->tipo_id : null);
        $pessoaId = EscolhasDoPedido::pessoa($setor, $request->input('pessoa_id'), $solicitacao->detalhe?->pessoa_id ? (int) $solicitacao->detalhe->pessoa_id : null);

        $idOuNada = fn ($v) => $v === null ? null : (int) $v;
        $mudou = array_keys(array_filter([
            'tipo'        => $tipoId !== $idOuNada($solicitacao->tipo_id) || $tipoNome !== $solicitacao->tipo,
            'descrição'   => $descricao !== $solicitacao->descricao,
            'quem pediu'  => $nome !== $solicitacao->solicitante_nome,
            'prioridade'  => $dados['prioridade'] !== $solicitacao->prioridade(),
            'para quem'   => $pessoaId !== $idOuNada($solicitacao->detalhe?->pessoa_id),
        ]));

        if ($mudou === []) {
            return back()->with('sucesso', 'Nada mudou no pedido.');
        }

        DB::transaction(function () use ($solicitacao, $tipoId, $tipoNome, $descricao, $nome, $dados, $pessoaId, $mudou, $request) {
            $solicitacao->update(['tipo_id' => $tipoId, 'tipo' => $tipoNome, 'descricao' => $descricao, 'solicitante_nome' => $nome]);
            $solicitacao->detalhe()->updateOrCreate([], ['prioridade' => $dados['prioridade'], 'pessoa_id' => $pessoaId]);
            $solicitacao->registrar('editada', null, $request->user()->name . ' mudou: ' . implode(', ', $mudou) . '.');
        });

        AvisoDoSetor::emitir($solicitacao, 'editada');

        return back()->with('sucesso', 'Pedido ' . Solicitacao::codigoLegivel($solicitacao->codigo) . ' corrigido.');
    }

    public function destroy(Request $request, Solicitacao $solicitacao): RedirectResponse
    {
        $solicitacao->loadMissing('setor:id,nome');
        $codigo = Solicitacao::codigoLegivel($solicitacao->codigo);

        DB::transaction(function () use ($solicitacao) {
            $solicitacao->detalhe()->delete();
            $solicitacao->delete(); // o histórico (solicitacao_eventos) vai junto, em cascata
        });

        // O que foi excluído e por quem: não fica no banco, fica no log.
        Log::info('Solicitação excluída pelo administrador', [
            'por'         => $request->user()->id . ' ' . $request->user()->name,
            'codigo'      => $solicitacao->codigo,
            'setor'       => $solicitacao->setor?->nome,
            'status'      => $solicitacao->status,
            'tipo'        => $solicitacao->tipo,
            'solicitante' => $solicitacao->solicitante_nome,
            'descricao'   => Str::limit($solicitacao->descricao, 300),
            'criada_em'   => $solicitacao->created_at?->toIso8601String(),
        ]);

        AvisoDoSetor::emitir($solicitacao, 'excluida');

        return back()->with('sucesso', "Pedido {$codigo} excluído.");
    }
}
