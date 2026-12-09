<?php

namespace App\Console\Commands;

use App\Models\CampanhaAcordo;
use App\Support\Campanha\RepetidosDaVirada;
use App\Models\CampanhaAtendimento;
use App\Models\CampanhaParcela;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copia a lista de atendidos da campanha (campanha_atendimentos e
 * campanha_parcelas) para os acordos que vieram do Hiper Compras.
 *
 * - Cada atendido vira um acordo do mesmo comprador, com a meta como valor e
 *   o faturamento da época; cada parcela paga vira um pagamento fora da nota
 *   (forma "outro"), com a data dela.
 * - As tabelas antigas só são lidas: nada nelas muda.
 * - Pode rodar de novo: o acordo guarda o id do atendido (atendimento_id) e
 *   o pagamento, o da parcela (importado_de); o que já veio é pulado.
 * - Atendido sem meta e sem nada pago não vira acordo (acordo precisa de
 *   valor): aparece no relatório para o comprador cadastrar.
 */
class TrazerAtendidosDaCampanha extends Command
{
    protected $signature = 'campanha:trazer-atendidos {--simular : Mostra o que seria copiado, sem gravar nada}';

    protected $description = 'Copia a lista de atendidos da campanha para os acordos (as tabelas antigas não mudam)';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        $relatorio = [];
        $avisos = [];
        $conta = function (string $o, int $n = 1) use (&$relatorio) {
            $relatorio[$o] = ($relatorio[$o] ?? 0) + $n;
        };

        DB::beginTransaction();
        try {
            CampanhaAtendimento::with(['user:id,name', 'parcelas'])->orderBy('id')->chunkById(200, function ($lote) use ($conta, &$avisos) {
                foreach ($lote as $at) {
                    /** @var CampanhaAtendimento $at */
                    if (CampanhaAcordo::where('atendimento_id', $at->id)->exists()) {
                        $conta('Atendidos já copiados antes');
                        continue;
                    }

                    $pago = $at->parcelas->sum(fn(CampanhaParcela $p) => (float) $p->valor);
                    $valor = (float) $at->investimento > 0 ? (float) $at->investimento : $pago;
                    if ($valor <= 0) {
                        $conta('Atendidos sem meta e sem pagamento (não viram acordo)');
                        $avisos[] = "Sem meta: {$at->fornecedor} ({$at->user?->name}). Cadastre o acordo quando houver valor.";
                        continue;
                    }

                    // Fornecedor que já veio do Hiper: vale o de lá, e a cópia já nasce
                    // escondida (decisão de 09/12/2026, ver RepetidosDaVirada).
                    $doHiper = RepetidosDaVirada::acordoDoHiper($at->chave);
                    $mesmoFornecedor = ! $doHiper && CampanhaAcordo::visiveis()->where('chave', $at->chave)->whereNull('atendimento_id')->exists();
                    if ($doHiper) {
                        $conta('Fornecedores nas duas listas da campanha: vale o do Hiper (a cópia dos atendidos ficou escondida)');
                    } elseif ($mesmoFornecedor) {
                        $avisos[] = "Confira: {$at->fornecedor} já tinha acordo cadastrado aqui.";
                        $conta('Atendidos com fornecedor que já tinha acordo (confira)');
                    }

                    $acordo = CampanhaAcordo::create([
                        'fornecedor' => mb_substr($at->fornecedor, 0, 160), 'chave' => $at->chave, 'cnpj' => '',
                        'comprador_id' => $at->user_id, 'comprador_nome' => (string) $at->user?->name,
                        'lancado_por_id' => $at->user_id, 'lancado_por_nome' => (string) $at->user?->name,
                        'valor' => round($valor, 2), 'faturamento' => $at->faturamento,
                        'observacoes' => $doHiper
                            ? RepetidosDaVirada::comMotivo('Copiado da lista de atendidos da campanha.', $doHiper->id)
                            : 'Copiado da lista de atendidos da campanha.',
                        'excluido_em' => $doHiper ? now() : null,
                        'atendimento_id' => $at->id,
                        'created_at' => $at->created_at, 'updated_at' => $at->updated_at,
                    ]);
                    $conta('Acordos criados a partir dos atendidos');

                    foreach ($at->parcelas as $p) {
                        $acordo->pagamentos()->create([
                            'uuid' => (string) Str::uuid(), 'valor' => (float) $p->valor, 'data' => $p->data,
                            'forma' => 'outro', 'observacao' => 'Parcela da lista de atendidos',
                            'registrado_por_id' => $at->user_id, 'registrado_por_nome' => (string) $at->user?->name,
                            'importado_de' => "atendimento-parcela:{$p->id}",
                            'created_at' => $p->created_at, 'updated_at' => $p->updated_at,
                        ]);
                        $conta('Parcelas pagas copiadas como pagamentos');
                    }
                    if ($pago > $valor) {
                        $conta('Acordos com pagamento acima da meta (aparecem com excedente)');
                    }
                }
            });

            $simular ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if (! $relatorio) {
            $this->info('Nenhum atendido na lista.');

            return self::SUCCESS;
        }
        $this->table(['O quê', 'Quantos'], collect($relatorio)->map(fn($n, $k) => [$k, $n])->values()->all());
        foreach ($avisos as $aviso) {
            $this->warn($aviso);
        }
        $this->info($simular ? 'Simulação: nada foi gravado.' : 'Atendidos copiados. A lista antiga continua como estava.');

        return self::SUCCESS;
    }
}
