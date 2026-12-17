<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Telas;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // ─── Papéis funcionais (espelham os setores reais, não uma hierarquia) ──────
    public const ROLE_RECEBIMENTO = 'recebimento'; // lança a nota quando o caminhão chega
    public const ROLE_PRE_LOTE    = 'pre_lote';    // analisa, abre/fecha cards, libera
    public const ROLE_COMPRAS     = 'compras';     // corrige no ERP, marca o card
    public const ROLE_VISITANTE   = 'visitante';   // só leitura: vê as notas, não age
    public const ROLE_SOLICITANTE = 'solicitante'; // só faz pedidos em Solicitações
    public const ROLE_ADMIN       = 'admin';

    public const ROLES = [
        self::ROLE_RECEBIMENTO,
        self::ROLE_PRE_LOTE,
        self::ROLE_COMPRAS,
        self::ROLE_VISITANTE,
        self::ROLE_SOLICITANTE,
        self::ROLE_ADMIN,
    ];

    /**
     * O Hipermon — o perfil que conta as novidades do sistema no chat.
     *
     * Não é gente: ninguém entra com ele (o login recusa), ninguém escreve para
     * ele (o chat recusa) e ele não aparece em Usuários. Fica FORA de ROLES de
     * propósito — ROLES é a lista que o admin escolhe ao criar uma conta, e
     * ninguém deve conseguir criar um segundo Hipermon por ali.
     *
     * A conta nasce na migration `create_hipermon`; quem fala por ele é o admin,
     * em Configurações › Novidades (App\Services\Novidades).
     */
    public const ROLE_SISTEMA   = 'sistema';
    public const HIPERMON_EMAIL = 'hipermon@sistema.local';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'acumula_recebimento',
        'notificacoes_ativas',
        'notificacoes_desligadas',
        // Avatar: o tipo ('emoji'|'monograma') e o valor (emoji com tom, ou cor).
        'avatar_tipo',
        'avatar_valor',
    
        'campanha_filtro_comprador',];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // As colunas cruas do avatar não vão pro JSON — o front consome só o
        // objeto normalizado `avatar` (getAvatarAttribute), anexado via $appends.
        'avatar_tipo',
        'avatar_valor',
    ];

    /** Sempre expõe o avatar montado, mesmo em relação carregada só com id/name. */
    protected $appends = ['avatar'];

    /**
     * O default da coluna vive no banco, mas só chega ao objeto depois de um
     * refresh — quem lesse a marca logo após o create() veria null. Repetir
     * aqui faz o valor em memória bater com o gravado desde o primeiro instante.
     */
    protected $attributes = [
        'acumula_recebimento' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'   => 'datetime',
            'password'            => 'hashed',
            'notificacoes_ativas' => 'boolean',
            'notificacoes_desligadas' => 'array',
            'acumula_recebimento' => 'boolean',
        ];
    }

    // ─── Avatar ─────────────────────────────────────────────────────────────────

    /**
     * Avatar normalizado para o frontend: {tipo, valor}. Se a relação veio
     * carregada sem as colunas do avatar (ex.: user:id,name), o tipo cai em
     * 'monograma' e o componente <Avatar> deriva a cor a partir do nome.
     */
    public function getAvatarAttribute(): array
    {
        return [
            'tipo'  => $this->avatar_tipo ?? 'monograma',
            'valor' => $this->avatar_valor,
        ];
    }

    // ─── Notificações ───────────────────────────────────────────────────────────

    public function notificacoes(): HasMany
    {
        return $this->hasMany(Notificacao::class);
    }

    // ─── Exclusão de conta ──────────────────────────────────────────────────────

    /**
     * Por que esta conta NÃO pode ser apagada — null quando pode.
     *
     * Vive aqui porque são duas portas para o mesmo ato: o admin apagando
     * alguém (tela de Usuários) e a pessoa apagando a si mesma (Perfil). A do
     * Perfil não tinha trava nenhuma, e por ali o único admin conseguia se
     * apagar — ninguém mais criaria usuário nem veria as estatísticas depois
     * disso. Pior: com nota lançada, a FK restritiva derrubava o pedido com
     * erro em vez de explicar o motivo.
     */
    public function impedimentoParaExclusao(): ?string
    {
        if ($this->isAdmin() && static::where('role', self::ROLE_ADMIN)->count() <= 1) {
            return 'Esta é a única conta de administrador — promova outra pessoa antes de excluí-la.';
        }

        if ($this->temHistorico()) {
            return 'Esta conta tem notas no histórico e não pode ser excluída. '
                 . 'Mude o papel dela para Visitante se quiser limitar o acesso.';
        }

        return null;
    }

    /**
     * O usuário é o criador (user_id) de notas — a FK é restritiva, então o
     * histórico manda: preserva-se a conta em vez de apagar o rastro.
     * (As tabelas legadas requisicoes/cadastros também têm FK e podem existir.)
     */
    private function temHistorico(): bool
    {
        if (Nota::withTrashed()->where('user_id', $this->id)->exists()) {
            return true;
        }

        foreach (['requisicoes', 'cadastros'] as $legada) {
            if (Schema::hasTable($legada) && DB::table($legada)->where('user_id', $this->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    // ─── Helpers de papel ───────────────────────────────────────────────────────

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    private function ehUmDe(string ...$roles): bool
    {
        return $this->isAdmin() || in_array($this->role, $roles, true);
    }

    /**
     * A nota que esta pessoa lança precisa avisar o pré-lote?
     *
     * Por padrão, quem é do pré-lote lançando nota antecipada NÃO avisa o
     * setor: quem lança é quem analisa, e o aviso seria ruído para os colegas.
     * Isso vale para a operação central, onde as duas funções são das mesmas
     * pessoas na mesma sala.
     *
     * Nas lojas em que uma pessoa só faz as duas coisas (loja 12), a suposição
     * cai: a nota que ela lança precisa aparecer para o pré-lote da central,
     * que é quem acompanha a fila de todas as lojas. O admin marca a conta em
     * Usuários e o silêncio deixa de valer para ela.
     */
    public function lancamentoAvisaPreLote(): bool
    {
        return $this->role !== self::ROLE_PRE_LOTE || $this->acumula_recebimento;
    }

    /** O perfil de novidades (ver ROLE_SISTEMA). */
    public function ehHipermon(): bool
    {
        return $this->role === self::ROLE_SISTEMA;
    }

    /** A conta do Hipermon, ou null se a migration ainda não a criou. */
    public static function hipermon(): ?self
    {
        return static::where('role', self::ROLE_SISTEMA)->first();
    }

    /** Visitante: acesso só-leitura — vê as notas, mas não executa nenhuma ação. */
    public function ehVisitante(): bool
    {
        return $this->role === self::ROLE_VISITANTE;
    }

    // ─── Permissões por ação (fonte única, usada por Gates e frontend) ──────────

    /** Lançar nota — recebimento (caminhão na porta) e pré-lote (antecipada) */
    public function podeLancarNota(): bool
    {
        return $this->ehUmDe(self::ROLE_RECEBIMENTO, self::ROLE_PRE_LOTE);
    }

    /** Abrir, resolver, reabrir e excluir cards — quem confere é o pré-lote */
    public function podeGerirCards(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE);
    }

    /** Marcar card como corrigido — quem corrige no ERP é compras */
    public function podeCorrigirCard(): bool
    {
        return $this->ehUmDe(self::ROLE_COMPRAS);
    }

    /**
     * Abrir card de CADASTRO (item sem cadastro no ERP) — todo papel operacional.
     *
     * Separado de podeGerirCards() porque não é o pacote inteiro: recebimento e
     * compras ABREM este card, mas continuam sem resolver, reabrir ou excluir
     * card nenhum. Quem CORRIGE o cadastro segue sendo compras (Card::TIPOS_COMPRAS).
     *
     * O motivo é de fluxo: o item sem cadastro aparece na hora de digitar a
     * nota (recebimento) ou quando o fornecedor liga avisando (compras). Quem
     * vê primeiro abre, em vez de pedir ao pré-lote que abra por ele.
     */
    public function podeAbrirCardDeCadastro(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE, self::ROLE_RECEBIMENTO, self::ROLE_COMPRAS);
    }

    /**
     * Abrir card de REGRA (a compra saiu fora do combinado) — pré-lote e compras.
     *
     * Mesmo recorte estreito do cadastro: compras ABRE, mas não resolve, reabre
     * nem exclui card nenhum. Quem RESOLVE a regra segue sendo o pré-lote.
     *
     * O motivo é de fluxo: quem negocia a regra com o fornecedor é compras, e
     * é ela quem sabe primeiro que a nota vem fora dela. Abrir na hora poupa o
     * repasse de recado ao pré-lote — que continua sendo quem fecha.
     */
    public function podeAbrirCardDeRegra(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE, self::ROLE_COMPRAS);
    }

    /** Liberar a nota (o ✅) — ato do pré-lote */
    public function podeLiberarNota(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE);
    }

    /** Editar os campos da nota — pré-lote e recebimento (quem lança) */
    public function podeEditarNotas(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE, self::ROLE_RECEBIMENTO);
    }

    /** Excluir notas da fila — pré-lote (excluir liberada é só admin) */
    public function podeGerenciarNotas(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE);
    }

    /**
     * Devolver uma nota liberada de volta ao recebimento — pré-lote e recebimento.
     * Para o caso de terem conferido errado e liberado, mas a nota segue com erro
     * e precisa ser reajustada.
     */
    public function podeDevolverNota(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE, self::ROLE_RECEBIMENTO);
    }

    /**
     * Excluir nota JÁ LIBERADA — só admin.
     *
     * A nota liberada é histórico fechado: o pré-lote pode apagar o que ainda
     * está na fila (lançado errado), mas desfazer o que já foi concluído é ato
     * de administração.
     */
    public function podeExcluirNotaLiberada(): bool
    {
        return $this->isAdmin();
    }

    /** Ver Estatísticas — quem tem no perfil (o perfil-padrão é o de compras) */
    public function podeVerEstatisticas(): bool
    {
        return $this->pelaTela(Telas::ESTATISTICAS);
    }

    /**
     * Ver o dossiê do fornecedor — quem tem no perfil (o perfil-padrão é o de
     * compras, quem negocia com o fornecedor). Fica separado de Estatísticas
     * de propósito: cada um é uma tela própria no perfil de acesso.
     */
    public function podeVerDossie(): bool
    {
        return $this->pelaTela(Telas::DOSSIE);
    }

    /** Gerenciar usuários — só admin */
    public function podeGerenciarUsuarios(): bool
    {
        return $this->isAdmin();
    }

    /** Gerenciar fornecedores prioritários (a aba Prioridades) — só admin */
    public function podeGerenciarPrioridades(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Importar a base de fornecedores (upsert em massa) — só admin.
     *
     * É o cadastro que TODAS as notas referenciam: um JSON errado renomeia
     * fornecedor em massa e leva junto o histórico de quem já apontou para ele.
     * Não ter tela não protege nada — o endpoint responde a qualquer requisição
     * autenticada, então a trava tem de ser aqui.
     */
    public function podeImportarFornecedores(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Vincular filial à matriz (a aba Fornecedores) — todo papel operacional.
     *
     * Quem esbarra no fornecedor duplicado é quem lança e quem confere a nota,
     * e a junção não apaga nada: as notas da filial passam para a matriz com
     * ocorrência registrada. Não precisa esperar o admin.
     */
    public function podeVincularFornecedores(): bool
    {
        return ! $this->ehVisitante() && $this->podeVerFila();
    }

    /**
     * Ações leves na tela de notas — comentar e reservar ("estou olhando").
     * Todos os papéis operacionais podem; o visitante é só leitura.
     */
    public function podeInteragir(): bool
    {
        return ! $this->ehVisitante();
    }

    /**
     * Editar a OBSERVAÇÃO da nota (na fila ou já liberada) — recebimento,
     * pré-lote e compras. É recado operacional, não conteúdo fiscal: compras
     * usa para registrar o que combinou com o fornecedor.
     */
    public function podeEditarObservacao(): bool
    {
        return $this->ehUmDe(self::ROLE_RECEBIMENTO, self::ROLE_COMPRAS, self::ROLE_PRE_LOTE);
    }

    /**
     * Cancelar a nota (o fornecedor cancelou a NF) — pré-lote e compras.
     * A nota sai da fila e vai para "Canceladas neste dia"; nada é excluído.
     */
    public function podeCancelarNota(): bool
    {
        return $this->ehUmDe(self::ROLE_PRE_LOTE, self::ROLE_COMPRAS);
    }

    /** Editar o lembrete CEASA de uma nota JÁ LIBERADA — só recebimento */
    public function podeEditarCeasaLiberada(): bool
    {
        return $this->ehUmDe(self::ROLE_RECEBIMENTO);
    }

    /**
     * Anexar documento/foto à nota (e remover) — todo papel operacional.
     *
     * Era só de recebimento e pré-lote, por serem quem tem a mercadoria na mão.
     * Na prática travava compras justamente quando ela tinha o que mostrar: o
     * print do pedido no ERP, o e-mail do fornecedor, a foto que o representante
     * mandou. Ela via os anexos dos outros e não podia responder com um.
     *
     * Anexar é ação leve, da mesma família de comentar — por isso segue a mesma
     * régua: todos, menos o visitante, que é só leitura.
     */
    public function podeAnexarNota(): bool
    {
        return $this->podeInteragir();
    }

    /**
     * Usar o quadro de devoluções (abrir cards e conferir) — quem tem no perfil
     * (os perfis-padrão são os do recebimento e do pré-lote).
     *
     * São os dois lados do recado que o quadro substitui: o recebimento
     * descobre na doca, o pré-lote na conferência, e o aviso vai numa direção
     * ou na outra conforme quem viu primeiro. Por isso os DOIS abrem e os DOIS
     * conferem — não há um dono fixo do card.
     *
     * Compras fica de fora: a devolução com boleto se resolve entre quem está
     * com a mercadoria e a nota na mão.
     */
    public function podeUsarDevolucoes(): bool
    {
        return $this->pelaTela(Telas::DEVOLUCOES, soQuemAge: true) && $this->podeVerFila();
    }

    /**
     * Usar a aba Campanha — a carta de aniversário que vai ao fornecedor.
     * Quem abre é o perfil de acesso (o perfil-padrão é o de compras).
     *
     * É trabalho de compras: quem negocia o investimento é quem escreve a
     * carta. O admin entra junto, como em todo o resto do sistema.
     *
     * A segunda metade da regra é o interruptor: com a campanha desligada em
     * Configurações, a aba não existe para ninguém. É o que tira a tela do
     * caminho fora da época da promoção, sem mexer no papel de ninguém.
     */
    public function podeUsarCampanha(): bool
    {
        return $this->pelaTela(Telas::CAMPANHA, soQuemAge: true) && Configuracao::campanhaAtiva();
    }

    /**
     * Usar a aba Cotação — a cotação CEASA de Mercearia, Bebidas e Frios.
     *
     * Pelo perfil de acesso, como a Campanha. O perfil-padrão é o de compras:
     * é quem manda a lista aos fornecedores e faz o pedido com os preços que
     * voltam. O admin entra junto.
     */
    public function podeUsarCotacao(): bool
    {
        return $this->pelaTela(Telas::COTACAO, soQuemAge: true);
    }

    /**
     * Ver a aba Caminhões (a planilha de chegada dos caminhões).
     *
     * Liberada PESSOA POR PESSOA em Configurações › Caminhões (pedido de
     * 17/12/2026; antes vinha do perfil de acesso). O admin vê sempre.
     */
    public function podeUsarChegadas(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return ! $this->ehHipermon() && $this->nivelNosCaminhoes() !== null;
    }

    /**
     * Mexer nos Caminhões (lançar caminhão, iniciar e terminar o recebimento,
     * desfazer, reabrir, comentar): "Pode mexer" em Configurações › Caminhões.
     * O admin mexe sempre; visitante nunca (é só leitura).
     *
     * Histórico: até a manhã de 17/12/2026 vinha do papel (recebimento); depois
     * do perfil ("Caminhões: pode mexer"); agora, da pessoa.
     */
    public function podeMarcarChegadas(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $this->ehDoTime() && $this->nivelNosCaminhoes() === CaminhaoAcesso::MEXER;
    }

    /** O que a pessoa tem na aba Caminhões: 'ver', 'mexer' ou null (lido uma vez por conta carregada). */
    public function nivelNosCaminhoes(): ?string
    {
        if (! $this->nivelNosCaminhoesLido) {
            $this->nivelNosCaminhoes = $this->exists
                ? CaminhaoAcesso::query()->where('user_id', $this->id)->value('nivel')
                : null;
            $this->nivelNosCaminhoesLido = true;
        }

        return in_array($this->nivelNosCaminhoes, CaminhaoAcesso::NIVEIS, true) ? $this->nivelNosCaminhoes : null;
    }

    private ?string $nivelNosCaminhoes = null;

    private bool $nivelNosCaminhoesLido = false;

    /**
     * As seções ADMINISTRATIVAS de Configurações — Usuários, Campanha de
     * aniversário e Fornecedores (renomear/apagar) — só admin.
     *
     * A tela de Configurações em si abre para todo mundo: o que muda por papel
     * é a lista de seções à esquerda. Matriz/Filial segue a régua de
     * podeVincularFornecedores(), e as marcas (Consignados, Feira, Uso e
     * consumo) a de podeMarcarFornecedores().
     */
    public function podeGerenciarConfiguracoes(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Marcar e desmarcar as marcas de fornecedor — consignado, feira, uso e
     * consumo (Fornecedor::MARCAS) — todo papel operacional.
     *
     * Mesma régua de Matriz/Filial: quem descobre que o fornecedor é consignado
     * é quem lança e quem confere a nota, e a marca não apaga nada — só põe um
     * selo nas notas dele. Ver a lista é de qualquer conta, inclusive o
     * visitante, que é só-leitura e continua sendo.
     */
    public function podeMarcarFornecedores(): bool
    {
        return ! $this->ehVisitante() && $this->podeVerFila();
    }

    // ─── Áreas vindas do Hiper Compras (Padaria e Cadastro de produtos) ─────
    //
    // O acesso mora em `usuario_acessos` (tabela nova: nada do que já existe
    // no banco muda). O papel da conta continua mandando na fila de notas;
    // estas chaves só abrem as áreas novas. Admin tem as duas sempre.

    public function acesso(): HasOne
    {
        return $this->hasOne(UsuarioAcesso::class);
    }

    public function podeUsarCadastro(): bool
    {
        return $this->pelaTela(Telas::CADASTRO, soQuemAge: true);
    }

    /** Comprador do Cadastro: dá o parecer e, nas pendentes, vê só as fichas dele. */
    public function ehCompradorDoCadastro(): bool
    {
        return ! $this->isAdmin()
            && $this->podeUsarCadastro()
            && $this->acesso?->perfil_cadastro === UsuarioAcesso::PERFIL_COMPRADOR;
    }

    /** Parecer da ficha: comprador (e o admin, que pode tudo). */
    public function podeDarParecerNaFicha(): bool
    {
        return $this->isAdmin() || $this->ehCompradorDoCadastro();
    }

    /** Editar e mudar a situação da ficha: quem cadastra, não o comprador. */
    public function podeTratarFicha(): bool
    {
        return $this->podeUsarCadastro() && ! $this->ehCompradorDoCadastro();
    }

    /** Painel das fichas, editor do formulário e exclusão: só admin. */
    public function podeGerenciarCadastro(): bool
    {
        return $this->isAdmin();
    }

    public function podeUsarPadaria(): bool
    {
        return $this->pelaTela(Telas::PADARIA, soQuemAge: true);
    }

    /** Conta de gente (não o Hipermon) e que não é só de leitura. */
    private function ehDoTime(): bool
    {
        return ! $this->ehHipermon() && ! $this->ehVisitante();
    }

    // ─── Perfil de acesso: quais telas a pessoa vê ──────────────────────────
    //
    // O admin monta perfis por setor (Compras, Recebimento, Padaria...) em
    // Configurações › Perfis de acesso, e cada conta recebe um. O papel continua
    // mandando no que a pessoa FAZ na fila de notas; o perfil, nas telas que ela
    // VÊ. Tabelas novas (perfis_acesso e usuario_perfil_acesso): `users` não muda.
    //
    // Regra do Samuell (09/12/2026): conta SEM perfil vê só as Solicitações.
    // Para ninguém perder acesso no deploy, a migration `perfis_iniciais` dá a
    // cada conta que já existe um perfil igual ao que ela via pelo papel.
    //
    // Fora do perfil: o admin vê tudo, e o Solicitante só vê as Solicitações.

    public function perfisDeAcesso(): BelongsToMany
    {
        return $this->belongsToMany(PerfilAcesso::class, 'usuario_perfil_acesso', 'user_id', 'perfil_acesso_id')
            ->withTimestamps();
    }

    /** Solicitante: conta que só faz pedidos aos setores (Solicitações). */
    public function ehSolicitante(): bool
    {
        return $this->role === self::ROLE_SOLICITANTE;
    }

    /** O papel usa perfil? Admin vê tudo; Solicitante e o Hipermon têm tela fixa. */
    public function usaPerfilDeAcesso(): bool
    {
        return ! $this->isAdmin() && ! $this->ehSolicitante() && ! $this->ehHipermon();
    }

    /** O perfil desta conta — null para quem não usa perfil e para quem não tem. */
    public function perfilDeAcesso(): ?PerfilAcesso
    {
        return $this->usaPerfilDeAcesso() ? $this->perfisDeAcesso->first() : null;
    }

    /**
     * A tela está liberada?
     *
     *   • admin: todas;
     *   • Solicitante, e conta sem perfil: só as Solicitações;
     *   • com perfil: as do perfil (e, nas telas em que se age, a conta não
     *     pode ser de visitante, que é só leitura).
     */
    private function pelaTela(string $tela, bool $soQuemAge = false): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->ehHipermon()) {
            return false;
        }

        $perfil = $this->perfilDeAcesso();

        if (! $perfil) {
            return $tela === Telas::SOLICITACOES;
        }

        return $perfil->libera($tela) && (! $soQuemAge || $this->ehDoTime());
    }

    /**
     * Ver a fila de notas (e o que mora junto dela: cards, anexos, comentários,
     * as listas de fornecedores em Configurações).
     */
    public function podeVerFila(): bool
    {
        return $this->pelaTela(Telas::NOTAS);
    }

    /** Pedir a outro setor e acompanhar os próprios pedidos (sem perfil, só isto). */
    public function podeUsarSolicitacoes(): bool
    {
        return $this->pelaTela(Telas::SOLICITACOES);
    }

    /**
     * Para onde a conta vai ao entrar (e ao clicar no logo): a primeira tela
     * liberada, na ordem de App\Support\Telas. Perfil sem tela nenhuma não
     * passa na validação; se acontecer mesmo assim, cai no Perfil da conta.
     */
    public function rotaInicial(): string
    {
        $telas = [
            'notas.index'        => fn() => $this->podeVerFila(),
            'padaria.inicio'     => fn() => $this->podeUsarPadaria(),
            'campanha.index'     => fn() => $this->podeUsarCampanha(),
            'cadastro.fichas'    => fn() => $this->podeUsarCadastro(),
            'solicitacoes.index' => fn() => $this->podeUsarSolicitacoes(),
            'estatisticas.index' => fn() => $this->podeVerEstatisticas(),
            'dossie.index'       => fn() => $this->podeVerDossie(),
            'cotacao.index'      => fn() => $this->podeUsarCotacao(),
            'chegadas.index'     => fn() => $this->podeUsarChegadas(),
        ];

        foreach ($telas as $rota => $pode) {
            if ($pode()) {
                return $rota;
            }
        }

        return 'profile.edit';
    }
}
