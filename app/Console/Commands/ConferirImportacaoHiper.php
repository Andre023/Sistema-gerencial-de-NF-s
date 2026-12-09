<?php

namespace App\Console\Commands;

use App\Models\FichaFoto;
use App\Support\Cadastro\FotosDaFicha;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SplFileObject;

/**
 * Confere a importação do Hiper Compras: a exportação, registro por registro,
 * contra o que está no banco daqui (php artisan hiper:conferir <pasta>).
 *
 * Para cada parte (lojas, notas da Padaria, acordos e pagamentos, notas da
 * campanha, transferências, fichas, comentários, fotos, histórico) diz quantos
 * vieram no Hiper, quantos estão aqui, quantos ficaram de fora com o motivo
 * (os mesmos da importação: NF-e já lançada aqui, loja não encontrada, foto com
 * prazo vencido...) e quantos FALTAM sem motivo. Confere também os valores, em
 * centavos: total das notas, valor dos acordos, pagamentos, parcelas.
 *
 * Só lê: não grava nada. Termina com erro (código 1) se faltar algum registro
 * ou se algum valor não bater — é o que o script da virada olha.
 */
class ConferirImportacaoHiper extends Command
{
    protected $signature = 'hiper:conferir {pasta : A mesma pasta usada no hiper:importar}';

    protected $description = 'Confere, registro por registro e centavo por centavo, a importação do Hiper Compras';

    private string $pasta;

    /** [parte => [hiper, aqui, [motivo => n], faltando]] */
    private array $linhas = [];

    /** [o quê => [no Hiper (centavos), aqui (centavos)]] */
    private array $valores = [];

    /** Exemplos do que falta ou não bate (até 10 por parte). */
    private array $problemas = [];

    /** Diferenças explicadas, só para informar. */
    private array $avisos = [];

    public function handle(): int
    {
        $this->pasta = rtrim((string) $this->argument('pasta'), '/\\');
        $manifesto = json_decode((string) @file_get_contents("{$this->pasta}/manifesto.json"), true);
        if (($manifesto['formato'] ?? null) !== 1) {
            $this->error('A pasta não parece uma exportação do Hiper Compras (manifesto.json com formato 1).');

            return self::FAILURE;
        }

        $this->info("Conferindo a exportação de {$manifesto['exportadoEm']} com o banco daqui (só leitura).");

        $lojas = $this->lojas();
        $this->compras($lojas);
        $this->acordos();
        $this->campanhaNotas();
        $this->transferencias($lojas);
        $fichas = $this->fichas();
        $this->fotos($fichas);
        $this->historico();
        $this->formulario();

        $this->newLine();
        $this->table(
            ['O quê', 'No Hiper', 'Aqui', 'De fora, com motivo', 'FALTANDO'],
            collect($this->linhas)->map(fn ($l, $parte) => [
                $parte, $l[0], $l[1],
                collect($l[2])->map(fn ($n, $motivo) => "{$n} {$motivo}")->implode('; ') ?: '-',
                $l[3] ?: '-',
            ])->values()->all(),
        );

        $this->table(
            ['Valores', 'No Hiper', 'Aqui', 'Diferença'],
            collect($this->valores)->map(fn ($v, $o) => [$o, $this->reais($v[0]), $this->reais($v[1]), $v[0] === $v[1] ? 'igual' : $this->reais($v[1] - $v[0])])->values()->all(),
        );

        foreach ($this->avisos as $aviso) {
            $this->line("  • {$aviso}");
        }

        $faltando = array_sum(array_column($this->linhas, 3));
        $valoresDiferentes = collect($this->valores)->filter(fn ($v) => $v[0] !== $v[1])->count();

        if ($faltando === 0 && $valoresDiferentes === 0 && ! $this->problemas) {
            $this->newLine();
            $this->info('✓ Tudo conferido: nenhum registro faltando e todos os valores iguais ao Hiper.');

            return self::SUCCESS;
        }

        $this->newLine();
        foreach ($this->problemas as $problema) {
            $this->error("  {$problema}");
        }
        $this->error("✗ A conferência encontrou {$faltando} registro(s) faltando e {$valoresDiferentes} valor(es) diferente(s). Não siga sem entender o motivo.");

        return self::FAILURE;
    }

