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
        $lista = fn (HasMany $rel) => $rel->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo'])
            ->map(fn ($x) => ['id' => $x->id, 'nome' => $x->nome, 'ativo' => (bool) $x->ativo])->all();

        return Inertia::render('Solicitacoes/Setor/Ajustes', [
            'setor'   => PainelDoSetorController::dadosDoSetor($setor),
            'pessoas' => $setor->pessoas()->with('vinculo.user:id,name,email')->orderByDesc('ativo')->orderBy('nome')->get()
                ->map(fn (SolicitacaoPessoa $x) => [
                    'id'    => $x->id,
                    'nome'  => $x->nome,
                    'ativo' => (bool) $x->ativo,
                    'conta' => $x->vinculo?->user ? ContasDasPessoas::dados($x->vinculo->user) : null,
                ])->all(),
            'tipos'   => $lista($setor->tipos()),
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

    /** Renomear, tirar da lista ou voltar. Quem sai da lista solta a conta, que pode entrar em outro setor. */
    public function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        return DB::transaction(function () use ($request, $pessoa) {
            $resposta = $this->atualizar($request, $pessoa, $this->setor($request)->pessoas(), 'Já existe alguém com esse nome na lista.');
            if (! $pessoa->ativo) {
                ContasDasPessoas::desvincular($pessoa);
            }

            return $resposta;
        });
    }

    /** As contas com nome parecido com o que está sendo digitado (só as que não estão em setor nenhum). */
    public function contas(Request $request): JsonResponse
    {
        return response()->json(['contas' => ContasDasPessoas::parecidas(mb_substr((string) $request->query('nome', ''), 0, 80))]);
    }

    /** Ligar alguém que já está na lista à conta dele. */
    public function vincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        abort_unless((int) $pessoa->setor_id === $this->setor($request)->id, 404);
        $request->validate(['user_id' => ['required', 'integer']], ['user_id.required' => 'Escolha a conta.']);
        if (! $pessoa->ativo) {
            throw ValidationException::withMessages(['user_id' => 'Volte a pessoa para a lista antes de ligar a conta.']);
        }

        DB::transaction(fn () => ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id')));

        return back();
    }

    public function desvincularConta(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        abort_unless((int) $pessoa->setor_id === $this->setor($request)->id, 404);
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
        return $this->atualizar($request, $tipo, $this->setor($request)->tipos(), 'Já existe um tipo com esse nome.');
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

    private function atualizar(Request $request, Model $item, HasMany $relacao, string $repetido): RedirectResponse
    {
        abort_unless((int) $item->setor_id === $this->setor($request)->id, 404);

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

        return back();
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
}
