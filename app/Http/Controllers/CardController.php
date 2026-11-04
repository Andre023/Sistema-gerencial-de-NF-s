<?php

namespace App\Http\Controllers;

use App\Events\NotaAtualizada;
use App\Http\Controllers\Concerns\RespondeAcaoDeNota;
use App\Models\Card;
use App\Models\Nota;
use App\Models\TipoCard;
use App\Services\Notificador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Ciclo do card de divergência:
 *
 *   abrir (pré-lote) → corrigir (compras) → resolver (pré-lote)
 *                       ↑______ reabrir (pré-lote), se ainda estiver errado
 */
class CardController extends Controller
{
    /*
     * A tela pede a nota alterada em vez da fila inteira quando pode aplicar
     * só aquela linha. Ver o trait para os números que motivaram isso.
     */
    use RespondeAcaoDeNota;

    // ─── ABRIR ────────────────────────────────────────────────────────────────

    public function store(Request $request, Nota $nota): RedirectResponse|JsonResponse
    {
        // Em geral só o pré-lote abre card. Quatro exceções:
        //
        //   • nota de CEASA — compras também abre qualquer tipo
        //   • os tipos de todo mundo (Importar NF, Recusa, Devolução) —
        //     qualquer papel operacional abre, porque não são erro de um
        //     setor só
        //   • Cadastro — recebimento e compras abrem, porque são quem esbarra
        //     no item sem cadastro antes do pré-lote (Card::TIPOS_RECEBIMENTO)
        //   • Regra — compras abre, porque é quem negocia a regra com o
        //     fornecedor e sabe primeiro que a nota vem fora dela
        //     (Card::TIPOS_COMPRAS_ABRE)
        //
        // Quem FECHA cada um é outra história, e mora em
        // Card::podeSerCorrigidoPor() — o cadastro continua sendo de compras,
        // e a regra continua sendo resolvida pelo pré-lote.
        //
        // Hoje "quem abre" vem da configuração de cada tipo (Configurações ›
        // Tipos de card). Fica fixo só o que é do fluxo: o admin abre tudo e,
        // em nota de CEASA, compras também.
        $user = $request->user();
        $config = TipoCard::porSlug((string) $request->input('tipo'));

        $podeAbrir = $user->isAdmin()
            || ($nota->ceasa && $user->podeCorrigirCard())
            // Tipo que não existe: deixa passar para a validação dizer que não existe.
            || $config === null
            || $config->abertoPor($user);

        abort_unless($podeAbrir, 403);

        if ($nota->liberada_em) {
            return $this->acaoRecusada($request, ['card' => 'A nota já foi liberada — não é possível abrir divergência.']);
        }

        $dados = $request->validate([
            'tipo'    => ['required', Rule::in(TipoCard::slugsAtivos())],
            'detalhe' => 'nullable|string|max:500',
        ]);

        $config = TipoCard::porSlug($dados['tipo']);

        // "Reconferir" é pedido de nova conferência do CEASA — não existe fora
        // dele. Vale também para o tipo que o admin marcou como só de CEASA.
        if ($config->so_ceasa && ! $nota->ceasa) {
            return $this->acaoRecusada($request, ['tipo' => $config->ehReconferir()
                ? 'O pedido de reconferência é exclusivo de notas de CEASA.'
                : 'O card de ' . $config->nome . ' é exclusivo de notas de CEASA.']);
        }

        /*
         * Pedir reconferência é pôr a nota no MESMO estado de quando compras
         * corrige uma pendência: "Reconferir". Antes era um card à parte, que
         * ficava aberto como divergência até alguém resolvê-lo — dois
         * "reconferir" diferentes na mesma tela. Agora o card nasce resolvido
         * (fica no histórico de quem pediu e quando) e a nota cai no status
         * Reconferir, que o pré-lote fecha ao liberar.
         */
        if ($config->ehReconferir()) {
            $nota->cards()->create([
                'tipo'          => $dados['tipo'],
                'detalhe'       => $dados['detalhe'] ?? null,
                'status'        => Card::STATUS_RESOLVIDO,
                'aberto_por'    => $user->id,
                'resolvido_por' => $user->id,
                'resolvido_em'  => now(),
            ]);

            $nota->limparVisualizacao();
            event(new NotaAtualizada($nota));

            return $this->acaoConcluida($request, $nota, 'Nota enviada para reconferir.');
        }

        // Um card ativo por tipo: se cadastro já está aberto, não abre outro igual
        $jaExiste = $nota->cards()
            ->where('tipo', $dados['tipo'])
            ->where('status', '!=', Card::STATUS_RESOLVIDO)
            ->exists();

        if ($jaExiste) {
            return $this->acaoRecusada($request, ['tipo' => 'Já existe um card de ' . mb_strtolower($config->nome) . ' em aberto nesta nota.']);
        }

        $nota->cards()->create([
            'tipo'       => $dados['tipo'],
            'detalhe'    => $dados['detalhe'] ?? null,
            'status'     => Card::STATUS_ABERTO,
            'aberto_por' => $request->user()->id,
        ]);

        $nota->limparVisualizacao(); // agiu na nota → solta o 🙋‍♂️
        event(new NotaAtualizada($nota));
        Notificador::cardAberto($nota, $request->user());

        return $this->acaoConcluida($request, $nota, 'Divergência registrada.');
    }

