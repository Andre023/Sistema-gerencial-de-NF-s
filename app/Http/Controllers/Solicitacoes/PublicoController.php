<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisoDoSetor;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\ConversaDoPedido;
use App\Support\Solicitacoes\EscolhasDoPedido;
use App\Support\Solicitacoes\FeitosPeloSetor;
use App\Support\Solicitacoes\FormatoDoErp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * O lado de quem pede: abre sem login.
 *
 * Tipo de pedido com o formato do ERP (ex.: "Acerto de estoque"): a descrição
 * é a lista de itens, código;quantidade, e sai completada com zeros no tamanho
 * do ERP (ver FormatoDoErp).
 *
 * Quem pede diz o nome, o que precisa e a prioridade, e recebe um link com um
 * código sorteado para acompanhar. Pode escolher, na lista do setor, a pessoa
 * que precisa atender (por isso os nomes da lista aparecem no formulário).
 * Escolhe também as lojas do pedido (uma, várias ou todas), pelo número, do
 * cadastro de lojas das Solicitações (Solicitações › Lojas).
 * Nada aqui mostra a fila do setor, nem quem está fazendo o pedido.
 *
 * Defesas, as mesmas da ficha pública: campo-isca contra robôs e limite de
 * envios no middleware. O IP não é guardado.
 */
class PublicoController extends Controller
{
    public function setores(): Response
    {
        return Inertia::render('Solicitacoes/Publico/Setores', [
            'setores' => SolicitacaoSetor::where('ativo', true)->orderBy('nome')->get(['nome', 'slug'])
                ->map(fn ($s) => ['nome' => $s->nome, 'slug' => $s->slug]),
        ]);
    }

    public function formulario(Request $request, string $slug): Response
    {
        return Inertia::render('Solicitacoes/Publico/Formulario', self::dadosDoFormulario($request, $this->setorAtivo($slug)));
    }

    /** O que o formulário do pedido precisa: aqui e no "Novo pedido" da tela de Solicitações. */
    public static function dadosDoFormulario(Request $request, SolicitacaoSetor $setor): array
    {
        $conta = $request->user();

        return [
            'setor' => ['nome' => $setor->nome, 'slug' => $setor->slug],
            'tipos' => $setor->tiposAtivos(),
            'pessoas' => $setor->pessoasAtivas(),
            'lojas' => EscolhasDoPedido::lojasAtivas(),
            'conta' => $conta ? ['nome' => $conta->name] : null,
            // No computador conectado com a senha de um setor: "Quem está pedindo?".
            'origem' => FeitosPeloSetor::paraOFormulario($request),
        ];
    }

    public function enviar(Request $request, string $slug): RedirectResponse
    {
        $setor = $this->setorAtivo($slug);

        // Campo-isca: invisível para pessoas; robô que preenche "consegue" enviar e nada é gravado.
        if (trim((string) $request->input('website', '')) !== '') {
            return redirect()->route('solicitacoes.publico.formulario', $setor->slug);
        }

        // Tipo com o formato do ERP: a descrição é a lista de itens, que pode ser maior.
        $doErp = EscolhasDoPedido::tipoDoErp($setor, $request->input('tipo'));
        $maximo = $doErp ? FormatoDoErp::MAX_TEXTO : 2000;

        $dados = $request->validate([
            'nome'       => ['required', 'string', 'max:80'],
            'descricao'  => ['required', 'string', 'max:' . $maximo],
            'prioridade' => ['nullable', 'string', 'in:' . implode(',', Solicitacao::PRIORIDADES)],
        ], [
            'nome.required'      => 'Diga o seu nome.',
            'nome.max'           => 'O nome pode ter até 80 caracteres.',
            'descricao.required' => 'Conte o que você precisa.',
            'descricao.max'      => 'A descrição pode ter até ' . number_format($maximo, 0, ',', '.') . ' caracteres.',
            'prioridade.in'      => 'Escolha a prioridade.',
        ]);

        $nome = trim(preg_replace('/\s+/u', ' ', $dados['nome']));
        $descricao = trim($dados['descricao']);
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Diga o seu nome.']);
        }
        if ($descricao === '') {
            throw ValidationException::withMessages(['descricao' => 'Conte o que você precisa.']);
        }

