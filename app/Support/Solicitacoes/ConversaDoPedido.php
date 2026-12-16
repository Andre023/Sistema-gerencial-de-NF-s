<?php

namespace App\Support\Solicitacoes;

use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoComentario;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * A conversa no pedido (pedido do Samuell, 16/12/2026): quem pediu, o setor e
 * o administrador comentam no próprio pedido para resolver o que faltar. Dá
 * para comentar em qualquer situação, até depois de resolvido ou recusado
 * ("chegou só metade"); o comentário não muda a situação do pedido.
 *
 * Quem escreve, em cada tela:
 *
 *   • página do pedido (/acompanhar/…), "Feitos por mim" e "Feitos pelo
 *     setor": QUEM PEDIU. No computador do setor que fez o pedido, diz qual
 *     pessoa do setor está escrevendo; com a conta do sistema, vale o nome da
 *     conta; sem conta, a pessoa diz o nome. Quem é do setor que ATENDE o
 *     pedido só lê ali: responde pela fila (para não falar como quem pediu);
 *   • fila do setor: o SETOR, dizendo qual pessoa do setor está escrevendo;
 *   • "Para mim" e "Fila do setor" na conta de quem está no setor: o SETOR,
 *     com a pessoa ligada à conta;
 *   • Todas as solicitações: o ADMINISTRADOR, com o nome da conta.
 *
 * Avisos (sempre do lado de lá, nunca a si mesmo):
 *
 *   • o setor ou o administrador escreveu → quem pediu: o comentário deixa uma
 *     linha "comentario" no histórico do pedido e vai pelo mesmo caminho das
 *     outras mudanças (ver NovidadesDoPedido);
 *   • quem pediu ou o administrador escreveu → o setor: os computadores com a
 *     senha do setor e a conta de quem está fazendo o pedido; se ninguém pegou
 *     ainda, a pessoa escolhida por quem pediu, ou todos do setor (como num
 *     pedido novo). Ver avisosDoSetor e avisosDaConta.
 */
class ConversaDoPedido
{
    public const MAX_TEXTO = 1000;

    /** O navegador que ficou fechado mais que isto não recebe o aviso dos comentários de antes. */
    public const DIAS = 3;

    /** No máximo tantos comentários por conferência dos avisos. */
    public const MAXIMO = 10;

    // ─── A conversa na tela ──────────────────────────────────────────────────

    /** Os comentários do pedido, como `visao` vê ('publica' para quem pediu, 'setor' para o setor e o administrador). */
    public static function lista(Solicitacao $s, string $visao): array
    {
        $setorNome = $s->setor?->nome;

        return $s->comentarios()->get()
            ->map(fn (SolicitacaoComentario $c) => $c->paraTela($visao, $setorNome))->all();
    }

    // ─── Quem está escrevendo ─────────────────────────────────────────────────

    /**
     * Quem escreve como QUEM PEDIU nesta tela (página do pedido, "Feitos por
     * mim", "Feitos pelo setor"). `pode` falso: quem está aqui é do setor que
     * atende o pedido e responde pela fila.
     */
    public static function vozDeQuemPediu(Request $request, Solicitacao $s): array
    {
        $setorAqui = SessaoDoSetor::atual($request);
        $conta = $request->user();

        // O computador do setor que FEZ o pedido: diz qual pessoa do setor está escrevendo.
        if ($setorAqui && FeitosPeloSetor::consulta($setorAqui)->whereKey($s->id)->exists()) {
            return self::vozDoComputadorDoSetor($setorAqui, $conta, SolicitacaoComentario::QUEM_PEDIU);
        }

        if ($conta && (int) $s->solicitante_user_id === (int) $conta->id) {
            return self::vozDaConta($conta, SolicitacaoComentario::QUEM_PEDIU);
        }

        $daConta = AvisosDaConta::resumo($conta);
        if (($setorAqui && $setorAqui->id === $s->setor_id) || ($daConta && (int) $daConta['setorId'] === (int) $s->setor_id)) {
            return [
                'pode'   => false,
                'lado'   => SolicitacaoComentario::QUEM_PEDIU,
                'motivo' => 'Você é do setor ' . ($s->setor?->nome ?? '') . ', que atende este pedido. Para responder, abra o pedido na fila do setor.',
                'link'   => $setorAqui && $setorAqui->id === $s->setor_id
                    ? route('solicitacoes.setor.painel', ['aba' => 'todas', 'busca' => $s->codigo, 'abrir' => $s->codigo])
                    : route('solicitacoes.index', ['ver' => 'fila', 'aba' => 'todas', 'busca' => $s->codigo, 'abrir' => $s->codigo]),
            ];
        }

        if ($conta) {
            return self::vozDaConta($conta, SolicitacaoComentario::QUEM_PEDIU);
        }

        // Sem conta: a pessoa diz o nome (começa com o nome de quem fez o pedido).
        return ['pode' => true, 'lado' => SolicitacaoComentario::QUEM_PEDIU, 'pergunta' => 'nome', 'nome' => $s->solicitante_nome];
    }

