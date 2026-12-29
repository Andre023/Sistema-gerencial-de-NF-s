// Tipos globais do sistema

export type Papel = 'recebimento' | 'pre_lote' | 'compras' | 'visitante' | 'solicitante' | 'admin';

export type TipoAvatar = 'emoji' | 'monograma';

/** Avatar normalizado que o backend anexa a todo User (getAvatarAttribute). */
export interface Avatar {
    tipo: TipoAvatar;
    /** emoji já com tom de pele, OU a cor do monograma; null = derivar do nome */
    valor: string | null;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role: Papel;
    notificacoes_ativas?: boolean;
    /** Os avisos do sino que a pessoa desmarcou no perfil. */
    notificacoes_desligadas?: string[] | null;
    email_verified_at?: string;
    avatar?: Avatar;
}

export interface Permissoes {
    /** Aba Cotação (cotação CEASA) — compras e admin */
    usarCotacao: boolean;
    /** Tela Chegadas (planilha de chegada dos caminhões) — pelo perfil de acesso; no começo, só admin */
    usarChegadas: boolean;
    /** Marcar a Fase 2 das Chegadas (iniciar, recebida, desfazer, reabrir) — recebimento e admin */
    marcarChegadas: boolean;
    lancarNota: boolean;
    gerirCards: boolean;
    corrigirCard: boolean;
    /**
     * Abrir card de Cadastro — pré-lote e recebimento.
     *
     * Não é um pedaço de `gerirCards`: quem tem só esta continua sem resolver,
     * reabrir ou excluir card nenhum. Abre este, e só ele.
     */
    abrirCardCadastro: boolean;
    /** Abrir card de Regra — pré-lote e compras. Mesmo recorte estreito do de cima. */
    abrirCardRegra: boolean;
    liberarNota: boolean;
    editarNotas: boolean;
    devolverNota: boolean;
    gerenciarNotas: boolean;
    /** Excluir nota já liberada (histórico fechado) — só admin */
    excluirNotaLiberada: boolean;
    /** Cancelar a nota (o fornecedor cancelou a NF) — pré-lote e compras */
    cancelarNota: boolean;
    verEstatisticas: boolean;
    /** Ver o dossiê do fornecedor (aba Fornecedores) */
    verDossie: boolean;
    gerenciarUsuarios: boolean;
    /** Gerenciar a aba Prioridades (fornecedores prioritários) — só admin */
    gerenciarPrioridades: boolean;
    /** Ações leves na fila (comentar, reservar) — todos menos o visitante */
    interagir: boolean;
    /** Editar a observação da nota (fila ou liberada) — recebimento, compras, pré-lote */
    editarObservacao: boolean;
    /** Editar o lembrete CEASA de uma nota já liberada — só recebimento */
    editarCeasaLiberada: boolean;
    /** Anexar e remover documento/foto da nota — recebimento e pré-lote */
    anexarNota: boolean;
    /** Abrir e conferir cards no quadro de devoluções — recebimento e pré-lote */
    usarDevolucoes: boolean;
    /**
     * Abrir a aba Campanha (a carta de aniversário) — compras e admin, e só
     * enquanto o admin mantiver a campanha ligada em Configurações.
     */
    usarCampanha: boolean;
    /**
     * As seções administrativas de Configurações (Usuários, Campanha,
     * Fornecedores) — só admin. A tela em si abre para todo mundo.
     */
    gerenciarConfiguracoes: boolean;
    /** Vincular filial à matriz (Configurações › Matriz/Filial) — todos menos o visitante */
    vincularFornecedores: boolean;
    /** Marcar as marcas de fornecedor — consignado, feira, uso e consumo (Configurações) — todos menos o visitante */
    marcarFornecedores: boolean;
    // Áreas vindas do Hiper Compras
    usarCadastro: boolean;
    compradorDoCadastro: boolean;
    darParecerNaFicha: boolean;
    tratarFicha: boolean;
    gerenciarCadastro: boolean;
    usarPadaria: boolean;
    gerenciarPadaria: boolean;
    gerenciarCampanha: boolean;
    verHistoricoHiper: boolean;
    /** Caminhões › Histórico: cada ação feita na aba Caminhões — só admin */
    verHistoricoCaminhoes: boolean;
    /** Estatísticas › Caminhões — só admin */
    verEstatisticasCaminhoes: boolean;
    gerenciarSolicitacoes: boolean;
    /** Perfil de acesso: a fila de notas (e Configurações, que são as listas dela). */
    verFila: boolean;
    /** Perfil de acesso: pedir a outro setor (conta sem perfil só vê isto). */
    usarSolicitacoes: boolean;
}

