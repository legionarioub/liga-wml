<?php
/* Ações sobre um jogo: marcar, confirmar, WO, remarcar, resultado, VAR e moderação.
 * Usado pela página do jogo e pela API do cliente. */

declare(strict_types=1);

require_once __DIR__ . '/league.php';

const EVENT_TYPES = [
    'goal' => '⚽ Gol', 'pen' => '⚽ Gol de pênalti', 'own' => '⚽ Gol contra', 'assist' => '👟 Assistência',
    'yellow' => '🟨 Amarelo', 'red' => '🟥 Vermelho', 'injury' => '🚑 Lesão', 'suspend' => '⛔ Suspensão (moderação)',
    'injury_out' => '🚑 Lesão em rodadas (moderação)', 'clear' => '✅ Liberar (tira a suspensão)',
];

function upload_dir(string $kind, int $match): string
{
    $d = __DIR__ . "/../uploads/$kind/$match";
    if (!is_dir($d)) mkdir($d, 0775, true);
    return $d;
}

/* Um PNG ou JPEG gravado como WebP (qualidade 90) em $dst; false quando o PHP não tem WebP ou a imagem não abre. */
function shot_webp(string $src, int $type, string $dst): bool
{
    if (!function_exists('imagewebp') || !in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) return false;
    $im = $type === IMAGETYPE_PNG ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src);
    if (!$im) return false;
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    $ok = @imagewebp($im, $dst, 90);
    imagedestroy($im);
    if (!$ok || !is_file($dst) || filesize($dst) < 100) { @unlink($dst); return false; }
    return true;
}

/* Os prints já guardados em PNG/JPEG viram WebP, poucos por vez (chamado pelo api/jobs.php a cada 20 s). */
function shots_to_webp(int $max = 12): void
{
    if (!function_exists('imagewebp') || kv_get('shots_webp_done')) return;
    $last = (int)(kv_get('shots_webp_last') ?? 0);
    $rows = all("SELECT * FROM shots WHERE id > ? AND file NOT LIKE '%.webp' ORDER BY id LIMIT " . (int)$max, [$last]);
    if (!$rows) { kv_set('shots_webp_done', date('Y-m-d H:i:s')); return; }
    $root = __DIR__ . '/..';
    foreach ($rows as $r) {
        $src = "$root/{$r['file']}";
        $info = is_file($src) ? @getimagesize($src) : false;
        $new = preg_replace('/\.[a-z]+$/i', '', $r['file']) . '.webp';
        if ($info && shot_webp($src, (int)$info[2], "$root/$new")) {
            q('UPDATE shots SET file = ? WHERE id = ?', [$new, $r['id']]);
            @unlink($src);
        }
        $last = (int)$r['id'];   /* um arquivo que não abre fica como está */
    }
    kv_set('shots_webp_last', (string)$last);
}

/* Guarda um print (PNG/JPEG/WebP) da partida. Devolve o caminho público. */
function save_shot(int $match, string $tmp, string $label): string
{
    $info = @getimagesize($tmp);
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) throw new RuntimeException('O print precisa ser PNG, JPEG ou WebP.');
    if (filesize($tmp) > 8 * 1024 * 1024) throw new RuntimeException('Print maior que 8 MB.');
    $base = sprintf('%s-%s', date('His'), substr(preg_replace('/[^a-z0-9]+/', '-', strtolower(ascii($label) ?: 'print')), 0, 40));
    $dir = upload_dir('shots', $match);
    /* PNG e JPEG viram WebP (um print do host: 1,4 MB em PNG sem compressão, uns 80 KB em WebP) */
    $name = shot_webp($tmp, $info[2] ?? 0, "$dir/$base.webp") ? "$base.webp" : "$base.$ext";
    $dst = "$dir/$name";
    if (!is_file($dst) && !(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dst) : rename($tmp, $dst))) throw new RuntimeException('Falha ao salvar o print.');
    $pub = "uploads/shots/$match/$name";
    ins('shots', ['match_id' => $match, 'label' => mb_substr($label, 0, 80), 'file' => $pub, 'created' => now()]);
    return $pub;
}

/* Registra o pedido de VAR, guardando a cópia da tática (se veio) numa pasta só da moderação. */
function save_var(array $m, int $team, ?int $target, string $note, ?string $tmp, ?string $orig): int
{
    $file = null;
    if ($tmp && is_file($tmp)) {
        if (filesize($tmp) > 4 * 1024 * 1024) throw new RuntimeException('Arquivo da tática maior que 4 MB.');
        $dir = upload_dir('var', (int)$m['id']);
        if (!is_file(__DIR__ . '/../uploads/var/.htaccess')) file_put_contents(__DIR__ . '/../uploads/var/.htaccess', "Require all denied\n");
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($orig ?: 'tatica.tct', PATHINFO_EXTENSION))) ?: 'bin';
        $file = sprintf('%s/%s-time%d.%s', $dir, date('Ymd-His'), $target ?? $team, $ext);
        if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $file) : rename($tmp, $file))) throw new RuntimeException('Falha ao salvar a tática.');
        $file = substr($file, strlen(realpath(__DIR__ . '/..')) + 1);
    }
    $id = ins('vars', ['match_id' => $m['id'], 'team_id' => $team, 'target_team' => $target, 'file' => $file, 'note' => mb_substr($note, 0, 2000), 'created' => now()]);
    logmsg((int)$m['id'], 'VAR pedido por ' . (team($team)['name'] ?? '?'));
    return $id;
}

