<?php

namespace App\Support\Solicitacoes;

use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoSetor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * As listas de um setor (pessoas e tipos de pedido): pôr, renomear, tirar e
 * voltar. As mesmas regras nos Ajustes de cada setor e em Configurações ›
 * Pessoas dos setores (as duas telas só do administrador).
 *
 * Nada se apaga: quem sai da lista fica guardado como inativo, para o histórico
 * continuar dizendo quem fez cada pedido.
 */
class ListaDoSetor
{
    /** Pôr alguém na lista do setor, já com a conta escolhida nas sugestões (opcional). */
    public static function criarPessoa(Request $request, SolicitacaoSetor $setor): SolicitacaoPessoa
    {
        $request->validate(['user_id' => ['nullable', 'integer']]);

        return DB::transaction(function () use ($request, $setor) {
            $pessoa = self::criar($request, $setor->pessoas(), 'pessoa', 'Essa pessoa já está na lista.');
            if ($request->filled('user_id')) {
                ContasDasPessoas::vincular($pessoa, (int) $request->input('user_id'));
            }

            return $pessoa;
        });
    }

    /** Renomear, tirar da lista ou voltar. Quem sai da lista solta a conta (ver SolicitacaoPessoa::booted). */
    public static function atualizarPessoa(Request $request, SolicitacaoPessoa $pessoa): void
    {
        DB::transaction(fn () => self::atualizar($request, $pessoa, $pessoa->setor->pessoas(), 'Já existe alguém com esse nome na lista.'));
    }

    /** Nome repetido de alguém que saiu da lista: volta para a lista, em vez de duplicar. */
    public static function criar(Request $request, HasMany $relacao, string $campo, string $repetido): Model
    {
        $nome = self::nome($request, $campo);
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

    /** Quem chama confere antes que o item é do setor certo. */
    public static function atualizar(Request $request, Model $item, HasMany $relacao, string $repetido): void
    {
        if ($request->has('ativo')) {
            $item->update(['ativo' => $request->boolean('ativo')]);
        }
        if ($request->has('nome')) {
            $nome = self::nome($request, 'nome');
            $outro = (clone $relacao)->whereKeyNot($item->getKey())->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)])->exists();
            if ($outro) {
                throw ValidationException::withMessages(['nome' => $repetido]);
            }
            $item->update(['nome' => $nome]);
        }
    }

    /** As pessoas para a tela: as da lista primeiro, cada uma com a conta ligada (se houver). */
    public static function pessoasComConta(SolicitacaoSetor $setor): array
    {
        return $setor->pessoas()->with('vinculo.user:id,name,email')->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo'])
            ->map(fn (SolicitacaoPessoa $x) => [
                'id'    => $x->id,
                'nome'  => $x->nome,
                'ativo' => (bool) $x->ativo,
                'conta' => $x->vinculo?->user ? ContasDasPessoas::dados($x->vinculo->user) : null,
            ])->all();
    }

    private static function nome(Request $request, string $campo): string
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
}