/** Uma tela que o perfil de acesso libera (App\Support\Telas). */
export interface TelaDoPerfil {
    chave: string;
    rotulo: string;
    descricao: string;
    /** Tela que mora dentro de outra (Devoluções, dentro da fila) */
    dependeDe: string | null;
}

/**
 * Documento ou foto preso à nota. O arquivo NÃO vem aqui: só o ponteiro e o
 * que a tela mostra sem abri-lo. O conteúdo sai pela rota notas.anexos.download,
 * que confere a sessão antes de entregar.
 */
export interface Anexo {
    id: number;
    nome: string;
    mime: string;
    /** bytes */
    tamanho: number;
    imagem: boolean;
    enviado_por: string | null;
    created_at: string;
}

export interface Fornecedor {
    id: number;
    nome: string;
    cnpj?: string | null;
    /** Fornecedor prioritário: sobe ao topo do pré-lote */
    prioridade?: boolean;
    /** Marcas do fornecedor (lib/marcas.ts): toda nota dele leva o selo junto do número */
    consignado?: boolean;
    feira?: boolean;
    uso_consumo?: boolean;
    /** Nomes das filiais vinculadas — a busca acha a matriz por qualquer um deles */
    filiais?: string[];
}

/**
 * O slug do tipo de card. Era uma lista fechada; hoje o admin cria tipos em
 * Configurações › Tipos de card, então é qualquer slug que venha do servidor.
 */
export type TipoCard = string;

/** Um tipo de card como o servidor manda (TipoCard::paraTela). */
export interface ConfigTipoCard {
    slug: string;
    nome: string;
    cor: string | null;
    ativo: boolean;
    /** compras: compras corrige e a nota vai para Reconferir · direto: quem resolve marca como feito */
    caminho: 'compras' | 'direto' | 'reconferir';
    abrem: string[];
    resolvem: string[];
    avisa: boolean;
    so_ceasa: boolean;
    sistema: boolean;
}
export type StatusCard = 'aberto' | 'resolvido';

export interface Card {
    id: number;
    tipo: TipoCard;
    status: StatusCard;
    detalhe: string | null;
    reaberturas: number;
}

export type StatusNota = 'pendente' | 'com_divergencia' | 'reconferir' | 'liberada' | 'cancelada';
export type OrigemNota = 'recebimento' | 'pre_lote';

export interface Nota {
    id: number;
    numero_nota: string;
    fornecedor: Fornecedor;
    user: User;
    loja: number;
    origem: OrigemNota;
    /** CEASA: 0 = não · 1 = CEASA 1 · 2 = CEASA 2 (compras também abre cards) */
    ceasa: number;
    observacao: string | null;
    status: StatusNota;
    cards: Card[];
    liberada_por: Pick<User, 'id' | 'name'> | null;
    liberada_em: string | null;
    /** Chegada física de uma nota já liberada (o caminhão trouxe depois) */
    recebida_em: string | null;
    /** Cancelamento (o fornecedor cancelou a NF) — null se ativa */
    cancelada_em: string | null;
    cancelada_por: Pick<User, 'id' | 'name'> | null;
    motivo_cancelamento: string | null;
    /** Fila de onde veio, quando a nota trocou de fila ("Pré-lote desde 19/06") */
    origem_anterior: OrigemNota | null;
    origem_anterior_data: string | null;
    origem_alterada_em: string | null;
    /** Quem está "olhando" a nota agora (mostra o avatar dela) — null se livre */
    visualizando_por: (Pick<User, 'id' | 'name'> & { avatar?: Avatar }) | null;
    visualizando_em: string | null;
    comentarios_count: number;
    anexos_count: number;
    created_at: string;
    atrasada: boolean;
    dias_aberta: number;
    nivel: Nivel;
    data_origem: string;
}

