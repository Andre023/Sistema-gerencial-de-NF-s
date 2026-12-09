<?php

namespace App\Console\Commands;

use App\Models\CampanhaAcordo;
use App\Models\CampanhaFornecedor;
use App\Models\CampanhaNota;
use App\Models\CompraPadaria;
use App\Models\FichaCadastro;
use App\Models\FichaFoto;
use App\Models\FichaFormulario;
use App\Models\Fornecedor;
use App\Models\Loja;
use App\Models\PerfilAcesso;
use App\Models\TransferenciaPadaria;
use App\Models\User;
use App\Models\UsuarioAcesso;
use App\Support\Campanha\RepetidosDaVirada;
use App\Support\Telas;
use App\Support\Cadastro\FotosDaFicha;
use App\Support\Padaria\FornecedorDaPadaria;
use App\Support\Padaria\ProdutoPadaria;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SplFileObject;

/**
 * Traz para cá os dados do Hiper Compras exportados por
 * scripts/hiper-compras/exportar.cjs: lojas, notas da Padaria,
 * transferências, a Campanha de aniversário (acordos com plano e pagamentos,
 * e as notas que os abatem), fichas do Cadastro (fotos e comentários) e o
 * formulário.
 *
 * Regras (as do banco de produção):
 * - Só grava nas tabelas novas. Nada que já existe aqui é alterado.
 * - Pode rodar de novo: cada linha guarda o _id do Hiper (importado_de /
 *   origem_id) e o que já veio é pulado.
 * - O cadastro de fornecedores só GANHA linhas com --criar-fornecedores; sem
 *   isso, a nota se liga a um fornecedor que já existe (CNPJ ou nome) ou fica
 *   só com o nome que veio.
 * - --simular faz tudo dentro de uma transação desfeita no fim e não grava
 *   foto: serve para ver o relatório antes.
 */
class ImportarHiperCompras extends Command
{
    protected $signature = 'hiper:importar
        {pasta : A pasta gerada pelo scripts/hiper-compras/exportar.cjs}
        {--simular : Confere tudo e mostra o relatório, sem gravar nada}
        {--com-acessos : Dá às contas daqui (pelo e-mail ou pelo nome) as telas que a pessoa usava no Hiper Compras (Padaria, Cadastro, Campanha) e a função no Cadastro}
        {--criar-fornecedores : Cria no cadastro de fornecedores os que as notas trazem e não existem aqui}';

    protected $description = 'Importa lojas, notas da Padaria, transferências e fichas do Cadastro exportadas do Hiper Compras';

    private string $pasta;
    private bool $simular;

    /** _id do usuário no Hiper → id da conta aqui (mesmo e-mail). */
    private array $usuarios = [];
    /** _id do usuário no Hiper → nome (para "quem fez" quando não há conta aqui). */
    private array $nomes = [];
    /** _id da loja no Hiper → id da loja aqui. */
    private array $lojas = [];
    /** "CNPJ|NOME" → id do fornecedor (ou null). */
    private array $fornecedores = [];
    /** _id do acordo no Hiper → id do acordo aqui. */
    private array $acordos = [];
    /** Catálogo de fornecedores do Hiper: nome comparável → CNPJ/CPF (só para ligar). */
    private array $catalogo = [];
    /** E-mail (minúsculo) → id da conta aqui. */
    private array $porEmail = [];
    /** NF-e puladas porque já existiam aqui (vão num aviso só). */
    private array $nfesRepetidas = [];

    private array $relatorio = [];
    private array $avisos = [];

    public function handle(): int
    {
        $this->pasta = rtrim((string) $this->argument('pasta'), '/\\');
        $this->simular = (bool) $this->option('simular');
        $this->usuarios = $this->nomes = $this->lojas = $this->fornecedores = $this->acordos = $this->catalogo = $this->porEmail = $this->nfesRepetidas = $this->relatorio = $this->avisos = [];

        $manifesto = $this->lerJson('manifesto.json');
        if (($manifesto['formato'] ?? null) !== 1) {
            $this->error('A pasta não parece uma exportação do Hiper Compras (manifesto.json com formato 1).');

            return self::FAILURE;
        }

        $this->info(($this->simular ? 'SIMULAÇÃO — nada será gravado. ' : '') . "Exportação de {$manifesto['exportadoEm']}.");

        if ($this->simular) {
            DB::beginTransaction();
        }

        try {
            $this->usuarios();
            $this->catalogo();
            $this->lojas();
            $this->compras();
            $this->acordos();
            $this->campanhaNotas();
            $this->transferencias();
            $fichas = $this->fichas();
            $this->fotos($fichas);
            $this->formulario();
            $this->historico();
            if ($this->option('com-acessos')) {
                $this->acessos();
            }
        } finally {
            if ($this->simular) {
                DB::rollBack();
            }
        }

        $this->newLine();
        $this->table(['O quê', 'Quantos'], collect($this->relatorio)->map(fn($n, $k) => [$k, $n])->values()->all());
        if ($n = count($this->nfesRepetidas)) {
            $this->avisos[] = "NF-e que já existiam aqui e não foram importadas de novo ({$n}): " . implode(', ', array_slice($this->nfesRepetidas, 0, 20))
                . ($n > 20 ? ' e mais ' . ($n - 20) . '.' : '.');
        }
        foreach (array_unique($this->avisos) as $aviso) {
            $this->warn($aviso);
        }
        $this->info($this->simular ? 'Simulação concluída: nada foi gravado.' : 'Importação concluída.');
        $this->line(sprintf('Memória máxima usada: %.0f MB.', memory_get_peak_usage(true) / 1048576));

        return self::SUCCESS;
    }

    // ─── Usuários (só para casar com as contas daqui) ────────────────────────

