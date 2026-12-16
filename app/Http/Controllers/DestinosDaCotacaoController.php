<?php

namespace App\Http\Controllers;

use App\Models\CotacaoDestino;
use App\Models\CotacaoDestinoOpcao;
use App\Services\AvisosDeSetor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Destinos da cotação — só o admin.
 *
 * As opções do passo 5 da cotação (Padaria, Sushi, Restaurante, Açougue…):
 * cadastrar, renomear, trocar o ícone, mudar a ordem, desativar e apagar.
 *
 * Apagar só vale para a opção que nenhum item de cotação usou. A que já foi
 * usada se desativa: some dos botões do passo 5, e o que já foi designado
 * para ela continua com o nome dela (no passo 5 e no aviso da tela de Notas).
 */
class DestinosDaCotacaoController extends Controller
{
    public function index(): Response
    {
        $usos = CotacaoDestino::query()->selectRaw('destino, count(*) as n')->groupBy('destino')->pluck('n', 'destino');

        return Inertia::render('Configuracoes/DestinosCotacao', [
            'opcoes' => CotacaoDestinoOpcao::query()->orderBy('ordem')->orderBy('id')->get()
                ->map(fn(CotacaoDestinoOpcao $o) => $o->paraTela() + [
                    'chave' => $o->id,
                    'usos'  => (int) ($usos[$o->slug] ?? 0),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $this->validar($request);

        CotacaoDestinoOpcao::create($dados + [
            'slug'  => $this->slugLivre($dados['nome']),
            'ordem' => (int) CotacaoDestinoOpcao::max('ordem') + 1,
        ]);
        AvisosDeSetor::avisar();

        return back()->with('success', "\"{$dados['nome']}\" cadastrado.");
    }

    /** O slug não muda: é ele que liga os itens já designados à opção. */
    public function update(Request $request, CotacaoDestinoOpcao $opcao): RedirectResponse
    {
        $opcao->update($this->validar($request, $opcao));
        AvisosDeSetor::avisar();

        return back()->with('success', "\"{$opcao->nome}\" salvo.");
    }

    public function destroy(CotacaoDestinoOpcao $opcao): RedirectResponse
    {
        if (CotacaoDestino::where('destino', $opcao->slug)->exists()) {
            return back()->withErrors(['opcao' => "\"{$opcao->nome}\" já tem itens designados em cotações. Desative em vez de apagar, para esses itens continuarem com o nome."]);
        }

        $opcao->delete();
        AvisosDeSetor::avisar();

        return back()->with('success', "\"{$opcao->nome}\" apagado.");
    }

    /** A nova ordem da lista: os ids, de cima para baixo. */
    public function ordenar(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];

        foreach (array_values($ids) as $i => $id) {
            CotacaoDestinoOpcao::whereKey($id)->update(['ordem' => $i + 1]);
        }
        // update() em massa não passa pelo evento do modelo: limpa o cache aqui.
        CotacaoDestinoOpcao::query()->first()?->touch();
        AvisosDeSetor::avisar();

        return back();
    }

    private function validar(Request $request, ?CotacaoDestinoOpcao $opcao = null): array
    {
        $request->merge(['nome' => trim((string) $request->input('nome')), 'icone' => trim((string) $request->input('icone')) ?: null]);

        return $request->validate([
            'nome'  => ['required', 'string', 'max:40', Rule::unique('cotacao_destino_opcoes', 'nome')->ignore($opcao?->id)],
            'icone' => ['nullable', 'string', 'max:16'],
            'ativo' => ['boolean'],
        ], [
            'nome.required' => 'Escreva o nome.',
            'nome.unique'   => 'Já existe uma opção com este nome.',
            'icone.max'     => 'O ícone é um emoji só (ou deixe em branco).',
        ]);
    }

    /**
     * O slug cabe em cotacao_destinos.destino (20) e nunca repete: nem o de
     * outra opção, nem um que já esteja gravado em algum item.
     */
    private function slugLivre(string $nome): string
    {
        $base = Str::slug($nome, '_');
        if (! preg_match('/^[a-z]/', $base)) {
            $base = 'd_' . $base;   // nunca só número: vira chave de array
        }
        $base = rtrim(mb_substr($base, 0, 16), '_');
        $slug = $base;

        for ($i = 2; CotacaoDestinoOpcao::where('slug', $slug)->exists() || CotacaoDestino::where('destino', $slug)->exists(); $i++) {
            $slug = $base . '_' . $i;
        }

        return $slug;
    }
}