export type Nivel = 'normal' | 'atencao' | 'alerta' | 'critico';

/** Contagem de pendentes por severidade — calculada antes do filtro de nível. */
export interface ResumoAlertas {
    critico: number;
    alerta: number;
    atencao: number;
}

export interface FiltrosAtivos {
    busca?: string | null;
    /** Lojas marcadas para aparecer (vazio = todas) */
    loja?: number[];
    nivel?: Nivel | null;
    status?: StatusNota | null;
    /** Tipo de divergência ainda em aberto (cadastro, custo, ...) */
    tipo?: TipoCard | null;
}

/** Quantas notas da fila têm cada tipo de divergência em aberto */
export type ResumoTipos = Record<TipoCard, number>;

/** Print ou PDF preso a um card de devolução. */
export interface DevolucaoAnexo {
    id: number;
    nome: string;
    /** bytes */
    tamanho: number;
    imagem: boolean;
}

/**
 * Um card do quadro de devoluções — o recado que antes ia pelo WhatsApp.
 * Não confundir com o card 'devolucao' da nota, que trava a liberação dela.
 */
export interface Devolucao {
    id: number;
    fornecedor: string;
    numero_nota: string;
    motivo: string;
    autorizado_por: string;
    /**
     * Vencimentos dos boletos, em YYYY-MM-DD e já ordenados. Vazio quando a
     * devolução ainda não tem boleto emitido — uma nota grande sai parcelada,
     * e o recado precisa citar todas as datas.
     */
    boletos_vencem: string[];
    /**
     * Não haverá boleto nesta devolução.
     *
     * Diferente de `boletos_vencem` vazio, que quer dizer "o boleto ainda não
     * saiu" — ali há o que esperar, aqui não há.
     */
    sem_boleto: boolean;
    criada_por: string | null;
    conferida_em: string | null;
    conferida_por: string | null;
    created_at: string;
    anexos: DevolucaoAnexo[];
}

export interface OpcoesSistema {
    lojas: number[];
    origens: OrigemNota[];
    tipos: TipoCard[];
    /** Tipos que o comprador pode marcar como corrigidos (regra fica de fora) */
    tiposCompras?: TipoCard[];
    /** Tipos que qualquer papel operacional pode ABRIR (Card::abertosPorQualquerPapel) */
    tiposQualquerPapel?: TipoCard[];
    /** Card::abertosPeloRecebimento() — os de qualquer papel mais o Cadastro */
    tiposRecebimento?: TipoCard[];
    /** Card::abertosPorCompras() — os do recebimento mais a Regra */
    tiposComprasAbre?: TipoCard[];
    /** Por quais cards o Cadastro é trocado ao ser corrigido (Card::SUBSTITUTOS_DE_CADASTRO) */
    substitutosCadastro?: TipoCard[];
    /** Limiares em dias de cada nível (definidos no backend) */
    sla?: { atencao: number; alerta: number; critico: number };
}

// ─── Sino ────────────────────────────────────────────────────────────────────

export type TipoNotificacao = 'divergencia' | 'corrigido' | 'reaberto' | 'liberada' | 'lancada' | 'doca' | 'regra';