    private function usuarios(): void
    {
        $contas = User::where('role', '!=', User::ROLE_SISTEMA)->get(['id', 'name', 'email']);
        $porEmail = $contas->mapWithKeys(fn(User $u) => [mb_strtolower(trim($u->email)) => $u->id]);
        $this->porEmail = $porEmail->all();
        $semEmail = [];
        $semConta = [];

        foreach ($this->linhas('usuarios.ndjson') as $u) {
            $this->nomes[$u['_id']] = (string) ($u['nome'] ?? '');
            $id = $porEmail[mb_strtolower(trim((string) ($u['email'] ?? '')))] ?? null;
            if ($id) {
                $this->usuarios[$u['_id']] = $id;
                $this->contar('Usuários do Hiper com conta aqui (mesmo e-mail)');
            } else {
                $semEmail[] = $u;
            }
        }

        // Pedido do Samuell (09/12/2026): quem tem conta no Hiper tem conta aqui,
        // às vezes com outro e-mail. Sem e-mail igual, liga pelo NOME — só quando
        // há exatamente uma conta compatível (nome igual ou que contém todas as
        // palavras do nome do Hiper) e ela ainda não foi ligada a outra pessoa.
        $jaLigadas = array_flip($this->usuarios);
        foreach ($semEmail as $u) {
            $conta = $this->contaPeloNome((string) ($u['nome'] ?? ''), $contas->reject(fn(User $c) => isset($jaLigadas[$c->id])));
            if ($conta) {
                $this->usuarios[$u['_id']] = $conta->id;
                $jaLigadas[$conta->id] = $u['_id'];
                $this->contar('Usuários do Hiper com conta aqui (pelo nome, e-mail diferente)');
                $this->avisos[] = "Ligado pelo nome: {$u['nome']} do Hiper é a conta {$conta->name} ({$conta->email}) daqui.";
            } else {
                $semConta[] = trim(($u['nome'] ?? '?') . (! empty($u['email']) ? " ({$u['email']})" : ''));
                $this->contar('Usuários do Hiper sem conta aqui');
            }
        }

        // As contas não são criadas aqui (decisão de 08/12/2026): a lista vai
        // para o admin criar em Usuários, com o papel certo. Senha nunca vem.
        if ($semConta) {
            $this->avisos[] = 'Sem conta aqui (crie em Usuários; até lá o nome fica nas fichas e acordos, sem avisos): ' . implode(', ', $semConta) . '.';
        }
    }

    /**
     * A conta daqui com o mesmo nome: igual (sem acento, maiúscula ou espaço a
     * mais) ou, não havendo, a única cujo nome contém todas as palavras do nome
     * do Hiper ("Leonardo" → "Leonardo Magalhães"). Mais de uma: nenhuma.
     */
    private function contaPeloNome(string $nome, \Illuminate\Support\Collection $contas): ?User
    {
        $normal = fn(string $n) => trim(preg_replace('/\s+/', ' ', mb_strtolower(\Illuminate\Support\Str::ascii($n))));
        $alvo = $normal($nome);
        if (mb_strlen($alvo) < 3) {
            return null;
        }

        $iguais = $contas->filter(fn(User $c) => $normal($c->name) === $alvo);
        if ($iguais->count() === 1) {
            return $iguais->first();
        }
        if ($iguais->count() > 1) {
            return null;
        }

        $palavras = explode(' ', $alvo);
        $contem = $contas->filter(fn(User $c) => ! array_diff($palavras, explode(' ', $normal($c->name))));

        return $contem->count() === 1 ? $contem->first() : null;
    }

    // ─── Lojas ───────────────────────────────────────────────────────────────

    private function lojas(): void
    {
        foreach ($this->linhas('lojas.ndjson') as $l) {
            if ($ja = Loja::where('importado_de', $l['_id'])->value('id')) {
                $this->lojas[$l['_id']] = $ja;
                $this->contar('Lojas já importadas antes');
                continue;
            }

            $nome = trim((string) $l['nome']);
            $igual = Loja::where('codigo', (int) $l['codigo'])->orWhere('nome', $nome)->first();
            if ($igual) {
                $this->lojas[$l['_id']] = $igual->id;
                $this->contar('Lojas que já existiam aqui (mesmo código ou nome), mantidas como estão');
                continue;
            }

            $cnpj = preg_replace('/\D/', '', (string) ($l['cnpj'] ?? ''));
            $loja = Loja::create([
                'codigo' => (int) $l['codigo'], 'nome' => $nome, 'cnpj' => strlen($cnpj) === 14 ? $cnpj : null,
                'ativa' => (bool) ($l['ativa'] ?? true), 'importado_de' => $l['_id'],
                'created_at' => $this->data($l['createdAt'] ?? null), 'updated_at' => $this->data($l['updatedAt'] ?? null),
            ]);
            $this->lojas[$l['_id']] = $loja->id;
            $this->contar('Lojas importadas');
        }
    }

    // ─── Notas da Padaria ────────────────────────────────────────────────────

    private function compras(): void
    {
        $lote = [];
        foreach ($this->linhas('compras.ndjson') as $c) {
            $lote[] = $c;
            if (count($lote) === 200) {
                $this->gravarCompras($lote);
                $lote = [];
            }
        }
        $this->gravarCompras($lote);
    }

