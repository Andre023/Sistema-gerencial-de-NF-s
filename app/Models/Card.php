<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma divergência da nota. Ciclo de vida:
 *
 *   aberto (pré-lote) → corrigido (compras marca) → resolvido (pré-lote confirma)
 *                        ↑___________ reaberto se ainda estiver errado
 */
class Card extends Model
{
    protected $table = 'cards';

    protected $fillable = [
        'nota_id',
        'tipo',
        'status',
        'detalhe',
        'aberto_por',
        'corrigido_por',
        'corrigido_em',
        'resolvido_por',
        'resolvido_em',
        'reaberturas',
    ];

    protected $casts = [
        'corrigido_em' => 'datetime',
        'resolvido_em' => 'datetime',
        'reaberturas'  => 'integer',
    ];

    public const TIPOS = ['cadastro', 'regra', 'bluesoft', 'custo', 'quantidade', 'sem_pedido', 'item_n_pedido', 'importar_nf', 'reconferir', 'recusa', 'devolucao'];

    /**
     * Rótulo legível. Só entra aqui o tipo que o padrão não resolve bem —
     * "devolucao" viraria "Devolucao", sem cedilha, nas Estatísticas e no Dossiê.
     */
    public const ROTULOS = [
        'devolucao' => 'Devolução',
    ];

    public static function rotulo(string $tipo): string
    {
        return TipoCard::porSlug($tipo)?->nome ?? self::ROTULOS[$tipo] ?? ucfirst(str_replace('_', ' ', $tipo));
    }

    // ─── Os tipos, da configuração (Configurações › Tipos de card) ─────────────
    //
    // As constantes abaixo (TIPOS, TIPOS_COMPRAS…) são o padrão de fábrica: a
    // migration create_tipos_card semeou a tabela com elas. O sistema lê as
    // funções — é por elas que o tipo que o admin cria ou muda passa a valer.

    /** @return list<string> todos os tipos, inclusive os desativados (as notas antigas os citam) */
    public static function tipos(): array
    {
        return TipoCard::slugs();
    }

