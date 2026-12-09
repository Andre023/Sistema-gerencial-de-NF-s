<?php

namespace App\Http\Controllers\Solicitacoes;

use App\Http\Controllers\Controller;
use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O administrador do sistema cria os setores e as senhas deles. Setor não se
 * apaga (os pedidos dele ficam): desativado, sai do formulário e do login.
 */
class SetoresController extends Controller
{
    public function index(): Response
    {
        $contagens = Solicitacao::selectRaw('setor_id, status, count(*) as n')->groupBy('setor_id', 'status')->get()
            ->groupBy('setor_id')->map(fn ($linhas) => $linhas->pluck('n', 'status'));

        return Inertia::render('Solicitacoes/Setores', [
            'setores' => SolicitacaoSetor::withCount(['pessoas' => fn ($q) => $q->where('ativo', true)])
                ->orderByDesc('ativo')->orderBy('nome')->get()
                ->map(fn (SolicitacaoSetor $s) => [
                    'id'          => $s->id,
                    'nome'        => $s->nome,
                    'slug'        => $s->slug,
                    'link'        => $s->linkPublico(),
                    'ativo'       => $s->ativo,
                    'pessoas'     => $s->pessoas_count,
                    'abertas'     => (int) ($contagens[$s->id][Solicitacao::ABERTA] ?? 0),
                    'emAndamento' => (int) ($contagens[$s->id][Solicitacao::EM_ANDAMENTO] ?? 0),
                    'resolvidas'  => (int) ($contagens[$s->id][Solicitacao::RESOLVIDA] ?? 0),
                ]),
            'linkGeral' => route('solicitacoes.publico.setores'),
            'linkLogin' => route('solicitacoes.setor.entrar'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'nome'  => ['required', 'string', 'max:80', Rule::unique('solicitacao_setores', 'nome')],
            'senha' => ['required', 'string', 'min:6', 'max:100'],
        ], $this->mensagens());

        $nome = trim(preg_replace('/\s+/u', ' ', $dados['nome']));
        SolicitacaoSetor::create([
            'nome'     => $nome,
            'slug'     => SolicitacaoSetor::slugLivre($nome),
            'password' => $dados['senha'],
        ]);

        return back()->with('sucesso', "Setor {$nome} criado. Passe a senha para quem trabalha nele.");
    }

    /** Renomear ou ativar/desativar. O link público não muda com o nome. */
    public function update(Request $request, SolicitacaoSetor $setor): RedirectResponse
    {
        $dados = $request->validate([
            'nome'  => ['sometimes', 'required', 'string', 'max:80', Rule::unique('solicitacao_setores', 'nome')->ignore($setor->id)],
            'ativo' => ['sometimes', 'boolean'],
        ], $this->mensagens());

        if (isset($dados['nome'])) {
            $setor->nome = trim(preg_replace('/\s+/u', ' ', $dados['nome']));
        }
        if (array_key_exists('ativo', $dados)) {
            $setor->ativo = (bool) $dados['ativo'];
        }
        $setor->save();

        return back()->with('sucesso', $setor->ativo ? 'Setor atualizado.' : "Setor {$setor->nome} desativado: ninguém entra nele e ele sai do formulário.");
    }

    /** Senha nova: todo mundo que entrou com a antiga sai, em todos os computadores. */
    public function senha(Request $request, SolicitacaoSetor $setor): RedirectResponse
    {
        $dados = $request->validate(['senha' => ['required', 'string', 'min:6', 'max:100']], $this->mensagens());
        SessaoDoSetor::trocarSenha($setor, $dados['senha']);

        return back()->with('sucesso', "Senha do setor {$setor->nome} trocada. Quem estava conectado precisa entrar de novo.");
    }

    private function mensagens(): array
    {
        return [
            'nome.required' => 'Digite o nome do setor.',
            'nome.unique'   => 'Já existe um setor com esse nome.',
            'nome.max'      => 'O nome pode ter até 80 caracteres.',
            'senha.required' => 'Digite a senha do setor.',
            'senha.min'     => 'A senha precisa de pelo menos 6 caracteres.',
        ];
    }
}