    // ─── Partes ──────────────────────────────────────────────────────────────

    /** @return array<string,int> _id da loja no Hiper → id daqui */
    private function lojas(): array
    {
        $mapa = [];
        $n = $aqui = $faltando = 0;
        $motivos = [];
        foreach ($this->ler('lojas.ndjson') as $l) {
            $n++;
            $id = DB::table('lojas')->where('importado_de', $l['_id'])->value('id');
            if ($id) {
                $aqui++;
            } elseif ($id = DB::table('lojas')->where('codigo', (int) $l['codigo'])->orWhere('nome', trim((string) $l['nome']))->value('id')) {
                $motivos['já existiam aqui (mesmo código ou nome)'] = ($motivos['já existiam aqui (mesmo código ou nome)'] ?? 0) + 1;
            } else {
                $faltando++;
                $this->problema('Lojas', "loja {$l['codigo']} ({$l['nome']}) não está aqui");
            }
            if ($id) {
                $mapa[$l['_id']] = $id;
            }
        }
        $this->linhas['Lojas'] = [$n, $aqui, $motivos, $faltando];

        return $mapa;
    }

    private function compras(array $lojas): void
    {
        $aquiPorHiper = DB::table('padaria_compras')->whereNotNull('importado_de')->pluck('id', 'importado_de');
        $itensAqui = DB::table('padaria_compra_itens')->select('compra_id', DB::raw('count(*) as n'))->groupBy('compra_id')->pluck('n', 'compra_id');
        $valorAqui = DB::table('padaria_compras')->whereNotNull('importado_de')->pluck('valor_total', 'importado_de');

        $n = $aqui = $faltando = 0;
        $motivos = [];
        $totalHiper = $totalAqui = $recalculadas = $itensDiferentes = 0;

        foreach ($this->ler('compras.ndjson') as $c) {
            $n++;
            $itens = array_values(array_filter($c['itens'] ?? [], fn ($i) => trim((string) ($i['descricao'] ?? '')) !== ''));
            $pelosItens = $this->centavos(array_sum(array_map(fn ($i) => (float) ($i['quantidade'] ?? 0) * (float) ($i['custoUnitario'] ?? 0), $itens)));
            $doHiper = $this->centavos((float) ($c['custoTotalCompra'] ?? 0));

            if ($id = $aquiPorHiper[$c['_id']] ?? null) {
                $aqui++;
                $totalHiper += $pelosItens;
                $totalAqui += $this->centavos((float) $valorAqui[$c['_id']]);
                if (abs($pelosItens - $doHiper) > 1) {
                    $recalculadas++;
                }
                if ((int) ($itensAqui[$id] ?? 0) !== count($itens)) {
                    $itensDiferentes++;
                    $this->problema('Notas da Padaria', "NF-e {$c['numeroNFe']}: " . count($itens) . ' itens no Hiper, ' . (int) ($itensAqui[$id] ?? 0) . ' aqui');
                }
                continue;
            }

            $numero = ltrim(preg_replace('/\D/', '', (string) ($c['numeroNFe'] ?? '')), '0');
            if (! isset($lojas[$c['lojaDestino'] ?? ''])) {
                $motivos['loja não encontrada'] = ($motivos['loja não encontrada'] ?? 0) + 1;
            } elseif ($numero !== '' && DB::table('padaria_compras')->where('numero_nfe', $numero)->exists()) {
                $motivos['NF-e já lançada aqui'] = ($motivos['NF-e já lançada aqui'] ?? 0) + 1;
                $this->avisos[] = "Nota da Padaria NF-e {$numero} do Hiper não entrou porque essa NF-e já está lançada aqui: confira se é a mesma nota.";
            } else {
                $faltando++;
                $this->problema('Notas da Padaria', "NF-e {$c['numeroNFe']} de {$c['dataCompra']} não está aqui");
            }
        }

        $this->linhas['Notas da Padaria'] = [$n, $aqui, $motivos, $faltando];
        $this->valores['Notas da Padaria (soma dos itens)'] = [$totalHiper, $totalAqui];
        if ($recalculadas) {
            $this->avisos[] = "{$recalculadas} nota(s) da Padaria tinham no Hiper um total diferente da soma dos itens: aqui vale a soma dos itens, como na importação.";
        }
        if ($itensDiferentes) {
            $this->linhas['Notas da Padaria'][3] += $itensDiferentes;
        }
    }