    /** @return list<string> os que compras corrige no ERP (o sino cobra compras) */
    public static function tiposCompras(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->caminho === TipoCard::CAMINHO_COMPRAS);
    }

    /** @return list<string> os de quem tem a mercadoria na mão: avisam pré-lote e recebimento */
    public static function tiposAvisamDoca(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->caminho === TipoCard::CAMINHO_DIRETO && $t->avisa
            && in_array(User::ROLE_RECEBIMENTO, $t->resolvem ?? [], true));
    }

    /** @return list<string> os que o pré-lote resolve direto (como a Regra): avisam quem resolve */
    public static function tiposAvisamPreLote(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->caminho === TipoCard::CAMINHO_DIRETO && $t->avisa
            && ! in_array(User::ROLE_RECEBIMENTO, $t->resolvem ?? [], true));
    }

    /**
     * Os papéis que resolvem estes tipos — quem o sino cobra.
     *
     * @param  iterable<string>  $tipos
     * @return list<string>
     */
    public static function papeisQueResolvem(iterable $tipos): array
    {
        $papeis = [];
        foreach ($tipos as $tipo) {
            array_push($papeis, ...(TipoCard::porSlug($tipo)?->resolvem ?? []));
        }

        return array_values(array_unique($papeis));
    }

    /**
     * Tipos que só existem em nota de CEASA. "Reconferir": compras pede que o
     * pré-lote confira de novo a nota do CEASA (hortifrúti tem muita variação
     * de peso/preço). Fora do CEASA a reconferência já é o fluxo normal.
     */
    public const TIPOS_SO_CEASA = ['reconferir'];

    /**
     * Tipos que o comprador corrige no ERP e marca aqui.
     * "Regra" fica de fora: é o pré-lote que resolve direto quando estiver acertada.
     * "Sem pedido" (nota chegou sem o pedido de compra) é de compras: quem lança
     * o pedido no ERP é o setor de compras. "Item n pedido" segue a mesma regra —
     * o acerto do item no pedido é feito por compras.
     */
    public const TIPOS_COMPRAS = ['cadastro', 'custo', 'quantidade', 'sem_pedido', 'item_n_pedido'];

    /**
     * Tipos que NÃO são erro de um setor só: recebimento, pré-lote e compras
     * podem ABRIR e marcar como feito. Ficam fora de TIPOS_COMPRAS, mas
     * qualquer papel operacional os resolve.
     *   • importar_nf  — a NF precisa ser importada no ERP
     *
     * Já houve aqui um "trocar_nota" (a nota tem de ser trocada com o
     * fornecedor). Saiu porque dizia a mesma coisa que a Recusa e só dividia o
     * mesmo fato em dois cardões: quando a nota tem de ser trocada, a
     * mercadoria daquela nota não entra — que é recusa. Os cards que existiam
     * viraram recusa na migration `cards_trocar_nota_viram_recusa`.
     */
    public const TIPOS_TODOS = ['importar_nf'];

    /**
     * Recusa e devolução — a mercadoria não fica.
     *
     * ABRIR é de qualquer papel: compras costuma ser quem descobre primeiro
     * (o fornecedor liga avisando), mas quem está na doca também vê na hora.
     *
     * FECHAR é só de quem tem a mercadoria na mão — recebimento e pré-lote.
     * Compras fica de fora de propósito: ela não vê a doca, e marcar "resolvido"
     * daqui seria afirmar que a carga saiu sem ter olhado para ela.
     *
     * Por isso não estão em TIPOS_COMPRAS (que faria o sino cobrar compras por
     * algo que ela não pode encerrar) nem em TIPOS_TODOS (que deixaria compras
     * fechar).
     */
    public const TIPOS_DOCA = ['recusa', 'devolucao'];

    /**
     * Tipos que qualquer papel operacional ABRE — os que não são erro de um
     * setor só. Fonte única: o controller e a tela perguntam aqui.
     */
    public static function abertosPorQualquerPapel(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->ativo && array_diff(TipoCard::PAPEIS, $t->abrem ?? []) === []);
    }

    /**
     * Tipos que recebimento e compras abrem além dos de qualquer papel.
     *
     * "Cadastro" (item sem cadastro no ERP) é erro que aparece antes de o
     * pré-lote olhar: na doca, quando a nota chega com um item que o sistema
     * não conhece; ou em compras, quando o fornecedor liga avisando. Quem vê
     * primeiro abre, em vez de a pendência esperar um repasse de recado.
     *
     * Fica FORA de abertosPorQualquerPapel() porque a permissão é a de
     * User::podeAbrirCardDeCadastro(), e o controller e a tela consultam essa
     * função — não a lista geral. Quem CORRIGE segue sendo compras (TIPOS_COMPRAS).
     */
    public const TIPOS_RECEBIMENTO = ['cadastro'];

    /**
     * Tudo que quem tem podeAbrirCardDeCadastro() pode abrir — os de qualquer
     * papel mais o Cadastro.
     *
     * Fonte única: o controller e a tela perguntam aqui, e não montam a lista
     * cada um por si. Já aconteceu de Recusa e Devolução serem aceitas pelo
     * controller e seguirem invisíveis no formulário, porque eram duas listas.
     */
    public static function abertosPeloRecebimento(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->ativo && in_array(User::ROLE_RECEBIMENTO, $t->abrem ?? [], true));
    }

    /**
     * Tipos que COMPRAS abre além dos do recebimento.
     *
     * "Regra" (a compra saiu fora do combinado — prazo, condição, preço
     * acertado) é o card que o pré-lote resolve direto quando a regra está
     * acertada. Só que quem negocia a regra com o fornecedor é compras, e é
     * ela quem sabe antes de a nota chegar que aquela compra veio fora do
     * combinado. Sem isto, compras tinha de pedir ao pré-lote que abrisse o
     * card para ele mesmo resolver depois.
     *
     * Fica FORA de abertosPorQualquerPapel() porque a permissão é a de
     * User::podeAbrirCardDeRegra(), e o controller e a tela consultam essa
     * função. Quem RESOLVE segue sendo o pré-lote (não está em TIPOS_COMPRAS).
     *
     * "Bluesoft" tem exatamente o comportamento da Regra — compras e pré-lote
     * abrem, o pré-lote resolve, e o sino avisa só o pré-lote — por isso mora
     * na mesma lista em vez de ganhar uma permissão própria.
     */
    public const TIPOS_COMPRAS_ABRE = ['regra', 'bluesoft'];

    /**
     * Tudo que compras pode abrir fora de CEASA — os do recebimento (que já
     * incluem o Cadastro) mais a Regra. Mesma regra das listas acima: uma
     * fonte só, do servidor.
     */
    public static function abertosPorCompras(): array
    {
        return TipoCard::onde(fn(TipoCard $t) => $t->ativo && in_array(User::ROLE_COMPRAS, $t->abrem ?? [], true));
    }

    /**
     * Cards que avisam o pré-lote e o recebimento.
     *
     * São os que compras costuma ABRIR (o fornecedor liga avisando) mas não
     * pode FECHAR: quem resolve é quem está com a mercadoria e o papel na mão.
     * Sem aviso, o card ficava aberto esperando alguém passar os olhos por
     * acaso — e o motor de notificação passava direto por eles, porque só
     * olhava para TIPOS_COMPRAS.
     *
     * "Importar NF" fica de fora de propósito: é tarefa de ERP, que a própria
     * compras costuma fazer, e não algo que dependa de olhar a doca.
     */
    public const TIPOS_AVISAM_DOCA = self::TIPOS_DOCA;

    /**
     * Cards que avisam só o pré-lote: a regra, que compras abre e o pré-lote
     * resolve. O recebimento fica de fora porque não resolve regra — cobrá-lo
     * por isso seria o mesmo que cobrar compras pela recusa.
     */
    public const TIPOS_AVISAM_PRE_LOTE = self::TIPOS_COMPRAS_ABRE;

    /**
     * Ao corrigir CADASTRO, o card é obrigatoriamente trocado por um destes.
     *
     * O item que não existia passa a existir — mas existir não é estar no
     * pedido. Cadastrar resolve metade do problema, e a outra metade é sempre
     * uma destas duas: ou não há pedido nenhum, ou há pedido e o item não está
     * nele. Sem a troca, o cadastro era corrigido e a pendência real seguia
     * invisível até alguém tropeçar nela na conferência.
     */
    public const SUBSTITUTOS_DE_CADASTRO = ['item_n_pedido', 'sem_pedido'];

    /**
     * A terceira saída: cadastrou e não sobrou pendência — é só reconferir.
     *
     * Existe porque nem todo cadastro deixa rastro: às vezes o item já estava
     * no pedido, e forçar um card criaria uma divergência falsa que alguém teria
     * de resolver depois. O que continua obrigatório é DIZER qual dos três casos
     * é — o que não pode é corrigir no automático, sem olhar.
     */
    public const SEM_TROCA = 'nenhum';

    /** As três respostas aceitas ao corrigir um cadastro. */
    public static function escolhasDeCadastro(): array
    {
        return [...self::SUBSTITUTOS_DE_CADASTRO, self::SEM_TROCA];
    }

    // Corrigir (compras) já resolve o card — não há estado intermediário.
    public const STATUS_ABERTO    = 'aberto';
    public const STATUS_RESOLVIDO = 'resolvido';

    public const STATUS = [
        self::STATUS_ABERTO,
        self::STATUS_RESOLVIDO,
    ];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class);
    }

    public function abertoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aberto_por');
    }

    public function corrigidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrigido_por');
    }

    public function resolvidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolvido_por');
    }

    /** Ainda pesa na nota (impede liberação). */
    public function ativo(): bool
    {
        return $this->status !== self::STATUS_RESOLVIDO;
    }

    /**
     * Compras só corrige os tipos que ela mesma arruma no ERP
     * (cadastro, custo, quantidade). Card de regra é do pré-lote. Admin pode tudo.
     */
    public function podeSerCorrigidoPor(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Quem marca "Corrigido ✓" / feito é quem a configuração do tipo diz
        // (Configurações › Tipos de card): compras nos que ela arruma no ERP,
        // recebimento e pré-lote na recusa e na devolução, todos no Importar NF.
        return (bool) TipoCard::porSlug($this->tipo)?->resolvidoPor($user);
    }
}
