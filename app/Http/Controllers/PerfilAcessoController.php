<?php

namespace App\Http\Controllers;

use App\Models\PerfilAcesso;
use App\Support\Telas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Perfis de acesso (só admin).
 *
 * Cada perfil é um setor com as telas que ele vê. Quem recebe o perfil é
 * escolhido em Configurações › Usuários. Mudar as telas de um perfil muda para
 * todos que o usam, na próxima tela que abrirem.
 */
class PerfilAcessoController extends Controller
{
    public function index(): Response
    {
        $perfis = PerfilAcesso::with(['usuarios' => fn ($q) => $q->select('users.id', 'users.name')->orderBy('name')])
            ->orderBy('nome')
            ->get()
            ->map(fn (PerfilAcesso $p) => [
                'id'      => $p->id,
                'nome'    => $p->nome,
                'telas'   => Telas::normalizar($p->telas ?? []),
                'pessoas' => $p->usuarios->pluck('name')->values(),
            ]);

        return Inertia::render('Configuracoes/Perfis', [
            'perfis' => $perfis,
            'telas'  => Telas::paraTela(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        PerfilAcesso::create($this->validar($request));

        return back()->with('sucesso', 'Perfil criado.');
    }

    public function update(Request $request, PerfilAcesso $perfil): RedirectResponse
    {
        $perfil->update($this->validar($request, $perfil));

        return back()->with('sucesso', 'Perfil atualizado. Quem usa este perfil já vê as telas novas na próxima tela que abrir.');
    }

    public function destroy(PerfilAcesso $perfil): RedirectResponse
    {
        $emUso = $perfil->usuarios()->count();

        if ($emUso > 0) {
            return back()->withErrors(['perfil' => $emUso === 1
                ? 'Uma pessoa usa este perfil. Troque o perfil dela em Usuários antes de excluir.'
                : "{$emUso} pessoas usam este perfil. Troque o perfil delas em Usuários antes de excluir."]);
        }

        $perfil->delete();

        return back()->with('sucesso', 'Perfil excluído.');
    }

    /** @return array{nome: string, telas: list<string>} */
    private function validar(Request $request, ?PerfilAcesso $perfil = null): array
    {
        $dados = $request->validate([
            'nome'    => ['required', 'string', 'max:60', Rule::unique('perfis_acesso', 'nome')->ignore($perfil?->id)],
            'telas'   => ['required', 'array', 'min:1'],
            'telas.*' => ['string', Rule::in(Telas::chaves())],
        ], [
            'nome.unique'  => 'Já existe um perfil com esse nome.',
            'telas.required' => 'Marque pelo menos uma tela.',
            'telas.min'    => 'Marque pelo menos uma tela.',
        ]);

        $telas = Telas::normalizar($dados['telas']);

        // Sobrou só tela pendurada (Devoluções sem a fila): fica sem tela nenhuma.
        if ($telas === []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'telas' => 'Marque pelo menos uma tela. Devoluções só abre junto com a fila de notas, e "pode mexer" só junto com Caminhões.',
            ]);
        }

        return ['nome' => trim($dados['nome']), 'telas' => $telas];
    }
}
