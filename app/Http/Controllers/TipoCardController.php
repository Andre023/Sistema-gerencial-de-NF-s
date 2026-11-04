<?php

namespace App\Http\Controllers;

use App\Models\Card;
use App\Models\TipoCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Tipos de card — só o admin.
 *
 * Criar, renomear, pintar, dizer quem abre e quem resolve, e desativar.
 *
 * Apagar só vale para o tipo criado aqui que nenhuma nota usou: o tipo que já
 * esteve em uma nota fica no histórico (Estatísticas, Dossiê), então em vez de
 * apagar se desativa — some da lista de abrir e os cards antigos continuam
 * com nome e cor.
 */
class TipoCardController extends Controller
{
    public function index(): Response
    {
        $usos = Card::query()->selectRaw('tipo, count(*) as n')->groupBy('tipo')->pluck('n', 'tipo');

        return Inertia::render('Configuracoes/TiposCard', [
            'tipos' => TipoCard::query()->orderBy('ordem')->orderBy('id')->get()
                ->map(fn(TipoCard $t) => $t->paraTela() + ['id' => $t->id, 'usos' => (int) ($usos[$t->slug] ?? 0)]),
            'papeis' => TipoCard::PAPEIS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $this->validar($request);

        $slug = $this->slugLivre($dados['nome']);

        TipoCard::create($dados + [
            'slug'    => $slug,
            'ordem'   => (int) TipoCard::max('ordem') + 1,
            'sistema' => false,
        ]);

        return back()->with('success', "Tipo \"{$dados['nome']}\" criado.");
    }

    public function update(Request $request, TipoCard $tipo): RedirectResponse
    {
        $dados = $this->validar($request, $tipo);

        // O pedido de reconferência é um só e tem regra própria: só o nome, a
        // cor, quem pede e o ativo mudam.
        if ($tipo->ehReconferir()) {
            $dados = array_intersect_key($dados, array_flip(['nome', 'cor', 'abrem', 'ativo']));
        }

        $tipo->update($dados);

        return back()->with('success', "Tipo \"{$tipo->nome}\" salvo.");
    }

    public function destroy(TipoCard $tipo): RedirectResponse
    {
        if ($tipo->sistema || Card::where('tipo', $tipo->slug)->exists()) {
            return back()->withErrors(['tipo' => 'Este tipo já foi usado em notas — desative em vez de apagar, para o histórico continuar com o nome dele.']);
        }

        $tipo->delete();

        return back()->with('success', "Tipo \"{$tipo->nome}\" apagado.");
    }

    /** A nova ordem da lista: os ids, de cima para baixo. */
    public function ordenar(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];

        foreach (array_values($ids) as $i => $id) {
            TipoCard::whereKey($id)->update(['ordem' => $i + 1]);
        }
        // update() em massa não passa pelo evento do modelo: limpa o cache aqui.
        TipoCard::query()->first()?->touch();

        return back();
    }

    private function validar(Request $request, ?TipoCard $tipo = null): array
    {
        $reconferir = $tipo?->ehReconferir() ?? false;

        $dados = $request->validate([
            'nome'       => ['required', 'string', 'max:60', Rule::unique('tipos_card', 'nome')->ignore($tipo?->id)],
            'cor'        => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'caminho'    => [$reconferir ? 'nullable' : 'required', Rule::in(TipoCard::CAMINHOS)],
            'abrem'      => ['present', 'array'],
            'abrem.*'    => [Rule::in(TipoCard::PAPEIS)],
            'resolvem'   => [$reconferir ? 'nullable' : 'required', 'array', $reconferir ? 'min:0' : 'min:1'],
            'resolvem.*' => [Rule::in(TipoCard::PAPEIS)],
            'avisa'      => ['boolean'],
            'so_ceasa'   => ['boolean'],
            'ativo'      => ['boolean'],
        ], [
            'nome.unique'     => 'Já existe um tipo com este nome.',
            'resolvem.required' => 'Marque quem resolve este card.',
            'resolvem.min'      => 'Marque quem resolve este card.',
            'cor.regex'       => 'Escolha uma cor válida.',
        ]);

        $dados['nome'] = trim($dados['nome']);
        $dados['abrem'] = array_values(array_unique($dados['abrem'] ?? []));
        $dados['resolvem'] = array_values(array_unique($dados['resolvem'] ?? []));

        return $dados;
    }

    private function slugLivre(string $nome): string
    {
        $base = mb_substr(Str::slug($nome, '_'), 0, 34) ?: 'tipo';
        $slug = $base;

        for ($i = 2; TipoCard::where('slug', $slug)->exists(); $i++) {
            $slug = $base . '_' . $i;
        }

        return $slug;
    }
}