    private function acordos(): void
    {
        if (! is_file("{$this->pasta}/acordos.ndjson")) {
            return;
        }

        $acordos = DB::table('campanha_acordos')->whereNotNull('importado_de')->get(['id', 'importado_de', 'valor'])->keyBy('importado_de');
        $parcelas = DB::table('campanha_acordo_parcelas')->select('acordo_id', DB::raw('count(*) as n'), DB::raw('sum(valor) as soma'))->groupBy('acordo_id')->get()->keyBy('acordo_id');
        $pagamentos = DB::table('campanha_pagamentos')->where('importado_de', 'like', 'hiper:%')->get(['importado_de', 'valor', 'estornado_em'])->keyBy('importado_de');

        $n = $aqui = $faltando = $nPag = $pagAqui = $pagFaltando = 0;
        $valorHiper = $valorAqui = $parcHiper = $parcAqui = $pagHiper = $pagAquiSoma = 0;

        foreach ($this->ler('acordos.ndjson') as $r) {
            $n++;
            $acordo = $acordos[$r['_id']] ?? null;
            $parcelasHiper = array_values($r['parcelasPagamento'] ?? []);

            if (! $acordo) {
                $faltando++;
                $this->problema('Acordos da campanha', "acordo de {$r['fornecedor']} não está aqui");
            } else {
                $aqui++;
                $valorHiper += (int) ($r['valorInicialCentavos'] ?? 0);
                $valorAqui += $this->centavos((float) $acordo->valor);
                $parcHiper += array_sum(array_map(fn ($p) => (int) $p['valorCentavos'], $parcelasHiper));
                $parcAqui += $this->centavos((float) ($parcelas[$acordo->id]->soma ?? 0));
                if ((int) ($parcelas[$acordo->id]->n ?? 0) !== count($parcelasHiper)) {
                    $faltando++;
                    $this->problema('Acordos da campanha', "acordo de {$r['fornecedor']}: " . count($parcelasHiper) . ' parcelas no Hiper, ' . (int) ($parcelas[$acordo->id]->n ?? 0) . ' aqui');
                }
            }

            foreach ($r['pagamentosExternos'] ?? [] as $pg) {
                $nPag++;
                $aquiPg = $pagamentos['hiper:' . strtolower((string) $pg['_id'])] ?? null;
                if (! $aquiPg) {
                    $pagFaltando++;
                    $this->problema('Pagamentos fora da nota', "pagamento de {$this->reais((int) $pg['valorCentavos'])} em {$pg['dataPagamento']} ({$r['fornecedor']}) não está aqui");
                    continue;
                }
                $pagAqui++;
                // Só os que valem (não estornados), dos dois lados
                if (empty($pg['estornadoEm'])) {
                    $pagHiper += (int) $pg['valorCentavos'];
                }
                if (! $aquiPg->estornado_em) {
                    $pagAquiSoma += $this->centavos((float) $aquiPg->valor);
                }
            }
        }

        $this->linhas['Acordos da campanha'] = [$n, $aqui, [], $faltando];
        $this->linhas['Pagamentos fora da nota'] = [$nPag, $pagAqui, [], $pagFaltando];
        $this->valores['Acordos: valor combinado'] = [$valorHiper, $valorAqui];
        $this->valores['Acordos: parcelas do plano'] = [$parcHiper, $parcAqui];
        $this->valores['Pagamentos fora da nota (não estornados)'] = [$pagHiper, $pagAquiSoma];
    }