export interface Notificacao {
    id: number;
    tipo: TipoNotificacao;
    nota_id: number;
    numero_nota: string | null;
    fornecedor: string | null;
    loja: number | null;
    /** Tipos de card citados no aviso ("CUSTO, CADASTRO") */
    tipos: TipoCard[];
    /** Quem fez a ação que gerou o aviso */
    autor: string | null;
    lida: boolean;
    encerrada: boolean;
    created_at: string;
    updated_at: string;
}

/** Estado do sino — vem nos props compartilhados e pelo canal privado do usuário */
export interface EstadoSino {
    pendentes: number;
    itens: Notificacao[];
    ativas: boolean;
}

// ─── Chat ────────────────────────────────────────────────────────────────────

/**
 * O anexo de uma mensagem. O arquivo não vem aqui — só o suficiente para a
 * bolha se desenhar antes de qualquer download.
 */
export interface AnexoMensagem {
    nome: string;
    mime: string;
    /** bytes */
    tamanho: number;
    imagem: boolean;
    /**
     * false = o prazo venceu e o arquivo saiu do servidor. A bolha ainda pode
     * mostrá-lo se ESTE navegador guardou a cópia quando o exibiu (IndexedDB,
     * ver lib/arquivosLocais). Se não guardou, mostra o aviso de expirado.
     */
    no_servidor: boolean;
    removido_em: string | null;
}

/**
 * Um emoji pendurado numa mensagem, do jeito que o servidor manda: cru, um par
 * por reação, sem agrupar.
 *
 * Quem agrupa é a tela (ver `agrupar` em Bolha.tsx) — o servidor não pode,
 * porque o mesmo payload vai para os dois lados da conversa e "minha" depende
 * de quem está olhando.
 */
export interface Reacao {
    emoji: string;
    user_id: number;
}

export interface Mensagem {
    id: number;
    texto: string | null;
    autor_id: number | null;
    autor: string | null;
    created_at: string;
    anexo: AnexoMensagem | null;
    /** Vem sempre, vazio quando ninguém reagiu. */
    reacoes: Reacao[];
    /**
     * Só no cliente: mensagem que ainda não voltou do servidor. A bolha aparece
     * na hora (com id negativo) e é substituída pela real quando a resposta
     * chega — é o que faz o envio parecer instantâneo.
     */
    pendente?: boolean;
    /** Só no cliente: o envio falhou e há o que tentar de novo. */
    falhou?: boolean;
}

/** Uma linha da lista de pessoas da barra lateral. */
export interface PessoaChat {
    id: number;
    nome: string;
    /** 'sistema' é o Hipermon, o perfil de novidades (não é papel de gente) */
    papel: Papel | 'sistema';
    avatar: Avatar | null;
    conversa_id: number | null;
    nao_lidas: number;
    ultima: {
        previa: string;
        em: string;
        /** true = a última mensagem foi minha (mostra o ✓ na lista) */
        minha: boolean;
    } | null;
}

/**
 * Alguém com mensagem por ler. Chega junto com a página (props compartilhadas),
 * para o rosto aparecer no topo da barra recolhida sem precisar abrir nada.
 */
export interface PendenteChat {
    id: number;
    nome: string;
    avatar: Avatar | null;
    nao_lidas: number;
    /** Data da última mensagem — é por ela que a ordem é decidida */
    em: string;
}

export type PageProps<T extends Record<string, unknown> = Record<string, unknown>> = T & {
    auth: { user: User; can: Permissoes };
    tiposCard?: ConfigTipoCard[];
    flash?: { sucesso?: string; erro?: string };
    notificacoes?: EstadoSino | null;
    /** Quem está com mensagem por ler, do mais recente para o mais antigo */
    conversasPendentes?: PendenteChat[];
    /** Solicitações: o setor logado neste navegador (login à parte da conta), se houver */
    setorSolicitacoes?: { id: number; nome: string; abertas: number } | null;
    /** Solicitações: o setor em que a conta está (a pessoa da lista ligada a ela), se houver */
    contaNoSetor?: { pessoaId: number; setorId: number; setorNome: string } | null;
};
