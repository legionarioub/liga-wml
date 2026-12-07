<?php
/* Banco, configuração e utilidades comuns do site da liga. */

declare(strict_types=1);

function cfg(?string $k = null)
{
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/../config.php';
        if (!is_file($f)) $f = __DIR__ . '/../config.sample.php';
        $c = require $f;
        date_default_timezone_set($c['timezone'] ?? 'America/Sao_Paulo');
    }
    return $k === null ? $c : ($c[$k] ?? null);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = cfg('dsn');
    $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    if (str_starts_with($dsn, 'mysql:')) {
        try {
            $probe = preg_match('/host=([^;]+)/', $dsn, $hm) ? $hm[1] : '127.0.0.1';
            $pp = preg_match('/port=(\d+)/', $dsn, $pm) ? (int)$pm[1] : 3306;
            $fp = @fsockopen($probe, $pp, $en, $es, 2);
            if (!$fp) {
                http_response_code(503);
                exit('<meta charset="utf-8"><body style="font:16px system-ui;padding:40px;max-width:640px">' .
                     '<h2>O MySQL está desligado</h2><p>Abra o painel do XAMPP e clique em <b>Start</b> na linha do <b>MySQL</b>. ' .
                     'Depois recarregue esta página.</p></body>');
            }
            fclose($fp);
            $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), $opt);
        } catch (PDOException $e) {
            /* O banco ainda não existe: cria e tenta de novo. */
            if (!preg_match('/dbname=([^;]+)/', $dsn, $m)) throw $e;
            $base = preg_replace('/dbname=[^;]+;?/', '', $dsn);
            $tmp = new PDO($base, cfg('db_user'), cfg('db_pass'), $opt);
            $tmp->exec('CREATE DATABASE IF NOT EXISTS `' . $m[1] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), $opt);
        }
    } else {
        $pdo = new PDO($dsn, null, null, $opt);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA journal_mode = WAL');
    }
    install_schema($pdo);
    return $pdo;
}

function is_mysql(): bool
{
    return str_starts_with(cfg('dsn'), 'mysql:');
}

