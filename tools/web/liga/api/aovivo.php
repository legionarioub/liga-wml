<?php
/* A tela da partida ao vivo (jogo.php → inc/aovivo.php).
 * POST (JSON) do mediador, a cada poucos segundos durante a partida: {m, minute, over, hg, ag, offset, events, teams,
 * players, lines}, o registro da partida como o jogo o mantém (liga_host.c write_stats_file). Fica em
 * data/aovivo/<jogo>.json.
 * GET ?m=ID[&n=LINHAS_JA_VISTAS], público: a mesma coisa, com as linhas de narração a partir da n-ésima. */
require __DIR__ . '/_api.php';

function team_kit(int $id): ?array
{
    $t = one('SELECT kit_fg, kit_bg FROM teams WHERE id = ?', [$id]);
    return $t && $t['kit_fg'] && $t['kit_bg'] ? ['fg' => $t['kit_fg'], 'bg' => $t['kit_bg']] : null;
}
function aovivo_file(int $id): string { return __DIR__ . '/../data/aovivo/' . $id . '.json'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $c = api_caller();
    if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
    $in = json_body();
    $_GET['m'] = $in['m'] ?? null;
    $m = api_match();
    $clean = fn($s) => mb_substr((string)$s, 0, 300);
    $num = fn($a) => array_map(fn($v) => is_numeric($v) ? $v + 0 : $clean($v), (array)$a);
    $d = ['m' => (int)$m['id'], 'minute' => (int)($in['minute'] ?? 0), 'over' => !empty($in['over']), 'hg' => (int)($in['hg'] ?? 0), 'ag' => (int)($in['ag'] ?? 0),
          'offset' => (int)($in['offset'] ?? 0), 'updated' => time(), 'events' => [], 'teams' => [], 'players' => [], 'lines' => []];
    foreach (array_slice((array)($in['events'] ?? []), 0, 80) as $e)
        $d['events'][] = ['side' => ($e['side'] ?? '') === 'away' ? 'away' : 'home', 'type' => preg_replace('/[^a-z]/', '', (string)($e['type'] ?? '')),
                          'minute' => (int)($e['minute'] ?? 0), 'player' => $clean($e['player'] ?? '')];
    foreach (['home', 'away'] as $sd) if (isset($in['teams'][$sd])) $d['teams'][$sd] = $num($in['teams'][$sd]);
    foreach (['home', 'away'] as $sd)
        foreach (['fg', 'bg'] as $k)
            if (preg_match('/^#[0-9a-f]{6}$/i', (string)($in['colours'][$sd][$k] ?? ''))) $d['colours'][$sd][$k] = $in['colours'][$sd][$k];
    foreach (array_slice((array)($in['players'] ?? []), 0, 44) as $p) $d['players'][] = $num($p);
    /* [minuto, id do lance, texto, ms em que a linha apareceu no jogo do host (desde a primeira)] */
    foreach (array_slice((array)($in['lines'] ?? []), 0, 1500) as $l) $d['lines'][] = [(int)($l[0] ?? 0), (int)($l[1] ?? 0), $clean($l[2] ?? ''), (int)($l[3] ?? -1)];
    $d['v'] = (int)round(microtime(true) * 1000);   /* a versão: a página espera por uma mais nova (GET &wait=1&v=) */
    /* as cores ficam no time: a tela já abre com elas, antes de a partida começar */
    foreach (['home' => (int)$m['home_id'], 'away' => (int)$m['away_id']] as $sd => $tid)
        if (!empty($d['colours'][$sd])) upd('teams', ['kit_fg' => $d['colours'][$sd]['fg'], 'kit_bg' => $d['colours'][$sd]['bg']], 'id = ?', [$tid]);
    $f = aovivo_file((int)$m['id']);
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    file_put_contents($f . '.tmp', json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    rename($f . '.tmp', $f);
    json_out(['ok' => true]);
}

$m = api_match();
$f = aovivo_file((int)$m['id']);
/* &wait=1&v=VERSÃO: segura a resposta até chegar uma versão mais nova (no máximo 20 s), para a página receber cada
 * atualização na hora, sem ficar perguntando. A sessão é solta antes, para não travar o resto do site do visitante. */
if (!empty($_GET['wait'])) {
    session_write_close();
    $since = (float)($_GET['v'] ?? 0);
    $until = microtime(true) + 20;
    while (microtime(true) < $until) {
        clearstatcache(true, $f);
        if (is_file($f) && filemtime($f) * 1000 + 999 >= $since) {
            $peek = json_decode((string)@file_get_contents($f), true);
            if ($peek && (int)($peek['v'] ?? 0) > $since) break;
        }
        usleep(150000);
    }
}
$d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: null) : null;
$m = api_match();   /* de novo: o jogo pode ter mudado durante a espera */
/* as cores de partidas de antes desta versão: guardadas nos times quando a tela é aberta */
if ($d && !empty($d['colours']))
    foreach (['home' => (int)$m['home_id'], 'away' => (int)$m['away_id']] as $sd => $tid)
        if (!empty($d['colours'][$sd]) && !team_kit($tid)) upd('teams', ['kit_fg' => $d['colours'][$sd]['fg'], 'kit_bg' => $d['colours'][$sd]['bg']], 'id = ?', [$tid]);
/* dados de uma tentativa anterior deste jogo (aberto de novo, remarcado): não valem para a partida de agora */
if ($d && $m['status'] === 'scheduled' && $m['sched_at'] && (int)($d['updated'] ?? 0) < ts($m['sched_at']) - 120) $d = null;
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$st = match_state($m, $comp);
$round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
$out = ['m' => (int)$m['id'], 'status' => $m['status'], 'phase' => $st['phase'], 'home' => team((int)$m['home_id'])['name'], 'away' => team((int)$m['away_id'])['name'],
        'competition' => $comp['name'], 'round' => $round['title'] ?? '', 'ready' => room_ready($m),
        'present' => array_values(array_map(fn($t) => (int)$t === (int)$m['home_id'] ? 'home' : 'away', array_keys($st['present']))), 'game_date' => $round['game_date'] ?? '', 'now' => time(), 'data' => null, 'results' => [],
        /* as cores dos dois times, do save (guardadas no time): a tela já abre com as certas */
        'colours' => array_filter(['home' => team_kit((int)$m['home_id']), 'away' => team_kit((int)$m['away_id'])])];
/* "Últimos Resultados": os outros jogos já terminados da competição, os mais recentes primeiro (a cada 30 s basta) */
if (empty($_GET['n']) || (int)($_GET['r'] ?? 0)) {
    foreach (all("SELECT m.hg, m.ag, m.status, h.name home, a.name away, r.title FROM matches m JOIN teams h ON h.id = m.home_id JOIN teams a ON a.id = m.away_id
                  JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND m.id <> ? AND m.status IN ('preliminary','approved','wo') AND m.home_id <> m.away_id
                  ORDER BY r.num DESC, COALESCE(m.finished_at, '') DESC, m.id DESC LIMIT 18", [$m['comp_id'], $m['id']]) as $x)
        $out['results'][] = ['home' => $x['home'], 'away' => $x['away'], 'hg' => (int)$x['hg'], 'ag' => (int)$x['ag'], 'round' => $x['title']];
}
if ($d) {
    $n = max(0, (int)($_GET['n'] ?? 0));
    $d['total'] = count($d['lines']);
    $d['from'] = min($n, $d['total']);
    $d['lines'] = array_slice($d['lines'], $d['from']);
    $out['data'] = $d;
}
json_out($out);
