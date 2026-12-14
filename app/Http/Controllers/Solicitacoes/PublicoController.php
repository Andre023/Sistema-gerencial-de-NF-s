<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisoDoSetor;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\EscolhasDoPedido;
use App\Support\Solicitacoes\FormatoDoErp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $setor = $this->setorAtivo($slug);
        $conta = $request->user();

        return Inertia::render('Solicitacoes/Publico/Formulario', [
            'setor' => ['nome' => $setor->nome, 'slug' => $setor->slug],
            'tipos' => $setor->tiposAtivos(),
            'pessoas' => $setor->pessoasAtivas(),
            'conta' => $conta ? ['nome' => $conta->name] : null,
        ]);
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
        $prioridade = $dados['prioridade'] ?? Solicitacao::PRIORIDADE_PADRAO;
        $pessoaId = EscolhasDoPedido::pessoa($setor, $request->input('pessoa_id'));
        $conta = $request->user();

        $solicitacao = DB::transaction(function () use ($setor, $tipoId, $tipoNome, $descricao, $nome, $conta, $prioridade, $pessoaId) {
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
            $s->registrar('criada');

            return $s;
        });

        AvisoDoSetor::emitir($solicitacao, 'criada');
        AvisosDaConta::emitir($solicitacao->load('detalhe'));

        // "Pedido enviado, guarde o link": só na primeira vez que a página abre.
        return redirect()->route('solicitacoes.publico.acompanhar', $solicitacao->codigo)
            ->with('solicitacao_nova', $solicitacao->codigo);
    }

    public function acompanhar(Request $request, string $codigo): HttpResponse
    {
        $solicitacao = Solicitacao::with(['setor', 'detalhe.pessoa:id,nome'])->where('codigo', Solicitacao::normalizarCodigo($codigo))->first();

        if (! $solicitacao) {
            return Inertia::render('Solicitacoes/Publico/Buscar', ['naoEncontrado' => Str::limit($codigo, 20, '')])
                ->toResponse($request)->setStatusCode(404);
        }

        return Inertia::render('Solicitacoes/Publico/Acompanhar', [
            'solicitacao' => $solicitacao->paraPublico(),
            'nova'        => $request->session()->get('solicitacao_nova') === $solicitacao->codigo,
        ])->toResponse($request);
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

        $lista = Solicitacao::with(['setor:id,nome,slug', 'detalhe.pessoa:id,nome'])->whereIn('codigo', $codigos)->orderByDesc('id')->get()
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
