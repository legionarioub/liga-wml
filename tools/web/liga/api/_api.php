<?php
/* Base da API usada pelo cliente da liga (cm0102/liga.html) e pelo mediador.
 * Autenticação: t = chave do técnico (link "Entrar no jogo"), k = chave do mediador (config host_key),
 * ou a sessão do site. */

declare(strict_types=1);

require_once __DIR__ . '/../inc/match_actions.php';

header('Cache-Control: no-store');

function api_param(string $k): ?string
{
    $v = $_POST[$k] ?? $_GET[$k] ?? null;
    if ($v === null && $k === 't') $v = $_SERVER['HTTP_X_LIGA_TOKEN'] ?? null;
    if ($v === null && $k === 'k') $v = $_SERVER['HTTP_X_LIGA_HOST'] ?? null;
    return $v === null ? null : (string)$v;
}

/* Quem chama: ['host' => bool, 'user' => ?array]. */
function api_caller(): array
{
    $k = api_param('k');
    $hk = (string)cfg('host_key');
    if ($k !== null && $hk !== '' && $hk !== 'troque-esta-chave' && hash_equals($hk, $k)) return ['host' => true, 'user' => null];
    $t = api_param('t');
    if ($t !== null && ($g = quick_guest($t))) return ['host' => false, 'user' => $g];   /* link público (sala.php) */
    if ($t !== null && strlen($t) >= 20) {
        $u = one('SELECT * FROM users WHERE token = ?', [$t]);
        if ($u) return ['host' => false, 'user' => $u];
    }
    if ($u = me()) return ['host' => false, 'user' => $u];
    json_out(['error' => 'Não autorizado.'], 401);
}

function api_match(): array
{
    $m = one('SELECT * FROM matches WHERE id = ?', [(int)api_param('m')]);
    if (!$m) json_out(['error' => 'Jogo não encontrado.'], 404);
    return $m;
}

/* Time do chamador neste jogo (0 se não for técnico de um dos dois). */
function caller_team(array $c, array $m): int
{
    $t = (int)($c['user']['team_id'] ?? 0);
    return in_array($t, [(int)$m['home_id'], (int)$m['away_id']], true) ? $t : 0;
}

function json_body(): array
{
    $raw = file_get_contents('php://input');
    $j = $raw ? json_decode($raw, true) : null;
    return is_array($j) ? $j : $_POST;
}
