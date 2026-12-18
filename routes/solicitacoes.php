<?php

use App\Http\Controllers\Solicitacoes\AcessoDoSetorController;
use App\Http\Controllers\Solicitacoes\AjustesDoSetorController;
use App\Http\Controllers\Solicitacoes\ConversaDoPedidoController;
use App\Http\Controllers\Solicitacoes\EstatisticasDasSolicitacoesController;
use App\Http\Controllers\Solicitacoes\FeitosPeloSetorController;
use App\Http\Controllers\Solicitacoes\LojasDasSolicitacoesController;
use App\Http\Controllers\Solicitacoes\MinhasSolicitacoesController;
use App\Http\Controllers\Solicitacoes\PainelDoSetorController;
use App\Http\Controllers\Solicitacoes\PessoasDosSetoresController;
use App\Http\Controllers\Solicitacoes\PublicoController;
use App\Http\Controllers\Solicitacoes\SetoresController;
use App\Http\Controllers\Solicitacoes\TodasAsSolicitacoesController;
use App\Http\Middleware\SetorLogado;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Solicitações: o balcão de pedidos entre setores
|--------------------------------------------------------------------------
| Três portas:
|   • /solicitar e /acompanhar — quem pede, sem login;
|   • /setor — o painel do setor (a fila), com a senha que o setor divide;
|   • /solicitacoes — dentro do sistema: pedir, "meus pedidos" e, só para o
|     administrador, os setores, as senhas e os ajustes de cada setor.
*/

Route::name('solicitacoes.publico.')->group(function () {
    Route::get('/solicitar', [PublicoController::class, 'setores'])->name('setores');
    Route::get('/solicitar/{slug}', [PublicoController::class, 'formulario'])->name('formulario');
    Route::post('/solicitar/{slug}', [PublicoController::class, 'enviar'])->middleware('throttle:30,10')->name('enviar');

    Route::get('/acompanhar', [PublicoController::class, 'buscar'])->middleware('throttle:60,1')->name('buscar');
    Route::post('/acompanhar/situacoes', [PublicoController::class, 'situacoes'])->middleware('throttle:30,1')->name('situacoes');
    Route::get('/acompanhar/{codigo}', [PublicoController::class, 'acompanhar'])->middleware('throttle:60,1')->name('acompanhar');
    // Quem pediu desfaz o pedido enquanto ninguém do setor começou a fazer.
    Route::post('/acompanhar/{codigo}/desfazer', [PublicoController::class, 'desfazer'])->middleware('throttle:20,1')->name('desfazer');
    // Os comentários do pedido, do lado de quem pediu (o código é a chave).
    Route::get('/acompanhar/{codigo}/conversa', [ConversaDoPedidoController::class, 'doPublico'])->middleware('throttle:60,1')->name('conversa');
    Route::post('/acompanhar/{codigo}/conversa', [ConversaDoPedidoController::class, 'comentarDoPublico'])->middleware('throttle:20,1')->name('comentar');
});