    private function gravarCompras(array $lote): void
    {
        if (! $lote) {
            return;
        }

        $jaVieram = CompraPadaria::whereIn('importado_de', array_column($lote, '_id'))->pluck('importado_de')->flip();

        $this->emTransacao(function () use ($lote, $jaVieram) {
            foreach ($lote as $c) {
                if (isset($jaVieram[$c['_id']])) {
                    $this->contar('Notas já importadas antes');
                    continue;
                }

                $lojaId = $this->lojas[$c['lojaDestino'] ?? ''] ?? null;
                if (! $lojaId) {
                    $this->contar('Notas puladas: loja não encontrada');
                    continue;
                }

                $numero = ltrim(preg_replace('/\D/', '', (string) ($c['numeroNFe'] ?? '')), '0');
                if ($numero !== '' && CompraPadaria::where('numero_nfe', $numero)->exists()) {
                    $this->contar('Notas puladas: NF-e já lançada aqui');
                    $this->nfesRepetidas[] = $numero;
                    continue;
                }

                $tipo = (string) ($c['tipoCompra'] ?? 'Para venda');
                if (! in_array($tipo, CompraPadaria::TIPOS, true)) {
                    $this->contar("Notas com tipo \"{$tipo}\" gravadas como \"Outros\"");
                    $tipo = 'Outros';
                }

                $itens = array_values(array_filter($c['itens'] ?? [], fn($i) => trim((string) ($i['descricao'] ?? '')) !== ''));
                $total = round(array_sum(array_map(fn($i) => (float) ($i['quantidade'] ?? 0) * (float) ($i['custoUnitario'] ?? 0), $itens)), 2);
                if (abs($total - (float) ($c['custoTotalCompra'] ?? $total)) > 0.01) {
                    $this->contar('Notas com total recalculado pelos itens');
                }

                $nome = trim((string) ($c['fornecedor'] ?? '')) ?: 'Fornecedor não informado';
                $cnpj = preg_replace('/\D/', '', (string) ($c['cnpjFornecedor'] ?? ''));

                $compra = CompraPadaria::create([
                    'loja_id' => $lojaId, 'tipo_compra' => $tipo,
                    'fornecedor_id' => $this->fornecedor($nome, $cnpj),
                    'fornecedor_nome' => mb_substr($nome, 0, 255), 'fornecedor_cnpj' => $cnpj,
                    'cnpj_destinatario' => preg_replace('/\D/', '', (string) ($c['cnpjDestinatario'] ?? '')),
                    'numero_nfe' => $numero !== '' ? $numero : null,
                    'data_compra' => substr((string) $c['dataCompra'], 0, 10),
                    'valor_total' => $total, 'importado_de' => $c['_id'],
                    'created_at' => $this->data($c['createdAt'] ?? null), 'updated_at' => $this->data($c['updatedAt'] ?? null),
                ]);

                DB::table('padaria_compra_itens')->insert(array_map(fn($i, $ordem) => [
                    'compra_id' => $compra->id, 'ordem' => $ordem,
                    'descricao' => mb_substr(trim((string) $i['descricao']), 0, 255),
                    'quantidade' => (float) ($i['quantidade'] ?? 0), 'custo_unitario' => (float) ($i['custoUnitario'] ?? 0),
                    'gtin' => mb_substr(trim((string) ($i['gtin'] ?? '')), 0, 20),
                    'referencia_fornecedor' => mb_substr(trim((string) ($i['referenciaFornecedor'] ?? '')), 0, 60),
                    'produto_chave' => ProdutoPadaria::chave($i['descricao']),
                    'produto_gtin' => ProdutoPadaria::gtin($i['gtin'] ?? ''),
                ], $itens, array_keys($itens)));

                $this->contar('Notas importadas');
                $this->contar('Itens de notas importados', count($itens));
            }
        });
    }

    /** O fornecedor do cadastro daqui, sem criar (a não ser com --criar-fornecedores). */
    private function fornecedor(string $nome, string $cnpj): ?int
    {
        $chave = $cnpj . '|' . mb_strtoupper($nome);
        if (array_key_exists($chave, $this->fornecedores)) {
            return $this->fornecedores[$chave];
        }

        if ($this->option('criar-fornecedores')) {
            $antes = Fornecedor::count();
            $id = FornecedorDaPadaria::resolver($nome, $cnpj)->id;
            if (Fornecedor::count() > $antes) {
                $this->contar('Fornecedores criados no cadastro');
            }
        } else {
            $achado = (strlen($cnpj) === 14 ? FornecedorDaPadaria::comCnpj(Fornecedor::query(), $cnpj)->orderBy('id')->first() : null)
                ?? Fornecedor::where('nome', mb_strtoupper(trim($nome)))->first();
            // Sem CNPJ (ou com um que não está aqui), o catálogo do Hiper pode
            // trazer o documento pelo nome: serve só para ligar, nada é criado.
            $doCatalogo = $this->catalogo[CampanhaFornecedor::chaveDe($nome)] ?? '';
            if (! $achado && strlen($doCatalogo) === 14 && $doCatalogo !== $cnpj) {
                $achado = FornecedorDaPadaria::comCnpj(Fornecedor::query(), $doCatalogo)->orderBy('id')->first();
                if ($achado) {
                    $this->contar('Fornecedores ligados ao cadastro daqui pelo catálogo do Hiper');
                }
            }
            $id = $achado?->efetivo()->id;
            if (! $id) {
                $this->contar('Fornecedores das notas sem cadastro aqui (a nota guarda o nome)');
            }
        }

        return $this->fornecedores[$chave] = $id;
    }

    // ─── Campanha de aniversário: acordos e notas ────────────────────────────

