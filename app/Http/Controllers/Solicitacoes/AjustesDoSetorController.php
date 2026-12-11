<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use App\Support\Solicitacoes\ContasDasPessoas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O que o próprio setor arruma: a lista de quem trabalha nele (para escolher
 * quem está fazendo) e os tipos de pedido do formulário. A senha não: é o
 * administrador do sistema quem troca (ver SetoresController).
 *
 * Nada se apaga: quem sai da lista fica guardado como inativo, para o
 * histórico continuar dizendo quem fez cada pedido.
 *
 * Cada pessoa da lista pode ser ligada à conta dela no sistema: ao digitar o
 * nome aparecem as contas com nome parecido (ver ContasDasPessoas). Uma conta
 * fica em um setor só, e quem sai da lista solta a conta.
 */
class AjustesDoSetorController extends Controller
{
    public function index(Request $request): Response
    {
        $setor = $this->setor($request);
        $lista = fn (HasMany $rel) => $rel->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo']);
        $item = fn (Model $x) => ['id' => $x->id, 'nome' => $x->nome, 'ativo' => (bool) $x->ativo];

        return Inertia::render('Solicitacoes/Setor/Ajustes', [
            'setor'   => PainelDoSetorController::dadosDoSetor($setor),
            'pessoas' => $lista($setor->pessoas()->with('vinculo.user:id,name,email'))
                ->map(fn (SolicitacaoPessoa $x) => $item($x) + [
                    'conta' => $x->vinculo?->user ? ContasDasPessoas::dados($x->vinculo->user) : null,
                ])->all(),
            'tipos'   => $lista($setor->tipos())->map($item)->all(),
        ]);
    }

    /** Pôr alguém na lista, já com a conta escolhida nas sugestões (opcional). */
    public function criarPessoa(Request $request): RedirectResponse
    {
        $request->validate(['user_id' => ['nullable', 'integer']]);
        $pessoas = $this->setor($request)->pessoas();

        DB::transaction(function () use ($request, $pessoas) {
            $pessoa = $this->criar($request, $pessoas, 'pessoa', 'Essa pessoa já está na lista.');
            if ($request->filled('user_id')) {
                ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id'));
            }
        });

        return back();
    }

    /** Renomear, tirar da lista ou voltar. Quem sai da lista solta a conta (ver SolicitacaoPessoa::booted). */
    public function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        DB::transaction(fn () => $this->atualizar($request, $pessoa, $this->setor($request)->pessoas(), 'Já existe alguém com esse nome na lista.'));

        return back();
    }

    /** As contas com nome parecido com o que está sendo digitado (só as que não estão em setor nenhum). */
    public function contas(Request $request): JsonResponse
    {
        return response()->json(['contas' => ContasDasPessoas::parecidas(mb_substr((string) $request->query('nome', ''), 0, 80))]);
    }

    /** Ligar alguém que já está na lista à conta dele. */
    public function vincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $this->doSetor($request, $pessoa);
        $request->validate(['user_id' => ['required', 'integer']], ['user_id.required' => 'Escolha a conta.']);
        ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id'));

        return back();
    }

    public function desvincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        $this->doSetor($request, $pessoa);
        ContasDasPessoas::desvincular($pessoa);

        return back();
    }

    public function criarTipo(Request $request): RedirectResponse
    {
        $this->criar($request, $this->setor($request)->tipos(), 'tipo', 'Esse tipo já existe.');

        return back();
    }

    public function atualizarTipo(Request $request, SolicitacaoTipo $tipo): RedirectResponse
    {
        $this->atualizar($request, $tipo, $this->setor($request)->tipos(), 'Já existe um tipo com esse nome.');

        return back();
    }

    /** Nome repetido de alguém que saiu da lista: volta para a lista, em vez de duplicar. */
    private function criar(Request $request, HasMany $relacao, string $campo, string $repetido): Model
    {
        $nome = $this->nome($request, $campo);
        $existente = (clone $relacao)->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)])->first();

        if ($existente?->ativo) {
            throw ValidationException::withMessages([$campo => $repetido]);
        }
        if ($existente) {
            $existente->update(['ativo' => true, 'nome' => $nome]);

            return $existente;
        }

        return $relacao->create(['nome' => $nome]);
    }

    private function atualizar(Request $request, Model $item, HasMany $relacao, string $repetido): void
    {
        $this->doSetor($request, $item);

        if ($request->has('ativo')) {
            $item->update(['ativo' => $request->boolean('ativo')]);
        }
        if ($request->has('nome')) {
            $nome = $this->nome($request, 'nome');
            $outro = (clone $relacao)->whereKeyNot($item->getKey())->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)])->exists();
            if ($outro) {
                throw ValidationException::withMessages(['nome' => $repetido]);
            }
            $item->update(['nome' => $nome]);
        }
    }

    private function nome(Request $request, string $campo): string
    {
        $request->validate([$campo => ['required', 'string', 'max:80']], [
            "{$campo}.required" => 'Digite o nome.',
            "{$campo}.max"      => 'O nome pode ter até 80 caracteres.',
        ]);
        $nome = trim(preg_replace('/\s+/u', ' ', (string) $request->input($campo)));
        if ($nome === '') {
            throw ValidationException::withMessages([$campo => 'Digite o nome.']);
        }

        return $nome;
    }

    private function setor(Request $request): SolicitacaoSetor
    {
        return $request->attributes->get('setor');
    }

    /** Pessoa ou tipo de outro setor: 404, como se não existisse. */
    private function doSetor(Request $request, Model $item): void
    {
        abort_unless((int) $item->setor_id === $this->setor($request)->id, 404);
    }
}