Route::prefix('setor')->name('solicitacoes.setor.')->group(function () {
    Route::get('/entrar', [AcessoDoSetorController::class, 'mostrar'])->name('entrar');
    Route::post('/entrar', [AcessoDoSetorController::class, 'entrar'])->middleware('throttle:30,1')->name('autenticar');
    Route::post('/sair', [AcessoDoSetorController::class, 'sair'])->name('sair');

    Route::middleware(SetorLogado::class)->group(function () {
        Route::get('/', [PainelDoSetorController::class, 'index'])->name('painel');
        Route::get('/avisos', [PainelDoSetorController::class, 'avisos'])->name('avisos');
        // O .txt para o ERP: os itens dos pedidos da fila filtrada por um tipo do ERP.
        Route::get('/arquivo-erp', [PainelDoSetorController::class, 'erp'])->middleware('throttle:30,1')->name('erp');
        // Os pedidos que o setor FEZ a outros setores, com o filtro por quem pediu.
        Route::get('/feitos', [FeitosPeloSetorController::class, 'index'])->name('feitos');

        Route::prefix('solicitacoes/{solicitacao}')->name('acoes.')->group(function () {
            Route::post('/assumir', [PainelDoSetorController::class, 'assumir'])->name('assumir');
            Route::post('/pessoa', [PainelDoSetorController::class, 'trocarPessoa'])->name('pessoa');
            Route::post('/devolver', [PainelDoSetorController::class, 'devolver'])->name('devolver');
            Route::post('/resolver', [PainelDoSetorController::class, 'resolver'])->name('resolver');
            Route::post('/recusar', [PainelDoSetorController::class, 'recusar'])->name('recusar');
            Route::post('/reabrir', [PainelDoSetorController::class, 'reabrir'])->name('reabrir');
        });

        // Os comentários do pedido, do lado do setor.
        Route::get('/solicitacoes/{solicitacao}/conversa', [ConversaDoPedidoController::class, 'doSetor'])->middleware('throttle:60,1')->name('conversa');
        Route::post('/solicitacoes/{solicitacao}/conversa', [ConversaDoPedidoController::class, 'comentarDoSetor'])->middleware('throttle:30,1')->name('comentar');

        // Os ajustes saíram do painel do setor: são só do administrador do sistema
        // (Solicitações › Setores e senhas › Ajustes). O endereço antigo leva o
        // administrador aos ajustes deste setor e os outros de volta à fila.
        Route::get('/ajustes', [AjustesDoSetorController::class, 'doPainel'])->name('ajustes');
    });
});

Route::middleware(['auth', 'verified'])->prefix('solicitacoes')->name('solicitacoes.')->group(function () {
    // Pedir e acompanhar: de quem tem no perfil, do Solicitante e de quem não tem perfil.
    Route::get('/', [MinhasSolicitacoesController::class, 'index'])
        ->middleware(\App\Http\Middleware\TelaLiberada::class . ':usar-solicitacoes')
        ->name('index');
    // O .txt para o ERP, das listas do setor da conta ("Para mim" e a fila).
    Route::get('/arquivo-erp', [MinhasSolicitacoesController::class, 'erp'])
        ->middleware([\App\Http\Middleware\TelaLiberada::class . ':usar-solicitacoes', 'throttle:30,1'])
        ->name('erp');
    // "Novo pedido" dentro da tela (18/12/2026): os dados do formulário do setor.
    Route::get('/novo/{slug}', [MinhasSolicitacoesController::class, 'formulario'])
        ->middleware([\App\Http\Middleware\TelaLiberada::class . ':usar-solicitacoes', 'throttle:60,1'])->name('novo');

    // Os avisos de pedido novo na tela de quem está na lista de um setor. Sem a
    // trava da tela: o aviso chega em qualquer tela do sistema.
    Route::get('/avisos', [MinhasSolicitacoesController::class, 'avisos'])->middleware('throttle:120,1')->name('avisos');
    // O aviso para quem pediu a cada mudança no pedido: também em qualquer tela do sistema.
    Route::get('/novidades', [MinhasSolicitacoesController::class, 'novidades'])->middleware('throttle:120,1')->name('novidades');
    // O endereço de antes (só o "pedido pronto"), para as telas abertas antes da versão acima.
    Route::get('/prontas', [MinhasSolicitacoesController::class, 'prontas'])->middleware('throttle:120,1')->name('prontas');

    // Os comentários do pedido, na conta de quem está no setor que atende ("Para mim" e "Fila do setor").
    Route::get('/conversa/{solicitacao}', [ConversaDoPedidoController::class, 'daConta'])->middleware('throttle:60,1')->name('conversa');
    Route::post('/conversa/{solicitacao}', [ConversaDoPedidoController::class, 'comentarDaConta'])->middleware('throttle:30,1')->name('comentar');

    Route::middleware('can:gerenciar-solicitacoes')->prefix('setores')->name('setores.')->group(function () {
        Route::get('/', [SetoresController::class, 'index'])->name('index');
        Route::post('/', [SetoresController::class, 'store'])->name('store');
        Route::patch('/{setor}', [SetoresController::class, 'update'])->name('update');
        Route::put('/{setor}/senha', [SetoresController::class, 'senha'])->name('senha');

        // Ajustes do setor: os tipos de pedido (e o formato do ERP) e, na mesma
        // tela, quem trabalha nele (as rotas de Configurações › Pessoas dos setores).
        Route::get('/{setor}/ajustes', [AjustesDoSetorController::class, 'index'])->name('ajustes');
        Route::post('/{setor}/tipos', [AjustesDoSetorController::class, 'criarTipo'])->name('tipos.store');
        Route::patch('/{setor}/tipos/{tipo}', [AjustesDoSetorController::class, 'atualizarTipo'])->name('tipos.update');
    });

    // Lojas: as que o formulário oferece, pelo número (só do administrador; independente da Padaria).
    Route::middleware('can:gerenciar-solicitacoes')->prefix('lojas')->name('lojas.')->group(function () {
        Route::get('/', [LojasDasSolicitacoesController::class, 'index'])->name('index');
        Route::post('/', [LojasDasSolicitacoesController::class, 'store'])->name('store');
        Route::patch('/{loja}', [LojasDasSolicitacoesController::class, 'update'])->name('update');
        Route::delete('/{loja}', [LojasDasSolicitacoesController::class, 'destroy'])->name('destroy');
    });

    // Todas as solicitações: o administrador corrige ou exclui pedidos de qualquer setor.
    Route::middleware('can:gerenciar-solicitacoes')->prefix('todas')->name('todas.')->group(function () {
        Route::get('/', [TodasAsSolicitacoesController::class, 'index'])->name('index');
        Route::get('/arquivo-erp', [TodasAsSolicitacoesController::class, 'erp'])->middleware('throttle:30,1')->name('erp');
        Route::put('/{solicitacao}', [TodasAsSolicitacoesController::class, 'update'])->name('update');
        // Os comentários do pedido, do lado do administrador.
        Route::get('/{solicitacao}/conversa', [ConversaDoPedidoController::class, 'doAdmin'])->middleware('throttle:60,1')->name('conversa');
        Route::post('/{solicitacao}/conversa', [ConversaDoPedidoController::class, 'comentarDoAdmin'])->middleware('throttle:30,1')->name('comentar');
        Route::delete('/{solicitacao}', [TodasAsSolicitacoesController::class, 'destroy'])->name('destroy');
    });
});