    /**
     * Os acordos (valores a receber) da campanha, com o plano de parcelas e os
     * pagamentos fora da nota — estornados inclusive, para o histórico ficar
     * igual. Exportação antiga, sem acordos.ndjson: pula.
     */
    private function acordos(): void
    {
        foreach ($this->linhas('acordos.ndjson', opcional: true) as $r) {
            $this->emTransacao(function () use ($r) {
                if ($ja = CampanhaAcordo::where('importado_de', $r['_id'])->value('id')) {
                    $this->acordos[$r['_id']] = $ja;
                    $this->contar('Acordos da campanha já importados antes');
                    // A lista de atendidos pode ter sido copiada depois da primeira importação
                    $this->valeODoHiper($ja);
                    // Conta criada depois da primeira importação: liga agora (só onde estava vazio).
                    $ligou = $this->ligarConta('campanha_acordos', ['id' => $ja], 'comprador_id', $r['compradorId'] ?? null)
                        + $this->ligarConta('campanha_acordos', ['id' => $ja], 'lancado_por_id', $r['lancadoPorId'] ?? null);
                    foreach ($r['pagamentosExternos'] ?? [] as $pg) {
                        $ligou += $this->ligarConta('campanha_pagamentos', ['uuid' => strtolower((string) $pg['_id'])], 'registrado_por_id', $pg['registradoPorId'] ?? null);
                    }
                    if ($ligou) {
                        $this->contar('Acordos ligados agora a contas criadas depois');
                    }

                    return;
                }

                $nome = mb_substr(trim((string) ($r['fornecedor'] ?? '')) ?: 'Fornecedor não informado', 0, 160);
                $cnpj = preg_replace('/\D/', '', (string) ($r['cnpjFornecedor'] ?? ''));
                $cnpj = in_array(strlen($cnpj), [11, 14], true) ? $cnpj : '';
                $chave = CampanhaFornecedor::chaveDe($nome);

                $acordo = CampanhaAcordo::create([
                    'fornecedor' => $nome, 'chave' => $chave, 'cnpj' => $cnpj, 'fornecedor_id' => $this->fornecedor($nome, $cnpj),
                    'descricao' => mb_substr((string) ($r['descricaoAcordo'] ?? ''), 0, 120),
                    'observacoes' => trim((string) ($r['observacoes'] ?? '')) ?: null,
                    'comprador_id' => $this->usuarios[$r['compradorId'] ?? ''] ?? null, 'comprador_nome' => (string) ($r['compradorNome'] ?? ''),
                    'lancado_por_id' => $this->usuarios[$r['lancadoPorId'] ?? ''] ?? null, 'lancado_por_nome' => (string) ($r['lancadoPorNome'] ?? ''),
                    'valor' => ((int) ($r['valorInicialCentavos'] ?? 0)) / 100,
                    'vencimento' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['vencimentoNota'] ?? '')) ? $r['vencimentoNota'] : null,
                    'ativo' => (bool) ($r['ativo'] ?? true), 'excluido_em' => $this->data($r['excluidoEm'] ?? null),
                    'importado_de' => $r['_id'],
                    'created_at' => $this->data($r['createdAt'] ?? null), 'updated_at' => $this->data($r['updatedAt'] ?? null),
                ]);
                $this->acordos[$r['_id']] = $acordo->id;
                $this->valeODoHiper($acordo->id);
                $this->contar($acordo->excluido_em ? 'Acordos da campanha importados (excluídos no Hiper, ficam escondidos)' : 'Acordos da campanha importados');
                if (! empty($r['compradorId']) && ! isset($this->usuarios[$r['compradorId']])) {
                    $this->contar('Acordos cujo comprador não tem conta aqui (fica o nome)');
                }

                $parcelas = [];
                foreach (array_values($r['parcelasPagamento'] ?? []) as $ordem => $p) {
                    $parcela = $acordo->parcelas()->create([
                        'ordem' => $ordem, 'valor' => ((int) $p['valorCentavos']) / 100,
                        'vencimento' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['vencimento'] ?? '')) ? $p['vencimento'] : null,
                        'forma' => (string) ($p['forma'] ?? 'outro'), 'recebido_em' => $this->data($p['recebidoEm'] ?? null),
                        'importado_de' => $p['_id'] ?? null,
                    ]);
                    $parcelas[(string) ($p['_id'] ?? '')] = $parcela->id;
                    $this->contar('Parcelas de acordos importadas');
                }