    private function campanhaNotas(): void
    {
        if (! is_file("{$this->pasta}/campanha-notas.ndjson")) {
            return;
        }

        $aquiNotas = DB::table('campanha_notas')->whereNotNull('importado_de')->pluck('valor_total_nota', 'importado_de');

        $n = $aqui = $faltando = 0;
        $motivos = [];
        $totalHiper = $totalAqui = 0;

        foreach ($this->ler('campanha-notas.ndjson') as $c) {
            $n++;
            if ($aquiNotas->has($c['_id'])) {
                $aqui++;
                $totalHiper += (float) ($c['valorTotalNota'] ?? 0) > 0 ? $this->centavos((float) $c['valorTotalNota']) : 0;
                $totalAqui += $this->centavos((float) ($aquiNotas[$c['_id']] ?? 0));
                continue;
            }

            $numero = ltrim(preg_replace('/\D/', '', (string) ($c['numeroNFe'] ?? '')), '0');
            if ($numero !== '' && (DB::table('campanha_notas')->where('numero_nfe', $numero)->exists() || DB::table('padaria_compras')->where('numero_nfe', $numero)->exists())) {
                $motivos['NF-e já lançada aqui'] = ($motivos['NF-e já lançada aqui'] ?? 0) + 1;
                $this->avisos[] = "Nota da campanha NF-e {$numero} do Hiper não entrou porque essa NF-e já está lançada aqui: confira se é a mesma nota.";
            } else {
                $faltando++;
                $this->problema('Notas da campanha', "NF-e {$c['numeroNFe']} de {$c['dataCompra']} não está aqui");
            }
        }

        $this->linhas['Notas da campanha'] = [$n, $aqui, $motivos, $faltando];
        $this->valores['Notas da campanha (valor total da nota)'] = [$totalHiper, $totalAqui];
    }

    private function transferencias(array $lojas): void
    {
        $aquiPorHiper = DB::table('padaria_transferencias')->whereNotNull('importado_de')->pluck('id', 'importado_de');
        $itensAqui = DB::table('padaria_transferencia_itens')->select('transferencia_id', DB::raw('count(*) as n'))->groupBy('transferencia_id')->pluck('n', 'transferencia_id');

        $n = $aqui = $faltando = 0;
        $motivos = [];
        foreach ($this->ler('transferencias.ndjson') as $t) {
            $n++;
            if ($id = $aquiPorHiper[$t['_id']] ?? null) {
                $aqui++;
                if ((int) ($itensAqui[$id] ?? 0) !== count($t['itens'] ?? [])) {
                    $faltando++;
                    $this->problema('Transferências', 'transferência de ' . ($t['data'] ?? $t['createdAt'] ?? '?') . ': itens diferentes');
                }
                continue;
            }
            if (! isset($lojas[$t['origem'] ?? ''], $lojas[$t['destino'] ?? ''])) {
                $motivos['loja não encontrada'] = ($motivos['loja não encontrada'] ?? 0) + 1;
            } else {
                $faltando++;
                $this->problema('Transferências', 'transferência de ' . ($t['data'] ?? $t['createdAt'] ?? '?') . ' não está aqui');
            }
        }
        $this->linhas['Transferências da Padaria'] = [$n, $aqui, $motivos, $faltando];
    }

    /** @return array<string,int> _id da ficha no Hiper → id daqui */
    private function fichas(): array
    {
        $aquiPorHiper = DB::table('fichas_cadastro')->whereNotNull('origem_id')->pluck('id', 'origem_id');
        $comentariosAqui = DB::table('ficha_comentarios')->select('ficha_id', DB::raw('count(*) as n'))->groupBy('ficha_id')->pluck('n', 'ficha_id');

        $n = $aqui = $faltando = $nCom = $comAqui = $comFaltando = 0;
        foreach ($this->ler('fichas.ndjson') as $f) {
            $n++;
            $id = $aquiPorHiper[$f['_id']] ?? null;
            $comentarios = count($f['comentarios'] ?? []);
            $nCom += $comentarios;
            if (! $id) {
                $faltando++;
                $comFaltando += $comentarios;
                $this->problema('Fichas do Cadastro', 'ficha de ' . ($f['descricao'] ?? '?') . ' não está aqui');
                continue;
            }
            $aqui++;
            $daqui = (int) ($comentariosAqui[$id] ?? 0);
            $comAqui += min($daqui, $comentarios);
            if ($daqui < $comentarios) {
                $comFaltando += $comentarios - $daqui;
                $this->problema('Comentários das fichas', 'ficha de ' . ($f['descricao'] ?? '?') . ": {$comentarios} comentários no Hiper, {$daqui} aqui");
            }
        }
        $this->linhas['Fichas do Cadastro'] = [$n, $aqui, [], $faltando];
        $this->linhas['Comentários das fichas'] = [$nCom, $comAqui, [], $comFaltando];

        return $aquiPorHiper->all();
    }