/* Grava placar e eventos (substitui os anteriores) e deixa o jogo como preliminar. */
function save_result(array $m, array $r, string $source): void
{
    $hg = (int)($r['hg'] ?? -1);
    $ag = (int)($r['ag'] ?? -1);
    if ($hg < 0 || $ag < 0 || $hg > 99 || $ag > 99) throw new RuntimeException('Placar inválido.');
    $pen = fn($k) => isset($r[$k]) && $r[$k] !== '' && $r[$k] !== null ? (int)$r[$k] : null;
    /* Jogo em partes: a parte anterior (interrompida por desconexão) soma; os minutos desta parte vêm depois dela. */
    $off = (int)($m['part_min'] ?? 0);
    $prev = json_decode($m['part_data'] ?? '', true) ?: [];
    if (!empty($r['interrupted'])) { save_part($m, $r, $source); return; }
    $events = $r['events'] ?? null;
    if ($off > 0 && $events !== null) {
        foreach ($events as &$e) if (isset($e['minute']) && $e['minute'] !== null && $e['minute'] !== '') $e['minute'] = (int)$e['minute'] + $off;
        unset($e);
        $events = array_merge($prev['events'] ?? [], $events);
    }
    if ($off > 0) { $hg += (int)$m['part_hg']; $ag += (int)$m['part_ag']; }
    $report = $r['report'] ?? null;
    if ($off > 0 && is_array($report)) $report['parts'] = array_merge($prev['parts'] ?? [], [['from' => $off + 1, 'to' => part_end($off), 'hg' => (int)$r['hg'], 'ag' => (int)$r['ag']]]);
    db()->beginTransaction();
    upd('matches', ['hg' => $hg, 'ag' => $ag, 'hp' => $pen('hp'), 'ap' => $pen('ap'), 'status' => 'preliminary', 'finished_at' => now(),
        'wo_team' => null, 'report' => json_encode($report, JSON_UNESCAPED_UNICODE), 'interrupt_req' => 0], 'id = ?', [$m['id']]);
    if ($events !== null) {
        q("DELETE FROM events WHERE match_id = ? AND type NOT IN ('suspend','injury_out','clear')", [$m['id']]);
        foreach ($events as $e) {
            $side = $e['side'] ?? $e[0] ?? '';
            $tid = $side === 'home' ? $m['home_id'] : ($side === 'away' ? $m['away_id'] : (int)$side);
            if (!in_array((int)$tid, [(int)$m['home_id'], (int)$m['away_id']], true)) continue;
            $type = $e['type'] ?? $e[2] ?? '';
            $player = trim((string)($e['player'] ?? $e[1] ?? ''));
            if (!isset(EVENT_TYPES[$type]) || in_array($type, ['suspend', 'injury_out', 'clear'], true) || $player === '') continue;
            $min = $e['minute'] ?? $e[3] ?? null;
            ins('events', ['match_id' => $m['id'], 'team_id' => $tid, 'player' => mb_substr($player, 0, 100), 'type' => $type,
                'minute' => $min === null || $min === '' ? null : (int)$min, 'info' => mb_substr((string)($e['info'] ?? $e[4] ?? ''), 0, 200)]);
        }
    }
    if (is_friendly(one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']])))   /* amistoso não passa pela moderação */
        upd('matches', ['status' => 'approved', 'approved_at' => now()], 'id = ?', [$m['id']]);
    db()->commit();
    logmsg((int)$m['id'], "Resultado preliminar $hg x $ag ($source)" . ($off > 0 ? " — soma das duas partes (minutos 1–$off e " . ($off + 1) . '–90)' : ''));
}

/* Uma parte interrompida (técnico caiu e não voltou; o outro pediu para remarcar): o mediador encerrou a partida no
 * minuto em que parou. Placar, eventos e estatísticas dessa parte ficam guardados; o jogo volta para "a marcar" e,
 * no jogo remarcado, valem só os minutos que faltam (o mediador encerra a partida nesse minuto). */
function save_part(array $m, array $r, string $source): void
{
    $off = (int)($m['part_min'] ?? 0);
    $min = max(1, min(89, (int)$r['interrupted']));
    $prev = json_decode($m['part_data'] ?? '', true) ?: [];
    $events = $prev['events'] ?? [];
    foreach ($r['events'] ?? [] as $e) {
        if (isset($e['minute']) && $e['minute'] !== null && $e['minute'] !== '') $e['minute'] = min((int)$e['minute'], $min) + $off;
        $events[] = $e;
    }
    $hg = (int)$m['part_hg'] + (int)$r['hg'];
    $ag = (int)$m['part_ag'] + (int)$r['ag'];
    $total = $off + $min;
    $parts = array_merge($prev['parts'] ?? [], [['from' => $off + 1, 'to' => $total, 'hg' => (int)$r['hg'], 'ag' => (int)$r['ag'],
        'drops' => $r['report']['drops'] ?? []]]);
    upd('matches', ['status' => 'pending', 'sched_at' => null, 'prop_team' => null, 'ok_home' => 0, 'ok_away' => 0, 'reschedules' => (int)$m['reschedules'] + 1,
        'part_min' => $total, 'part_hg' => $hg, 'part_ag' => $ag, 'kicked_off' => null, 'live' => null, 'interrupt_req' => 0, 'end_ok' => null,
        'part_data' => json_encode(['events' => $events, 'parts' => $parts], JSON_UNESCAPED_UNICODE)], 'id = ?', [$m['id']]);
    q('DELETE FROM presence WHERE match_id = ?', [$m['id']]);
    logmsg((int)$m['id'], "Partida interrompida aos {$total}' (desconexão), placar parcial $hg x $ag ($source). Faltam " . (90 - $total) .
        ' minutos (+' . PART_EXTRA . ' de acréscimo): no jogo remarcado valem só os minutos 1 a ' . part_limit($total) . ' (' . ($total + 1) . "' a " . part_end($total) . "' na súmula).");
}

/* O host caiu no meio da partida (o mediador ou o CM fecharam): o que foi jogado não se perde. O último retrato do ao
 * vivo (data/aovivo/<jogo>.json: placar, gols, cartões, estatísticas e narração até o minuto em que parou) vira a
 * primeira parte, como numa partida interrompida por desconexão, e o jogo abre de novo na hora, só com os minutos que
 * faltam; no fim a súmula soma as duas partes. Devolve a mensagem ou lança RuntimeException. */
function resume_from_live(array $m, string $source): string
{
    if ($m['status'] !== 'scheduled' || !$m['kicked_off']) throw new RuntimeException('Este jogo não está com a partida em andamento.');
    $sib = copa_sibling($m);
    $legs = array_filter([$m, $sib && $sib['status'] === 'scheduled' ? $sib : null]);
    $best = null;
    foreach ($legs as $g) {
        $d = json_decode((string)@file_get_contents(__DIR__ . '/../data/aovivo/' . (int)$g['id'] . '.json'), true);
        if (!$d || !empty($d['over']) || (int)($d['offset'] ?? 0) !== (int)$g['part_min']) continue;
        if ((int)($d['updated'] ?? 0) < ts($m['sched_at']) - 120) continue;          /* de uma tentativa anterior */
        if (!$best || $d['updated'] > $best[1]['updated']) $best = [$g, $d];
    }
    if (!$best) throw new RuntimeException('Não há registro ao vivo desta partida para continuar dele.');
    [$g, $d] = $best;
    $min = (int)$d['minute'];
    if ($min < 1 || (int)$g['part_min'] + $min > 89) throw new RuntimeException("A partida parou no minuto $min: não dá para continuar dele.");
    $off = (int)$g['part_min'];
    save_part($g, ['hg' => (int)$d['hg'], 'ag' => (int)$d['ag'], 'events' => $d['events'] ?? [], 'interrupted' => $min,
                   'report' => ['drops' => [], 'source' => $source, 'host_crash' => 1]], $source);
    $g = one('SELECT * FROM matches WHERE id = ?', [$g['id']]);
    save_stats($g, ['teams' => $d['teams'] ?? [], 'players' => $d['players'] ?? [], 'lines' => $d['lines'] ?? [], 'offset' => $off, 'to' => $off + $min]);
    copa_sync((int)$g['id']);
    /* abre de novo agora, por 1 hora (como "Abrir agora"): os técnicos ainda estão lá */
    $set = ['status' => 'scheduled', 'sched_at' => date('Y-m-d H:i:00'), 'ok_home' => 1, 'ok_away' => 1, 'prop_team' => null,
            'quick_until' => date('Y-m-d H:i:00', time() + 3600), 'quick_key' => $m['quick_key'] ?: bin2hex(random_bytes(16)),
            'interrupt_req' => 0, 'kicked_off' => null, 'live' => null];
    foreach ($legs as $x) upd('matches', $set, 'id = ?', [(int)$x['id']]);
    $total = $off + $min;
    logmsg((int)$m['id'], "O host caiu aos {$total}': placar, gols, cartões e estatísticas até aí guardados ({$d['hg']} x {$d['ag']} nesta parte). " .
        'O jogo abriu de novo com os ' . (90 - $total) . ' minutos que faltam + ' . PART_EXTRA . ' de acréscimo; a súmula soma as partes.');
    return "Guardado até os {$total}' e o jogo aberto de novo com os " . (90 - $total) . ' minutos que faltam + ' . PART_EXTRA . ' de acréscimo (o mediador prepara em 1 a 3 min).';
}

/* Partida interrompida (desconexão ou o host caiu): os dois técnicos aceitaram terminar ali, ou a moderação decidiu. O
 * placar, os eventos e as estatísticas da parte jogada viram o resultado (preliminar, como qualquer outro); se a
 * continuação estava aberta, o mediador vê que o jogo saiu da sala e fecha o host. */
function can_end_here(array $m): bool
{
    return (int)$m['part_min'] > 0 && ($m['status'] === 'pending' || $m['status'] === 'scheduled' && !$m['kicked_off']);
}
function finish_from_part(array $m, string $source): void
{
    $prev = json_decode($m['part_data'] ?? '', true) ?: [];
    save_result($m, ['hg' => 0, 'ag' => 0, 'events' => [], 'report' => null], $source);
    $report = ['source' => $source, 'ended_early' => (int)$m['part_min'], 'parts' => $prev['parts'] ?? []];
    upd('matches', ['report' => json_encode($report, JSON_UNESCAPED_UNICODE), 'end_ok' => null, 'kicked_off' => null, 'live' => null, 'quick_until' => null],
        'id = ?', [$m['id']]);
    q('DELETE FROM presence WHERE match_id = ?', [$m['id']]);
    logmsg((int)$m['id'], "Partida encerrada aos {$m['part_min']}' ($source): vale o placar parcial {$m['part_hg']} x {$m['part_ag']}");
}

/* Linhas do formulário de súmula ("Jogador; tipo; minuto" por linha) para eventos. */
function parse_event_lines(string $text, string $side): array
{
    $alias = ['g' => 'goal', 'gol' => 'goal', 'p' => 'pen', 'pen' => 'pen', 'gc' => 'own', 'contra' => 'own', 'a' => 'assist', 'assist' => 'assist',
              'y' => 'yellow', 'am' => 'yellow', 'amarelo' => 'yellow', 'r' => 'red', 'v' => 'red', 'vermelho' => 'red', 'l' => 'injury', 'lesao' => 'injury', 'lesão' => 'injury'];
    $out = [];
    foreach (preg_split('/\R/', $text) as $ln) {
        $p = array_map('trim', explode(';', $ln));
        if (count($p) < 2 || $p[0] === '') continue;
        $t = $alias[mb_strtolower($p[1])] ?? $p[1];
        $out[] = ['side' => $side, 'player' => $p[0], 'type' => $t, 'minute' => $p[2] ?? null, 'info' => $p[3] ?? ''];
    }
    return $out;
}

function match_action(array $m, array $comp, string $act, array $in, array $files): string
{
    $u = require_login();
    $side = user_side($m);
    $mine = $side === 'home' ? (int)$m['home_id'] : ($side === 'away' ? (int)$m['away_id'] : 0);
    $mod = is_mod();
    $s = comp_settings($comp);
    $st = match_state($m, $comp);
    $id = (int)$m['id'];
    $need_owner = function () use ($mine) { if (!$mine) throw new RuntimeException('Só os técnicos dos dois times podem fazer isso.'); };
    $need_mod = function () use ($mod) { if (!$mod) throw new RuntimeException('Só a moderação pode fazer isso.'); };

    $fr = is_friendly($comp);
    if ($fr && in_array($act, ['propose', 'confirm', 'reject', 'change_ok', 'change_no', 'wo', 'extend'], true))
        throw new RuntimeException('Host manual não tem horário marcado nem WO: o administrador abre o jogo.');
    if (str_starts_with($act, 'f_')) return friendly_action($act, ['id' => $id] + $in);

    switch ($act) {
        case 'propose':
            $need_owner();
            if (!in_array($m['status'], ['pending', 'proposed', 'scheduled'], true)) throw new RuntimeException('Este jogo não pode mais ser marcado.');
            $t = strtotime(str_replace('T', ' ', (string)($in['when'] ?? '')));
            if (!$t || $t < time() + 5 * 60) throw new RuntimeException('Informe uma data e hora futuras.');
            $w = match_window($m);
            if ($t < $w['start'] || $t > $w['end'])
                throw new RuntimeException('Só dá para marcar dentro do prazo da rodada: ' . date('d/m/Y', $w['start']) . ' a ' . date('d/m/Y H:i', $w['end']) . '.');
            if ($pb = pending_before($m)) throw new RuntimeException(pending_before_msg($pb[0]));
            if ($o = schedule_clash($m, $t))
                throw new RuntimeException(schedule_clash_msg($o));
            if ($m['status'] === 'scheduled') {
                /* jogo já marcado: o horário combinado continua valendo até o adversário aceitar o novo */
                if ($st['phase'] !== 'wait') throw new RuntimeException('A sala do jogo já abriu: não dá mais para mudar o horário por aqui.');
                upd('matches', ['change_at' => date('Y-m-d H:i:00', $t), 'change_team' => $mine], 'id = ?', [$id]);
                logmsg($id, 'Pedido de mudança de horário: ' . fmt_dt(date('Y-m-d H:i:00', $t)) . ' (por ' . team($mine)['name'] . ')');
                return 'Pedido de mudança enviado. Até o adversário aceitar, continua valendo ' . fmt_dt($m['sched_at']) . '.';
            }
            upd('matches', ['sched_at' => date('Y-m-d H:i:00', $t), 'prop_team' => $mine, 'ok_home' => (int)($side === 'home'), 'ok_away' => (int)($side === 'away'),
                'status' => 'proposed'], 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            logmsg($id, 'Horário proposto: ' . fmt_dt(date('Y-m-d H:i:00', $t)));
            return 'Horário enviado. Agora o adversário precisa confirmar.';
        case 'confirm':
            $need_owner();
            if ($m['status'] !== 'proposed' || $m['prop_team'] == $mine) throw new RuntimeException('Não há horário do adversário para confirmar.');
            if ($pb = pending_before($m)) throw new RuntimeException(pending_before_msg($pb[0]));
            $w = match_window($m);
            if (ts($m['sched_at']) < $w['start'] || ts($m['sched_at']) > $w['end']) throw new RuntimeException('O horário proposto está fora do prazo da rodada. Proponham outro.');
            if ($o = schedule_clash($m, ts($m['sched_at'])))
                throw new RuntimeException('Enquanto isso marcaram outro jogo: ' . schedule_clash_msg($o) . ' Proponham outro horário.');
            upd('matches', ['ok_home' => 1, 'ok_away' => 1, 'status' => 'scheduled', 'change_at' => null, 'change_team' => null], 'id = ?', [$id]);
            logmsg($id, 'Horário confirmado pelos dois: ' . fmt_dt($m['sched_at']));
            return 'Jogo marcado! A sala do jogo abre aqui na hora marcada.';
        case 'change_ok':
            $need_owner();
            if ($m['status'] !== 'scheduled' || !$m['change_at'] || (int)$m['change_team'] === $mine) throw new RuntimeException('Não há pedido de mudança do adversário.');
            if ($st['phase'] !== 'wait') throw new RuntimeException('A sala do jogo já abriu: o horário não muda mais.');
            $t = ts($m['change_at']);
            $w = match_window($m);
            if ($t < time() + 5 * 60 || $t < $w['start'] || $t > $w['end']) throw new RuntimeException('O novo horário já passou ou está fora do prazo da rodada. Peçam outro.');
            if ($o = schedule_clash($m, $t))
                throw new RuntimeException(schedule_clash_msg($o) . ' Peçam outro horário.');
            upd('matches', ['sched_at' => $m['change_at'], 'change_at' => null, 'change_team' => null], 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            logmsg($id, 'Mudança de horário aceita: agora ' . fmt_dt($m['change_at']));
            return 'Horário mudado para ' . fmt_dt($m['change_at']) . '.';
        case 'change_no':
            $need_owner();
            upd('matches', ['change_at' => null, 'change_team' => null], 'id = ?', [$id]);
            logmsg($id, 'Pedido de mudança de horário ' . ((int)$m['change_team'] === $mine ? 'cancelado' : 'recusado') . ' por ' . team($mine)['name']);
            return 'Continua valendo ' . fmt_dt($m['sched_at']) . '.';
        case 'reject':
            $need_owner();
            upd('matches', ['status' => 'pending', 'sched_at' => null, 'prop_team' => null, 'ok_home' => 0, 'ok_away' => 0], 'id = ?', [$id]);
            logmsg($id, 'Horário recusado');
            return 'Horário recusado. Combinem outro.';
        case 'reschedule':
            if ($fr) {   /* amistoso: volta para "a iniciar" a qualquer momento (a partida em andamento vai até o fim) */
                $need_owner();
                if ($st['phase'] === 'live') throw new RuntimeException('A partida está em andamento: ela vai até o fim.');
            } elseif (!$mod) {
                $need_owner();
                if ($m['status'] !== 'scheduled') throw new RuntimeException('Só um jogo marcado pode ser remarcado.');
                if ($st['phase'] === 'live') throw new RuntimeException('A partida está em andamento: ela vai até o fim.');
                if ($st['phase'] === 'paused' && !$st['can_resched'])
                    throw new RuntimeException('O adversário caiu: ele tem ' . room_cfg('drop_wait_min', $comp) . ' minutos para voltar antes de poder remarcar.');
                if ($st['phase'] === 'room' && !$st['can_resched']) throw new RuntimeException('A sala já abriu; espere ' . $s['wo_after_min'] . ' minutos após o horário para remarcar.');
            }
            if ($m['kicked_off'] && $m['status'] === 'scheduled') {
                /* A partida começou: o mediador encerra no minuto em que parou e guarda essa parte (placar, estatísticas,
                 * prints); o jogo volta para "a marcar" quando o resultado parcial chegar (api/result.php). */
                upd('matches', ['interrupt_req' => 1], 'id = ?', [$id]);
                logmsg($id, 'Remarcação pedida com a partida pausada: o mediador encerra a partida no minuto em que parou');
                return 'Pedido enviado: o mediador encerra a partida no minuto em que parou e guarda o placar parcial. Em seguida o jogo volta para "a marcar".';
            }
            upd('matches', ['status' => 'pending', 'sched_at' => null, 'prop_team' => null, 'ok_home' => 0, 'ok_away' => 0, 'reschedules' => (int)$m['reschedules'] + 1,
                'change_at' => null, 'change_team' => null], 'id = ?', [$id]);
            if ($fr) { q('DELETE FROM presence WHERE match_id = ?', [$id]); logmsg($id, 'Host manual fechado pelo técnico'); return 'O jogo fechou. O administrador pode abrir o host de novo.'; }
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            logmsg($id, 'Jogo remarcado (volta para "a marcar")');
            return 'Jogo voltou para "a marcar". Combinem o novo horário.';
        case 'wo':
            $need_owner();
            if ($m['status'] !== 'scheduled' || !wo_team_ok($st, $mine))
                throw new RuntimeException($st['phase'] === 'paused'
                    ? 'O WO por desconexão só pode ser pedido ' . room_cfg('drop_wait_min', $comp) . ' minutos depois da queda, por quem ficou no jogo.'
                    : 'O WO só pode ser pedido por quem está na sala, ' . $s['wo_after_min'] . ' minutos após o horário, com o adversário ausente.');
            $g = (int)$s['wo_goals'];
            upd('matches', ['status' => 'wo', 'wo_team' => $mine, 'hg' => $side === 'home' ? $g : 0, 'ag' => $side === 'away' ? $g : 0, 'finished_at' => now()], 'id = ?', [$id]);
            logmsg($id, 'WO pedido por ' . team($mine)['name'] . ($st['phase'] === 'paused' ? ' (o adversário caiu durante a partida e não voltou)' : ''));
            return 'WO registrado. A moderação pode revisar.';
        case 'result':
            if (!$mod) { $need_owner(); if ($m['status'] !== 'scheduled') throw new RuntimeException('Resultado já enviado.'); }
            $r = ['hg' => $in['hg'] ?? '', 'ag' => $in['ag'] ?? '', 'hp' => $in['hp'] ?? '', 'ap' => $in['ap'] ?? '',
                  'events' => array_merge(parse_event_lines($in['ev_home'] ?? '', 'home'), parse_event_lines($in['ev_away'] ?? '', 'away'))];
            save_result($m, $r, $mod ? 'moderação' : 'enviado por ' . team($mine)['name']);
            foreach ($files['shots']['tmp_name'] ?? [] as $i => $tmp) if ($tmp) save_shot($id, $tmp, $files['shots']['name'][$i] ?? 'print');
            return 'Resultado enviado como preliminar.';
        case 'var':
            $need_owner();
            if ($m['status'] !== 'scheduled') throw new RuntimeException('O VAR é pedido durante a partida: o mediador salva a tática em uso na hora.');
            save_var($m, $mine, $mine == $m['home_id'] ? (int)$m['away_id'] : (int)$m['home_id'], (string)($in['note'] ?? ''), null, null);
            return 'VAR pedido: o mediador salva a tática do adversário em instantes e a moderação confere.';

        /* ----- moderação ----- */
        case 'mod_save':
            $need_mod();
            $row = ['status' => $in['status'] ?? $m['status'], 'notes' => trim((string)($in['notes'] ?? '')) ?: null];
            foreach (['hg', 'ag', 'hp', 'ap'] as $k) $row[$k] = ($in[$k] ?? '') === '' ? null : (int)$in[$k];
            $row['wo_team'] = $row['status'] === 'wo' ? (int)($in['wo_team'] ?? 0) ?: null : null;
            if (!empty($in['sched_at']) && is_admin()) $row['sched_at'] = date('Y-m-d H:i:00', strtotime(str_replace('T', ' ', $in['sched_at'])));
            if (in_array($row['status'], PLAYED, true) && ($row['hg'] === null || $row['ag'] === null)) throw new RuntimeException('Informe o placar.');
            if (in_array($row['status'], PLAYED, true) && !$m['finished_at']) $row['finished_at'] = now();
            if ($row['status'] === 'approved') { $row['approved_by'] = $u['id']; $row['approved_at'] = now(); }
            if ($row['status'] === 'scheduled') { $row['ok_home'] = 1; $row['ok_away'] = 1; }
            if ($row['status'] !== 'scheduled' || isset($row['sched_at'])) $row['quick_until'] = null;
            upd('matches', $row, 'id = ?', [$id]);
            logmsg($id, 'Moderação: ' . (STATUS[$row['status']] ?? $row['status']) . ($row['hg'] !== null ? " {$row['hg']} x {$row['ag']}" : ''));
            return 'Jogo atualizado.';
        case 'quick_open':
            /* O administrador abre o jogo agora, por 1 hora (times sem login no site que combinaram fora dele). O
             * mediador prepara o save e abre o host; passada 1 hora, fecha, jogado ou não (como um amistoso). */
            if (!is_admin()) throw new RuntimeException('Só o administrador abre um jogo na hora.');
            if (in_array($m['status'], PLAYED, true)) throw new RuntimeException('Este jogo já tem resultado.');
            $slots = (int)(cfg('mediator_slots') ?: 3);
            if (mediator_busy() >= $slots) throw new RuntimeException("As $slots salas do mediador estão ocupadas agora. Tente daqui a pouco.");
            $until = date('Y-m-d H:i:00', time() + 3600);
            $set = ['status' => 'scheduled', 'sched_at' => date('Y-m-d H:i:00'), 'ok_home' => 1, 'ok_away' => 1,
                    'quick_until' => $until, 'quick_key' => $m['quick_key'] ?: bin2hex(random_bytes(16)),
                    'interrupt_req' => 0, 'kicked_off' => null, 'live' => null];
            upd('matches', $set, 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            if (($sib = copa_sibling($m)) && !in_array($sib['status'], PLAYED, true)) upd('matches', $set, 'id = ?', [(int)$sib['id']]);
            logmsg($id, 'Administrador abriu o jogo agora, até ' . date('H:i', strtotime($until)));
            return 'Jogo aberto agora até ' . date('H:i', strtotime($until)) . '. O mediador prepara o jogo de rede (1 a 3 min) e fecha sozinho em 1 hora. O link do jogo (abaixo, em Moderação) é público: quem abre assiste ao vivo; para jogar, cada técnico entra com o login dele.';
        case 'end_here':
            if (!can_end_here($m)) throw new RuntimeException('Este jogo não é uma partida interrompida esperando a continuação.');
            if ($mod && !$mine) { finish_from_part($m, 'moderação'); return 'Partida encerrada com o placar parcial.'; }
            $need_owner();
            $ok = array_filter(explode(',', (string)$m['end_ok']));
            if (!in_array($side, $ok, true)) $ok[] = $side;
            if (in_array('home', $ok, true) && in_array('away', $ok, true)) {
                finish_from_part($m, 'os dois técnicos aceitaram terminar ali');
                return 'Os dois aceitaram: a partida terminou com o placar parcial e foi para a moderação.';
            }
            upd('matches', ['end_ok' => implode(',', $ok)], 'id = ?', [$id]);
            logmsg($id, team($mine)['name'] . " aceitou terminar a partida aos {$m['part_min']}' com o placar parcial");
            return 'Você aceitou terminar aqui. Falta o adversário aceitar; até lá vale a continuação.';
        case 'end_here_no':
            $need_owner();
            $ok = array_values(array_diff(array_filter(explode(',', (string)$m['end_ok'])), [$side]));
            upd('matches', ['end_ok' => $ok ? implode(',', $ok) : null], 'id = ?', [$id]);
            return 'Você retirou o aceite.';
        case 'live_resume':
            if (!is_admin()) throw new RuntimeException('Só o administrador faz isso.');
            return resume_from_live($m, 'administrador: o host caiu');
        case 'quick_cancel':
            /* Cancelar o jogo aberto agora pelo administrador: volta para "a marcar" como estava antes; o mediador vê que o
             * jogo saiu da sala e fecha o host (uma partida começada é descartada: nada vai para a súmula). */
            if (!is_admin()) throw new RuntimeException('Só o administrador cancela um jogo aberto por ele.');
            if (empty($m['quick_until']) || $m['status'] !== 'scheduled') throw new RuntimeException('Este jogo não está aberto pelo administrador.');
            $back = ['status' => 'pending', 'sched_at' => null, 'ok_home' => 0, 'ok_away' => 0, 'prop_team' => null, 'quick_until' => null,
                     'interrupt_req' => 0, 'kicked_off' => null, 'live' => null];
            upd('matches', $back, 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            if (($sib = copa_sibling($m)) && $sib['status'] === 'scheduled') { upd('matches', $back, 'id = ?', [(int)$sib['id']]); q('DELETE FROM presence WHERE match_id = ?', [(int)$sib['id']]); }
            @unlink(__DIR__ . '/../data/aovivo/' . $id . '.json');
            logmsg($id, 'Administrador cancelou o jogo aberto agora: volta para "a marcar"' . ($m['kicked_off'] ? ' (a partida começada foi descartada)' : ''));
            return 'Jogo cancelado: voltou para "a marcar" e o mediador fecha o host em instantes.';
        case 'extend':
            if (!is_admin()) throw new RuntimeException('Só o administrador dá mais prazo a um jogo.');
            $d = trim((string)($in['until'] ?? ''));
            if ($d === '') {
                upd('matches', ['deadline_until' => null], 'id = ?', [$id]);
                logmsg($id, 'Moderação: prazo do jogo volta a ser o da rodada');
                return 'Prazo do jogo voltou ao da rodada.';
            }
            $t = strtotime($d . ' 23:59:00');
            if (!$t) throw new RuntimeException('Data inválida.');
            upd('matches', ['deadline_until' => date('Y-m-d H:i:00', $t)], 'id = ?', [$id]);
            logmsg($id, 'Moderação: prazo do jogo prorrogado até ' . date('d/m/Y', $t));
            return 'Prazo prorrogado até ' . date('d/m/Y', $t) . '. Os dois times só marcam a rodada seguinte depois de jogar esta.';
        case 'approve':
            $need_mod();
            if ($m['hg'] === null) throw new RuntimeException('Sem placar para aprovar.');
            upd('matches', ['status' => $m['status'] === 'wo' ? 'wo' : 'approved', 'approved_by' => $u['id'], 'approved_at' => now()], 'id = ?', [$id]);
            logmsg($id, 'Resultado aprovado');
            return 'Resultado aprovado.';
        case 'add_event':
            $need_mod();
            $tid = (int)($in['team'] ?? 0);
            $type = (string)($in['type'] ?? '');
            if (!in_array($tid, [(int)$m['home_id'], (int)$m['away_id']], true) || !isset(EVENT_TYPES[$type]) || trim($in['player'] ?? '') === '')
                throw new RuntimeException('Preencha time, jogador e tipo.');
            if ($type === 'injury_out') throw new RuntimeException('A liga não considera lesões: não há lesão em rodadas.');
            ins('events', ['match_id' => $id, 'team_id' => $tid, 'player' => mb_substr(trim($in['player']), 0, 100), 'type' => $type,
                'minute' => ($in['minute'] ?? '') === '' ? null : (int)$in['minute'], 'info' => mb_substr(trim($in['info'] ?? ''), 0, 200)]);
            logmsg($id, 'Evento adicionado: ' . EVENT_TYPES[$type] . ' ' . trim($in['player']));
            return 'Evento adicionado.';
        case 'del_event':
            $need_mod();
            q('DELETE FROM events WHERE id = ? AND match_id = ?', [(int)($in['eid'] ?? 0), $id]);
            logmsg($id, 'Evento removido');
            return 'Evento removido.';
        case 'del_shot':
            $need_mod();
            $sh = one('SELECT * FROM shots WHERE id = ? AND match_id = ?', [(int)($in['sid'] ?? 0), $id]);
            if ($sh) { @unlink(__DIR__ . '/../' . $sh['file']); q('DELETE FROM shots WHERE id = ?', [$sh['id']]); }
            return 'Print removido.';
        case 'add_shots':
            $need_mod();
            foreach ($files['shots']['tmp_name'] ?? [] as $i => $tmp) if ($tmp) save_shot($id, $tmp, $files['shots']['name'][$i] ?? 'print');
            return 'Prints adicionados.';
    }
    throw new RuntimeException('Ação desconhecida.');
}

/* As estatísticas completas de um jogo (do mediador, api/stats.php, ou lidas dos prints, admin/ocr.php):
 * {teams: {home, away}, players: [{side, name, ...}], lines: [[minuto, evento, texto]], offset?, to?}. Devolve quantos
 * jogadores entraram. */
function save_stats(array $m, array $in): int
{
    /* Jogo em partes (interrompido por desconexão e remarcado): offset = minutos já jogados antes desta parte. Cada parte
     * fica guardada à parte; a página do jogo mostra uma por uma, com os minutos da súmula (offset + minuto). */
    $off = max(0, (int)($in['offset'] ?? 0));
    $part = $off + 1;
    $old = one('SELECT data FROM match_stats WHERE match_id = ?', [$m['id']]);
    $data = $old ? (json_decode($old['data'], true) ?: []) : [];
    if (!isset($data['parts'])) $data = ['parts' => $data ? ['0' => $data] : []];   /* formato antigo: uma parte só */
    if ($off === 0) $data['parts'] = [];
    $data['parts'][(string)$off] = ['teams' => $in['teams'] ?? [], 'lines' => $in['lines'] ?? [], 'to' => (int)($in['to'] ?? 0) ?: null];
    ksort($data['parts'], SORT_NUMERIC);
    db()->beginTransaction();
    q('DELETE FROM match_stats WHERE match_id = ?', [$m['id']]);
    if ($off === 0) q('DELETE FROM match_players WHERE match_id = ?', [$m['id']]);
    else q('DELETE FROM match_players WHERE match_id = ? AND part = ?', [$m['id'], $part]);
    ins('match_stats', ['match_id' => $m['id'], 'created' => now(), 'data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
    $n = 0;
    foreach ($in['players'] ?? [] as $p) {
        $tid = ($p['side'] ?? '') === 'home' ? (int)$m['home_id'] : (($p['side'] ?? '') === 'away' ? (int)$m['away_id'] : 0);
        if (!$tid || trim((string)($p['name'] ?? '')) === '') continue;
        ins('match_players', ['match_id' => $m['id'], 'team_id' => $tid, 'player' => mb_substr(trim($p['name']), 0, 100), 'part' => $part,
            'rating' => isset($p['rating']) ? (int)$p['rating'] : null, 'goals' => (int)($p['goals'] ?? 0), 'assists' => (int)($p['assists'] ?? 0),
            'yellow' => (int)($p['yellow'] ?? 0), 'red' => (int)($p['red'] ?? 0), 'fouls' => (int)($p['fouls'] ?? 0),
            'data' => json_encode($p, JSON_UNESCAPED_UNICODE)]);
        $n++;
    }
    db()->commit();
    return $n;
}

/* O link público de um jogo (a página dele, com a tela ao vivo). Para entrar e jogar, cada técnico usa o login dele. */
function quick_url(array $m): string
{
    $https = ($_SERVER['HTTPS'] ?? '') && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_url() . 'jogo.php?id=' . (int)$m['id'];
}
