<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use App\Models\SolicitacaoTipo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'pessoas' => $lista($setor->pessoas()),
            'tipos'   => $lista($setor->tipos()),
        ]);
    }

    public function criarPessoa(Request $request): RedirectResponse
    {
        return $this->criar($request, $this->setor($request)->pessoas(), 'pessoa', 'Essa pessoa já está na lista.');
    }

    public function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): RedirectResponse
    {
        return $this->atualizar($request, $pessoa, $this->setor($request)->pessoas(), 'Já existe alguém com esse nome na lista.');
    }

    public function criarTipo(Request $request): RedirectResponse
    {
        return $this->criar($request, $this->setor($request)->tipos(), 'tipo', 'Esse tipo já existe.');
    }

    public function atualizarTipo(Request $request, SolicitacaoTipo $tipo): RedirectResponse
    {
        return $this->atualizar($request, $tipo, $this->setor($request)->tipos(), 'Já existe um tipo com esse nome.');
    }

    /** Nome repetido de alguém que saiu da lista: volta para a lista, em vez de duplicar. */
    private function criar(Request $request, HasMany $relacao, string $campo, string $repetido): RedirectResponse
    {
        $nome = $this->nome($request, $campo);
        $existente = (clone $relacao)->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)])->first();

        if ($existente?->ativo) {
            throw ValidationException::withMessages([$campo => $repetido]);
        }
        if ($existente) {
            $existente->update(['ativo' => true, 'nome' => $nome]);
        } else {
            $relacao->create(['nome' => $nome]);
        }

        return back();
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