    private function fotos(array $fichas): void
    {
        $caminhos = DB::table('ficha_fotos')->where('caminho', 'like', '%/hiper-%')->pluck('caminho')->flip();
        $limite = now()->subDays(FichaFoto::DIAS_DE_VALIDADE);

        $n = $aqui = $faltando = 0;
        $motivos = [];
        $soma = function (string $m) use (&$motivos) {
            $motivos[$m] = ($motivos[$m] ?? 0) + 1;
        };

        foreach ($this->ler('fotos.ndjson') as $foto) {
            $n++;
            $fichaId = $fichas[$foto['ficha'] ?? ''] ?? null;
            $nomes = $fichaId ? ["fichas/{$fichaId}/hiper-{$foto['_id']}.jpg", "fichas/{$fichaId}/hiper-{$foto['_id']}.webp"] : [];
            if ($fichaId && (isset($caminhos[$nomes[0]]) || isset($caminhos[$nomes[1]]))) {
                $aqui++;
                continue;
            }

            $prazo = ! empty($foto['createdAt']) ? CarbonImmutable::parse($foto['createdAt']) : null;
            $conteudo = @file_get_contents($this->pasta . '/' . ($foto['arquivo'] ?? ''));
            if (! $fichaId) {
                $soma('ficha não importada');
            } elseif ($prazo && $prazo->lessThanOrEqualTo($limite)) {
                $soma('prazo de 14 dias vencido (o sistema apaga, como o Hiper)');
            } elseif ($conteudo === false || ! FotosDaFicha::tipoReal($conteudo)) {
                $soma('arquivo ausente ou não é JPEG/WebP');
            } else {
                $faltando++;
                $this->problema('Fotos das fichas', "foto {$foto['_id']} não está aqui");
            }
        }
        $this->linhas['Fotos das fichas'] = [$n, $aqui, $motivos, $faltando];
    }

    private function historico(): void
    {
        if (! is_file("{$this->pasta}/historico.ndjson")) {
            return;
        }

        $n = $aqui = 0;
        $lote = [];
        $conferir = function () use (&$lote, &$aqui) {
            if ($lote) {
                $aqui += DB::table('hiper_historico')->whereIn('importado_de', $lote)->count();
                $lote = [];
            }
        };
        foreach ($this->ler('historico.ndjson') as $h) {
            $n++;
            $lote[] = (string) $h['_id'];
            if (count($lote) === 500) {
                $conferir();
            }
        }
        $conferir();

        $this->linhas['Histórico de ações'] = [$n, $aqui, [], $n - $aqui];
        if ($n !== $aqui) {
            $this->problema('Histórico de ações', ($n - $aqui) . ' ações do Hiper não estão aqui');
        }
    }

    private function formulario(): void
    {
        if (! is_file("{$this->pasta}/formulario.json")) {
            return;
        }
        $tem = DB::table('ficha_formulario')->exists();
        $this->linhas['Formulário da ficha'] = [1, $tem ? 1 : 0, [], $tem ? 0 : 1];
        if (! $tem) {
            $this->problema('Formulário da ficha', 'o formulário do Hiper não está aqui');
        }
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private function ler(string $arquivo): \Generator
    {
        $caminho = "{$this->pasta}/{$arquivo}";
        if (! is_file($caminho)) {
            throw new RuntimeException("Falta {$arquivo} na pasta da exportação.");
        }
        foreach (new SplFileObject($caminho) as $linha) {
            if (trim((string) $linha) !== '') {
                yield json_decode($linha, true, flags: JSON_THROW_ON_ERROR);
            }
        }
    }

    private function centavos(float $reais): int
    {
        return (int) round($reais * 100);
    }

    private function reais(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '') . 'R$ ' . number_format(abs($centavos) / 100, 2, ',', '.');
    }

    private function problema(string $parte, string $texto): void
    {
        $da = array_filter($this->problemas, fn ($p) => str_starts_with($p, "{$parte}:"));
        if (count($da) < 10) {
            $this->problemas[] = "{$parte}: {$texto}";
        }
    }
}
