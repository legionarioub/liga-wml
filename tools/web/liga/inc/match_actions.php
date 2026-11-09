<?php
/* Ações sobre um jogo: marcar, confirmar, WO, remarcar, resultado, VAR e moderação.
 * Usado pela página do jogo e pela API do cliente. */

declare(strict_types=1);

require_once __DIR__ . '/league.php';

const EVENT_TYPES = [
    'goal' => '⚽ Gol', 'pen' => '⚽ Gol de pênalti', 'own' => '⚽ Gol contra', 'assist' => '👟 Assistência',
    'yellow' => '🟨 Amarelo', 'red' => '🟥 Vermelho', 'injury' => '🚑 Lesão', 'suspend' => '⛔ Suspensão (moderação)',
    'injury_out' => '🚑 Lesão em rodadas (moderação)', 'clear' => '✅ Liberar (tira suspensão e lesão)',
];

function upload_dir(string $kind, int $match): string
{
    $d = __DIR__ . "/../uploads/$kind/$match";
    if (!is_dir($d)) mkdir($d, 0775, true);
    return $d;
}

/* Guarda um print (PNG/JPEG/WebP) da partida. Devolve o caminho público. */
function save_shot(int $match, string $tmp, string $label): string
{
    $info = @getimagesize($tmp);
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) throw new RuntimeException('O print precisa ser PNG, JPEG ou WebP.');
    if (filesize($tmp) > 8 * 1024 * 1024) throw new RuntimeException('Print maior que 8 MB.');
    $name = sprintf('%s-%s.%s', date('His'), substr(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $label) ?: 'print')), 0, 40), $ext);
    $dst = upload_dir('shots', $match) . '/' . $name;
    if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dst) : rename($tmp, $dst))) throw new RuntimeException('Falha ao salvar o print.');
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
    db()->beginTransaction();
    upd('matches', ['hg' => $hg, 'ag' => $ag, 'hp' => $pen('hp'), 'ap' => $pen('ap'), 'status' => 'preliminary', 'finished_at' => now(),
        'wo_team' => null, 'report' => json_encode($r['report'] ?? null, JSON_UNESCAPED_UNICODE)], 'id = ?', [$m['id']]);
    if (isset($r['events'])) {
        q("DELETE FROM events WHERE match_id = ? AND type NOT IN ('suspend','injury_out','clear')", [$m['id']]);
        foreach ($r['events'] as $e) {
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
    db()->commit();
    logmsg((int)$m['id'], "Resultado preliminar $hg x $ag ($source)");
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

    switch ($act) {
        case 'propose':
            $need_owner();
            if (!in_array($m['status'], ['pending', 'proposed', 'scheduled'], true)) throw new RuntimeException('Este jogo não pode mais ser marcado.');
            $t = strtotime(str_replace('T', ' ', (string)($in['when'] ?? '')));
            if (!$t || $t < time() + 5 * 60) throw new RuntimeException('Informe uma data e hora futuras.');
            upd('matches', ['sched_at' => date('Y-m-d H:i:00', $t), 'prop_team' => $mine, 'ok_home' => (int)($side === 'home'), 'ok_away' => (int)($side === 'away'),
                'status' => 'proposed'], 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            logmsg($id, 'Horário proposto: ' . fmt_dt(date('Y-m-d H:i:00', $t)));
            return 'Horário enviado. Agora o adversário precisa confirmar.';
        case 'confirm':
            $need_owner();
            if ($m['status'] !== 'proposed' || $m['prop_team'] == $mine) throw new RuntimeException('Não há horário do adversário para confirmar.');
            upd('matches', ['ok_home' => 1, 'ok_away' => 1, 'status' => 'scheduled'], 'id = ?', [$id]);
            logmsg($id, 'Horário confirmado pelos dois: ' . fmt_dt($m['sched_at']));
            return 'Jogo marcado! Ele abre aqui ' . $s['open_before_min'] . ' minutos antes.';
        case 'reject':
            $need_owner();
            upd('matches', ['status' => 'pending', 'sched_at' => null, 'prop_team' => null, 'ok_home' => 0, 'ok_away' => 0], 'id = ?', [$id]);
            logmsg($id, 'Horário recusado');
            return 'Horário recusado. Combinem outro.';
        case 'reschedule':
            if (!$mod) {
                $need_owner();
                if ($m['status'] !== 'scheduled') throw new RuntimeException('Só um jogo marcado pode ser remarcado.');
                if ($st['open'] && time() < $st['wo_at']) throw new RuntimeException('A sala já abriu; espere ' . $s['wo_after_min'] . ' minutos após o horário para remarcar.');
            }
            upd('matches', ['status' => 'pending', 'sched_at' => null, 'prop_team' => null, 'ok_home' => 0, 'ok_away' => 0, 'reschedules' => (int)$m['reschedules'] + 1], 'id = ?', [$id]);
            q('DELETE FROM presence WHERE match_id = ?', [$id]);
            logmsg($id, 'Jogo remarcado (volta para "a marcar")');
            return 'Jogo voltou para "a marcar". Combinem o novo horário.';
        case 'wo':
            $need_owner();
            if (!$st['can_wo'] || !isset($st['present'][$mine])) throw new RuntimeException('O WO só pode ser pedido por quem está na sala, ' . $s['wo_after_min'] . ' minutos após o horário, com o adversário ausente.');
            $g = (int)$s['wo_goals'];
            upd('matches', ['status' => 'wo', 'wo_team' => $mine, 'hg' => $side === 'home' ? $g : 0, 'ag' => $side === 'away' ? $g : 0, 'finished_at' => now()], 'id = ?', [$id]);
            logmsg($id, 'WO pedido por ' . team($mine)['name']);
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
            $tmp = $files['tactic']['tmp_name'] ?? null;
            save_var($m, $mine, $mine == $m['home_id'] ? (int)$m['away_id'] : (int)$m['home_id'], (string)($in['note'] ?? ''), $tmp ?: null, $files['tactic']['name'] ?? null);
            return 'VAR pedido. A moderação vai analisar.';

        /* ----- moderação ----- */
        case 'mod_save':
            $need_mod();
            $row = ['status' => $in['status'] ?? $m['status'], 'notes' => trim((string)($in['notes'] ?? '')) ?: null];
            foreach (['hg', 'ag', 'hp', 'ap'] as $k) $row[$k] = ($in[$k] ?? '') === '' ? null : (int)$in[$k];
            $row['wo_team'] = $row['status'] === 'wo' ? (int)($in['wo_team'] ?? 0) ?: null : null;
            if (!empty($in['sched_at'])) $row['sched_at'] = date('Y-m-d H:i:00', strtotime(str_replace('T', ' ', $in['sched_at'])));
            if (in_array($row['status'], PLAYED, true) && ($row['hg'] === null || $row['ag'] === null)) throw new RuntimeException('Informe o placar.');
            if (in_array($row['status'], PLAYED, true) && !$m['finished_at']) $row['finished_at'] = now();
            if ($row['status'] === 'approved') { $row['approved_by'] = $u['id']; $row['approved_at'] = now(); }
            if ($row['status'] === 'scheduled') { $row['ok_home'] = 1; $row['ok_away'] = 1; }
            upd('matches', $row, 'id = ?', [$id]);
            logmsg($id, 'Moderação: ' . (STATUS[$row['status']] ?? $row['status']) . ($row['hg'] !== null ? " {$row['hg']} x {$row['ag']}" : ''));
            return 'Jogo atualizado.';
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
