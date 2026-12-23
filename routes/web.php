<?php

use App\Http\Controllers\AnexoController;
use App\Http\Controllers\CampanhaController;
use App\Http\Controllers\CardController;
use App\Http\Controllers\ChegadasController;
use App\Http\Controllers\ComentarioController;
use App\Http\Controllers\ConfiguracaoController;
use App\Http\Controllers\MarcaFornecedorController;
use App\Http\Controllers\ConversaController;
use App\Http\Controllers\ConsideracoesFinaisController;
use App\Http\Controllers\CotacaoController;
use App\Http\Controllers\DevolucaoController;
use App\Http\Controllers\DossieController;
use App\Http\Controllers\EstatisticaController;
use App\Http\Controllers\FornecedorController;
use App\Http\Controllers\FornecedorVinculoController;
use App\Http\Controllers\NotaController;
use App\Http\Controllers\NovidadeController;
use App\Http\Controllers\OcorrenciaController;
use App\Http\Controllers\NotificacaoController;
use App\Http\Controllers\PrioridadeController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PerfilAcessoController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\TelaLiberada;
use App\Models\Fornecedor;
use Illuminate\Support\Facades\Route;

// ─── PORTA DE ENTRADA ─────────────────────────────────────────────────────────
//
// Não existe página pública: quem chega vai para o login, e quem já está logado
// vai direto para a fila (o logo da navbar aponta para cá). Antes aqui morava a
// splash padrão do Laravel, que anunciava a versão do framework e do PHP para
// quem varre a internet atrás de versão vulnerável.

//
// A tela inicial é a primeira que o perfil de acesso da conta libera (a fila,
// quase sempre); sem perfil, as Solicitações (User::rotaInicial).
Route::get('/', fn() => redirect()->route(auth()->check() ? auth()->user()->rotaInicial() : 'login'));

// ─── FICHA DE CADASTRO PÚBLICA (sem login) ────────────────────────────────────
//
// A única página aberta: o fornecedor recebe o link, preenche o produto e
// envia. Não vê nada do sistema. O limite de envios por IP vale aqui (throttle)
// e de novo no controller, pelo hash do IP (veio do Hiper Compras).
Route::prefix('ficha-cadastro')->name('ficha-publica.')->group(function () {
    Route::get('/',      [\App\Http\Controllers\Cadastro\FichaPublicaController::class, 'mostrar'])->name('mostrar');
    Route::get('/ajuda', [\App\Http\Controllers\Cadastro\FichaPublicaController::class, 'guia'])->name('guia');
    Route::post('/',     [\App\Http\Controllers\Cadastro\FichaPublicaController::class, 'receber'])
        ->middleware('throttle:20,60')
        ->name('receber');
});

// ─── AUTENTICADO ──────────────────────────────────────────────────────────────