    // ─── CORRIGIR (compras arruma no ERP → card resolvido, some da fila) ───────

    public function corrigir(Request $request, Nota $nota, Card $card): RedirectResponse|JsonResponse
    {
        $this->garanteVinculo($nota, $card);

        // Autorização por card (podeSerCorrigidoPor): compras corrige os tipos dela
        // (cadastro/custo/quantidade/sem_pedido); "Importar NF" é marcado por
        // recebimento, pré-lote ou compras; regra é do pré-lote; admin tudo.
        if (! $card->podeSerCorrigidoPor($request->user())) {
            abort(403, 'Você não pode marcar este card como corrigido.');
        }

        if ($card->status !== Card::STATUS_ABERTO) {
            return $this->acaoRecusada($request, ['card' => 'Este card não está aberto.']);
        }

        /*
         * Corrigir cadastro exige DIZER o que ficou pendente.
         *
         * O item que não existia passa a existir — mas existir não é estar no
         * pedido. Em geral sobra uma destas duas: ou não há pedido nenhum
         * (sem_pedido), ou há e o item não está nele (item_n_pedido). Às vezes
         * não sobra nada, e aí é só reconferir ('nenhum').
         *
         * O campo é obrigatório mesmo tendo a saída do 'nenhum': o que se quer
         * evitar não é a ausência de troca, é corrigir no automático sem olhar.
         * Antes, o cadastro era corrigido e a pendência real só aparecia quando
         * alguém tropeçava nela na conferência.
         */
        $substituto = null;

        if ($card->tipo === 'cadastro') {
            $request->validate([
                'substituto' => ['required', Rule::in(Card::escolhasDeCadastro())],
            ], [
                'substituto.required' => 'Diga o que ficou pendente depois do cadastro.',
                'substituto.in'       => 'Escolha "Item n pedido", "Sem pedido" ou "Só conferir".',
            ]);

            $escolha = $request->input('substituto');

            // 'nenhum' é resposta válida, e não um substituto: o card se resolve
            // e nada novo nasce.
            $substituto = $escolha === Card::SEM_TROCA ? null : $escolha;
        }

        // Corrigir já resolve: sem passo de confirmação por card. corrigido_por
        // registra que a resolução veio de compras (a conferência final é a liberação).
        $card->update([
            'status'        => Card::STATUS_RESOLVIDO,
            'corrigido_por' => $request->user()->id,
            'corrigido_em'  => now(),
        ]);

        // Um card ativo por tipo (mesma regra do store): se o substituto já
        // estiver aberto nesta nota, a troca não duplica — o cadastro se resolve
        // e a pendência que já existia continua valendo por si.
        $trocou = false;

        if ($substituto) {
            $jaAberto = $nota->cards()
                ->where('tipo', $substituto)
                ->where('status', '!=', Card::STATUS_RESOLVIDO)
                ->exists();

            if (! $jaAberto) {
                $nota->cards()->create([
                    'tipo'       => $substituto,
                    'status'     => Card::STATUS_ABERTO,
                    'aberto_por' => $request->user()->id,
                ]);

                $trocou = true;
            }
        }

        $nota->limparVisualizacao(); // agiu na nota → solta o 🙋‍♂️
        // O broadcast atualiza a fila de quem está com a tela aberta; a
        // notificação é o que alcança quem não está olhando agora.
        event(new NotaAtualizada($nota));
        Notificador::cardCorrigido($nota, $card, $request->user());

        // O card novo é pendência nova: quem cuida dele precisa ser avisado.
        // Vai depois do cardCorrigido de propósito — aquele reduz o aviso ao
        // que sobrou, e este volta a acender com o que acabou de entrar.
        if ($trocou) {
            Notificador::cardAberto($nota->fresh('cards'), $request->user());
        }

        return $this->acaoConcluida($request, $nota, $trocou
            ? 'Cadastro corrigido e trocado por ' . Card::rotulo($substituto) . '.'
            : 'Card corrigido.');
    }

