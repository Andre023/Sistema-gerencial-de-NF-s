<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\AvisoDoSetor;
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
 * Quem pede diz só o nome e o que precisa, e recebe um link com um código
 * sorteado para acompanhar. Nada aqui mostra a fila do setor, nem quem está
 * fazendo o pedido.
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

        $dados = $request->validate([
            'nome'      => ['required', 'string', 'max:80'],
            'descricao' => ['required', 'string', 'max:2000'],
        ], [
            'nome.required'      => 'Diga o seu nome.',
            'nome.max'           => 'O nome pode ter até 80 caracteres.',
            'descricao.required' => 'Conte o que você precisa.',
            'descricao.max'      => 'A descrição pode ter até 2.000 caracteres.',
        ]);

        $nome = trim(preg_replace('/\s+/u', ' ', $dados['nome']));
        $descricao = trim($dados['descricao']);
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Diga o seu nome.']);
        }
        if ($descricao === '') {
            throw ValidationException::withMessages(['descricao' => 'Conte o que você precisa.']);
        }

        $tipo = $request->input('tipo');
        [$tipoId, $tipoNome] = $this->tipoEscolhido($setor, is_scalar($tipo) ? (string) $tipo : null);
        $conta = $request->user();

        $solicitacao = DB::transaction(function () use ($setor, $tipoId, $tipoNome, $descricao, $nome, $conta) {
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
            $s->registrar('criada');

            return $s;
        });

        AvisoDoSetor::emitir($solicitacao, 'criada');

        // "Pedido enviado, guarde o link": só na primeira vez que a página abre.
        return redirect()->route('solicitacoes.publico.acompanhar', $solicitacao->codigo)
            ->with('solicitacao_nova', $solicitacao->codigo);
    }

    public function acompanhar(Request $request, string $codigo): HttpResponse
    {
        $solicitacao = Solicitacao::with('setor')->where('codigo', Solicitacao::normalizarCodigo($codigo))->first();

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

        $lista = Solicitacao::with('setor:id,nome,slug')->whereIn('codigo', $codigos)->orderByDesc('id')->get()
            ->map(fn (Solicitacao $s) => [
                ...collect($s->paraPublico())->only(['codigo', 'codigoLegivel', 'setor', 'tipo', 'status', 'criadaEm', 'concluidaEm'])->all(),
                'resumo' => Str::limit($s->descricao, 90),
            ]);

        return response()->json(['solicitacoes' => $lista]);
    }

    private function setorAtivo(string $slug): SolicitacaoSetor
    {
        return SolicitacaoSetor::where('slug', $slug)->where('ativo', true)->firstOrFail();
    }

    /** O tipo escolhido no formulário: um dos tipos do setor, ou "outro" (sem tipo). */
    private function tipoEscolhido(SolicitacaoSetor $setor, ?string $valor): array
    {
        $tipos = $setor->tipos()->where('ativo', true)->pluck('nome', 'id');
        if ($tipos->isEmpty() || $valor === 'outro') {
            return [null, null];
        }
        if ($valor === null || $valor === '' || ! $tipos->has((int) $valor)) {
            throw ValidationException::withMessages(['tipo' => 'Escolha o tipo do pedido.']);
        }

        return [(int) $valor, $tipos[(int) $valor]];
    }
}
