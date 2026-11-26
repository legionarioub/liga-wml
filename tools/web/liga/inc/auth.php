<?php
/* Sessão, papéis (admin, mod, owner) e proteção CSRF. */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('ligasess');
    session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function me(): ?array
{
    static $u = false;
    if ($u === false) {
        $u = null;
        if (!empty($_SESSION['uid'])) $u = one('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]);
    }
    return $u;
}

function is_admin(): bool { return (me()['role'] ?? '') === 'admin'; }
/* Os IPs do Radmin digitados (até 3, IPv4), como ficam no banco: "26.1.2.3,26.4.5.6"; null se nenhum. Erro se algum não é IP. */
function radmin_ips_clean(array $list): ?string
{
    $out = [];
    foreach ($list as $ip) {
        foreach (preg_split('/[\s,;]+/', trim((string)$ip)) as $x) {
            if ($x === '') continue;
            if (!filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new RuntimeException("\"$x\" não é um IP (exemplo: 26.123.45.67).");
            $out[$x] = 1;
        }
    }
    if (count($out) > 3) throw new RuntimeException('No máximo 3 IPs do Radmin (um por aparelho).');
    return $out ? implode(',', array_keys($out)) : null;
}

/* Abre, abre de novo e cancela jogos do Host Manual: o administrador e o login "host" (papel host, só isso). */
function can_host(): bool { return in_array(me()['role'] ?? '', ['admin', 'host'], true); }
function is_mod(): bool { return in_array(me()['role'] ?? '', ['admin', 'mod'], true); }
function my_team(): ?int { $t = me()['team_id'] ?? null; return $t ? (int)$t : null; }

function require_login(): array
{
    if (!me()) redirect('login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
    /* senha padrão: primeiro troca senha, nome e WhatsApp em Minha conta */
    if (!empty(me()['must_change']) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'conta.php') {
        flash('Primeiro acesso: troque a senha padrão e informe seu nome e WhatsApp.', 'warn');
        redirect('conta.php');
    }
    return me();
}

/* O login digitado: igual ao cadastrado ou só diferente em maiúsculas, acentos e espaços ("brejo da cruz" = "Brejo da Cruz"). */
function login_key(string $s): string { return preg_replace('/[^a-z0-9]+/', '', strtolower(ascii(trim($s)))); }
function find_login(string $login): ?array
{
    if ($u = one('SELECT * FROM users WHERE login = ?', [$login])) return $u;
    $k = login_key($login);
    if ($k === '') return null;
    foreach (all('SELECT * FROM users') as $u) if (login_key($u['login']) === $k) return $u;
    return null;
}
function require_mod(): void { require_login(); if (!is_mod()) { http_response_code(403); exit('Somente moderadores.'); } }
function require_admin(): void { require_login(); if (!is_admin()) { http_response_code(403); exit('Somente administradores.'); } }

function csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf() . '">'; }
function check_csrf(): void
{
    if (($_POST['csrf'] ?? '') !== csrf()) { http_response_code(400); exit('Formulário expirado. Volte e tente de novo.'); }
}

function flash(?string $msg = null, string $kind = 'ok')
{
    if ($msg !== null) { $_SESSION['flash'][] = [$kind, $msg]; return null; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function user_token(int $uid): string
{
    $t = val('SELECT token FROM users WHERE id = ?', [$uid]);
    if (!$t) {
        $t = bin2hex(random_bytes(20));
        upd('users', ['token' => $t], 'id = ?', [$uid]);
    }
    return $t;
}