        [$tipoId, $tipoNome] = EscolhasDoPedido::tipo($setor, $request->input('tipo'));
        if ($doErp) {
            // 7891234567890;12,5 → 07891234567890;0000012.500, uma linha por item.
            $descricao = FormatoDoErp::descricaoOuErro($descricao);
        }
        // Acerto de estoque (tipo do ERP) é sempre urgente: o formulário nem mostra a prioridade.
        $prioridade = $doErp ? Solicitacao::PRIORIDADE_DO_ERP : ($dados['prioridade'] ?? Solicitacao::PRIORIDADE_PADRAO);
        $pessoaId = EscolhasDoPedido::pessoa($setor, $request->input('pessoa_id'));
        // As lojas vêm pelo número (`lojas_numeros`). Tela aberta antes desta versão
        // (sem o campo, ou com o `lojas` antigo, que levava o id da loja da Padaria):
        // o pedido vai sem loja e quem já tinha escrito não perde o texto. A tela
        // nova sempre manda o campo, mesmo vazio.
        $lojas = $request->exists('lojas_numeros') ? EscolhasDoPedido::lojas($request->input('lojas_numeros')) : null;
        $conta = $request->user();
        // De que setor (e de quem dele) vem o pedido: a lista "Feitos pelo setor".
        $origem = FeitosPeloSetor::origemAoPedir($request);

        $solicitacao = DB::transaction(function () use ($setor, $tipoId, $tipoNome, $descricao, $nome, $conta, $prioridade, $pessoaId, $lojas, $origem) {
            $s = Solicitacao::create([
                'codigo'              => Solicitacao::novoCodigo(),
                'setor_id'            => $setor->id,
                'tipo_id'             => $tipoId,
                'tipo'                => $tipoNome,
                'descricao'           => $descricao,
                'solicitante_nome'    => $nome,
                'solicitante_user_id' => $conta?->id,
                'status'              => Solicitacao::ABERTA,
            ]);
            $s->detalhe()->create(['prioridade' => $prioridade, 'pessoa_id' => $pessoaId]);
            if ($lojas !== null) {
                $s->lojas()->create($lojas);
            }
            if ($origem !== null) {
                $s->origem()->create($origem);
            }
            $s->registrar('criada');

            return $s;
        });

        AvisoDoSetor::emitir($solicitacao, 'criada');
        AvisosDaConta::emitir($solicitacao->load('detalhe'));

        // Do "Novo pedido" da tela de Solicitações (com a conta): volta para a lista,
        // com o pedido novo aberto (18/12/2026: tudo numa tela só).
        if ($conta && $request->boolean('voltar_para_lista')) {
            return redirect()->route('solicitacoes.index', ['abrir' => $solicitacao->codigo, 'novo' => 1])
                ->with('sucesso', 'Pedido enviado para ' . $setor->nome . '. Ele aparece aqui, e você recebe um aviso a cada mudança.');
        }

