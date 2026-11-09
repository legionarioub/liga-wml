<?php
/* Copie para config.php e ajuste. */
return [
    /* MySQL do XAMPP (o banco é criado sozinho na primeira visita). */
    'dsn'      => 'mysql:host=127.0.0.1;port=3306;dbname=liga;charset=utf8mb4',
    'db_user'  => 'root',
    'db_pass'  => '',
    /* Alternativa sem MySQL: 'dsn' => 'sqlite:' . __DIR__ . '/data/liga.sqlite', */

    'site_name' => 'World Manager League',
    'timezone'  => 'America/Sao_Paulo',

    /* Endereço do cliente da liga (fase 2) e do cliente normal. */
    'client_url' => '/cm0102/liga.html',
    'plain_client_url' => '/cm0102/',

    /* IP do VPS na rede do Radmin VPN: quem joga pelo CM do próprio PC entra no jogo de rede desse endereço,
       onde o mediador (ABC) espera os dois técnicos. */
    'mediator_ip' => '26.0.0.1',
    /* Endereço do mediador para quem joga no navegador: o relay liga 10.66.0.1 ao jogo do mediador
       (relay\start-relay.bat com --bridge 10.66.0.1=<mediator_ip>). */
    'mediator_web' => '10.66.0.1',

    /* Chave do mediador (instância host do ABC). Troque por uma frase longa. */
    'host_key' => 'troque-esta-chave',

    /* Regras padrão de uma competição nova. */
    'open_before_min' => 30,   /* o jogo abre X minutos antes do horário */
    'wo_after_min'    => 15,   /* WO pode ser pedido X minutos depois do horário */
    'wo_goals'        => 3,    /* placar do WO: 3 x 0 */
    'yellow_limit'    => 3,    /* amarelos para 1 jogo de suspensão */
    'red_games'       => 1,    /* jogos de suspensão por vermelho */
];
