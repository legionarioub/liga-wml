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
    /* A sala do jogo abre na hora marcada (o mediador prepara o save uns minutos antes). WO e remarcação ficam
       disponíveis depois do prazo de WO de cada competição (padrão 20 min). */
    'host_lead_min'   => 5,    /* o mediador começa a preparar o save X minutos antes do horário */
    'host_window_min' => 60,   /* se a partida não começar até X min depois do horário, o host fecha */
    'drop_wait_min'   => 20,   /* quem caiu durante a partida tem X min para voltar; depois: WO ou remarcar */
    'wo_goals'        => 3,    /* placar do WO: 3 x 0 */
    'yellow_limit'    => 3,    /* amarelos para 1 jogo de suspensão */
    'red_games'       => 1,    /* jogos de suspensão por vermelho */
];
