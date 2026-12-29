<?php

namespace App\Console\Commands;

use App\Models\CaminhaoComentario;
use App\Models\CaminhaoHistorico;
use App\Models\CaminhaoManual;
use App\Models\CaminhaoRecusa;
use App\Models\ChegadaRecebimento;
use App\Models\User;
use App\Support\Chegadas\HistoricoDosCaminhoes as Historico;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

/**
 * Monta o Histórico dos Caminhões de antes do histórico existir, com o que já
 * estava gravado nas tabelas dos Caminhões: início e fim de cada recebimento,
 * lançado à mão e excluído, recusado / recolhido e desfeito, comentários e o
 * "começar do zero" que está valendo. As linhas ficam marcadas como
 * reconstituídas.
 *
 * Só LÊ as tabelas dos Caminhões e só ESCREVE em caminhao_historico. Pode
 * rodar quantas vezes quiser: o que já está no histórico (gravado na hora ou
 * por uma rodada anterior) não entra de novo.
 *
 * "Desfez o início" e "Reabriu" de antes não deixaram marca: não aparecem.
 * Quem apagou um comentário antigo também não ficou gravado.
 */
class HistoricoDosCaminhoesDeAntes extends Command
{
    protected $signature = 'caminhoes:historico-de-antes';

    protected $description = 'Monta o Histórico dos Caminhões de antes dele existir (só escreve em caminhao_historico; pode rodar de novo)';

    /** @var array<string, true> as ações que já estão no histórico ("acao|ref") */
    private array $ja = [];

    /** @var array<int, ?User> */
    private array $pessoas = [];

    private int $novas = 0;

    public function handle(): int
    {
        // O mesmo objeto pode rodar mais de uma vez (testes, schedule): começa do zero.
        $this->pessoas = [];
        $this->novas = 0;
        $this->ja = CaminhaoHistorico::query()->whereNotNull('ref')->get(['acao', 'ref'])
            ->mapWithKeys(fn(CaminhaoHistorico $h) => [$h->acao . '|' . $h->ref => true])->all();

        ChegadaRecebimento::query()->orderBy('id')->each(function (ChegadaRecebimento $r) {
            $caminhao = null;
            $doCaminhao = function () use (&$caminhao, $r) {
                return $caminhao ??= Historico::doRecebimento($r);
            };

            $this->gravar(Historico::INICIADO, $r->data->toDateString(), $doCaminhao, 'r:' . $r->id,
                $r->conferente ? 'Conferente: ' . $r->conferente : null, $r->iniciado_por, $r->iniciado_em);

            if ($r->recebido_em) {
                // O recebimento só muda no Receber e no Reabrir: o updated_at é a
                // hora em que o fim foi marcado.
                $marcado = $r->updated_at ?? $r->recebido_em;
                $depois = abs($marcado->getTimestamp() - $r->recebido_em->getTimestamp()) > 300;
                $this->gravar(Historico::RECEBIDO, $r->data->toDateString(), $doCaminhao, 'r:' . $r->id,
                    $depois ? 'Fim informado: ' . Historico::quando($r->recebido_em) . ' (o início foi ' . Historico::quando($r->iniciado_em) . ')' : null,
                    $r->recebido_por, $marcado);
            }
        });

        CaminhaoManual::query()->orderBy('id')->each(function (CaminhaoManual $m) {
            $caminhao = fn() => Historico::doManual($m);
            $this->gravar(Historico::LANCADO, $m->data->toDateString(), $caminhao, 'm:' . $m->id,
                'Chegou às ' . $m->chegou_em->copy()->timezone(config('app.timezone'))->format('H:i') . ($m->observacao ? ' · ' . $m->observacao : ''),
                $m->lancado_por, $m->created_at);

            if ($m->excluido_em) {
                $this->gravar(Historico::EXCLUIDO, $m->data->toDateString(), $caminhao, 'm:' . $m->id, null, $m->excluido_por, $m->excluido_em);
            }
        });

        CaminhaoRecusa::query()->orderBy('id')->get()->groupBy('marcacao')->each(function ($linhas, string $marcacao) {
            $r = $linhas->first();
            $caminhao = fn() => $r->caminhao_manual_id && ($m = CaminhaoManual::find($r->caminhao_manual_id))
                ? Historico::doManual($m)
                : Historico::deNotas($linhas->pluck('nota_id')->filter()->map(fn($id) => (int) $id)->values()->all());

            $this->gravar(Historico::RECUSADO, $r->data->toDateString(), $caminhao, 'x:' . $marcacao, $r->motivo, $r->user_id, $r->created_at, $r->autor);

            if ($r->desfeita_em) {
                $this->gravar(Historico::RECUSA_DESFEITA, $r->data->toDateString(), $caminhao, 'x:' . $marcacao,
                    'Motivo que estava: ' . $r->motivo, $r->desfeita_por, $r->desfeita_em);
            }
        });

        CaminhaoComentario::query()->orderBy('id')->each(function (CaminhaoComentario $c) {
            $caminhao = fn() => $c->caminhao_manual_id && ($m = CaminhaoManual::find($c->caminhao_manual_id))
                ? Historico::doManual($m)
                : Historico::deNotas(array_filter([(int) $c->nota_id]));

            $this->gravar(Historico::COMENTOU, $c->data->toDateString(), $caminhao, 'c:' . $c->id, $c->texto, $c->user_id, $c->created_at, $c->autor);

            if ($c->excluido_em) {
                $this->gravar(Historico::COMENTARIO_APAGADO, $c->data->toDateString(), $caminhao, 'c:' . $c->id, $c->texto, null, $c->excluido_em);
            }
        });

        if ($desde = OpcoesDosCaminhoes::comecaEm()) {
            $this->gravar(Historico::COMECOU_DO_ZERO, $desde->timezone(config('app.timezone'))->toDateString(), fn() => [],
                'z:' . $desde->toIso8601String(), 'A tela passou a mostrar só o que chegou a partir de ' . Historico::quando($desde) . '.', null, $desde);
        }

        $this->info($this->novas === 0 ? 'Nada novo: o histórico já tinha tudo.' : "Pronto: {$this->novas} ações de antes entraram no histórico.");

        return self::SUCCESS;
    }

    private function gravar(string $acao, string $data, callable $caminhao, string $ref, ?string $detalhe, ?int $userId, ?CarbonInterface $quando, ?string $autor = null): void
    {
        if ($quando === null || isset($this->ja[$acao . '|' . $ref])) {
            return;
        }

        $pessoa = $userId ? ($this->pessoas[$userId] ??= User::find($userId)) : null;
        $c = $caminhao();

        CaminhaoHistorico::create([
            'acao'          => $acao,
            'data'          => $data,
            'ref'           => $ref,
            'fornecedor'    => isset($c['fornecedor']) ? mb_substr($c['fornecedor'], 0, 255) : null,
            'lojas'         => $c['lojas'] ?? null,
            'notas'         => $c['notas'] ?? null,
            'detalhe'       => $detalhe,
            'user_id'       => $pessoa?->id,
            'autor'         => $autor ?? ($pessoa ? mb_substr(trim((string) $pessoa->name), 0, 100) : null),
            'reconstituido' => true,
            'created_at'    => $quando,
            'updated_at'    => $quando,
        ]);

        $this->ja[$acao . '|' . $ref] = true;
        $this->novas++;
    }
}