    /** Na fila do setor: o setor escreve, dizendo qual pessoa está escrevendo. */
    public static function vozNoSetor(SolicitacaoSetor $setor, ?User $conta): array
    {
        return self::vozDoComputadorDoSetor($setor, $conta, SolicitacaoComentario::SETOR);
    }

    /** Na conta de quem está no setor que atende ("Para mim" e "Fila do setor"). */
    public static function vozDaContaNoSetor(User $conta): array
    {
        $resumo = AvisosDaConta::resumo($conta);
        $pessoa = $resumo ? SolicitacaoPessoa::find($resumo['pessoaId']) : null;

        return [
            'pode'     => (bool) $pessoa,
            'lado'     => SolicitacaoComentario::SETOR,
            'pergunta' => null,
            'nome'     => $pessoa?->nome ?? $conta->name,
            'pessoaId' => $pessoa?->id,
            'setor'    => $resumo['setorNome'] ?? null,
        ];
    }

    public static function vozDoAdmin(User $conta): array
    {
        return self::vozDaConta($conta, SolicitacaoComentario::ADMIN);
    }

    private static function vozDaConta(User $conta, string $lado): array
    {
        return ['pode' => true, 'lado' => $lado, 'pergunta' => null, 'nome' => $conta->name];
    }

    /**
     * Computador com a senha do setor: "Quem está escrevendo?" entre as pessoas
     * do setor. Com a conta de alguém do setor aberta junto, ela já vem marcada.
     * Setor sem a lista de pessoas: escreve com o nome do setor.
     */
    private static function vozDoComputadorDoSetor(SolicitacaoSetor $setor, ?User $conta, string $lado): array
    {
        $pessoas = $setor->pessoasAtivas();
        if ($pessoas === []) {
            return ['pode' => true, 'lado' => $lado, 'pergunta' => null, 'nome' => $setor->nome, 'setorId' => $setor->id, 'setor' => $setor->nome];
        }

        $daConta = AvisosDaConta::resumo($conta);

        return [
            'pode'     => true,
            'lado'     => $lado,
            'pergunta' => 'pessoa',
            'pessoas'  => $pessoas,
            'setorId'  => $setor->id,
            'setor'    => $setor->nome,
            'eu'       => $daConta && (int) $daConta['setorId'] === (int) $setor->id ? (int) $daConta['pessoaId'] : null,
        ];
    }

