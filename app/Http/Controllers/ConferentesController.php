<?php

namespace App\Http\Controllers;

use App\Models\ChegadaConferente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Conferentes — só o admin.
 *
 * A lista de quem recebe os caminhões na doca. O "Iniciar recebimento" da
 * tela de Chegadas escolhe daqui (só os ativos). Cada recebimento guarda o
 * nome do momento, então dá para renomear, desativar e apagar sem mexer no
 * que já foi recebido.
 */
class ConferentesController extends Controller
{
    public function index(): Response
    {
        $usos = \App\Models\ChegadaRecebimento::query()
            ->whereNotNull('conferente_id')
            ->selectRaw('conferente_id, count(*) as n')
            ->groupBy('conferente_id')
            ->pluck('n', 'conferente_id');

        return Inertia::render('Configuracoes/Conferentes', [
            'conferentes' => ChegadaConferente::query()->orderBy('nome')->get()
                ->map(fn(ChegadaConferente $c) => [
                    'id'    => $c->id,
                    'nome'  => $c->nome,
                    'ativo' => $c->ativo,
                    'usos'  => (int) ($usos[$c->id] ?? 0),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $this->validar($request);
        ChegadaConferente::create($dados + ['ativo' => true]);

        return back()->with('success', "\"{$dados['nome']}\" cadastrado.");
    }

    public function update(Request $request, ChegadaConferente $conferente): RedirectResponse
    {
        $conferente->update($this->validar($request, $conferente));

        return back()->with('success', "\"{$conferente->nome}\" salvo.");
    }

    public function destroy(ChegadaConferente $conferente): RedirectResponse
    {
        $nome = $conferente->nome;
        $conferente->delete(); // os recebimentos dele ficam com o nome guardado

        return back()->with('success', "\"{$nome}\" excluído. Os recebimentos antigos continuam com o nome.");
    }

    private function validar(Request $request, ?ChegadaConferente $conferente = null): array
    {
        $request->merge(['nome' => preg_replace('/\s+/', ' ', trim((string) $request->input('nome')))]);

        return $request->validate([
            'nome'  => ['required', 'string', 'max:60', Rule::unique('chegada_conferentes', 'nome')->ignore($conferente?->id)],
            'ativo' => ['sometimes', 'boolean'],
        ], [
            'nome.required' => 'Escreva o nome.',
            'nome.max'      => 'Use até 60 letras.',
            'nome.unique'   => 'Já existe um conferente com este nome.',
        ]);
    }
}
