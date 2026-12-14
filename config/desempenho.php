<?php

/*
 * Painel de desempenho (Configurações › Desempenho, só admin).
 *
 * Os limites dizem quando o painel fica amarelo ("atenção") e vermelho
 * ("lento"), e quando o Hipermon avisa os administradores no chat. Estão aqui,
 * e não espalhados no código, para ajustar sem mexer em mais nada.
 */
return [

    // Medir os acessos. Nos testes automáticos fica desligado (eles contam
    // consultas ao banco), a não ser que o próprio teste ligue.
    'ativo' => env('DESEMPENHO_ATIVO', true),

    // Consulta ao banco a partir deste tempo entra na lista de consultas lentas.
    'consulta_lenta_ms' => 300,

    // Quantos dias de medidas guardar.
    'dias' => 30,

    'limites' => [
        // Os 5% acessos mais lentos da última hora (p95), em ms
        'p95_atencao_ms' => 1000,
        'p95_lento_ms'   => 2000,
        // Abaixo disto o p95 não diz nada (poucos acessos na hora)
        'acessos_minimos' => 20,
        // Erros do servidor (5xx), em % dos acessos da última hora
        'erros_atencao_pct' => 1,
        'erros_lento_pct'   => 5,
        // Memória do servidor em uso, em %
        'memoria_atencao_pct' => 85,
        'memoria_lento_pct'   => 95,
        // Disco em uso, em %
        'disco_atencao_pct' => 80,
        'disco_lento_pct'   => 90,
        // Tarefa esperando na fila há mais de X minutos (fila parada)
        'fila_parada_min' => 10,
    ],

    // O Hipermon avisa os admins no chat no máximo uma vez a cada X horas por motivo.
    'aviso_a_cada_horas' => 3,

    // Quem recebe esses avisos (pedido de 14/12/2026): só estas contas de
    // administrador — na produção, 1 = Administrador, 5 = André, 7 = Samuell.
    // Os outros administradores não recebem o aviso técnico. Para trocar sem
    // mexer no código: DESEMPENHO_AVISAR=1,5,7 no .env (e config:cache). Se
    // nenhuma delas for administradora (conta apagada ou rebaixada), o aviso
    // vai para todos os administradores, para nunca se perder.
    'avisar_contas' => array_values(array_filter(array_map('intval', explode(',', (string) env('DESEMPENHO_AVISAR', '1,5,7'))))),
];