    /**
     * De quem é o comentário que está sendo enviado, conforme a voz da tela:
     * ['lado', 'nome', 'pessoa_id', 'user_id']. A pessoa escolhida (computador do
     * setor) e o nome digitado (sem conta) são conferidos aqui.
     */
    public static function autor(Request $request, array $voz): array
    {
        if (! $voz['pode']) {
            throw new HttpException(403, $voz['motivo'] ?? 'Você não pode comentar neste pedido por aqui.');
        }

        $autor = [
            'lado'      => $voz['lado'],
            'nome'      => $voz['nome'] ?? '',
            // Conta de quem está no setor: a pessoa da lista ligada à conta.
            'pessoa_id' => $voz['pessoaId'] ?? null,
            'user_id'   => $request->user()?->id,
        ];

        if (($voz['pergunta'] ?? null) === 'pessoa') {
            $valor = $request->input('pessoa_id');
            if ($valor === null || $valor === '') {
                throw ValidationException::withMessages(['pessoa_id' => 'Escolha quem está escrevendo.']);
            }
            $setor = SolicitacaoSetor::find($voz['setorId'] ?? 0);
            $pessoa = is_scalar($valor) ? $setor?->pessoas()->where('ativo', true)->find((int) $valor) : null;
            if (! $pessoa) {
                throw ValidationException::withMessages(['pessoa_id' => 'Essa pessoa não está mais na lista do setor. Escolha de novo.']);
            }
            $autor['nome'] = $pessoa->nome;
            $autor['pessoa_id'] = $pessoa->id;
        } elseif (($voz['pergunta'] ?? null) === 'nome') {
            $dados = $request->validate(['nome' => ['required', 'string', 'max:80']], [
                'nome.required' => 'Diga o seu nome.',
                'nome.max'      => 'O nome pode ter até 80 caracteres.',
            ]);
            $nome = trim(preg_replace('/\s+/u', ' ', $dados['nome']));
            if ($nome === '') {
                throw ValidationException::withMessages(['nome' => 'Diga o seu nome.']);
            }
            $autor['nome'] = $nome;
        }

        $autor['nome'] = Str::limit($autor['nome'] !== '' ? $autor['nome'] : 'Sem nome', 80, '');

        return $autor;
    }

    /** O texto do comentário: obrigatório, até MAX_TEXTO caracteres. */
    public static function texto(Request $request): string
    {
        $dados = $request->validate(['texto' => ['required', 'string', 'max:' . self::MAX_TEXTO]], [
            'texto.required' => 'Escreva o comentário.',
            'texto.max'      => 'O comentário pode ter até ' . number_format(self::MAX_TEXTO, 0, ',', '.') . ' caracteres.',
        ]);
        $texto = trim($dados['texto']);
        if ($texto === '') {
            throw ValidationException::withMessages(['texto' => 'Escreva o comentário.']);
        }

        return $texto;
    }

    // ─── Gravar e avisar ─────────────────────────────────────────────────────

    public static function comentar(Solicitacao $s, array $autor, string $texto): SolicitacaoComentario
    {
        $comentario = DB::transaction(function () use ($s, $autor, $texto) {
            $c = $s->comentarios()->create([...$autor, 'texto' => $texto]);
            // O setor ou o administrador escreveu: a linha no histórico leva o aviso a quem pediu.
            if ($autor['lado'] !== SolicitacaoComentario::QUEM_PEDIU) {
                $s->registrar('comentario', $autor['lado'] === SolicitacaoComentario::SETOR ? $autor['pessoa_id'] : null);
            }

            return $c;
        });

        // A fila do setor aberta recarrega (o número de comentários do cartão) e confere os avisos.
        AvisoDoSetor::emitir($s, 'comentario');

        if ($autor['lado'] !== SolicitacaoComentario::QUEM_PEDIU) {
            NovidadesDoPedido::emitir($s, $autor['user_id']);
        }
        if ($autor['lado'] !== SolicitacaoComentario::SETOR) {
            self::avisarContasDoSetor($s, $autor['user_id']);
        }

        return $comentario;
    }