        // "Pedido enviado, guarde o link": só na primeira vez que a página abre.
        return redirect()->route('solicitacoes.publico.acompanhar', $solicitacao->codigo)
            ->with('solicitacao_nova', $solicitacao->codigo);
    }

    public function acompanhar(Request $request, string $codigo): HttpResponse
    {
        $solicitacao = Solicitacao::with(['setor', 'detalhe.pessoa:id,nome', 'lojas'])->where('codigo', Solicitacao::normalizarCodigo($codigo))->first();

        if (! $solicitacao) {
            return Inertia::render('Solicitacoes/Publico/Buscar', ['naoEncontrado' => Str::limit($codigo, 20, '')])
                ->toResponse($request)->setStatusCode(404);
        }

        return Inertia::render('Solicitacoes/Publico/Acompanhar', [
            'solicitacao' => $solicitacao->paraPublico(),
            'nova'        => $request->session()->get('solicitacao_nova') === $solicitacao->codigo,
            // Os comentários e quem vai escrever (a tela também confere sozinha, ver ConversaDoPedido).
            'conversa'    => [
                'comentarios' => ConversaDoPedido::lista($solicitacao, 'publica'),
                'voz'         => ConversaDoPedido::vozDeQuemPediu($request, $solicitacao),
            ],
        ])->toResponse($request);
    }

    /**
     * "Desfazer o pedido": quem pediu tira o pedido enquanto ninguém do setor
     * marcou "Estou fazendo" (pedido de 14/12/2026). Pedido enviado não se
     * edita: errou, desfaz e pede de novo. Depois que alguém pegou, só o setor
     * (recusando) ou o administrador.
     *
     * O código é a chave, como na página do pedido: quem tem o link é quem
     * pediu. O pedido sai do banco com o histórico (como na exclusão do
     * administrador) e o que ele era fica no log. A trava da linha impede que
     * alguém do setor pegue o pedido no mesmo instante em que ele é desfeito.
     * `voltar=lista`: veio de "Feitos por mim", volta para lá.
     */
    public function desfazer(Request $request, string $codigo): RedirectResponse
    {
        $codigo = Solicitacao::normalizarCodigo($codigo);

        [$solicitacao, $desfeito] = DB::transaction(function () use ($codigo) {
            $s = Solicitacao::where('codigo', $codigo)->lockForUpdate()->first();
            abort_unless($s, 404);
            if ($s->status !== Solicitacao::ABERTA || $s->pessoa_id !== null) {
                return [$s, false];
            }
            $s->loadMissing(['setor:id,nome,slug,ativo', 'detalhe', 'lojas']);
            $s->apagar();

            return [$s, true];
        });

        if (! $desfeito) {
            throw ValidationException::withMessages([
                'desfazer' => 'Alguém do setor já começou a fazer este pedido: não dá mais para desfazer. Se precisar, fale com o setor.',
            ]);
        }

        Log::info('Solicitação desfeita por quem pediu', [
            'conta'       => $request->user()?->id,
            'codigo'      => $solicitacao->codigo,
            'setor'       => $solicitacao->setor?->nome,
            'tipo'        => $solicitacao->tipo,
            'lojas'       => $solicitacao->lojas?->texto(),
            'solicitante' => $solicitacao->solicitante_nome,
            'descricao'   => Str::limit($solicitacao->descricao, 300),
            'criada_em'   => $solicitacao->created_at?->toIso8601String(),
        ]);
        AvisoDoSetor::emitir($solicitacao, 'desfeita');

        $aviso = 'Pedido ' . Solicitacao::codigoLegivel($solicitacao->codigo) . ' desfeito: saiu da fila do setor.';
        if ($request->input('voltar') === 'lista') {
            return back()->with('sucesso', $aviso);
        }

        return $solicitacao->setor?->ativo
            ? redirect()->route('solicitacoes.publico.formulario', $solicitacao->setor->slug)->with('sucesso', $aviso . ' Se precisar, faça um novo pedido.')
            : redirect()->route('solicitacoes.publico.buscar')->with('sucesso', $aviso);
    }

    /** "Acompanhar um pedido": digita o código, ou vê os pedidos feitos neste aparelho. */
    public function buscar(Request $request): HttpResponse
    {
        $digitado = (string) $request->query('codigo', '');
        $codigo = Solicitacao::normalizarCodigo($digitado);

        if ($codigo !== '' && Solicitacao::where('codigo', $codigo)->exists()) {
            return redirect()->route('solicitacoes.publico.acompanhar', $codigo);
        }

        return Inertia::render('Solicitacoes/Publico/Buscar', [
            'naoEncontrado' => $codigo !== '' ? Str::limit($digitado, 20, '') : null,
        ])->toResponse($request);
    }

    /**
     * A situação dos pedidos que este aparelho guardou (o navegador lembra os
     * códigos). Só devolve o que o código já mostraria na página dele.
     */
    public function situacoes(Request $request): JsonResponse
    {
        $codigos = collect((array) $request->input('codigos', []))
            ->filter(fn ($c) => is_string($c))
            ->map(fn ($c) => Solicitacao::normalizarCodigo($c))
            ->filter()->unique()->take(30)->values();

        $lista = Solicitacao::with(['setor:id,nome,slug', 'detalhe.pessoa:id,nome', 'lojas'])->whereIn('codigo', $codigos)->orderByDesc('id')->get()
            ->map(fn (Solicitacao $s) => [
                ...collect($s->paraPublico())->only(['codigo', 'codigoLegivel', 'setor', 'tipo', 'status', 'prioridade', 'criadaEm', 'concluidaEm'])->all(),
                'resumo' => Str::limit($s->descricao, 90),
            ]);

        return response()->json(['solicitacoes' => $lista]);
    }

    private function setorAtivo(string $slug): SolicitacaoSetor
    {
        return SolicitacaoSetor::where('slug', $slug)->where('ativo', true)->firstOrFail();
    }
}
