<?php

/*
 * Cadastro de produtos (fichas dos fornecedores, vindas do Hiper Compras).
 *
 * Num arquivo de config, e não em env() espalhado: com `config:cache` (que o
 * deploy roda) o env() fora daqui devolve nulo.
 */
return [
    // Teto do espaço das fotos das fichas. Fotos de ficha em aberto nunca são
    // apagadas para abrir espaço; as de fichas resolvidas saem primeiro.
    'fotos_limite_mb' => (int) env('FICHA_FOTOS_LIMITE_MB', 150),

    // Envios da ficha pública por hora, por origem (hash do IP).
    'envios_por_hora' => (int) env('FICHA_ENVIOS_POR_HORA', 20),
];