Route::middleware(['auth', 'verified'])->group(function () {

    // Dashboard (é para onde o login manda): a tela inicial da conta — a fila
    // de notas, ou a primeira tela do perfil de acesso dela.
    Route::get('/dashboard', fn() => redirect()->route(auth()->user()->rotaInicial()))->name('dashboard');

    // Perfil
    Route::get('/profile',    [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile',  [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::patch('/profile/notificacoes', [ProfileController::class, 'notificacoes'])
         ->name('profile.notificacoes');
    Route::patch('/profile/avatar', [ProfileController::class, 'avatar'])->name('profile.avatar');

    // ── Sino ───────────────────────────────────────────────────────────────────
    Route::prefix('notificacoes')->name('notificacoes.')->group(function () {
        Route::post('/{notificacao}/abrir', [NotificacaoController::class, 'abrir'])->name('abrir');
        Route::post('/ler-todas',           [NotificacaoController::class, 'lerTodas'])->name('lerTodas');
    });

    // ── Chat interno (a barra lateral) ─────────────────────────────────────────
    //
    // Todo mundo conversa com todo mundo, inclusive o visitante: aqui não se
    // executa ação sobre nota nenhuma, é recado entre colegas. A autorização é
    // participar da conversa, e mora no controller.
    //
    // A ORDEM IMPORTA: as rotas fixas ('mensagens/…') vêm antes de '/{pessoa}',
    // senão a palavra "mensagens" seria lida como o nome de um usuário.
    Route::prefix('conversas')->name('conversas.')->group(function () {
        Route::get('/', [ConversaController::class, 'index'])->name('index');

        // O anexo. Sai só por aqui, com 'auth' na frente e conferência de
        // participação — o arquivo mora fora de public/, como o da nota.
        Route::get('/mensagens/{mensagem}/arquivo', [ConversaController::class, 'arquivo'])
            ->name('mensagens.arquivo');

        // Reagir com emoji. Fica no bloco das fixas pelo mesmo motivo do
        // arquivo: 'mensagens' não pode ser confundido com nome de usuário.
        Route::post('/mensagens/{mensagem}/reagir', [ConversaController::class, 'reagir'])
            ->name('mensagens.reagir');

        Route::post('/{conversa}/lida', [ConversaController::class, 'lida'])->name('lida');

        Route::get('/{pessoa}',  [ConversaController::class, 'mostrar'])->name('mostrar');
        Route::post('/{pessoa}', [ConversaController::class, 'enviar'])->name('enviar');
    });

    // ── Devoluções (o quadro entre pré-lote e recebimento) ─────────────────────
    //
    // Os dois setores abrem e os dois conferem: o aviso vai numa direção ou na
    // outra conforme quem descobriu o problema. Compras fica de fora — isso se
    // resolve entre quem está com a mercadoria e a nota na mão.
    Route::middleware('can:usar-devolucoes')->prefix('devolucoes')->name('devolucoes.')->group(function () {
        Route::post('/',                     [DevolucaoController::class, 'store'])->name('store');
        Route::post('/{devolucao}/anexos',   [DevolucaoController::class, 'anexar'])->name('anexar');
        Route::post('/{devolucao}/conferir', [DevolucaoController::class, 'conferir'])->name('conferir');
        Route::post('/{devolucao}/reabrir',  [DevolucaoController::class, 'reabrir'])->name('reabrir');
        Route::delete('/{devolucao}',        [DevolucaoController::class, 'destroy'])->name('destroy');

        // O arquivo mora fora de public/ e só sai por aqui, com sessão na frente
        Route::get('/{devolucao}/anexos/{anexo}',    [DevolucaoController::class, 'arquivo'])->name('arquivo');
        Route::delete('/{devolucao}/anexos/{anexo}', [DevolucaoController::class, 'removerAnexo'])->name('anexos.destroy');
    });

    // ── Chegadas (a planilha de chegada dos caminhões) ─────────────────────────
    // Ver: quem foi liberado em Configurações › Caminhões (e o admin). As
    // ações conferem 'marcar-chegadas' ("Pode mexer", liberado por pessoa em
    // Configurações › Caminhões) no controller; sem ele, a pessoa só vê.
    Route::middleware(TelaLiberada::class . ':usar-chegadas')->prefix('chegadas')->name('chegadas.')->group(function () {
        Route::get('/',       [ChegadasController::class, 'index'])->name('index');
        Route::get('/dados',  [ChegadasController::class, 'dados'])->name('dados');
        // Sem ".xlsx" no caminho de propósito: o nginx da produção trata
        // extensões de arquivo como estáticos.
        Route::get('/excel',  [ChegadasController::class, 'excel'])->name('excel');
        // Histórico (23/12/2026): cada ação feita na aba, com quem fez e quando. Só o admin.
        Route::get('/historico', [\App\Http\Controllers\HistoricoDosCaminhoesController::class, 'index'])
            ->middleware('can:ver-historico-caminhoes')->name('historico');
        // O filtro de lojas fica fixado na conta de cada um.
        Route::post('/filtro', [ChegadasController::class, 'filtro'])->middleware('throttle:60,1')->name('filtro');
        Route::post('/iniciar', [ChegadasController::class, 'iniciar'])->middleware('throttle:60,1')->name('iniciar');
        Route::post('/{recebimento}/receber',  [ChegadasController::class, 'receber'])->name('receber');
        Route::post('/{recebimento}/desfazer', [ChegadasController::class, 'desfazer'])->name('desfazer');
        Route::post('/{recebimento}/reabrir',  [ChegadasController::class, 'reabrir'])->name('reabrir');
        // Caminhão lançado à mão e comentários (17/12/2026): de quem pode mexer.
        Route::post('/manual', [ChegadasController::class, 'lancar'])->middleware('throttle:30,1')->name('manual.lancar');
        Route::post('/manual/{manual}/iniciar', [ChegadasController::class, 'iniciarManual'])->middleware('throttle:60,1')->name('manual.iniciar');
        Route::post('/manual/{manual}/excluir', [ChegadasController::class, 'excluirManual'])->name('manual.excluir');
        Route::post('/comentarios', [ChegadasController::class, 'comentar'])->middleware('throttle:60,1')->name('comentar');
        Route::post('/comentarios/{comentario}/apagar', [ChegadasController::class, 'excluirComentario'])->name('comentario.apagar');
        // "Recusado / recolhido" (18/12/2026): marca só o caminhão.
        Route::post('/recusa', [ChegadasController::class, 'marcarRecusa'])->middleware('throttle:60,1')->name('recusar');
        Route::post('/desfazer-recusa', [ChegadasController::class, 'desfazerRecusa'])->middleware('throttle:60,1')->name('recusa.desfazer');
    });

    // ── Notas (a fila do dia) ──────────────────────────────────────────────────
    // De quem tem a fila no perfil de acesso (e do admin).
    Route::middleware(TelaLiberada::class . ':ver-fila')->prefix('notas')->name('notas.')->group(function () {
        Route::get('/',              [NotaController::class, 'index'])->name('index');
        // As lojas marcadas ficam salvas na conta (18/12/2026).
        Route::post('/filtro',       [NotaController::class, 'filtro'])->middleware('throttle:60,1')->name('filtro');
        // Os cards Padaria / Sushi / Restaurante sozinhos: a tela busca aqui
        // quando eles mudam, em vez de recarregar a tela de Notas inteira.
        Route::get('/avisos-setor',  fn() => response()->json(['cards' => \App\Services\AvisosDeSetor::paraNotas()]))->name('avisos-setor');
        Route::post('/',             [NotaController::class, 'store'])->name('store');
        Route::patch('/{nota}',      [NotaController::class, 'update'])->name('update');
        Route::patch('/{nota}/liberada', [NotaController::class, 'editarLiberada'])->name('editar-liberada');
        Route::post('/{nota}/liberar', [NotaController::class, 'liberar'])->name('liberar');
        Route::post('/{nota}/devolver', [NotaController::class, 'devolver'])->name('devolver');
        Route::post('/{nota}/cancelar',    [NotaController::class, 'cancelar'])->name('cancelar');
        Route::post('/{nota}/descancelar', [NotaController::class, 'descancelar'])->name('descancelar');
        Route::post('/{nota}/visualizar', [NotaController::class, 'visualizar'])->name('visualizar');
        Route::delete('/{nota}',     [NotaController::class, 'destroy'])->name('destroy');

        // Cards de divergência: abrir (pré-lote) → corrigir (compras) → resolver (pré-lote)
        Route::prefix('{nota}/cards')->name('cards.')->group(function () {
            Route::post('/',                      [CardController::class, 'store'])->name('store');
            Route::patch('/{card}/corrigir',      [CardController::class, 'corrigir'])->name('corrigir');
            Route::patch('/{card}/resolver',      [CardController::class, 'resolver'])->name('resolver');
            Route::patch('/{card}/reabrir',       [CardController::class, 'reabrir'])->name('reabrir');
            Route::delete('/{card}',              [CardController::class, 'destroy'])->name('destroy');
        });

        // Anexos: documento/foto da nota. Enviar e remover é do recebimento e do
        // pré-lote (Gate dentro do controller); VER é de qualquer conta logada —
        // compras precisa da foto da avaria para resolver o card.
        // O arquivo mora fora de public/ e só sai por aqui, com 'auth' na frente.
        Route::prefix('{nota}/anexos')->name('anexos.')->group(function () {
            Route::get('/',                  [AnexoController::class, 'index'])->name('index');
            Route::post('/',                 [AnexoController::class, 'store'])->name('store');
            Route::get('/{anexo}',           [AnexoController::class, 'download'])->name('download');
            Route::delete('/{anexo}',        [AnexoController::class, 'destroy'])->name('destroy');
        });

        // Comentários (JSON — o modal busca a thread sob demanda). Todos os papéis
        // comentam: é o canal de contexto entre recebimento, pré-lote e compras.
        Route::prefix('{nota}/comentarios')->name('comentarios.')->group(function () {
            Route::get('/',                [ComentarioController::class, 'index'])->name('index');
            Route::post('/',               [ComentarioController::class, 'store'])->name('store');
            Route::delete('/{comentario}', [ComentarioController::class, 'destroy'])->name('destroy');
        });

        // Ocorrências: o que aconteceu com a nota, quem fez e quando. Só GET —
        // ninguém escreve nem apaga por aqui. Quem grava são os observers, na
        // hora do fato; log que a tela consegue editar não vale como registro.
        Route::get('/{nota}/ocorrencias', [OcorrenciaController::class, 'index'])
             ->name('ocorrencias.index');
    });

    // ── Fornecedores ───────────────────────────────────────────────────────────
    // Upsert em massa no cadastro que todas as notas referenciam: só admin.
    Route::post('/fornecedores/importar', [FornecedorController::class, 'importar'])
         ->middleware('can:importar-fornecedores')
         ->name('fornecedores.importar');

    // ── Fornecedores: matriz e filial (todos menos o visitante) ───────────────
    //
    // Mora em Configurações desde que a aba saiu da navbar; os nomes das rotas
    // ficaram (fornecedores.*) — só o endereço mudou.
    Route::middleware('can:vincular-fornecedores')->prefix('configuracoes/matriz-filial')->name('fornecedores.')->group(function () {
        Route::get('/',                        [FornecedorVinculoController::class, 'index'])->name('index');
        Route::get('/buscar',                  [FornecedorVinculoController::class, 'buscar'])->name('buscar');
        Route::patch('/{filial}/matriz',       [FornecedorVinculoController::class, 'vincular'])->name('vincular');
        Route::delete('/{filial}/matriz',      [FornecedorVinculoController::class, 'desvincular'])->name('desvincular');
    });

    // ── Estatísticas (admin e compras)───────────────────────────────────────────
    Route::get('/estatisticas', [EstatisticaController::class, 'index'])
        ->middleware('can:ver-estatisticas')
        ->name('estatisticas.index');

    // Estatísticas › Caminhões (23/12/2026): de quem tem a aba Caminhões.
    Route::get('/estatisticas/caminhoes', [\App\Http\Controllers\EstatisticasDosCaminhoesController::class, 'index'])
        ->middleware(TelaLiberada::class . ':usar-chegadas')
        ->name('estatisticas.caminhoes');

    // ── Dossiê do fornecedor ───────────────────────────────────────────────────
    Route::get('/dossie', [DossieController::class, 'index'])
        ->middleware('can:ver-dossie')
        ->name('dossie.index');

    // ── Prioridades (só admin) ─────────────────────────────────────────────────
    Route::middleware('can:gerenciar-prioridades')->prefix('prioridades')->name('prioridades.')->group(function () {
        Route::get('/',               [PrioridadeController::class, 'index'])->name('index');
        Route::patch('/{fornecedor}', [PrioridadeController::class, 'alternar'])->name('alternar');
    });

    // ── Campanha de aniversário (compras + admin) ──────────────────────────────
    //
    // A carta que vai ao fornecedor: o comprador preenche nome, faturamento e
    // investimento, e leva o Word pronto. O Gate 'usar-campanha' junta as duas
    // condições — ser de compras E a campanha estar ligada pelo admin.
    Route::middleware('can:usar-campanha')->prefix('campanha')->name('campanha.')->group(function () {

        // A lista de atendidos: quem ja recebeu a campanha e quanto do
        // combinado ja entrou. JSON porque a lista vive dentro da propria
        // tela, sem navegacao — e de cada comprador, entao o filtro por dono
        // fica no controller.
        Route::get('/atendidos',              [CampanhaController::class, 'atendidos'])->name('atendidos');
        Route::get('/atendidos/exportar',     [CampanhaController::class, 'exportarAtendidos'])->name('atendidos.exportar');
        Route::post('/atendidos',             [CampanhaController::class, 'incluirAtendido'])->name('atendidos.incluir');
        Route::patch('/atendidos/{atendido}', [CampanhaController::class, 'atualizarAtendido'])->name('atendidos.atualizar');
        Route::delete('/atendidos/{atendido}',[CampanhaController::class, 'removerAtendido'])->name('atendidos.remover');

        // As parcelas de um atendimento, e o filtro por comprador que a tela
        // guarda na conta (e nao no navegador).
        Route::post('/atendidos/{atendido}/parcelas', [CampanhaController::class, 'incluirParcela'])->name('parcelas.incluir');
        Route::delete('/atendidos/{atendido}/parcelas/{parcela}', [CampanhaController::class, 'removerParcela'])->name('parcelas.remover');
        Route::patch('/atendidos-filtro', [CampanhaController::class, 'salvarFiltroAtendidos'])->name('atendidos.filtro');
        Route::get('/',            [CampanhaController::class, 'index'])->name('index');
        Route::post('/baixar',     [CampanhaController::class, 'baixar'])->name('baixar');

        // O esqueleto do texto é de cada comprador: salvar guarda o dele,
        // restaurar apaga e devolve o padrão da loja.
        Route::post('/texto',      [CampanhaController::class, 'salvarTexto'])->name('texto.salvar');
        Route::delete('/texto',    [CampanhaController::class, 'restaurarTexto'])->name('texto.restaurar');

        // A base de faturamento: o ranking de compras que vem do ERP em .xlsx.
        // Cada envio troca a base inteira — é uma foto dos últimos 12 meses.
        Route::post('/planilha',   [CampanhaController::class, 'importarPlanilha'])->name('planilha.importar');
        Route::delete('/planilha', [CampanhaController::class, 'removerPlanilha'])->name('planilha.remover');

        // Acordos, notas da campanha e relatórios — vieram do Hiper Compras.
        // O controle dos acordos substitui a lista de atendidos (que foi
        // copiada para cá pelo comando campanha:trazer-atendidos). Histórico
        // das notas (editar/excluir) e painel: só admin.
        $acordos = \App\Http\Controllers\Campanha\AcordoController::class;
        $notas = \App\Http\Controllers\Campanha\NotaCampanhaController::class;

        Route::get('/acordos',                [$acordos, 'index'])->name('acordos');
        Route::get('/acordos/lista',          [$acordos, 'lista'])->name('acordos.lista');
        Route::get('/acordos/opcoes',         [$acordos, 'opcoes'])->name('acordos.opcoes');
        Route::get('/acordos/compradores',    [$acordos, 'compradoresJson'])->name('acordos.compradores');
        Route::get('/acordos/alertas',        [$acordos, 'alertas'])->name('acordos.alertas');
        Route::get('/acordos/fornecedores',   [$acordos, 'fornecedores'])->name('acordos.fornecedores');
        Route::post('/acordos',               [$acordos, 'store'])->name('acordos.store');
        Route::post('/acordos/pagamentos-lote', [$acordos, 'lote'])->name('acordos.lote');
        Route::put('/acordos/{acordo}',       [$acordos, 'update'])->name('acordos.update');
        Route::delete('/acordos/{acordo}',    [$acordos, 'destroy'])->name('acordos.destroy');
        Route::patch('/acordos/{acordo}/parcelas/{parcela}', [$acordos, 'receberParcela'])->name('acordos.parcela');
        Route::post('/acordos/{acordo}/pagamentos', [$acordos, 'pagamento'])->name('acordos.pagamento');
        Route::patch('/acordos/{acordo}/pagamentos/{pagamento}/estornar', [$acordos, 'estornar'])->name('acordos.estornar');

        Route::get('/notas/nova',             [$notas, 'nova'])->name('notas.nova');
        Route::get('/notas/existe',           [$notas, 'existe'])->name('notas.existe');
        Route::post('/notas',                 [$notas, 'store'])->name('notas.store');
        Route::get('/notas',                  [$notas, 'historico'])->middleware('can:gerenciar-campanha')->name('notas.historico');
        Route::get('/notas/lista',            [$notas, 'lista'])->name('notas.lista');
        Route::get('/notas/{nota}',           [$notas, 'show'])->name('notas.show');
        Route::get('/notas/{nota}/editar',    [$notas, 'editar'])->name('notas.editar');
        Route::put('/notas/{nota}',           [$notas, 'update'])->name('notas.update');
        Route::delete('/notas/{nota}',        [$notas, 'destroy'])->name('notas.destroy');
        Route::get('/notas/{nota}/vincular',  [$notas, 'telaVincular'])->name('notas.vincular.tela');
        Route::patch('/notas/{nota}/acordo',  [$notas, 'vincular'])->name('notas.vincular');

        Route::inertia('/relatorios', 'Campanha/Relatorios')->name('relatorios');
        // O Excel do relatório dos acordos. Rota da própria Campanha: com a da
        // Padaria, quem tinha só a Campanha levava 403 ao baixar.
        Route::post('/exportar/excel',        \App\Http\Controllers\RelatorioExcelController::class)->name('exportar.excel');
        Route::inertia('/painel', 'Campanha/Painel')->middleware('can:gerenciar-campanha')->name('painel');
    });

    // ── Histórico de ações do Hiper Compras (admin, só consulta) ───────────────
    Route::middleware('can:ver-historico-hiper')->prefix('hiper/historico')->name('hiper.historico')->group(function () {
        Route::get('/',      [\App\Http\Controllers\Hiper\HistoricoHiperController::class, 'index'])->name('');
        Route::get('/lista', [\App\Http\Controllers\Hiper\HistoricoHiperController::class, 'lista'])->name('.lista');
    });

    // ── Cotação CEASA (compras + admin) ────────────────────────────────────────
    //
    // Do estoque baixo das lojas ao pedido: listas de compra, a prévia que vai
    // aos fornecedores, as respostas deles e a planilha de compra. As folhas
    // são editadas por operações (PATCH .../folhas/{folha}) que valem na hora
    // para todos os compradores com a cotação aberta.
    //
    // scopeBindings: a folha precisa ser DESTA cotação — sem isso, trocar o
    // número na URL editaria a folha de outra.
    Route::middleware('can:usar-cotacao')->prefix('cotacao')->name('cotacao.')->scopeBindings()->group(function () {
        // Passo 5: o vínculo "Oesa" → fornecedor do cadastro vale para todas
        // as cotações, por isso fica fora do /{cotacao}.
        Route::post('/fornecedores/resolver',  [ConsideracoesFinaisController::class, 'resolver'])->name('fornecedores.resolver');
        Route::post('/fornecedores/vincular',  [ConsideracoesFinaisController::class, 'vincular'])->name('fornecedores.vincular');
        Route::delete('/fornecedores/vincular', [ConsideracoesFinaisController::class, 'desvincular'])->name('fornecedores.desvincular');
        Route::post('/fornecedores/ignorar',   [ConsideracoesFinaisController::class, 'ignorar'])->name('fornecedores.ignorar');
        Route::get('/fornecedores/buscar',     [ConsideracoesFinaisController::class, 'buscarFornecedor'])->name('fornecedores.buscar');

        Route::get('/',             [CotacaoController::class, 'index'])->name('index');
        Route::post('/',            [CotacaoController::class, 'store'])->name('store');
        Route::get('/{cotacao}',    [CotacaoController::class, 'mostrar'])->name('mostrar');
        Route::patch('/{cotacao}',  [CotacaoController::class, 'renomear'])->name('renomear');
        Route::delete('/{cotacao}', [CotacaoController::class, 'excluir'])->name('excluir');

        Route::post('/{cotacao}/listas',     [CotacaoController::class, 'importarListas'])->name('listas.importar');
        Route::post('/{cotacao}/respostas',  [CotacaoController::class, 'importarRespostas'])->name('respostas.importar');
        Route::post('/{cotacao}/em-branco',  [CotacaoController::class, 'folhaEmBranco'])->name('folhas.em-branco');
        Route::post('/{cotacao}/previa',     [CotacaoController::class, 'gerarPrevia'])->name('previa.gerar');
        Route::post('/{cotacao}/compra',     [CotacaoController::class, 'gerarCompra'])->name('compra.gerar');

        Route::get('/{cotacao}/exportar/lista',  [CotacaoController::class, 'exportarLista'])->name('exportar.lista');
        Route::get('/{cotacao}/exportar/compra', [CotacaoController::class, 'exportarCompra'])->name('exportar.compra');

        Route::get('/{cotacao}/folhas/{folha}',          [CotacaoController::class, 'folha'])->name('folhas.mostrar');
        Route::patch('/{cotacao}/folhas/{folha}',        [CotacaoController::class, 'alterar'])->name('folhas.alterar');
        Route::delete('/{cotacao}/folhas/{folha}',       [CotacaoController::class, 'removerFolha'])->name('folhas.remover');
        Route::get('/{cotacao}/folhas/{folha}/exportar', [CotacaoController::class, 'exportarFolha'])->name('folhas.exportar');

        Route::get('/{cotacao}/consideracoes',               [ConsideracoesFinaisController::class, 'mostrar'])->name('consideracoes');
        Route::post('/{cotacao}/destinos',                   [ConsideracoesFinaisController::class, 'designar'])->name('destinos.designar');
        Route::delete('/{cotacao}/destinos/{destino}',       [ConsideracoesFinaisController::class, 'removerDestino'])->name('destinos.remover');
        Route::patch('/{cotacao}/chegada',                   [ConsideracoesFinaisController::class, 'chegada'])->name('chegada');
    });

    // ── Configurações ──────────────────────────────────────────────────────────
    //
    // A tela com seletor à esquerda. Abre para TODO MUNDO; o que muda por papel
    // é a lista de seções:
    //
    //   • Usuários, Campanha, Fornecedores — só admin (gerenciar-configuracoes)
    //   • Matriz/Filial                    — todos menos o visitante (acima)
    //   • Consignados, Feira, Uso e consumo — todos veem; marcar é de quem opera
    //
    // Usuários mora aqui dentro desde que saiu da navbar — o menu não comportava
    // mais uma aba, e o lugar de "quem pode o quê" é junto das outras chaves.
    Route::middleware('can:gerenciar-usuarios')->prefix('configuracoes/usuarios')->name('usuarios.')->group(function () {
        Route::get('/',              [UserController::class, 'index'])->name('index');
        Route::post('/',             [UserController::class, 'store'])->name('store');
        Route::patch('/{user}',      [UserController::class, 'update'])->name('update');
        Route::delete('/{user}',     [UserController::class, 'destroy'])->name('destroy');
    });

    // ── Perfis de acesso: quais telas cada setor vê (só admin) ────────────────
    Route::middleware('can:gerenciar-usuarios')->prefix('configuracoes/perfis')->name('perfis.')->group(function () {
        Route::get('/',            [PerfilAcessoController::class, 'index'])->name('index');
        Route::post('/',           [PerfilAcessoController::class, 'store'])->name('store');
        Route::patch('/{perfil}',  [PerfilAcessoController::class, 'update'])->name('update');
        Route::delete('/{perfil}', [PerfilAcessoController::class, 'destroy'])->name('destroy');
    });

    // As seções abertas de Configurações são as listas de fornecedores da fila:
    // com perfil de acesso sem a fila, Configurações some junto.
    Route::middleware(TelaLiberada::class . ':ver-fila')->prefix('configuracoes')->name('configuracoes.')->group(function () {
        // A porta da tela: entra pela primeira seção que a conta enxerga.
        Route::get('/', [ConfiguracaoController::class, 'index'])->name('index');

        // Marcas de fornecedor (consignados, feira, uso-consumo): a lista abre
        // para qualquer conta; marcar tem Gate próprio. O `where` fecha a URL
        // nos slugs conhecidos — sem ele, /configuracoes/qualquer-coisa cairia
        // aqui em vez de dar 404.
        Route::get('/{marca}', [MarcaFornecedorController::class, 'index'])
             ->where('marca', Fornecedor::padraoDeRotaDasMarcas())
             ->name('marca');
        Route::patch('/{marca}/{fornecedor}', [MarcaFornecedorController::class, 'alternar'])
             ->where('marca', Fornecedor::padraoDeRotaDasMarcas())
             ->middleware('can:marcar-fornecedores')
             ->name('marca.alternar');
    });

    Route::middleware('can:gerenciar-configuracoes')->prefix('configuracoes')->name('configuracoes.')->group(function () {
        // Painel de desempenho: o sistema está rápido? (ver App\Support\Desempenho)
        Route::get('/desempenho',       [\App\Http\Controllers\DesempenhoController::class, 'index'])->name('desempenho');
        Route::get('/desempenho/dados', [\App\Http\Controllers\DesempenhoController::class, 'dados'])->name('desempenho.dados');

        Route::get('/campanha',   [ConfiguracaoController::class, 'campanha'])->name('campanha');
        Route::patch('/campanha', [ConfiguracaoController::class, 'atualizarCampanha'])->name('campanha.atualizar');

        // Fornecedores: as duas listas (notas e campanha), com busca no
        // servidor. São ~2.800 nomes — mandar todos para a tela repetiria o
        // erro que custava 136 KB por ação na fila.
        Route::get('/fornecedores', [ConfiguracaoController::class, 'fornecedores'])->name('fornecedores');
        Route::get('/fornecedores/buscar', [ConfiguracaoController::class, 'buscarFornecedores'])->name('fornecedores.buscar');
        Route::patch('/fornecedores/{fornecedor}', [ConfiguracaoController::class, 'renomearFornecedor'])->name('fornecedores.renomear');
        Route::patch('/fornecedores-campanha/{campanhaFornecedor}', [ConfiguracaoController::class, 'renomearFornecedorCampanha'])->name('fornecedores.campanha.renomear');
        Route::delete('/fornecedores/{fornecedor}', [ConfiguracaoController::class, 'excluirFornecedor'])->name('fornecedores.excluir');
        Route::delete('/fornecedores-campanha/{campanhaFornecedor}', [ConfiguracaoController::class, 'excluirFornecedorCampanha'])->name('fornecedores.campanha.excluir');

        // Tipos de card: o admin cria, configura e desativa
        Route::get('/tipos-card',            [\App\Http\Controllers\TipoCardController::class, 'index'])->name('tipos-card');
        Route::post('/tipos-card',           [\App\Http\Controllers\TipoCardController::class, 'store'])->name('tipos-card.store');
        Route::post('/tipos-card/ordem',     [\App\Http\Controllers\TipoCardController::class, 'ordenar'])->name('tipos-card.ordenar');
        Route::patch('/tipos-card/{tipo}',   [\App\Http\Controllers\TipoCardController::class, 'update'])->name('tipos-card.update');
        Route::delete('/tipos-card/{tipo}',  [\App\Http\Controllers\TipoCardController::class, 'destroy'])->name('tipos-card.destroy');

        // Destinos da cotação: as opções do passo 5 (Padaria, Sushi,
        // Restaurante, Açougue…) e dos avisos na tela de Notas
        Route::get('/destinos-cotacao',             [\App\Http\Controllers\DestinosDaCotacaoController::class, 'index'])->name('destinos-cotacao');
        Route::post('/destinos-cotacao',            [\App\Http\Controllers\DestinosDaCotacaoController::class, 'store'])->name('destinos-cotacao.store');
        Route::post('/destinos-cotacao/ordem',      [\App\Http\Controllers\DestinosDaCotacaoController::class, 'ordenar'])->name('destinos-cotacao.ordenar');
        Route::patch('/destinos-cotacao/{opcao}',   [\App\Http\Controllers\DestinosDaCotacaoController::class, 'update'])->name('destinos-cotacao.update');
        Route::delete('/destinos-cotacao/{opcao}',  [\App\Http\Controllers\DestinosDaCotacaoController::class, 'destroy'])->name('destinos-cotacao.destroy');

        // Caminhões: as opções da tela (notas no "Iniciar recebimento", número das notas, começar do zero)
        Route::get('/caminhoes',          [\App\Http\Controllers\CaminhoesController::class, 'index'])->name('caminhoes');
        Route::patch('/caminhoes',        [\App\Http\Controllers\CaminhoesController::class, 'update'])->name('caminhoes.update');
        Route::post('/caminhoes/comeco',  [\App\Http\Controllers\CaminhoesController::class, 'comeco'])->name('caminhoes.comeco');
        // Quem usa a aba Caminhões, pessoa por pessoa (17/12/2026).
        Route::post('/caminhoes/acesso',  [\App\Http\Controllers\CaminhoesController::class, 'acesso'])->name('caminhoes.acesso');
        // Quais tags das notas entram na aba Caminhões (17/12/2026).
        Route::post('/caminhoes/tags',    [\App\Http\Controllers\CaminhoesController::class, 'tags'])->name('caminhoes.tags');
        // Fornecedores cujas notas não entram na aba Caminhões (17/12/2026).
        Route::post('/caminhoes/fornecedores', [\App\Http\Controllers\CaminhoesController::class, 'fornecedores'])->name('caminhoes.fornecedores');

        // Conferentes: quem recebe os caminhões (o "Iniciar recebimento" de Chegadas escolhe daqui)
        Route::get('/conferentes',                  [\App\Http\Controllers\ConferentesController::class, 'index'])->name('conferentes');
        Route::post('/conferentes',                 [\App\Http\Controllers\ConferentesController::class, 'store'])->name('conferentes.store');
        Route::patch('/conferentes/{conferente}',   [\App\Http\Controllers\ConferentesController::class, 'update'])->name('conferentes.update');
        Route::delete('/conferentes/{conferente}',  [\App\Http\Controllers\ConferentesController::class, 'destroy'])->name('conferentes.destroy');

        // Novidades: o admin escreve, o Hipermon conta no chat para todo mundo
        Route::get('/novidades',  [NovidadeController::class, 'index'])->name('novidades');
        Route::post('/novidades', [NovidadeController::class, 'publicar'])->name('novidades.publicar');
    });

    // ── Cadastro de produtos (vindo do Hiper Compras) ──────────────────────────
    //
    // Quem tem a área Cadastro (Configurações › Usuários) vê as fichas que os
    // fornecedores mandaram. Comprador dá o parecer; quem cadastra no ERP
    // edita e muda a situação; o admin tem o painel e o editor do formulário.
    Route::middleware('can:usar-cadastro')->prefix('cadastro')->name('cadastro.')->group(function () {
        $c = \App\Http\Controllers\Cadastro\FichaCadastroController::class;

        Route::get('/fichas',                [$c, 'index'])->name('fichas');
        Route::get('/fichas/lista',          [$c, 'lista'])->name('fichas.lista');
        Route::get('/fichas/pendentes',      [$c, 'pendentes'])->name('fichas.pendentes');
        Route::get('/fichas/compradores',    [$c, 'compradores'])->name('fichas.compradores');
        Route::get('/fotos/{foto}',          [$c, 'foto'])->name('fotos');
        Route::patch('/fichas/{ficha}',          [$c, 'editar'])->name('fichas.editar');
        Route::patch('/fichas/{ficha}/status',   [$c, 'status'])->name('fichas.status');
        Route::patch('/fichas/{ficha}/parecer',  [$c, 'parecer'])->name('fichas.parecer');
        Route::delete('/fichas/{ficha}',         [$c, 'excluir'])->name('fichas.excluir');
        Route::post('/fichas/{ficha}/comentarios',                  [$c, 'comentar'])->name('fichas.comentar');
        Route::delete('/fichas/{ficha}/comentarios/{comentario}',   [$c, 'excluirComentario'])->name('fichas.comentarios.excluir');

        Route::middleware('can:gerenciar-cadastro')->group(function () {
            Route::get('/painel',       [\App\Http\Controllers\Cadastro\FichaPainelController::class, 'index'])->name('painel');
            Route::get('/painel/dados', [\App\Http\Controllers\Cadastro\FichaPainelController::class, 'dados'])->name('painel.dados');
            Route::get('/formulario',   [\App\Http\Controllers\Cadastro\FichaFormularioController::class, 'edit'])->name('formulario');
            Route::put('/formulario',   [\App\Http\Controllers\Cadastro\FichaFormularioController::class, 'update'])->name('formulario.salvar');
        });
    });

    // ── Padaria (vinda do Hiper Compras) ───────────────────────────────────────
    //
    // Quem tem a área Padaria (Configurações › Usuários) lança as notas (à mão
    // ou pela DANFE em PDF, lida no navegador), consulta relatórios, uso e
    // consumo, comparador, curva ABC, lojas e transferências. O histórico com
    // editar/excluir é do admin, como era no Hiper Compras.
    Route::middleware('can:usar-padaria')->prefix('padaria')->name('padaria.')->group(function () {
        $p = \App\Http\Controllers\Padaria\PadariaController::class;
        $c = \App\Http\Controllers\Padaria\CompraPadariaController::class;
        $l = \App\Http\Controllers\Padaria\LojaController::class;
        $t = \App\Http\Controllers\Padaria\TransferenciaPadariaController::class;

        Route::get('/',                  [$p, 'inicio'])->name('inicio');
        Route::get('/resumo',            [$c, 'resumo'])->name('resumo');
        Route::get('/relatorios',        [$p, 'relatorios'])->name('relatorios');
        Route::get('/fornecedores',      [$p, 'relatorios'])->name('fornecedores');
        Route::get('/relatorio',         [$c, 'relatorio'])->name('relatorio');
        Route::post('/exportar/excel',   \App\Http\Controllers\RelatorioExcelController::class)->name('exportar.excel');
        Route::get('/uso-e-consumo',     [$p, 'usoConsumo'])->name('uso-consumo');
        Route::get('/uso-e-consumo/dados', [$p, 'usoConsumoDados'])->name('uso-consumo.dados');
        Route::get('/comparador',        [$p, 'comparador'])->name('comparador');
        Route::get('/comparador/dados',  [$p, 'comparadorDados'])->name('comparador.dados');
        Route::get('/curva-abc',         [$p, 'curvaAbc'])->name('curva-abc');
        Route::get('/curva-abc/dados',   [$p, 'curvaAbcDados'])->name('curva-abc.dados');

        Route::get('/compras/nova',      [$c, 'nova'])->name('compras.nova');
        Route::get('/compras/sugestoes', [$c, 'sugestoes'])->name('compras.sugestoes');
        Route::get('/compras/gtin',      [$c, 'gtin'])->name('compras.gtin');
        Route::get('/compras/existe',    [$c, 'existeNfe'])->name('compras.existe');
        Route::post('/compras',          [$c, 'store'])->name('compras.store');
        Route::get('/compras',           [$c, 'historico'])->middleware('can:gerenciar-padaria')->name('compras.historico');
        Route::get('/compras/lista',     [$c, 'lista'])->name('compras.lista');
        Route::get('/compras/{compra}',  [$c, 'show'])->name('compras.show');
        Route::get('/compras/{compra}/editar', [$c, 'editar'])->name('compras.editar');
        Route::put('/compras/{compra}',  [$c, 'update'])->name('compras.update');
        Route::delete('/compras/{compra}', [$c, 'destroy'])->name('compras.destroy');

        Route::get('/lojas',               [$l, 'index'])->name('lojas');
        Route::post('/lojas',              [$l, 'store'])->name('lojas.store');
        Route::put('/lojas/{loja}',        [$l, 'update'])->name('lojas.update');
        Route::patch('/lojas/{loja}/ativa', [$l, 'alternar'])->name('lojas.alternar');
        Route::delete('/lojas/{loja}',     [$l, 'destroy'])->name('lojas.destroy');

        Route::get('/transferencias',          [$t, 'index'])->name('transferencias');
        Route::get('/transferencias/lista',    [$t, 'lista'])->name('transferencias.lista');
        Route::post('/transferencias',         [$t, 'store'])->name('transferencias.store');
        Route::put('/transferencias/{transferencia}',    [$t, 'update'])->name('transferencias.update');
        Route::delete('/transferencias/{transferencia}', [$t, 'destroy'])->name('transferencias.destroy');
    });
});

// Solicitações: o balcão de pedidos entre setores (com partes sem login)
require __DIR__ . '/solicitacoes.php';

require __DIR__ . '/auth.php';
