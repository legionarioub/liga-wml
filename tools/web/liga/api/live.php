<?php
/* POST (JSON) do mediador, a cada mudança e a cada 30 s: {m, started, minute, paused, absent: [home|away],
 * drops: [{side, who, minute, back_s}], interrupted}. Guarda a situação da partida (matches.live): começou (kicked_off),
 * pausada desde quando, quem caiu. Cada queda e cada volta vai para o histórico do jogo (moderação). */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$in = json_body();
$_GET['m'] = $in['m'] ?? null;
$m = api_match();
if ($m['status'] !== 'scheduled') json_out(['ok' => true, 'status' => $m['status'], 'interrupt' => false]);
$old = json_decode($m['live'] ?? '', true) ?: [];
$name = fn($side) => team($side === 'home' ? (int)$m['home_id'] : (int)$m['away_id'])['name'] ?? $side;
$absent = array_values(array_intersect(['home', 'away'], (array)($in['absent'] ?? [])));
$paused = !empty($in['paused']) && $absent;
$addr = preg_match('/^10\.66\.\d{1,3}\.\d{1,3}$/', (string)($in['addr'] ?? '')) ? $in['addr'] : null;
$live = ['addr' => $addr, 'slot' => max(1, (int)($in['slot'] ?? 1)), 'started' => !empty($in['started']), 'minute' => (int)($in['minute'] ?? 0), 'paused' => $paused, 'absent' => $absent,
         'paused_since' => $paused ? ($old['paused_since'] ?? now()) : null, 'drops' => [], 'updated' => now()];
foreach ((array)($in['drops'] ?? []) as $i => $d) {
    $d = ['side' => in_array($d['side'] ?? '', ['home', 'away'], true) ? $d['side'] : '', 'who' => mb_substr((string)($d['who'] ?? ''), 0, 100),
          'minute' => (int)($d['minute'] ?? -1), 'back_s' => (int)($d['back_s'] ?? -1)];
    $live['drops'][] = $d;
    $was = $old['drops'][$i] ?? null;
    $when = $d['minute'] > 0 ? "aos {$d['minute']}'" : 'antes do início da partida';
    if (!$was) logmsg((int)$m['id'], "⚠ Desconexão: {$d['who']} (" . $name($d['side']) . ") caiu $when; partida pausada");
    if ($d['back_s'] >= 0 && (!$was || $was['back_s'] < 0))
        logmsg((int)$m['id'], "Reconexão: {$d['who']} (" . $name($d['side']) . ') voltou depois de ' . sprintf('%d min %02d s', intdiv($d['back_s'], 60), $d['back_s'] % 60) . '; partida retomada');
}
$row = ['live' => json_encode($live, JSON_UNESCAPED_UNICODE)];
if ($live['started'] && !$m['kicked_off']) { $row['kicked_off'] = now(); logmsg((int)$m['id'], 'Partida iniciada no mediador'); }
upd('matches', $row, 'id = ?', [$m['id']]);
json_out(['ok' => true, 'status' => $m['status'], 'interrupt' => (bool)$m['interrupt_req']]);
