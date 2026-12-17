<?php

namespace App\Support;

/**
 * As telas que um perfil de acesso libera (ver App\Models\PerfilAcesso).
 *
 * A ordem da lista é a ordem da tela de perfis e também a da tela inicial:
 * quem entra no sistema cai na primeira tela liberada (User::rotaInicial).
 *
 * Fora daqui, e sempre abertas a qualquer conta: Conversas, o sino e o Perfil.
 * Usuários, Prioridades e as seções administrativas de Configurações seguem
 * só do administrador, que vê tudo e não tem perfil. Conta sem perfil (e o
 * Solicitante) só vê as Solicitações.
 */
final class Telas
{
    public const NOTAS        = 'notas';
    public const DEVOLUCOES   = 'devolucoes';
    public const PADARIA      = 'padaria';
    public const CAMPANHA     = 'campanha';
    public const CADASTRO     = 'cadastro';
    public const SOLICITACOES = 'solicitacoes';
    public const ESTATISTICAS = 'estatisticas';
    public const DOSSIE       = 'dossie';
    public const COTACAO      = 'cotacao';
    /**
     * Fora dos perfis desde 17/12/2026: a aba Caminhões é liberada pessoa por
     * pessoa em Configurações › Caminhões (ver User::podeUsarChegadas). As
     * chaves ficam só para quem ainda as tiver guardadas num perfil antigo
     * (são ignoradas).
     */
    public const CHEGADAS       = 'chegadas';
    public const CHEGADAS_MEXER = 'chegadas_mexer';

    /** chave => [rótulo, explicação curta] */
    public const LISTA = [
        self::NOTAS        => ['Fila de notas', 'Recebimento, pré-lote, liberadas e canceladas, e as listas de fornecedores em Configurações. O que a pessoa pode fazer na fila continua vindo do papel.'],
        self::DEVOLUCOES   => ['Devoluções', 'O quadro de devoluções, dentro da fila de notas.'],
        self::PADARIA      => ['Padaria', 'Notas da padaria, relatórios, curva ABC, comparador e transferências.'],
        self::CAMPANHA     => ['Campanha de aniversário', 'Carta, acordos, notas da campanha e relatórios.'],
        self::CADASTRO     => ['Cadastro de produtos', 'As fichas que os fornecedores mandam pelo link.'],
        self::SOLICITACOES => ['Solicitações', 'Pedir algo a outro setor e acompanhar os próprios pedidos.'],
        self::ESTATISTICAS => ['Estatísticas', 'Os números da fila de notas.'],
        self::DOSSIE       => ['Fornecedores', 'O dossiê de cada fornecedor.'],
        self::COTACAO      => ['Cotação', 'A cotação CEASA de Mercearia, Bebidas e Frios.'],
        // Caminhões saiu dos perfis em 17/12/2026: é liberada por pessoa em
        // Configurações › Caminhões ("só vê" ou "pode mexer").
    ];

    /**
     * Telas que moram dentro de outra: sem a de cima, não há onde abrir.
     * O quadro de devoluções é uma seção da página de notas.
     */
    public const DEPENDE_DE = [
        self::DEVOLUCOES => self::NOTAS,
    ];

    /** @return list<string> */
    public static function chaves(): array
    {
        return array_keys(self::LISTA);
    }

    /**
     * Limpa uma lista vinda do formulário: só chaves conhecidas, sem repetição,
     * na ordem oficial, e sem tela pendurada numa que ficou de fora.
     *
     * @param  array<int,string>  $telas
     * @return list<string>
     */
    public static function normalizar(array $telas): array
    {
        $marcadas = array_values(array_filter(self::chaves(), fn ($t) => in_array($t, $telas, true)));

        return array_values(array_filter(
            $marcadas,
            fn ($t) => ! isset(self::DEPENDE_DE[$t]) || in_array(self::DEPENDE_DE[$t], $marcadas, true),
        ));
    }

    /** Para a tela: [{chave, rotulo, descricao, dependeDe}] */
    public static function paraTela(): array
    {
        return array_map(fn ($chave) => [
            'chave'     => $chave,
            'rotulo'    => self::LISTA[$chave][0],
            'descricao' => self::LISTA[$chave][1],
            'dependeDe' => self::DEPENDE_DE[$chave] ?? null,
        ], self::chaves());
    }
}
