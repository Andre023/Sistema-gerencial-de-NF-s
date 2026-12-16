<?php

namespace App\Support\Solicitacoes;

use App\Models\Solicitacao;
use App\Models\SolicitacaoOrigem;
use App\Models\SolicitacaoPessoaConta;
use App\Models\SolicitacaoSetor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Os pedidos que um setor FEZ a outros setores (pedido do Samuell,
 * 16/12/2026): a lista "Feitos pelo setor" no painel do setor, com o filtro
 * por quem do setor pediu.
 *
 * De que setor veio cada pedido:
 *
 *   • a origem gravada ao pedir (solicitacao_origens): no computador conectado
 *     com a senha do setor, o formulário pede "Quem está pedindo?"; com a
 *     conta do sistema ligada a uma pessoa do setor, vale a pessoa da conta;
 *   • pedido sem origem gravada (os de antes desta versão): conta pela conta de
 *     quem pediu, se ela estiver ligada a uma pessoa do setor.
 *
 * Pedido feito sem conta e sem a senha de setor (só com o nome digitado) não
 * tem como saber de que setor veio, e não entra.
 */
class FeitosPeloSetor
{
    /** Os pedidos que o setor fez (com `pessoaId`, só os dessa pessoa do setor). */
    public static function consulta(SolicitacaoSetor $setor, ?int $pessoaId = null): Builder
    {
        $contas = SolicitacaoPessoaConta::query()
            ->whereIn('pessoa_id', $pessoaId !== null ? [$pessoaId] : $setor->pessoas()->select('id'))
            ->pluck('user_id')->all();

        return Solicitacao::query()->where(fn (Builder $q) => $q
            ->whereHas('origem', fn (Builder $o) => $o->where('setor_id', $setor->id)
                ->when($pessoaId !== null, fn (Builder $o) => $o->where('pessoa_id', $pessoaId)))
            ->orWhere(fn (Builder $a) => $a->whereDoesntHave('origem')->whereIn('solicitante_user_id', $contas)));
    }

    /** As opções do filtro: as pessoas do setor com quantos pedidos cada uma fez (a mesma conta de consulta). */
    public static function opcoes(SolicitacaoSetor $setor): array
    {
        $porOrigem = SolicitacaoOrigem::query()->where('setor_id', $setor->id)->whereNotNull('pessoa_id')
            ->selectRaw('pessoa_id, count(*) as n')->groupBy('pessoa_id')->pluck('n', 'pessoa_id');
        $contaDe = self::contasDasPessoas($setor);
        $porConta = $contaDe === [] ? collect() : Solicitacao::query()->whereDoesntHave('origem')
            ->whereIn('solicitante_user_id', array_values($contaDe))->toBase()
            ->selectRaw('solicitante_user_id, count(*) as n')->groupBy('solicitante_user_id')->pluck('n', 'solicitante_user_id');

        return FiltroDePessoa::opcoes($setor, fn (int $id) => (int) ($porOrigem[$id] ?? 0)
            + (isset($contaDe[$id]) ? (int) ($porConta[$contaDe[$id]] ?? 0) : 0));
    }

    /**
     * Quem do setor pediu, para mostrar na lista: a pessoa da origem gravada
     * ou, no pedido de antes, a pessoa ligada à conta de quem pediu.
     * Precisa de `origem.pessoa` carregado.
     */
    public static function quemPediu(Solicitacao $s, array $pessoaDaConta): ?string
    {
        if ($s->origem) {
            return $s->origem->pessoa?->nome;
        }

        return $s->solicitante_user_id !== null ? ($pessoaDaConta[$s->solicitante_user_id] ?? null) : null;
    }

    /** As contas ligadas às pessoas do setor: [user_id => nome da pessoa]. */
    public static function pessoaDaConta(SolicitacaoSetor $setor): array
    {
        return SolicitacaoPessoaConta::with('pessoa:id,nome')
            ->whereIn('pessoa_id', $setor->pessoas()->select('id'))->get()
            ->mapWithKeys(fn (SolicitacaoPessoaConta $c) => [$c->user_id => $c->pessoa?->nome])->all();
    }

    /** [pessoa_id => user_id] das pessoas do setor que têm conta ligada. */
    private static function contasDasPessoas(SolicitacaoSetor $setor): array
    {
        return SolicitacaoPessoaConta::query()->whereIn('pessoa_id', $setor->pessoas()->select('id'))
            ->pluck('user_id', 'pessoa_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * De onde vem o pedido que está sendo feito agora: ['setor_id', 'pessoa_id']
     * ou nulo. O computador conectado com a senha de um setor vale mais que a
     * conta (é o computador do setor, dividido por várias pessoas).
     *
     * Com a senha do setor, "Quem está pedindo?" é obrigatório quando o setor
     * tem a lista de pessoas. Tela aberta antes desta versão (sem o campo
     * `origem_pessoa_id`): grava só o setor, para o pedido não travar.
     */
    public static function origemAoPedir(Request $request): ?array
    {
        $setor = SessaoDoSetor::atual($request);
        if ($setor) {
            if (! $request->exists('origem_pessoa_id')) {
                return ['setor_id' => $setor->id, 'pessoa_id' => null];
            }

            $valor = $request->input('origem_pessoa_id');
            if ($valor === null || $valor === '') {
                if ($setor->pessoas()->where('ativo', true)->exists()) {
                    throw ValidationException::withMessages(['origem_pessoa_id' => 'Escolha quem está pedindo.']);
                }

                return ['setor_id' => $setor->id, 'pessoa_id' => null];
            }

            $pessoa = is_scalar($valor) ? $setor->pessoas()->where('ativo', true)->find((int) $valor) : null;
            if (! $pessoa) {
                throw ValidationException::withMessages(['origem_pessoa_id' => 'Essa pessoa não está mais na lista do setor. Escolha de novo.']);
            }

            return ['setor_id' => $setor->id, 'pessoa_id' => $pessoa->id];
        }

        $conta = AvisosDaConta::resumo($request->user());

        return $conta ? ['setor_id' => (int) $conta['setorId'], 'pessoa_id' => (int) $conta['pessoaId']] : null;
    }

    /** O que o formulário precisa para "Quem está pedindo?": só no computador conectado com a senha de um setor. */
    public static function paraOFormulario(Request $request): ?array
    {
        $setor = SessaoDoSetor::atual($request);

        return $setor ? ['setor' => $setor->nome, 'setorId' => $setor->id, 'pessoas' => $setor->pessoasAtivas()] : null;
    }
}