// Estatísticas › Solicitações (só o administrador): quanto demora, a média de
// atendimento e quem tem feito.
Route::middleware(['auth', 'verified', 'can:gerenciar-solicitacoes'])
    ->get('/estatisticas/solicitacoes', [EstatisticasDasSolicitacoesController::class, 'index'])
    ->name('estatisticas.solicitacoes');

// Configurações › Pessoas dos setores: o administrador liga as pessoas de cada
// setor às contas do sistema (a mesma lista dos Ajustes de cada setor).
Route::middleware(['auth', 'verified', 'can:gerenciar-solicitacoes'])
    ->prefix('configuracoes/pessoas-dos-setores')->name('configuracoes.pessoas-setores.')->group(function () {
        Route::get('/', [PessoasDosSetoresController::class, 'index'])->name('index');
        Route::get('/contas', [PessoasDosSetoresController::class, 'contas'])->middleware('throttle:60,1')->name('contas');
        Route::post('/{setor}/pessoas', [PessoasDosSetoresController::class, 'criarPessoa'])->name('pessoas.store');
        Route::patch('/pessoas/{pessoa}', [PessoasDosSetoresController::class, 'atualizarPessoa'])->name('pessoas.update');
        Route::put('/pessoas/{pessoa}/conta', [PessoasDosSetoresController::class, 'vincularConta'])->name('pessoas.conta');
        Route::delete('/pessoas/{pessoa}/conta', [PessoasDosSetoresController::class, 'desvincularConta'])->name('pessoas.conta.destroy');
    });
