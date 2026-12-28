<?php

namespace App\Http\Middleware;

use App\Services\Conversas;
use App\Services\Notificador;
use App\Support\Solicitacoes\AvisosDaConta;
use App\Support\Solicitacoes\SessaoDoSetor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user,
                // Permissões derivadas da função — o frontend usa isto para mostrar/ocultar
                'can'  => $user ? [
                    'lancarNota'        => $user->podeLancarNota(),
                    'gerirCards'        => $user->podeGerirCards(),
                    'corrigirCard'      => $user->podeCorrigirCard(),
                    'abrirCardCadastro' => $user->podeAbrirCardDeCadastro(),
                    'abrirCardRegra'    => $user->podeAbrirCardDeRegra(),
                    'liberarNota'       => $user->podeLiberarNota(),
                    'editarNotas'       => $user->podeEditarNotas(),
                    'devolverNota'      => $user->podeDevolverNota(),
                    'gerenciarNotas'    => $user->podeGerenciarNotas(),
                    'excluirNotaLiberada' => $user->podeExcluirNotaLiberada(),
                    'verEstatisticas'   => $user->podeVerEstatisticas(),
                    'verDossie'         => $user->podeVerDossie(),
                    'gerenciarUsuarios' => $user->podeGerenciarUsuarios(),
                    'gerenciarPrioridades' => $user->podeGerenciarPrioridades(),
                    'interagir'            => $user->podeInteragir(),
                    'cancelarNota'         => $user->podeCancelarNota(),
                    'editarObservacao'     => $user->podeEditarObservacao(),
                    'editarCeasaLiberada'      => $user->podeEditarCeasaLiberada(),
                    'anexarNota'              => $user->podeAnexarNota(),
                    'usarDevolucoes'          => $user->podeUsarDevolucoes(),
                    'usarCampanha'            => $user->podeUsarCampanha(),
                    'usarCotacao'             => $user->podeUsarCotacao(),
                    'usarChegadas'            => $user->podeUsarChegadas(),
                    'marcarChegadas'          => $user->podeMarcarChegadas(),
                    'gerenciarConfiguracoes'  => $user->podeGerenciarConfiguracoes(),
                    'vincularFornecedores'    => $user->podeVincularFornecedores(),
                    'marcarFornecedores'      => $user->podeMarcarFornecedores(),
                    'usarCadastro'            => $user->podeUsarCadastro(),
                    'compradorDoCadastro'     => $user->ehCompradorDoCadastro(),
                    'darParecerNaFicha'       => $user->podeDarParecerNaFicha(),
                    'tratarFicha'             => $user->podeTratarFicha(),
                    'gerenciarCadastro'       => $user->podeGerenciarCadastro(),
                    'usarPadaria'             => $user->podeUsarPadaria(),
                    'gerenciarPadaria'        => $user->isAdmin(),
                    'gerenciarCampanha'       => $user->isAdmin(),
                    'verHistoricoHiper'       => $user->isAdmin(),
                    'verHistoricoCaminhoes'   => $user->isAdmin(),
                    'verEstatisticasCaminhoes' => $user->isAdmin(),
                    'gerenciarSolicitacoes'   => $user->isAdmin(),
                    // Perfil de acesso: a fila (e Configurações, que hoje é das
                    // listas de fornecedores da fila) e as Solicitações.
                    'verFila'                 => $user->podeVerFila(),
                    'usarSolicitacoes'        => $user->podeUsarSolicitacoes(),
                ] : null,
            ],
            /*
             * Os tipos de card, com nome, cor e quem abre/resolve — vêm de
             * Configurações › Tipos de card. A tela inteira (fila, sino,
             * Dossiê) lê o nome e a cor daqui. Em cache: não custa consulta.
             */
            'tiposCard' => $user ? fn() => \App\Models\TipoCard::paraTelaTodos() : [],
            /*
             * O sino: estado inicial da lista. Depois disso quem mantém ao vivo
             * é o evento NotificacoesAtualizadas no canal privado do usuário.
             *
             * Dentro de uma closure, e isso não é estilo: o Inertia só avalia
             * closure quando a prop entra na resposta. Como CHAMADA DIRETA ela
             * rodava em toda requisição — inclusive nas ações da fila, que pedem
             * reload parcial e descartam o resultado. Eram 6,6 ms e 4 consultas
             * jogadas fora a cada card confirmado, medidos em produção.
             */
            'notificacoes' => $user ? fn() => Notificador::paraUsuario($user) : null,

            // Chat: quem está com mensagem por ler, da mais recente para a mais
            // antiga. É o que põe o rosto de quem falou no topo da barra
            // recolhida assim que a página abre — antes disso só havia um número
            // aceso, sem dizer de quem era.
            //
            // Traz SÓ quem tem pendência (quase sempre ninguém), e não as 26
            // contas: a lista inteira continua sendo buscada sob demanda, quando
            // alguém expande a barra.
            //
            // Closure pelo mesmo motivo do sino, acima.
            'conversasPendentes' => $user ? fn() => Conversas::pendentesDe($user) : [],

            // Solicitações: o setor logado NESTE navegador (outro login, à parte
            // da conta). Com ele, os avisos de pedido novo chegam em qualquer
            // tela do sistema, e não só no painel do setor.
            'setorSolicitacoes' => fn() => SessaoDoSetor::resumo($request),

            // Solicitações: o setor em que a CONTA está (a pessoa da lista ligada
            // a ela). Com ele, os pedidos para ela chegam em qualquer tela, sem a
            // senha do setor. Uma consulta pela chave única de user_id.
            'contaNoSetor' => $user ? fn() => AvisosDaConta::resumo($user) : null,

            /*
             * Mensagens de uma ação (ex.: "Nota movida.") — o layout mostra como
             * toast. Sem isto, o ->with('sucesso', ...) dos controllers se perde.
             *
             * `always` porque as ações da fila pedem reload PARCIAL (`only:`), e
             * num parcial o Inertia devolve só as props pedidas e mantém as
             * antigas para o resto. O flash ficaria preso no valor anterior: o
             * "Nota liberada" nunca apareceria, e o aviso de quem já está
             * olhando a nota — que chega por flash.erro — se perderia junto.
             * Os `errors` de validação já vêm assim do próprio Inertia.
             */
            'flash' => Inertia::always([
                'sucesso' => $request->session()->get('sucesso'),
                'erro'    => $request->session()->get('erro'),
            ]),
        ];
    }
}
