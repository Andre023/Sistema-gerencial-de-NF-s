<?php

namespace App\Providers;

use App\Models\Anexo;
use App\Models\Card;
use App\Models\Comentario;
use App\Models\Nota;
use App\Models\User;
use App\Observers\AnexoObserver;
use App\Observers\CardObserver;
use App\Observers\ComentarioObserver;
use App\Observers\NotaObserver;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // O terminate() do medidor precisa da mesma instância do handle()
        $this->app->singleton(\App\Http\Middleware\MedirDesempenho::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Caminhões: toda mudança numa nota ou num caminhão faz a lista
        // guardada deixar de valer (ver App\Support\Chegadas\ListaDosCaminhoes).
        \Illuminate\Support\Facades\Event::listen(
            [\App\Events\NotaAtualizada::class, \App\Events\ChegadasAtualizadas::class],
            fn() => \App\Support\Chegadas\ListaDosCaminhoes::mudou(),
        );

        // ─── Livro de ocorrências ─────────────────────────────────────
        //
        // Nos observers, e não espalhado pelos controllers, de propósito: assim a
        // rota nova que alguém escrever amanhã já nasce registrada. Ver
        // App\Services\Ocorrencias para as duas camadas do desenho.
        Nota::observe(NotaObserver::class);
        Card::observe(CardObserver::class);
        Comentario::observe(ComentarioObserver::class);
        Anexo::observe(AnexoObserver::class);

        // ─── Senha ──────────────────────────────────────────────────────────────
        //
        // Password::defaults() sem configuração exige só 8 caracteres — "12345678"
        // passa. Como o login é a única porta do sistema e ele fica exposto na
        // internet, a senha fraca é o caminho mais curto para dentro; nenhuma das
        // outras travas ajuda depois que alguém entra com credencial válida.
        //
        // uncompromised() consulta a base pública de senhas vazadas mandando só o
        // começo do hash (a senha em si nunca sai daqui). Se o serviço estiver
        // fora do ar a regra passa — não trava o cadastro de usuário por isso.
        // Fora de produção fica leve, para os testes não dependerem de rede.
        Password::defaults(fn() => app()->isProduction()
            ? Password::min(10)->letters()->numbers()->uncompromised()
            : Password::min(8));

        // ─── Autorização por função ─────────────────────────────────────────────
        // As regras vivem no model User (fonte única, reaproveitada pelo frontend).
        Gate::define('lancar-nota',        fn(User $u) => $u->podeLancarNota());
        Gate::define('gerir-cards',        fn(User $u) => $u->podeGerirCards());
        Gate::define('corrigir-card',      fn(User $u) => $u->podeCorrigirCard());
        Gate::define('abrir-card-cadastro', fn(User $u) => $u->podeAbrirCardDeCadastro());
        Gate::define('abrir-card-regra',   fn(User $u) => $u->podeAbrirCardDeRegra());
        Gate::define('liberar-nota',       fn(User $u) => $u->podeLiberarNota());
        Gate::define('editar-notas',       fn(User $u) => $u->podeEditarNotas());
        Gate::define('gerenciar-notas',    fn(User $u) => $u->podeGerenciarNotas());
        Gate::define('devolver-nota',      fn(User $u) => $u->podeDevolverNota());
        Gate::define('excluir-nota-liberada', fn(User $u) => $u->podeExcluirNotaLiberada());
        Gate::define('ver-estatisticas',   fn(User $u) => $u->podeVerEstatisticas());
        Gate::define('ver-dossie',         fn(User $u) => $u->podeVerDossie());
        Gate::define('gerenciar-usuarios', fn(User $u) => $u->podeGerenciarUsuarios());
        Gate::define('gerenciar-prioridades', fn(User $u) => $u->podeGerenciarPrioridades());
        Gate::define('importar-fornecedores', fn(User $u) => $u->podeImportarFornecedores());
        Gate::define('vincular-fornecedores', fn(User $u) => $u->podeVincularFornecedores());
        Gate::define('interagir',          fn(User $u) => $u->podeInteragir());
        // Ver o livro de ocorrências é de todo papel operacional — registro que
        // só a chefia enxerga vira vigilância; visto por quem trabalha na nota,
        // vira o combinado da equipe. Ninguém apaga: não há rota para isso.
        Gate::define('ver-ocorrencias',    fn(User $u) => $u->podeInteragir());
        Gate::define('cancelar-nota',      fn(User $u) => $u->podeCancelarNota());
        Gate::define('editar-observacao',  fn(User $u) => $u->podeEditarObservacao());
        Gate::define('editar-ceasa-liberada',      fn(User $u) => $u->podeEditarCeasaLiberada());
        Gate::define('anexar-nota',        fn(User $u) => $u->podeAnexarNota());

        // Quadro de devoluções: quem lança nota é quem vive esse recado — o
        // recebimento na doca e o pré-lote na conferência. Os dois abrem e os
        // dois conferem, de propósito: o aviso vai numa direção ou na outra
        // conforme quem descobriu o problema.
        Gate::define('usar-devolucoes',    fn(User $u) => $u->podeUsarDevolucoes());

        // Campanha de aniversário: papel de compras E o interruptor do admin
        // ligado. Desligada, a aba não abre nem para quem sabe o endereço.
        Gate::define('usar-campanha',      fn(User $u) => $u->podeUsarCampanha());
        Gate::define('usar-cotacao',       fn(User $u) => $u->podeUsarCotacao());
        // Caminhões (chave 'chegadas'): ver e mexer liberados por pessoa (Configurações › Caminhões).
        Gate::define('usar-chegadas',      fn(User $u) => $u->podeUsarChegadas());
        Gate::define('marcar-chegadas',    fn(User $u) => $u->podeMarcarChegadas());
        Gate::define('gerenciar-configuracoes', fn(User $u) => $u->podeGerenciarConfiguracoes());

        // Marcas de fornecedor (consignado, feira, uso e consumo): a lista é de
        // todos, marcar é de quem opera a fila.
        Gate::define('marcar-fornecedores', fn(User $u) => $u->podeMarcarFornecedores());

        // Áreas vindas do Hiper Compras. As regras moram no User (acesso por
        // área em `usuario_acessos`); ver App\Support\Cadastro.
        Gate::define('usar-cadastro',       fn(User $u) => $u->podeUsarCadastro());
        Gate::define('parecer-ficha',       fn(User $u) => $u->podeDarParecerNaFicha());
        Gate::define('tratar-ficha',        fn(User $u) => $u->podeTratarFicha());
        Gate::define('gerenciar-cadastro',  fn(User $u) => $u->podeGerenciarCadastro());
        Gate::define('usar-padaria',        fn(User $u) => $u->podeUsarPadaria());
        // Histórico com editar/excluir notas e os gráficos: só admin (como no Hiper Compras)
        Gate::define('gerenciar-padaria',   fn(User $u) => $u->isAdmin());
        // Campanha: histórico das notas (editar/excluir) e painel dos acordos são do admin (como no Hiper Compras)
        Gate::define('gerenciar-campanha',  fn(User $u) => $u->isAdmin());
        // O histórico de ações que veio do Hiper Compras: consulta do admin
        Gate::define('ver-historico-hiper', fn(User $u) => $u->isAdmin());
        // Caminhões › Histórico: cada ação feita na aba Caminhões, só o admin (pedido de 23/12/2026)
        Gate::define('ver-historico-caminhoes', fn(User $u) => $u->isAdmin());
        // Estatísticas › Caminhões: também só o admin (decisão de 28/12/2026)
        Gate::define('ver-estatisticas-caminhoes', fn(User $u) => $u->isAdmin());
        // Solicitações: criar setores e trocar as senhas deles.
        Gate::define('gerenciar-solicitacoes', fn(User $u) => $u->isAdmin());

        // Perfis de acesso (quais telas cada setor vê). Conta sem perfil só vê
        // as Solicitações (ver User::pelaTela).
        Gate::define('ver-fila',            fn(User $u) => $u->podeVerFila());
        Gate::define('usar-solicitacoes',   fn(User $u) => $u->podeUsarSolicitacoes());
    }
}