    // ─── RESOLVER (pré-lote fecha direto — principalmente cards de regra) ──────

    public function resolver(Request $request, Nota $nota, Card $card): RedirectResponse|JsonResponse
    {
        Gate::authorize('gerir-cards');

        $this->garanteVinculo($nota, $card);

        if ($card->status === Card::STATUS_RESOLVIDO) {
            return $this->acaoRecusada($request, ['card' => 'Este card já foi resolvido.']);
        }

        $card->update([
            'status'        => Card::STATUS_RESOLVIDO,
            'resolvido_por' => $request->user()->id,
            'resolvido_em'  => now(),
        ]);

        $nota->limparVisualizacao(); // agiu na nota → solta o 🙋‍♂️
        event(new NotaAtualizada($nota));
        Notificador::cardResolvido($nota, $request->user());

        return $this->acaoConcluida($request, $nota, 'Card resolvido.');
    }

    // ─── REABRIR (na conferência final o pré-lote achou que ainda está errado) ─

    public function reabrir(Request $request, Nota $nota, Card $card): RedirectResponse|JsonResponse
    {
        Gate::authorize('gerir-cards');

        $this->garanteVinculo($nota, $card);

        if ($card->status !== Card::STATUS_RESOLVIDO) {
            return $this->acaoRecusada($request, ['card' => 'Só é possível reabrir um card já resolvido.']);
        }

        $card->update([
            'status'        => Card::STATUS_ABERTO,
            'corrigido_por' => null,
            'corrigido_em'  => null,
            'resolvido_por' => null,
            'resolvido_em'  => null,
            'reaberturas'   => $card->reaberturas + 1,
        ]);

        $nota->limparVisualizacao(); // agiu na nota → solta o 🙋‍♂️
        event(new NotaAtualizada($nota));
        Notificador::cardReaberto($nota, $request->user());

        return $this->acaoConcluida($request, $nota, 'Card reaberto.');
    }

    // ─── EXCLUIR (aberto por engano) ──────────────────────────────────────────

    public function destroy(Request $request, Nota $nota, Card $card): RedirectResponse|JsonResponse
    {
        Gate::authorize('gerir-cards');

        $this->garanteVinculo($nota, $card);

        $card->delete();

        $nota->limparVisualizacao(); // agiu na nota → solta o 🙋‍♂️
        event(new NotaAtualizada($nota));
        // Card aberto por engano: se era o único de compras, o aviso deles some
        Notificador::cardResolvido($nota, $request->user());

        return $this->acaoConcluida($request, $nota, 'Card removido.');
    }

    // ─── HELPERS ──────────────────────────────────────────────────────────────

    /** Garante que o card pertence mesmo à nota da URL. */
    private function garanteVinculo(Nota $nota, Card $card): void
    {
        abort_if($card->nota_id !== $nota->id, 404);
    }
}