function install_schema(PDO $pdo): void
{
    $my = str_starts_with(cfg('dsn'), 'mysql:');
    $id = $my ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id INTEGER PRIMARY KEY AUTOINCREMENT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $t = [
        'users' => "$id, login VARCHAR(60) NOT NULL UNIQUE, pass VARCHAR(255) NOT NULL, name VARCHAR(100) NOT NULL,
                    role VARCHAR(10) NOT NULL DEFAULT 'owner', team_id INT NULL, token VARCHAR(64) NULL, phone VARCHAR(30) NULL,
                    created VARCHAR(19) NULL",
        'teams' => "$id, name VARCHAR(100) NOT NULL, short VARCHAR(12) NULL, logo VARCHAR(600) NULL,
                    game_name VARCHAR(100) NULL, color VARCHAR(7) NULL",
        'comps' => "$id, name VARCHAR(150) NOT NULL, slug VARCHAR(60) NOT NULL UNIQUE, format VARCHAR(20) NOT NULL,
                    settings TEXT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active', logo VARCHAR(600) NULL, created VARCHAR(19) NULL",
        'comp_teams' => "comp_id INT NOT NULL, team_id INT NOT NULL, grp VARCHAR(4) NULL, seed INT NULL,
                    PRIMARY KEY (comp_id, team_id)",
        'rounds' => "$id, comp_id INT NOT NULL, num INT NOT NULL, title VARCHAR(60) NOT NULL, stage VARCHAR(10) NOT NULL DEFAULT 'group',
                    starts VARCHAR(19) NULL, ends VARCHAR(19) NULL, game_date VARCHAR(10) NULL",
        'matches' => "$id, comp_id INT NOT NULL, round_id INT NOT NULL, num VARCHAR(20) NULL, home_id INT NOT NULL, away_id INT NOT NULL,
                    leg INT NOT NULL DEFAULT 1, tie VARCHAR(20) NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending',
                    sched_at VARCHAR(19) NULL, prop_team INT NULL, ok_home INT NOT NULL DEFAULT 0, ok_away INT NOT NULL DEFAULT 0,
                    hg INT NULL, ag INT NULL, hp INT NULL, ap INT NULL, wo_team INT NULL,
                    finished_at VARCHAR(19) NULL, approved_by INT NULL, approved_at VARCHAR(19) NULL,
                    reschedules INT NOT NULL DEFAULT 0, notes TEXT NULL, report TEXT NULL",
        'presence' => "match_id INT NOT NULL, team_id INT NOT NULL, user_id INT NULL, first_seen VARCHAR(19) NULL, seen VARCHAR(19) NULL,
                    src VARCHAR(10) NULL, PRIMARY KEY (match_id, team_id)",
        'events' => "$id, match_id INT NOT NULL, team_id INT NOT NULL, player VARCHAR(100) NOT NULL, type VARCHAR(10) NOT NULL,
                    minute INT NULL, info VARCHAR(200) NULL",
        'shots' => "$id, match_id INT NOT NULL, label VARCHAR(80) NULL, file VARCHAR(200) NOT NULL, created VARCHAR(19) NULL",
        'vars' => "$id, match_id INT NOT NULL, team_id INT NOT NULL, target_team INT NULL, file VARCHAR(200) NULL, note TEXT NULL,
                    status VARCHAR(10) NOT NULL DEFAULT 'open', decision TEXT NULL, created VARCHAR(19) NULL",
        'polls' => "$id, comp_id INT NULL, title VARCHAR(200) NOT NULL, options TEXT NOT NULL, closes VARCHAR(19) NULL, created VARCHAR(19) NULL",
        'votes' => "poll_id INT NOT NULL, user_id INT NOT NULL, choice INT NOT NULL, PRIMARY KEY (poll_id, user_id)",
        'log' => "$id, user_id INT NULL, match_id INT NULL, msg TEXT NOT NULL, created VARCHAR(19) NULL",
        'seasons' => "$id, name VARCHAR(100) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active', save_file VARCHAR(255) NULL,
                    created VARCHAR(19) NULL, closed VARCHAR(19) NULL",
        'match_stats' => "match_id INT NOT NULL PRIMARY KEY, data " . ($my ? 'MEDIUMTEXT' : 'TEXT') . " NOT NULL, created VARCHAR(19) NULL",
        'match_players' => "$id, match_id INT NOT NULL, team_id INT NOT NULL, player VARCHAR(100) NOT NULL, rating INT NULL,
                    goals INT NOT NULL DEFAULT 0, assists INT NOT NULL DEFAULT 0, yellow INT NOT NULL DEFAULT 0, red INT NOT NULL DEFAULT 0,
                    fouls INT NOT NULL DEFAULT 0, data TEXT NULL",
        'team_players' => "$id, season_id INT NOT NULL, team_id INT NOT NULL, player VARCHAR(100) NOT NULL, position VARCHAR(30) NULL,
                    ord INT NOT NULL DEFAULT 0",
        'kv' => "k VARCHAR(60) NOT NULL PRIMARY KEY, v TEXT NULL",
        /* Táticas cadastradas (Painel → Táticas): em cada jogo o mediador deixa no jogo só as dos dois times. */
        'tactics' => "$id, team_id INT NOT NULL, name VARCHAR(100) NOT NULL, file VARCHAR(255) NOT NULL, size INT NOT NULL DEFAULT 0,
                    created VARCHAR(19) NULL",
        /* Ranking de clubes WML (Painel → Ranking WML): pontos e números de todas as edições, e os títulos. */
        'rank_clubs' => "$id, name VARCHAR(100) NOT NULL, coach VARCHAR(100) NULL, team_id INT NULL, pg INT NOT NULL DEFAULT 0,
                    j INT NOT NULL DEFAULT 0, v INT NOT NULL DEFAULT 0, e INT NOT NULL DEFAULT 0, d INT NOT NULL DEFAULT 0, gp INT NOT NULL DEFAULT 0, gc INT NOT NULL DEFAULT 0, c_j INT NOT NULL DEFAULT 0, c_v INT NOT NULL DEFAULT 0, c_e INT NOT NULL DEFAULT 0, c_d INT NOT NULL DEFAULT 0, c_gp INT NOT NULL DEFAULT 0, c_gc INT NOT NULL DEFAULT 0, f_j INT NOT NULL DEFAULT 0, f_v INT NOT NULL DEFAULT 0, f_e INT NOT NULL DEFAULT 0, f_d INT NOT NULL DEFAULT 0, f_gp INT NOT NULL DEFAULT 0, f_gc INT NOT NULL DEFAULT 0",
        /* Equipe da rodada (Painel → Equipe da rodada; inc/equipe.php) */
        'team_week' => "$id, comp_id INT NOT NULL, round_id INT NOT NULL, formation VARCHAR(12) NOT NULL DEFAULT '4-4-2', data TEXT NULL,
                    published INT NOT NULL DEFAULT 0, updated VARCHAR(19) NULL",
        'rank_titles' => "$id, comp VARCHAR(60) NOT NULL, edition VARCHAR(10) NULL, started VARCHAR(10) NULL, champion VARCHAR(100) NOT NULL,
                    vice VARCHAR(100) NULL, link VARCHAR(300) NULL",
    ];
    foreach ($t as $name => $cols)
        $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($cols)$tail");
    ensure_column($pdo, 'comps', 'season_id', 'INT NULL');
    /* A partida ao vivo (o mediador informa) e o jogo em partes (interrompido por desconexão e remarcado). */
    ensure_column($pdo, 'matches', 'kicked_off', 'VARCHAR(19) NULL');
    ensure_column($pdo, 'matches', 'live', 'TEXT NULL');
    ensure_column($pdo, 'matches', 'interrupt_req', 'INT NOT NULL DEFAULT 0');
    ensure_column($pdo, 'matches', 'part_min', 'INT NOT NULL DEFAULT 0');
    ensure_column($pdo, 'matches', 'part_hg', 'INT NULL');
    ensure_column($pdo, 'matches', 'part_ag', 'INT NULL');
    ensure_column($pdo, 'matches', 'part_data', 'TEXT NULL');
    ensure_column($pdo, 'matches', 'end_ok', 'VARCHAR(20) NULL');   /* partida interrompida: os times que aceitaram terminar ali (home,away) */
    ensure_column($pdo, 'match_players', 'part', 'INT NOT NULL DEFAULT 1');
    ensure_column($pdo, 'seasons', 'rules', 'TEXT NULL');
    ensure_column($pdo, 'matches', 'deadline_until', 'VARCHAR(19) NULL');   /* prazo prorrogado pela moderação */
    /* jogo marcado com pedido de mudança de horário: o horário combinado vale até o adversário aceitar */
    ensure_column($pdo, 'matches', 'change_at', 'VARCHAR(19) NULL');
    ensure_column($pdo, 'matches', 'quick_until', 'VARCHAR(19) NULL');   /* aberto pelo admin agora, até esta hora */
    ensure_column($pdo, 'matches', 'quick_key', 'VARCHAR(40) NULL');     /* o link público desse jogo (sala.php?k=) */
    ensure_column($pdo, 'matches', 'change_team', 'INT NULL');
    /* VAR: quando o mediador salvou as táticas em uso no jogo (pedido pelo site, api/jobs.php → api/tactic.php) */
    ensure_column($pdo, 'vars', 'tct_at', 'VARCHAR(19) NULL');
    /* tática enviada por um técnico só para um amistoso ("comp-tie"); some depois do amistoso, nunca vale em jogo oficial */
    ensure_column($pdo, 'tactics', 'friendly_tie', 'VARCHAR(40) NULL');
    /* login criado pelo admin com a senha padrão: o técnico troca senha, nome e WhatsApp no primeiro acesso */
    ensure_column($pdo, 'users', 'must_change', 'INT NOT NULL DEFAULT 0');
    /* até 3 IPs do Radmin do técnico (um por aparelho): o mediador manda a conexão do CM do PC para o jogo do time dele */
    ensure_column($pdo, 'users', 'radmin_ips', 'VARCHAR(60) NULL');
    /* as cores do uniforme do time no save (texto, fundo), como o jogo pinta o nome dele: vêm do mediador (ao vivo) */
    ensure_column($pdo, 'teams', 'kit_fg', 'VARCHAR(7) NULL');
    ensure_column($pdo, 'teams', 'kit_bg', 'VARCHAR(7) NULL');
    /* Amistosos viraram "Host Manual" (o admin abre o jogo de dois times) */
    if (!$pdo->query("SELECT v FROM kv WHERE k = 'mig_host_manual'")->fetchColumn()) {
        $pdo->exec("UPDATE comps SET name = 'Host Manual' WHERE format = 'amistoso'");
        $pdo->exec("UPDATE rounds SET title = 'Host Manual' WHERE comp_id IN (SELECT id FROM comps WHERE format = 'amistoso')");
        $pdo->exec("INSERT INTO kv (k, v) VALUES ('mig_host_manual', '1')");
    }
    /* o login "host" (senha 123456): só abre e cancela jogos do Host Manual */
    if (!$pdo->query("SELECT v FROM kv WHERE k = 'mig_host_login'")->fetchColumn()) {
        $has = $pdo->prepare('SELECT id FROM users WHERE login = ?');
        $has->execute(['host']);
        if (!$has->fetchColumn())
            $pdo->prepare("INSERT INTO users (login, pass, name, role, created) VALUES ('host', ?, 'Host Manual', 'host', ?)")->execute([password_hash('123456', PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
        $pdo->exec("INSERT INTO kv (k, v) VALUES ('mig_host_login', '1')");
    }
    /* Regras da sala (v2): o jogo abre na hora marcada e o WO vale 20 min depois. */
    if (!$pdo->query("SELECT v FROM kv WHERE k = 'mig_sala_v2'")->fetchColumn()) {
        foreach ($pdo->query('SELECT id, settings FROM comps')->fetchAll() as $c) {
            $s = json_decode($c['settings'] ?? '', true) ?: [];
            $s['open_before_min'] = 0;
            if (($s['wo_after_min'] ?? 15) == 15) $s['wo_after_min'] = 20;
            $pdo->prepare('UPDATE comps SET settings = ? WHERE id = ?')->execute([json_encode($s), $c['id']]);
        }
        $pdo->exec("INSERT INTO kv (k, v) VALUES ('mig_sala_v2', '1')");
    }
}

/* Acrescenta uma coluna que uma versão nova do site precisa, num banco já criado. */
function ensure_column(PDO $pdo, string $table, string $col, string $def): void
{
    $my = str_starts_with(cfg('dsn'), 'mysql:');
    $cols = $my ? array_column($pdo->query("SHOW COLUMNS FROM $table")->fetchAll(), 'Field')
                : array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    if (!in_array($col, $cols, true)) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
}

function kv_get(string $k): ?string { $v = val('SELECT v FROM kv WHERE k = ?', [$k]); return $v === null ? null : (string)$v; }
function kv_set(string $k, ?string $v): void
{
    q('DELETE FROM kv WHERE k = ?', [$k]);
    if ($v !== null) ins('kv', ['k' => $k, 'v' => $v]);
}

/* Regras da temporada (Painel → Temporadas): valem para todas as competições dela e para a sala de cada jogo. */
const RULES_DEFAULT = ['wo_after_min' => 20, 'host_window_min' => 60, 'drop_wait_min' => 20, 'wo_goals' => 3, 'yellow_limit' => 3, 'red_games' => 1];
const RULES_LABELS = [
    'wo_after_min' => 'WO: minutos depois do horário para o adversário entrar',
    'host_window_min' => 'Host aberto: minutos depois do horário para a partida começar',
    'drop_wait_min' => 'Desconexão: minutos para quem caiu voltar',
    'wo_goals' => 'Gols do WO',
    'yellow_limit' => 'Amarelos para 1 jogo de suspensão',
    'red_games' => 'Jogos de suspensão por vermelho',
];
function season_rules(?array $season): array
{
    $r = json_decode($season['rules'] ?? '', true) ?: [];
    $out = [];
    foreach (RULES_DEFAULT as $k => $v) $out[$k] = isset($r[$k]) && $r[$k] !== '' ? max(0, (int)$r[$k]) : $v;
    return $out;
}
function comp_season(array $comp): ?array
{
    static $cache = [];
    $id = (int)($comp['season_id'] ?? 0);
    if (!$id) { try { return current_season(); } catch (Throwable $e) { return null; } }
    return $cache[$id] ??= one('SELECT * FROM seasons WHERE id = ?', [$id]);
}

/* A temporada atual (a última aberta). Na primeira vez cria a "Temporada 21" e põe nela as competições sem temporada. */
function current_season(): array
{
    $s = one("SELECT * FROM seasons WHERE status = 'active' ORDER BY id DESC LIMIT 1") ?? one('SELECT * FROM seasons ORDER BY id DESC LIMIT 1');
    if (!$s) {
        $id = ins('seasons', ['name' => 'Temporada 21', 'status' => 'active', 'save_file' => 'WML ED21 Oficial.sav', 'created' => now()]);
        $s = one('SELECT * FROM seasons WHERE id = ?', [$id]);
    }
    q('UPDATE comps SET season_id = ? WHERE season_id IS NULL', [$s['id']]);
    return $s;
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}
function all(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
function ins(string $table, array $row): int
{
    $k = array_keys($row);
    q("INSERT INTO $table (" . implode(',', $k) . ') VALUES (' . implode(',', array_fill(0, count($k), '?')) . ')', array_values($row));
    return (int)db()->lastInsertId();
}
function upd(string $table, array $row, string $where, array $wp = []): void
{
    $set = implode(',', array_map(fn($c) => "$c = ?", array_keys($row)));
    q("UPDATE $table SET $set WHERE $where", array_merge(array_values($row), $wp));
}

function now(): string { return date('Y-m-d H:i:s'); }
function ts(?string $s): int { return $s ? strtotime($s) : 0; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function fmt_dt(?string $s, bool $weekday = true): string
{
    if (!$s) return '';
    $t = strtotime($s);
    $d = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][(int)date('w', $t)];
    return ($weekday ? "$d " : '') . date('d/m H:i', $t);
}
function fmt_d(?string $s): string { return $s ? date('d/m/Y', strtotime($s)) : ''; }

function comp_settings(array $comp): array
{
    $s = json_decode($comp['settings'] ?? '', true) ?: [];
    return $s + [
        'legs' => 1, 'pairs' => [], 'swiss_rounds' => 8, 'swiss_other' => 0, 'ko_qualify' => 0, 'ko_legs' => 1, 'final_legs' => 1,
        'interval_days' => 7, 'start' => date('Y-m-d'), 'game_start' => '', 'game_step' => 7,
        'open_before_min' => 0, 'count_preliminary' => 1,
    ] + array_intersect_key(season_rules(comp_season($comp)), array_flip(['wo_after_min', 'wo_goals', 'yellow_limit', 'red_games']));
}

function logmsg(?int $match, string $msg): void
{
    $u = function_exists('me') ? me() : null;
    ins('log', ['user_id' => $u['id'] ?? null, 'match_id' => $match, 'msg' => $msg, 'created' => now()]);
}

function base_url(): string
{
    $d = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    foreach (['/admin', '/api'] as $sub)
        if (str_ends_with($d, $sub)) $d = substr($d, 0, -strlen($sub));
    return $d . '/';
}

function redirect(string $to): never
{
    header('Location: ' . (preg_match('#^(https?:)?/#', $to) ? $to : base_url() . $to));
    exit;
}

function json_out($data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function team_logo(?array $t, int $size = 40): string
{
    if (!$t) return '';
    $src = $t['logo'] ?? '';
    if ($src && !preg_match('#^(https?:)?/#', $src)) $src = base_url() . $src;
    if ($src)
        return '<img class="logo" loading="lazy" src="' . h($src) . '" alt="" width="' . $size . '" height="' . $size . '">';
    $ini = mb_strtoupper(mb_substr($t['name'], 0, 1));
    return '<span class="logo logo-ini" style="width:' . $size . 'px;height:' . $size . 'px">' . h($ini) . '</span>';
}
cfg();
/* avisos do PHP não aparecem para quem usa o site (vão para o log do Apache); config.php 'debug' => true mostra */
if (!cfg('debug')) ini_set('display_errors', '0');

/* Logo da liga (cabeçalho do site quando a competição não tem escudo): Painel → Temporadas. */
const SITE_LOGO_DEFAULT = 'https://firebasestorage.googleapis.com/v0/b/copafacil-web.appspot.com/o/evts%2F-nrzjccdyjygvxvuqfj01679948622244.png?alt=media';
function site_logo(): string { return (string)(kv_get('site_logo') ?? SITE_LOGO_DEFAULT); }

/* Guarda no servidor uma imagem que está fora (Copa Fácil): uploads/logos/<hash>.png. Devolve o caminho local, ou a
 * mesma URL se não deu para baixar. */
function cache_logo(?string $url): ?string
{
    if (!$url || !preg_match('#^https?://#', $url)) return $url;
    $dir = __DIR__ . '/../uploads/logos';
    @mkdir($dir, 0775, true);
    $ext = preg_match('/\.(png|jpe?g|webp|gif|svg)(\?|$)/i', $url, $m) ? strtolower($m[1]) : 'png';
    $rel = 'uploads/logos/' . md5($url) . '.' . $ext;
    if (is_file(__DIR__ . '/../' . $rel)) return $rel;
    $ctx = stream_context_create(['http' => ['timeout' => 15, 'user_agent' => 'liga-wml']]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false || strlen($data) < 100) return $url;
    file_put_contents(__DIR__ . '/../' . $rel, $data);
    return $rel;
}

/* Texto sem acentos (para chaves e nomes de arquivo). Aceita texto que não é UTF-8 válido (nomes e posições lidos do
 * save vêm em Windows-1252): converte antes, sem os avisos do iconv. */
function ascii(string $s): string
{
    if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return $t === false ? preg_replace('/[^\x20-\x7e]/', '', $s) : $t;
}

/* Texto lido do save que pode não ser UTF-8 (Windows-1252): em UTF-8. */
function utf8(?string $s): string
{
    $s = (string)$s;
    return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}