    /** As contas do setor que recebem o aviso do comentário: as de contasDoComentario, menos quem escreveu. */
    private static function avisarContasDoSetor(Solicitacao $s, ?int $quemEscreveu): void
    {
        try {
            $contas = array_values(array_filter(self::contasDoComentario($s), fn (int $id) => $id !== $quemEscreveu));
            if ($contas !== []) {
                // O mesmo evento do pedido novo: a tela da conta só confere os avisos (ver AvisosDaConta).
                event(new SolicitacaoParaVoce($contas, $s->id));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Quem do setor fica sabendo do comentário de quem pediu: a conta de quem
     * está fazendo o pedido; se ninguém pegou ainda, a da pessoa escolhida por
     * quem pediu, ou as de todos do setor.
     *
     * @return list<int>
     */
    public static function contasDoComentario(Solicitacao $s): array
    {
        $pessoa = $s->pessoa_id ?? $s->detalhe()->value('pessoa_id');

        return SolicitacaoPessoaConta::query()
            ->whereNotNull('user_id')
            ->whereHas('pessoa', fn ($q) => $q->where('ativo', true)->where('setor_id', $s->setor_id)
                ->when($pessoa, fn ($p) => $p->whereKey($pessoa)))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    // ─── Os avisos para o setor ──────────────────────────────────────────────

    /**
     * Para os computadores com a senha do setor: os comentários de quem pediu
     * e do administrador nos pedidos do setor, depois do último que a tela
     * conhecia. Sem `depois`, a tela acabou de abrir e só quer saber de onde
     * partir. `$quemEsta`: a conta aberta junto (não recebe o próprio comentário).
     */
    public static function avisosDoSetor(SolicitacaoSetor $setor, ?int $depois, ?int $quemEsta): array
    {
        $doSetor = fn () => SolicitacaoComentario::query()
            ->whereHas('solicitacao', fn (Builder $q) => $q->where('setor_id', $setor->id));

        return [
            'ultimoComentario' => (int) $doSetor()->max('id'),
            'comentarios'      => $depois === null ? [] : self::paraOAviso($doSetor(), $depois, $quemEsta),
        ];
    }

    /**
     * Para a conta de quem está no setor: os comentários de quem pediu e do
     * administrador nos pedidos que esta pessoa está fazendo, nos que quem
     * pediu escolheu para ela (ainda sem ninguém fazendo) e nos que ninguém
     * pegou nem foi escolhido.
     */
    public static function avisosDaConta(array $resumo, User $conta, ?int $depois): array
    {
        $eu = (int) $resumo['pessoaId'];
        $meus = fn () => SolicitacaoComentario::query()->whereHas('solicitacao', fn (Builder $q) => $q
            ->where('setor_id', $resumo['setorId'])
            ->where(fn (Builder $w) => $w
                ->where('pessoa_id', $eu)
                ->orWhere(fn (Builder $n) => $n->whereNull('pessoa_id')->where(fn (Builder $d) => $d
                    ->whereHas('detalhe', fn (Builder $x) => $x->where('pessoa_id', $eu))
                    ->orWhereDoesntHave('detalhe', fn (Builder $x) => $x->whereNotNull('pessoa_id'))))));

        return [
            'ultimoComentario' => (int) $meus()->max('id'),
            'comentarios'      => $depois === null ? [] : self::paraOAviso($meus(), $depois, $conta->id),
        ];
    }

    /** O cartão do aviso: o pedido (como no aviso de pedido novo) e o comentário, como o setor vê. */
    private static function paraOAviso(Builder $consulta, int $depois, ?int $quemEsta): array
    {
        return $consulta
            ->with(['solicitacao' => fn ($q) => $q->with(['setor:id,nome', 'detalhe.pessoa:id,nome', 'lojas'])])
            ->whereIn('lado', [SolicitacaoComentario::QUEM_PEDIU, SolicitacaoComentario::ADMIN])
            ->where('id', '>', $depois)
            ->where('created_at', '>=', now()->subDays(self::DIAS))
            ->when($quemEsta, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('user_id')->orWhere('user_id', '!=', $quemEsta)))
            ->orderByDesc('id')->limit(self::MAXIMO)->get()
            ->filter(fn (SolicitacaoComentario $c) => $c->solicitacao !== null)
            ->map(fn (SolicitacaoComentario $c) => [
                ...$c->solicitacao->paraAviso(),
                'codigoLegivel' => Solicitacao::codigoLegivel($c->solicitacao->codigo),
                'comentario'    => [...$c->paraTela('setor', $c->solicitacao->setor?->nome), 'texto' => Str::limit($c->texto, 300)],
            ])
            ->values()->all();
    }
}
