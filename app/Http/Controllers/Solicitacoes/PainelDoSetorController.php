<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisoDoSetor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O painel do setor: a fila dele e o que fazer com cada pedido.
 *
 * Cada setor só enxerga os próprios pedidos (pedido de outro setor responde 404,
 * como se não existisse). As mudanças de situação são condicionais no banco
 * ("só assume se ainda estiver aberta"): duas pessoas clicando ao mesmo tempo,
 * a segunda fica sabendo quem já assumiu, em vez de passar por cima.
 */
class PainelDoSetorController extends Controller
{
    private const ABAS = ['abertas', 'resolvidas', 'recusadas', 'todas'];

    public function index(Request $request): Response
    {
        $setor = $this->setor($request);
        $aba = in_array($request->query('aba'), self::ABAS, true) ? $request->query('aba') : 'abertas';
        $busca = Str::limit(trim((string) $request->query('busca', '')), 80, '');

        $consulta = Solicitacao::with(['pessoa:id,nome', 'eventos.pessoa:id,nome'])->where('setor_id', $setor->id);
        match ($aba) {
            // Primeiro o que ninguém pegou, do mais antigo ao mais novo; depois o que está sendo feito.
            'abertas'    => $consulta->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Solicitacao::ABERTA])->orderBy('id'),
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
        $contagens = Solicitacao::where('setor_id', $setor->id)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return Inertia::render('Solicitacoes/Setor/Painel', [
            'setor'     => $this->dadosDoSetor($setor),
            'pessoas'   => $setor->pessoasAtivas(),
            'aba'       => $aba,
            'busca'     => $busca,
            'contagens' => collect(Solicitacao::STATUS)->mapWithKeys(fn ($s) => [$s => (int) ($contagens[$s] ?? 0)]),
            'solicitacoes' => [
                'dados'   => collect($pagina->items())->map(fn (Solicitacao $s) => $s->setRelation('setor', $setor)->paraSetor())->all(),
                'pagina'  => $pagina->currentPage(),
                'paginas' => $pagina->lastPage(),
                'total'   => $pagina->total(),
            ],
            'ultimaId'  => (int) Solicitacao::where('setor_id', $setor->id)->max('id'),
        ]);
    }

    /**
     * Para os avisos: quantos estão na fila e quais pedidos chegaram depois do
     * último que esta tela já conhecia. A tela chama ao receber o evento ao
     * vivo e, por garantia, de tempos em tempos.
     */
    public function avisos(Request $request): JsonResponse
    {
        $setor = $this->setor($request);
        // Sem "depois": a tela acabou de abrir e só quer saber de onde partir.
        $depois = $request->filled('depois') ? max(0, (int) $request->query('depois')) : null;

        $novas = $depois === null ? collect() : Solicitacao::where('setor_id', $setor->id)->where('id', '>', $depois)->orderBy('id')->limit(10)
            ->get(['id', 'codigo', 'tipo', 'descricao', 'solicitante_nome', 'status'])
            ->map(fn (Solicitacao $s) => [
                'id'          => $s->id,
                'codigo'      => $s->codigo,
                'tipo'        => $s->tipo,
                'solicitante' => $s->solicitante_nome,
                'resumo'      => Str::limit(preg_replace('/\s+/u', ' ', $s->descricao), 120),
                'status'      => $s->status,
            ]);

        return response()->json([
            'setor'    => $setor->nome,
            'abertas'  => Solicitacao::where('setor_id', $setor->id)->where('status', Solicitacao::ABERTA)->count(),
            'ultimaId' => (int) Solicitacao::where('setor_id', $setor->id)->max('id'),
            'novas'    => $novas,
        ]);
    }

    /** "Estou fazendo": sai da fila, com quem está fazendo. */
    public function assumir(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetor($request, $solicitacao);
        $pessoaId = $this->pessoaDoSetor($setor, $request->input('pessoa_id'));

        return $this->mudar($solicitacao, [Solicitacao::ABERTA], [
            'status' => Solicitacao::EM_ANDAMENTO, 'pessoa_id' => $pessoaId, 'assumida_em' => now(),
        ], 'assumida', $pessoaId);
    }

    /** Outra pessoa do setor passou a fazer. */
    public function trocarPessoa(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $setor = $this->doSetor($request, $solicitacao);
        $pessoaId = $this->pessoaDoSetor($setor, $request->input('pessoa_id'));

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], ['pessoa_id' => $pessoaId], 'trocou', $pessoaId);
    }

    /** Ninguém está fazendo mais: volta para a fila. */
    public function devolver(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::ABERTA, 'pessoa_id' => null, 'assumida_em' => null,
        ], 'devolvida', $solicitacao->pessoa_id);
    }

    public function resolver(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);
        $resposta = $this->resposta($request, false);

        return $this->mudar($solicitacao, [Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::RESOLVIDA, 'resposta' => $resposta, 'concluida_em' => now(),
        ], 'resolvida', $solicitacao->pessoa_id, $resposta);
    }

    /** O setor não vai fazer: quem pediu vê o motivo. */
    public function recusar(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);
        $resposta = $this->resposta($request, true);

        return $this->mudar($solicitacao, [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO], [
            'status' => Solicitacao::RECUSADA, 'resposta' => $resposta, 'concluida_em' => now(),
        ], 'recusada', $solicitacao->pessoa_id, $resposta);
    }

    /** Resolveu cedo demais, ou recusou por engano: volta para a fila. */
    public function reabrir(Request $request, Solicitacao $solicitacao): JsonResponse
    {
        $this->doSetor($request, $solicitacao);

        return $this->mudar($solicitacao, [Solicitacao::RESOLVIDA, Solicitacao::RECUSADA], [
            'status' => Solicitacao::ABERTA, 'pessoa_id' => null, 'resposta' => null,
            'assumida_em' => null, 'concluida_em' => null,
        ], 'reaberta');
    }

    /**
     * Muda a situação só se ela ainda for uma das esperadas, na mesma consulta.
     * Se outra pessoa mudou antes, responde 409 contando o que aconteceu.
     */
    private function mudar(Solicitacao $solicitacao, array $de, array $campos, string $evento, ?int $pessoaId = null, ?string $texto = null): JsonResponse
    {
        $mudou = DB::transaction(function () use ($solicitacao, $de, $campos, $evento, $pessoaId, $texto) {
            $n = Solicitacao::whereKey($solicitacao->id)->whereIn('status', $de)
                ->update([...$campos, 'updated_at' => now()]);
            if ($n) {
                $solicitacao->registrar($evento, $pessoaId, $texto);
            }

            return $n > 0;
        });

        $atual = $solicitacao->fresh(['setor', 'pessoa:id,nome', 'eventos.pessoa:id,nome']);

        if (! $mudou) {
            return response()->json(['message' => $this->oQueAconteceu($atual), 'solicitacao' => $atual->paraSetor()], 409);
        }

        AvisoDoSetor::emitir($atual, $evento);

        return response()->json(['solicitacao' => $atual->paraSetor()]);
    }

    private function oQueAconteceu(Solicitacao $s): string
    {
        return match ($s->status) {
            Solicitacao::EM_ANDAMENTO => ($s->pessoa ? "{$s->pessoa->nome} já está fazendo este pedido." : 'Alguém do setor já está fazendo este pedido.'),
            Solicitacao::RESOLVIDA    => 'Este pedido já foi resolvido.',
            Solicitacao::RECUSADA     => 'Este pedido já foi recusado.',
            default                   => 'Este pedido voltou para a fila.',
        } . ' A lista foi atualizada.';
    }

    private function setor(Request $request): SolicitacaoSetor
    {
        return $request->attributes->get('setor');
    }

    /** Pedido de outro setor: 404, como se não existisse. */
    private function doSetor(Request $request, Solicitacao $solicitacao): SolicitacaoSetor
    {
        $setor = $this->setor($request);
        abort_unless($solicitacao->setor_id === $setor->id, 404);

        return $setor;
    }

    /**
     * Quem vai fazer. Obrigatório quando o setor tem a lista de pessoas; sem
     * lista (setor que ainda não cadastrou ninguém), o pedido anda sem nome.
     */
    private function pessoaDoSetor(SolicitacaoSetor $setor, mixed $pessoaId): ?int
    {
        if ($pessoaId === null || $pessoaId === '') {
            if ($setor->pessoas()->where('ativo', true)->exists()) {
                throw ValidationException::withMessages(['pessoa_id' => 'Escolha quem vai fazer.']);
            }

            return null;
        }

        $pessoa = $setor->pessoas()->where('ativo', true)->find((int) $pessoaId);
        if (! $pessoa) {
            throw ValidationException::withMessages(['pessoa_id' => 'Essa pessoa não está na lista do setor.']);
        }

        return $pessoa->id;
    }

    private function resposta(Request $request, bool $obrigatoria): ?string
    {
        $dados = $request->validate(
            ['resposta' => [$obrigatoria ? 'required' : 'nullable', 'string', 'max:1000']],
            ['resposta.required' => 'Diga a quem pediu por que não vai ser feito.', 'resposta.max' => 'A resposta pode ter até 1.000 caracteres.'],
        );
        $texto = trim((string) ($dados['resposta'] ?? ''));
        if ($obrigatoria && $texto === '') {
            throw ValidationException::withMessages(['resposta' => 'Diga a quem pediu por que não vai ser feito.']);
        }

        return $texto === '' ? null : $texto;
    }

    public static function dadosDoSetor(SolicitacaoSetor $setor): array
    {
        return ['id' => $setor->id, 'nome' => $setor->nome, 'slug' => $setor->slug, 'link' => $setor->linkPublico()];
    }
}