                foreach ($r['pagamentosExternos'] ?? [] as $pg) {
                    $acordo->pagamentos()->create([
                        'uuid' => strtolower((string) $pg['_id']), 'parcela_id' => $parcelas[(string) ($pg['parcelaId'] ?? '')] ?? null,
                        'valor' => ((int) $pg['valorCentavos']) / 100, 'data' => $pg['dataPagamento'], 'forma' => (string) $pg['forma'],
                        'numero_nota' => (string) ($pg['numeroNota'] ?? ''), 'observacao' => mb_substr((string) ($pg['observacao'] ?? ''), 0, 200),
                        'lote' => isset($pg['loteId']) ? strtolower((string) $pg['loteId']) : null,
                        'registrado_por_id' => $this->usuarios[$pg['registradoPorId'] ?? ''] ?? null, 'registrado_por_nome' => (string) ($pg['registradoPorNome'] ?? ''),
                        'estornado_em' => $this->data($pg['estornadoEm'] ?? null),
                        'estornado_por_id' => $this->usuarios[$pg['estornadoPorId'] ?? ''] ?? null, 'estornado_por_nome' => (string) ($pg['estornadoPorNome'] ?? ''),
                        'importado_de' => 'hiper:' . strtolower((string) $pg['_id']),
                        'created_at' => $this->data($pg['registradoEm'] ?? null), 'updated_at' => $this->data($pg['estornadoEm'] ?? $pg['registradoEm'] ?? null),
                    ]);
                    $this->contar('Pagamentos fora da nota importados');
                }
            });
        }
    }

    /** As notas da campanha, ligadas ao acordo que abatiam no Hiper. */
    private function campanhaNotas(): void
    {
        foreach ($this->linhas('campanha-notas.ndjson', opcional: true) as $c) {
            $this->emTransacao(function () use ($c) {
                if (CampanhaNota::where('importado_de', $c['_id'])->exists()) {
                    $this->contar('Notas da campanha já importadas antes');

                    return;
                }
                $numero = ltrim(preg_replace('/\D/', '', (string) ($c['numeroNFe'] ?? '')), '0');
                if ($numero !== '' && (CampanhaNota::where('numero_nfe', $numero)->exists() || CompraPadaria::where('numero_nfe', $numero)->exists())) {
                    $this->contar('Notas da campanha puladas: NF-e já lançada aqui');
                    $this->nfesRepetidas[] = $numero;

                    return;
                }

                $itens = array_values(array_filter($c['itens'] ?? [], fn($i) => trim((string) ($i['descricao'] ?? '')) !== ''));
                $produtos = round(array_sum(array_map(fn($i) => (float) ($i['quantidade'] ?? 0) * (float) ($i['custoUnitario'] ?? 0), $itens)), 2);
                $total = (float) ($c['valorTotalNota'] ?? 0) > 0 ? round((float) $c['valorTotalNota'], 2) : null;
                $nome = trim((string) ($c['fornecedor'] ?? '')) ?: 'Fornecedor não informado';
                $cnpj = preg_replace('/\D/', '', (string) ($c['cnpjFornecedor'] ?? ''));
                $acordo = $this->acordos[$c['recebivelFornecedor'] ?? ''] ?? null;

                $nota = CampanhaNota::create([
                    'acordo_id' => $acordo, 'loja_id' => $this->lojas[$c['lojaDestino'] ?? ''] ?? null,
                    'fornecedor_id' => $this->fornecedor($nome, $cnpj), 'fornecedor_nome' => mb_substr($nome, 0, 255),
                    'fornecedor_cnpj' => mb_substr($cnpj, 0, 14), 'cnpj_destinatario' => mb_substr(preg_replace('/\D/', '', (string) ($c['cnpjDestinatario'] ?? '')), 0, 14),
                    'numero_nfe' => $numero !== '' ? $numero : null, 'data_compra' => substr((string) $c['dataCompra'], 0, 10),
                    'valor_produtos' => $produtos, 'valor_total_nota' => $total, 'valor_abatido' => $total ?: $produtos,
                    'importado_de' => $c['_id'],
                    'created_at' => $this->data($c['createdAt'] ?? null), 'updated_at' => $this->data($c['updatedAt'] ?? null),
                ]);
                foreach ($itens as $ordem => $i) {
                    $nota->itens()->create([
                        'ordem' => $ordem, 'descricao' => mb_substr(trim((string) $i['descricao']), 0, 255),
                        'quantidade' => (float) ($i['quantidade'] ?? 0), 'custo_unitario' => (float) ($i['custoUnitario'] ?? 0),
                        'gtin' => mb_substr(trim((string) ($i['gtin'] ?? '')), 0, 20), 'referencia_fornecedor' => mb_substr(trim((string) ($i['referenciaFornecedor'] ?? '')), 0, 60),
                    ]);
                }
                $this->contar('Notas da campanha importadas');
                if (! $acordo && ! empty($c['recebivelFornecedor'])) {
                    $this->contar('Notas da campanha cujo acordo não veio (ficam sem acordo)');
                }
            });
        }
    }

    // ─── Transferências ──────────────────────────────────────────────────────

    private function transferencias(): void
    {
        $this->emTransacao(function () {
            foreach ($this->linhas('transferencias.ndjson') as $t) {
                if (TransferenciaPadaria::where('importado_de', $t['_id'])->exists()) {
                    $this->contar('Transferências já importadas antes');
                    continue;
                }
                $origem = $this->lojas[$t['origem'] ?? ''] ?? null;
                $destino = $this->lojas[$t['destino'] ?? ''] ?? null;
                if (! $origem || ! $destino) {
                    $this->contar('Transferências puladas: loja não encontrada');
                    continue;
                }

                $transferencia = TransferenciaPadaria::create([
                    'loja_origem_id' => $origem, 'loja_destino_id' => $destino,
                    'data_transferencia' => substr((string) ($t['dataTransferencia'] ?? $t['createdAt']), 0, 10),
                    'observacao' => isset($t['observacao']) ? mb_substr((string) $t['observacao'], 0, 1000) : null,
                    'importado_de' => $t['_id'],
                    'created_at' => $this->data($t['createdAt'] ?? null), 'updated_at' => $this->data($t['updatedAt'] ?? null),
                ]);
                foreach (array_values($t['itens'] ?? []) as $ordem => $i) {
                    $transferencia->itens()->create([
                        'ordem' => $ordem, 'descricao' => mb_substr(trim((string) $i['descricao']), 0, 255),
                        'quantidade' => (float) $i['quantidade'], 'gtin' => mb_substr(trim((string) ($i['gtin'] ?? '')), 0, 20),
                    ]);
                }
                $this->contar('Transferências importadas');
            }
        });
    }

    // ─── Fichas do Cadastro ──────────────────────────────────────────────────

    /** @return array<string,int> _id da ficha no Hiper → id aqui */
    private function fichas(): array
    {
        $mapa = [];

        $this->emTransacao(function () use (&$mapa) {
            foreach ($this->linhas('fichas.ndjson') as $f) {
                if ($ja = FichaCadastro::where('origem_id', $f['_id'])->value('id')) {
                    $mapa[$f['_id']] = $ja;
                    $this->contar('Fichas já importadas antes');
                    $ligou = $this->ligarConta('fichas_cadastro', ['id' => $ja], 'responsavel_id', $f['responsavel'] ?? null)
                        + $this->ligarConta('fichas_cadastro', ['id' => $ja], 'tratado_por_id', $f['tratadoPorId'] ?? null);
                    if ($ligou) {
                        $this->contar('Fichas ligadas agora a contas criadas depois');
                    }
                    continue;
                }

                $status = in_array($f['status'] ?? '', FichaCadastro::STATUS, true) ? $f['status'] : 'pendente';
                $ficha = FichaCadastro::create([
                    'razao' => mb_substr((string) ($f['razao'] ?? ''), 0, 160),
                    'cnpj' => mb_substr((string) ($f['cnpj'] ?? ''), 0, 14),
                    'descricao' => mb_substr((string) ($f['descricao'] ?? ''), 0, 200),
                    'marca' => mb_substr((string) ($f['marca'] ?? ''), 0, 100),
                    'peso' => mb_substr((string) ($f['peso'] ?? ''), 0, 60),
                    'ean' => mb_substr((string) ($f['ean'] ?? ''), 0, 700),
                    'dun' => mb_substr((string) ($f['dun'] ?? ''), 0, 700),
                    'compra' => in_array($f['compra'] ?? '', ['', 'Caixa', 'Unidade', 'Quilo'], true) ? ($f['compra'] ?? '') : '',
                    'qtd' => isset($f['qtd']) ? (float) $f['qtd'] : null,
                    'ncm' => preg_match('/^\d{8}$/', (string) ($f['ncm'] ?? '')) ? $f['ncm'] : '',
                    'codforn' => mb_substr((string) ($f['codforn'] ?? ''), 0, 60),
                    'custo' => isset($f['custo']) ? (float) $f['custo'] : null,
                    'gestor' => mb_substr((string) ($f['gestor'] ?? ''), 0, 100),
                    'observacao' => isset($f['observacao']) && $f['observacao'] !== '' ? (string) $f['observacao'] : null,
                    'extras' => ! empty($f['extras']) ? $f['extras'] : null,
                    'campos_snapshot' => $f['camposSnapshot'] ?? null,
                    'qtd_fotos' => (int) ($f['qtdFotos'] ?? 0),
                    'bytes_fotos' => null,
                    'fotos_sem_espaco' => isset($f['fotosSemEspaco']) ? (int) $f['fotosSemEspaco'] : null,
                    'status' => $status,
                    // Ficha antiga (de antes do parecer existir) não traz o campo: fica sem parecer.
                    'parecer' => in_array((string) ($f['parecer'] ?? ''), FichaCadastro::PARECERES, true) ? (string) ($f['parecer'] ?? '') : '',
                    'parecer_por' => $f['parecerPor'] ?? null,
                    'parecer_em' => $this->data($f['parecerEm'] ?? null),
                    'responsavel_id' => $this->usuarios[$f['responsavel'] ?? ''] ?? null,
                    'tratado_por' => $f['tratadoPor'] ?? null,
                    'tratado_por_id' => $this->usuarios[$f['tratadoPorId'] ?? ''] ?? null,
                    'tratado_em' => $this->data($f['tratadoEm'] ?? null),
                    'origem_hash' => $f['origemHash'] ?? null,
                    'origem_id' => $f['_id'],
                    'created_at' => $this->data($f['createdAt'] ?? null), 'updated_at' => $this->data($f['updatedAt'] ?? null),
                ]);
                $mapa[$f['_id']] = $ficha->id;
                $this->contar('Fichas importadas');

                if (! empty($f['responsavel']) && ! isset($this->usuarios[$f['responsavel']])) {
                    $this->contar('Fichas cujo comprador não tem conta aqui (ficam sem responsável)');
                }

                foreach ($f['comentarios'] ?? [] as $c) {
                    DB::table('ficha_comentarios')->insert([
                        'ficha_id' => $ficha->id, 'user_id' => $this->usuarios[$c['autorId'] ?? ''] ?? null,
                        'autor' => mb_substr((string) ($c['autor'] ?? ($this->nomes[$c['autorId'] ?? ''] ?? '')), 0, 255),
                        'texto' => mb_substr((string) $c['texto'], 0, 1000),
                        'created_at' => $this->data($c['criadoEm'] ?? null) ?? now(), 'updated_at' => $this->data($c['criadoEm'] ?? null) ?? now(),
                    ]);
                    $this->contar('Comentários de fichas importados');
                }
            }
        });

        return $mapa;
    }

    /** Fotos das fichas. O caminho leva o _id do Hiper: a mesma foto nunca entra duas vezes. */
    private function fotos(array $fichas): void
    {
        $tocadas = [];
        $limite = now()->subDays(FichaFoto::DIAS_DE_VALIDADE);

        foreach ($this->linhas('fotos.ndjson') as $foto) {
            $fichaId = $fichas[$foto['ficha'] ?? ''] ?? null;
            if (! $fichaId) {
                $this->contar('Fotos puladas: ficha não encontrada');
                continue;
            }
            $prazo = $this->data($foto['createdAt'] ?? null);
            if ($prazo && $prazo->lessThanOrEqualTo($limite)) {
                $this->contar('Fotos puladas: prazo de 14 dias já vencido');
                continue;
            }

            $conteudo = @file_get_contents($this->pasta . '/' . $foto['arquivo']);
            $mime = $conteudo !== false ? FotosDaFicha::tipoReal($conteudo) : null;
            if (! $mime) {
                $this->contar('Fotos puladas: arquivo ausente ou não é JPEG/WebP');
                continue;
            }

            $caminho = "fichas/{$fichaId}/hiper-{$foto['_id']}." . ($mime === 'image/webp' ? 'webp' : 'jpg');
            if (FichaFoto::where('caminho', $caminho)->exists()) {
                $this->contar('Fotos já importadas antes');
                continue;
            }

            if (! $this->simular) {
                if (! FichaFoto::gravarArquivo($caminho, $conteudo)) {
                    $this->contar('Fotos puladas: não foi possível gravar no disco (permissão?)');
                    continue;
                }
                FichaFoto::create([
                    'ficha_id' => $fichaId, 'ordem' => (int) ($foto['ordem'] ?? 0), 'mime' => $mime,
                    'tamanho' => strlen($conteudo), 'caminho' => $caminho, 'prazo_desde' => $prazo,
                ]);
                $tocadas[$fichaId] = true;
            }
            $this->contar('Fotos importadas');
            $this->contar('Espaço das fotos importadas (KB)', (int) ceil(strlen($conteudo) / 1024));
        }

        foreach (array_keys($tocadas) as $id) {
            FotosDaFicha::recontar($id);
        }
    }

    private function formulario(): void
    {
        $doc = $this->lerJson('formulario.json', obrigatorio: false);
        if (! $doc) {
            $this->contar('Formulário da ficha: não veio (fica o padrão)');

            return;
        }
        if (FichaFormulario::exists()) {
            $this->contar('Formulário da ficha: já há um salvo aqui, mantido');

            return;
        }

        $config = array_diff_key($doc, array_flip(['_id', '__v', 'createdAt', 'updatedAt', 'revision']));
        FichaFormulario::create(['revision' => (int) ($doc['revision'] ?? 1), 'config' => $config]);
        $this->contar('Formulário da ficha: importado');
    }

    /**
     * Quem usava Padaria, Cadastro ou Aniversário no Hiper ganha essas telas aqui.
     *
     * Quem abre as telas é o perfil de acesso da conta. Pedido do Samuell
     * (09/12/2026): fazer a comparação sozinho. Para cada pessoa do Hiper com
     * conta aqui (pelo e-mail ou pelo nome), se o perfil dela não tem alguma tela
     * que ela usava lá, ela passa a um perfil igual ao atual MAIS essas telas
     * (ex.: "Compras" → "Compras + Cadastro"), criado na primeira vez e
     * reaproveitado para quem precisar da mesma combinação. Nunca tira tela de
     * ninguém. A função no Cadastro (comprador ou auxiliar) vem do Hiper.
     */
    private function acessos(): void
    {
        $telas = ['padaria' => Telas::PADARIA, 'aniversario' => Telas::CAMPANHA, 'cadastro' => Telas::CADASTRO];
        $rotulos = [Telas::PADARIA => 'Padaria', Telas::CAMPANHA => 'Campanha', Telas::CADASTRO => 'Cadastro'];

        foreach ($this->linhas('usuarios.ndjson') as $u) {
            $userId = $this->usuarios[$u['_id']] ?? null;
            $areas = (array) ($u['areas'] ?? []);
            if (! $userId || ! array_intersect($areas, array_keys($telas))) {
                continue;
            }

            // A função no Cadastro e as áreas, anotadas como no Hiper
            if (array_intersect($areas, ['padaria', 'cadastro'])) {
                $acesso = UsuarioAcesso::firstOrNew(['user_id' => $userId]);
                $acesso->padaria = $acesso->padaria || in_array('padaria', $areas, true);
                if (in_array('cadastro', $areas, true)) {
                    $acesso->cadastro = true;
                    $acesso->perfil_cadastro ??= in_array($u['perfil'] ?? '', ['comprador', 'auxiliar'], true) ? $u['perfil'] : 'auxiliar';
                }
                if ($acesso->isDirty()) {
                    $acesso->save();
                    $this->contar('Contas com a função no Cadastro anotada (do Hiper)');
                }
            }

            $conta = User::find($userId);
            if (! $conta || $conta->isAdmin()) {
                continue; // o admin já vê tudo
            }
            if (! $conta->usaPerfilDeAcesso() || $conta->ehVisitante()) {
                $this->avisos[] = "{$conta->name} usava " . implode(', ', array_map(fn($a) => $rotulos[$telas[$a]], array_intersect(array_keys($telas), $areas)))
                    . ' no Hiper, mas aqui o papel dela é ' . $conta->role . ' (só ' . ($conta->ehVisitante() ? 'olha' : 'faz pedidos') . '): mude o papel em Usuários, se for o caso.';
                continue;
            }

            $perfil = $conta->perfilDeAcesso();
            $atuais = $perfil?->telas ?? [Telas::SOLICITACOES];
            $faltam = array_values(array_diff(array_values(array_intersect_key($telas, array_flip($areas))), $atuais));
            $faltam = array_values(array_intersect(array_keys($rotulos), $faltam)); // na ordem das telas
            if (! $faltam) {
                continue;
            }

            $base = $perfil?->nome ?? (PerfilAcesso::PADRAO_DOS_PAPEIS[$conta->role][0] ?? ucfirst($conta->role));
            $novo = $this->perfilComTelas(
                $base . ' + ' . implode(' + ', array_map(fn($t) => $rotulos[$t], $faltam)),
                Telas::normalizar([...$atuais, ...$faltam]),
            );
            $conta->perfisDeAcesso()->sync([$novo->id]);

            $this->contar('Contas que ganharam as telas que usavam no Hiper');
            $this->avisos[] = "{$conta->name}: perfil " . ($perfil?->nome ?? 'nenhum') . " → {$novo->nome} (usava " . implode(', ', array_map(fn($t) => $rotulos[$t], $faltam)) . ' no Hiper).';
        }
    }

    /** O perfil com este nome e estas telas: reaproveita o igual; nome já usado com outras telas ganha "(Hiper)". */
    private function perfilComTelas(string $nome, array $telas): PerfilAcesso
    {
        for ($tentativa = 0; ; $tentativa++) {
            $candidato = $tentativa === 0 ? $nome : "{$nome} (Hiper" . ($tentativa > 1 ? " {$tentativa}" : '') . ')';
            $existente = PerfilAcesso::where('nome', $candidato)->first();
            if (! $existente) {
                return PerfilAcesso::create(['nome' => mb_substr($candidato, 0, 60), 'telas' => $telas]);
            }
            if (Telas::normalizar($existente->telas ?? []) === $telas) {
                return $existente;
            }
        }
    }

    /**
     * Fornecedor nas duas listas da campanha: vale o acordo do Hiper, e a cópia
     * da lista de atendidos fica escondida (ver RepetidosDaVirada). Só o acordo
     * ativo do Hiper manda; o que estava excluído lá não esconde nada aqui.
     */
    private function valeODoHiper(int $acordoId): void
    {
        $acordo = CampanhaAcordo::find($acordoId);
        if (! $acordo || $acordo->excluido_em) {
            return;
        }

        $escondidas = RepetidosDaVirada::esconderCopiaDosAtendidos($acordo->chave, $acordo->id);
        if ($escondidas) {
            $this->contar('Fornecedores nas duas listas da campanha: vale o do Hiper (a cópia dos atendidos ficou escondida)');
        }
    }

    // ─── Catálogo e histórico ────────────────────────────────────────────────

    /**
     * O catálogo de fornecedores do Hiper (nome + CNPJ/CPF). Não vira linha
     * nenhuma aqui: só ajuda a ligar notas e acordos sem CNPJ ao fornecedor
     * certo do cadastro daqui (ver fornecedor()).
     */
    private function catalogo(): void
    {
        foreach ($this->linhas('catalogo.ndjson', opcional: true) as $c) {
            $doc = preg_replace('/\D/', '', (string) ($c['documento'] ?? ''));
            if (in_array(strlen($doc), [11, 14], true) && trim((string) ($c['nome'] ?? '')) !== '') {
                $this->catalogo[CampanhaFornecedor::chaveDe((string) $c['nome'])] = $doc;
            }
        }
        if ($this->catalogo) {
            $this->contar('Catálogo do Hiper: fornecedores com documento (só para ligar)', count($this->catalogo));
        }
    }

    /**
     * O histórico de ações do Hiper, num arquivo de consulta do admin
     * (hiper_historico). Em lotes, e o que já veio é ignorado pelo _id.
     */
    private function historico(): void
    {
        $lote = [];
        $gravar = function () use (&$lote) {
            if (! $lote) {
                return;
            }
            $novas = DB::table('hiper_historico')->insertOrIgnore($lote);
            if ($novas) {
                $this->contar('Ações do histórico importadas', $novas);
            }
            if ($novas < count($lote)) {
                $this->contar('Ações do histórico já importadas antes', count($lote) - $novas);
            }
            $lote = [];
        };

        foreach ($this->linhas('historico.ndjson', opcional: true) as $h) {
            $email = mb_strtolower(trim((string) ($h['usuarioEmail'] ?? (is_array($h['detalhes'] ?? null) ? ($h['detalhes']['email'] ?? '') : ''))));
            $detalhes = isset($h['detalhes']) && $h['detalhes'] !== [] ? json_encode($h['detalhes'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null;
            $lote[] = [
                'acao' => mb_substr((string) ($h['acao'] ?? ''), 0, 60), 'entidade' => mb_substr((string) ($h['entidade'] ?? ''), 0, 60),
                'entidade_id' => isset($h['entidadeId']) ? mb_substr((string) $h['entidadeId'], 0, 80) : null,
                'detalhes' => $detalhes !== false && strlen((string) $detalhes) <= 60000 ? $detalhes : null,
                'usuario_nome' => mb_substr((string) ($h['usuarioNome'] ?? ''), 0, 255), 'usuario_email' => mb_substr($email, 0, 255),
                'user_id' => $this->porEmail[$email] ?? null,
                'criado_em' => $this->data($h['criadoEm'] ?? null), 'importado_de' => (string) $h['_id'],
            ];
            if (count($lote) === 500) {
                $gravar();
            }
        }
        $gravar();

        // Contas criadas depois da primeira importação: o histórico delas passa a apontar para a conta.
        $ligadas = 0;
        foreach ($this->porEmail as $email => $userId) {
            $ligadas += DB::table('hiper_historico')->whereNull('user_id')->where('usuario_email', $email)->update(['user_id' => $userId]);
        }
        if ($ligadas) {
            $this->contar('Ações do histórico ligadas agora a contas criadas depois', $ligadas);
        }
    }

    /**
     * Preenche a conta daqui numa linha já importada, quando a pessoa do Hiper
     * ganhou conta depois (mesmo e-mail). Só preenche o que está vazio: nada
     * que alguém já escolheu aqui é trocado.
     */
    private function ligarConta(string $tabela, array $onde, string $coluna, ?string $hiperId): int
    {
        $userId = $this->usuarios[$hiperId ?? ''] ?? null;
        if (! $userId) {
            return 0;
        }

        return DB::table($tabela)->where($onde)->whereNull($coluna)->update([$coluna => $userId]);
    }

    // ─── Leitura da pasta ────────────────────────────────────────────────────

    /** Lê um .ndjson linha a linha (a exportação pode ser grande e a VM tem 1 GB). */
    private function linhas(string $arquivo, bool $opcional = false): \Generator
    {
        $caminho = "{$this->pasta}/{$arquivo}";
        if (! is_file($caminho)) {
            if ($opcional) {
                return;
            }
            throw new RuntimeException("Falta {$arquivo} na pasta da exportação.");
        }

        $f = new SplFileObject($caminho);
        foreach ($f as $n => $linha) {
            if (trim((string) $linha) === '') {
                continue;
            }
            $dado = json_decode($linha, true);
            if (! is_array($dado)) {
                throw new RuntimeException("{$arquivo}, linha " . ($n + 1) . ': não é JSON.');
            }
            yield $dado;
        }
    }

    private function lerJson(string $arquivo, bool $obrigatorio = true): ?array
    {
        $caminho = "{$this->pasta}/{$arquivo}";
        if (! is_file($caminho)) {
            if ($obrigatorio) {
                throw new RuntimeException("Falta {$arquivo} na pasta da exportação.");
            }

            return null;
        }

        return json_decode((string) file_get_contents($caminho), true);
    }

    private function data(?string $iso): ?CarbonImmutable
    {
        return $iso ? CarbonImmutable::parse($iso)->setTimezone(config('app.timezone')) : null;
    }

    /** Na simulação já há uma transação aberta por fora; fora dela, cada parte grava junta. */
    private function emTransacao(callable $fazer): void
    {
        $this->simular ? $fazer() : DB::transaction($fazer);
    }

    private function contar(string $o, int $quantos = 1): void
    {
        $this->relatorio[$o] = ($this->relatorio[$o] ?? 0) + $quantos;
    }
}
