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
function is_mod(): bool { return in_array(me()['role'] ?? '', ['admin', 'mod'], true); }
function my_team(): ?int { $t = me()['team_id'] ?? null; return $t ? (int)$t : null; }

function require_login(): array
{
    if (!me()) redirect('login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
    return me();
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
