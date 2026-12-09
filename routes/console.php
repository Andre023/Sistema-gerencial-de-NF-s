<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── Rotinas agendadas ────────────────────────────────────────────────────────
//
// O cron do servidor chama `schedule:run` a cada minuto, e quem decide o que
// roda e quando é este arquivo. Registre aqui e pronto — não precisa mexer no
// servidor de novo.
//
// Onde o cron mora: /etc/cron.d/nfs-schedule (instalado em 14/08/2026).
//
// Até essa data este comentário dizia que o cron existia, mas ele nunca tinha
// sido instalado — o crontab estava vazio. O sintoma seria mudo: nada aqui
// roda, e ninguém descobre até procurar o efeito que não aconteceu. Se um dia
// uma rotina agendada parecer não acontecer, conferir a linha é o primeiro
// passo:
//
//     sudo cat /etc/cron.d/nfs-schedule
//     sudo journalctl -u cron --since '-10 min' | grep schedule:run
//
// Exemplos do que mais caberia:
//     Schedule::command('queue:prune-failed --hours=168')->daily();
//     Schedule::call(fn() => /* resumo do dia por e-mail */)->dailyAt('18:00');
//
// A faxina dos anexos do chat: foto e documento saem do disco depois de
// alguns dias (Mensagem::DIAS_NO_SERVIDOR). Quem abriu dentro do prazo
// continua vendo — o navegador guardou a cópia dele.
//
// De madrugada de propósito: apagar arquivo mexe em disco, e às 3h a VM está
// parada — nenhum recebimento esperando a tela responder.
Schedule::command('chat:limpar-anexos')->dailyAt('03:20');

// Os prints dos cards de devolução, uma semana depois de o card ser conferido.
// O prazo conta da CONFERÊNCIA: enquanto ninguém conferiu, o print é a única
// coisa que permite conferir.
Schedule::command('devolucoes:limpar-anexos')->dailyAt('03:30');

// A janela de três semanas do chat: cada MENSAGEM sai 21 dias depois de ter
// sido mandada (Mensagem::DIAS_DE_VIDA). Não é uma zeragem periódica — a
// conversa vai perdendo o rabo enquanto ganha começo, e quem conversa todo dia
// sempre tem as últimas três semanas inteiras.
//
// Depois das outras duas de propósito: às 03:20 os anexos do chat já saíram do
// disco, então quando esta chega quase não há arquivo para apagar junto —
// sobra só o DELETE das linhas.
Schedule::command('chat:limpar-mensagens')->dailyAt('03:40');

// A caixa de entrada do sino: aviso já lido ou encerrado sai depois de
// Notificacao::DIAS_DE_VIDA (7 dias sem mexer). O que continua PENDENTE nunca sai, por
// mais velho que seja — se ninguém agiu, aquele aviso ainda é a cobrança.
//
// A tabela era a maior do banco (40 mil linhas, 10,4 MB) e nada a limpava. Não
// há perda de histórico: quem guarda o que aconteceu com a nota é `ocorrencias`.
//
// Por último de propósito: é a faxina mais pesada na primeira noite (dezenas de
// milhares de linhas de uma vez), e às 03:50 as outras três já terminaram.
Schedule::command('notificacoes:limpar')->dailyAt('03:50');

// As fotos das fichas de cadastro, 14 dias depois de a ficha ser resolvida
// (cadastrada ou rejeitada). Ficha em aberto nunca perde foto: o prazo só
// começa quando ela sai das pendentes (ver App\Support\Cadastro\FotosDaFicha).
Schedule::command('cadastro:limpar-fotos')->dailyAt('03:35');

// Painel de desempenho (Configurações › Desempenho): a cada 5 minutos mede o
// servidor (memória, disco, carga, banco, fila) e, se algo está vermelho, o
// Hipermon avisa os administradores no chat. Roda DENTRO do schedule:run, sem
// abrir outro processo do PHP: a VM tem 1 GB.
Schedule::call(fn () => \App\Support\Desempenho\Painel::medirEAvisar())
    ->everyFiveMinutes()
    ->name('desempenho:medir')
    ->withoutOverlapping();

// A faxina das medidas do painel: o que passou de 30 dias (config/desempenho.php).
Schedule::command('desempenho:limpar')->dailyAt('04:10');
