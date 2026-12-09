<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Sem AddLinkHeadersForPreloadedAssets, de proposito: ele repetia no
            // cabecalho `Link` cada JS/CSS que a pagina pre-carrega, com o dominio
            // inteiro. Em 09/12 os PRs #1 a #10 fizeram a tela de Notas passar de
            // 4 KB de cabecalho, o buffer padrao do nginx estourou e o site caiu
            // com 502. O HTML ja traz os mesmos <link rel="modulepreload"> pelo
            // @vite, entao o navegador pre-carrega igual - o cabecalho era
            // duplicata. A trava esta em tests/Feature/TamanhoDoCabecalhoTest.php.
            \App\Http\Middleware\CabecalhosDeSeguranca::class,
            // Painel de desempenho: mede cada acesso (grava depois de responder)
            \App\Http\Middleware\MedirDesempenho::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
