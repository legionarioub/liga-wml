<?php
/* Amistosos: fora da liga, não contam para nada (classificação, estatísticas da temporada, suspensões, ranking).
 * Um técnico desafia outro; aceito, os dois jogos (ida e volta, no mesmo save, como na copa) ficam "a iniciar" e
 * qualquer um dos dois clica em Iniciar quando quiser: o jogo abre na hora no mediador e os dois são avisados no site.
 * Ficam numa competição escondida por temporada ("Amistosos", formato amistoso), com uma rodada só, sem prazo. */

declare(strict_types=1);

function is_friendly(?array $comp): bool { return ($comp['format'] ?? '') === 'amistoso'; }

/* Depois de iniciado, o amistoso tem 1 hora para ser jogado (ida e volta) e terminar; aí o mediador fecha o jogo. */
const FRIENDLY_MIN = 60;

/* A competição dos amistosos da temporada em andamento (criada na primeira vez). */
function friendly_comp(bool $create = true): ?array
{
    $season = current_season();
    $sid = (int)($season['id'] ?? 0);
    $c = one("SELECT * FROM comps WHERE format = 'amistoso' AND " . ($sid ? 'season_id = ?' : 'season_id IS NULL') . ' ORDER BY id DESC LIMIT 1', $sid ? [$sid] : []);
    if ($c || !$create) return $c;
    $id = ins('comps', ['name' => 'Host Manual', 'slug' => 'amistosos-' . ($sid ?: 0) . '-' . substr(md5((string)microtime(true)), 0, 4), 'format' => 'amistoso',
        'settings' => json_encode(['interval_days' => 7, 'start' => date('Y-m-d')]), 'status' => 'active', 'created' => now(), 'season_id' => $sid ?: null]);
    ins('rounds', ['comp_id' => $id, 'num' => 1, 'title' => 'Host Manual', 'stage' => 'friendly', 'starts' => '2000-01-01 00:00:00', 'ends' => '2099-12-31 23:59:00']);
    return one('SELECT * FROM comps WHERE id = ?', [$id]);
}

/* Os dois jogos (ida e volta) de um amistoso. */
function friendly_legs(array $m): array
{
    return all('SELECT * FROM matches WHERE comp_id = ? AND tie = ? ORDER BY leg, id', [$m['comp_id'], $m['tie']]);
}

/* Quantos jogos estão ocupando o mediador agora (um confronto de ida e volta conta 1). */
function mediator_busy(): int
{
    $n = 0;
    $seen = [];
    foreach (all("SELECT * FROM matches WHERE status = 'scheduled' AND sched_at IS NOT NULL") as $m) {
        $at = ts($m['sched_at']);
        if (time() < $at - room_cfg('host_lead_min') * 60) continue;
        $comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
        $st = match_state($m, $comp);
        if ($m['kicked_off'] ? time() > $at + 4 * 3600 : time() > $st['deadline']) continue;
        $k = $m['tie'] ? $m['comp_id'] . '-' . $m['tie'] : 'm' . $m['id'];
        if (!isset($seen[$k])) { $seen[$k] = 1; $n++; }
    }
    return $n;
}

/* ---------- Táticas do amistoso: além das cadastradas pela liga, cada técnico pode mandar até 2 táticas suas só para
 * aquele amistoso. Ficam em tactics com friendly_tie = "comp-tie" (fora da lista oficial, nunca vão a jogo oficial) e são
 * apagadas quando o amistoso acaba. ---------- */
const FRIENDLY_TACTICS = 2;
function friendly_tie_key(array $m): string { return $m['comp_id'] . '-' . $m['tie']; }
function friendly_tactics(array $m, ?int $team = null): array
{
    return all('SELECT * FROM tactics WHERE friendly_tie = ?' . ($team ? ' AND team_id = ' . (int)$team : '') . ' ORDER BY team_id, id', [friendly_tie_key($m)]);
}
function friendly_tactic_add(array $m, int $team, string $tmp, string $orig): string
{
    $size = (int)@filesize($tmp);
    $head = is_file($tmp) ? (string)file_get_contents($tmp, false, null, 0, 4) : '';
    /* uma tática do CM 01/02: .tct, poucos KB, começa com 5e ec 98 00 (Formation::save_to_disk 0x5b6900) */
    if (!preg_match('/\.tct$/i', $orig) || $size < 100 || $size > 65536 || $head !== "\x5e\xec\x98\x00") throw new RuntimeException('Envie uma tática do CM 01/02 (arquivo .tct).');
    if (count(friendly_tactics($m, $team)) >= FRIENDLY_TACTICS) throw new RuntimeException('Cada time pode mandar até ' . FRIENDLY_TACTICS . ' táticas para o amistoso. Apague uma para mandar outra.');
    $name = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '', preg_replace('/\.tct$/i', '', basename($orig)))), 0, 50) ?: 'tatica';
    $dir = __DIR__ . '/../data/tactics/amistosos';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $file = 'amistosos/' . friendly_tie_key($m) . '-' . $team . '-' . substr(md5($name . microtime()), 0, 6) . '.tct';
    if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, __DIR__ . '/../data/tactics/' . $file) : copy($tmp, __DIR__ . '/../data/tactics/' . $file)))
        throw new RuntimeException('Falha ao salvar a tática.');
    ins('tactics', ['team_id' => $team, 'name' => $name . ' (amistoso)', 'file' => $file, 'size' => $size, 'created' => now(), 'friendly_tie' => friendly_tie_key($m)]);
    logmsg((int)$m['id'], 'Amistoso: ' . (team($team)['name'] ?? '') . ' mandou a tática ' . $name);
    return "Tática \"$name\" enviada para o amistoso.";
}
/* amistoso que acabou (os dois jogos jogados, ou cancelado): as táticas dele somem */
function friendly_tactics_cleanup(): void
{
    foreach (all('SELECT DISTINCT friendly_tie FROM tactics WHERE friendly_tie IS NOT NULL') as $r) {
        [$cid, $tie] = explode('-', $r['friendly_tie'], 2) + [1 => ''];
        $open = (int)val("SELECT COUNT(*) FROM matches WHERE comp_id = ? AND tie = ? AND status NOT IN ('preliminary','approved','wo','cancelled')", [(int)$cid, $tie]);
        if ($open) continue;
        foreach (all('SELECT * FROM tactics WHERE friendly_tie = ?', [$r['friendly_tie']]) as $t) @unlink(__DIR__ . '/../data/tactics/' . $t['file']);
        q('DELETE FROM tactics WHERE friendly_tie = ?', [$r['friendly_tie']]);
    }
}

/* Amistoso iniciado há mais de 1 hora sem terminar (ninguém jogou, ou não deu tempo): o mediador já fechou o jogo;
 * o que ficou sem resultado volta para "a iniciar". */
function friendly_expire(): void
{
    friendly_tactics_cleanup();
    $fc = friendly_comp(false);
    if (!$fc) return;
    foreach (all("SELECT * FROM matches WHERE comp_id = ? AND status = 'scheduled' AND sched_at IS NOT NULL", [$fc['id']]) as $m) {
        if (time() <= ts($m['sched_at']) + FRIENDLY_MIN * 60) continue;
        upd('matches', ['status' => 'pending', 'sched_at' => null, 'ok_home' => 0, 'ok_away' => 0, 'kicked_off' => null, 'live' => null, 'interrupt_req' => 0], 'id = ?', [$m['id']]);
        q('DELETE FROM presence WHERE match_id = ?', [$m['id']]);
        logmsg((int)$m['id'], 'Passou 1 hora do início sem terminar: o host fechou'
            . ($m['kicked_off'] ? ' (a partida tinha começado e não terminou a tempo)' : ''));
    }
}

/* ---------- Host Manual: o administrador escolhe o time da casa e o de fora e abre o host na hora, um jogo só. As
 * regras são as dos amistosos de antes: 1 hora para jogar, não conta para nada, prints (se ligados), as táticas
 * cadastradas dos dois times, entrar no jogo com o login do time. ---------- */
/* $two: ida e volta no mesmo save (como na copa): o $home joga em casa a ida, o $away em casa a volta. */
function host_manual_open(int $home, int $away, bool $two = false): int
{
    require_login();
    if (!can_host()) throw new RuntimeException('Só o administrador ou o login do host abre jogos do Host Manual.');
    if (!$home || !$away || $home === $away || !team($home) || !team($away)) throw new RuntimeException('Escolha dois times diferentes.');
    $slots = (int)(cfg('mediator_slots') ?: 3);
    if (mediator_busy() >= $slots) throw new RuntimeException("As $slots salas do mediador estão ocupadas agora (jogos da liga ou outros hosts). Tente daqui a pouco.");
    $fc = friendly_comp();
    if (one("SELECT id FROM matches WHERE comp_id = ? AND status = 'scheduled' AND (home_id IN (?, ?) OR away_id IN (?, ?))", [$fc['id'], $home, $away, $home, $away]))
        throw new RuntimeException('Um desses times já está num host aberto agora.');
    $rid = (int)val('SELECT id FROM rounds WHERE comp_id = ? ORDER BY num LIMIT 1', [$fc['id']]);
    $n = (int)val('SELECT COUNT(DISTINCT tie) FROM matches WHERE comp_id = ?', [$fc['id']]) + 1;
    $tie = 'H' . $n . '-' . substr(md5((string)microtime(true)), 0, 4);
    $row = ['comp_id' => $fc['id'], 'round_id' => $rid, 'tie' => $tie, 'status' => 'scheduled', 'sched_at' => date('Y-m-d H:i:00'),
            'ok_home' => 1, 'ok_away' => 1, 'interrupt_req' => 0];
    $id = ins('matches', $row + ['num' => $n . 'H', 'home_id' => $home, 'away_id' => $away, 'leg' => 1]);
    if ($two) $id2 = ins('matches', $row + ['num' => $n . 'V', 'home_id' => $away, 'away_id' => $home, 'leg' => 2]);
    logmsg($id, 'Host manual aberto por ' . (me()['name'] ?? 'admin') . ': ' . team($home)['name'] . ' x ' . team($away)['name']
        . ($two ? ' (ida; a volta, ' . team($away)['name'] . ' x ' . team($home)['name'] . ', no mesmo save logo depois)' : ''));
    if ($two) logmsg($id2, 'Host manual (volta) aberto junto com a ida');
    return $id;
}

/* Admin: abre de novo um host manual que fechou sem terminar, ou cancela um. */
function host_manual_action(string $act, int $id): string
{
    require_login();
    if (!can_host()) throw new RuntimeException('Só o administrador ou o login do host abre jogos do Host Manual.');
    $m = one('SELECT * FROM matches WHERE id = ?', [$id]);
    $fc = $m ? one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]) : null;
    if (!$m || !is_friendly($fc)) throw new RuntimeException('Jogo não encontrado.');
    if ($act === 'h_reopen') {
        if (!in_array($m['status'], ['pending', 'challenge'], true)) throw new RuntimeException('Este jogo não está fechado para abrir de novo.');
        $slots = (int)(cfg('mediator_slots') ?: 3);
        if (mediator_busy() >= $slots) throw new RuntimeException("As $slots salas do mediador estão ocupadas agora. Tente daqui a pouco.");
        /* ida e volta: os jogos ainda sem resultado abrem juntos */
        foreach ($m['tie'] ? friendly_legs($m) : [$m] as $l) {
            if (!in_array($l['status'], ['pending', 'challenge'], true)) continue;
            upd('matches', ['status' => 'scheduled', 'sched_at' => date('Y-m-d H:i:00'), 'ok_home' => 1, 'ok_away' => 1, 'interrupt_req' => 0, 'kicked_off' => null, 'live' => null], 'id = ?', [(int)$l['id']]);
            q('DELETE FROM presence WHERE match_id = ?', [(int)$l['id']]);
        }
        logmsg($id, 'Host manual aberto de novo por ' . (me()['name'] ?? 'admin'));
        return 'Host aberto de novo: o mediador abre o jogo em instantes (1 hora para jogar).';
    }
    if ($act === 'h_cancel') {
        if (in_array($m['status'], PLAYED, true) || $m['status'] === 'cancelled') throw new RuntimeException('Este jogo já terminou.');
        foreach ($m['tie'] ? friendly_legs($m) : [$m] as $l) {
            if (in_array($l['status'], PLAYED, true) || $l['status'] === 'cancelled') continue;
            upd('matches', ['status' => 'cancelled', 'sched_at' => null, 'live' => null], 'id = ?', [(int)$l['id']]);
            q('DELETE FROM presence WHERE match_id = ?', [(int)$l['id']]);
        }
        logmsg($id, 'Host manual cancelado por ' . (me()['name'] ?? 'admin') . ($m['kicked_off'] ? ' (a partida tinha começado)' : ''));
        return 'Jogo cancelado: o mediador fecha o host.';
    }
    throw new RuntimeException('Ação desconhecida.');
}

/* Técnico (com WhatsApp) de um time. */
function team_coach(int $team): ?array
{
    return one('SELECT name, phone FROM users WHERE team_id = ? ORDER BY phone IS NULL, id LIMIT 1', [$team]);
}

function wa_link(?array $coach, string $text): string
{
    $n = preg_replace('/\D/', '', (string)($coach['phone'] ?? ''));
    return $n ? 'https://wa.me/' . $n . '?text=' . rawurlencode($text) : '';
}

/* Ações dos amistosos (host-manual.php e jogo.php). Devolve a mensagem para o técnico. */
function friendly_action(string $act, array $in): string
{
    require_login();
    $mine = my_team();
    if (!$mine) throw new RuntimeException('Sua conta não está ligada a um time.');
    if ($act === 'f_challenge') {
        $to = (int)($in['team'] ?? 0);
        if (!$to || $to === $mine || !team($to)) throw new RuntimeException('Escolha o adversário.');
        $fc = friendly_comp();
        if (one("SELECT id FROM matches WHERE comp_id = ? AND status IN ('challenge','pending','proposed','scheduled')
                 AND ((home_id = ? AND away_id = ?) OR (home_id = ? AND away_id = ?))", [$fc['id'], $mine, $to, $to, $mine]))
            throw new RuntimeException('Vocês já têm um amistoso em aberto. Joguem ou cancelem esse antes.');
        $rid = (int)val('SELECT id FROM rounds WHERE comp_id = ? ORDER BY num LIMIT 1', [$fc['id']]);
        $n = (int)val('SELECT COUNT(DISTINCT tie) FROM matches WHERE comp_id = ?', [$fc['id']]) + 1;
        $tie = 'A' . $n . '-' . substr(md5((string)microtime(true)), 0, 4);
        db()->beginTransaction();
        $id = ins('matches', ['comp_id' => $fc['id'], 'round_id' => $rid, 'num' => $n . 'A', 'home_id' => $mine, 'away_id' => $to, 'leg' => 1, 'tie' => $tie,
            'status' => 'challenge', 'prop_team' => $mine]);
        ins('matches', ['comp_id' => $fc['id'], 'round_id' => $rid, 'num' => $n . 'B', 'home_id' => $to, 'away_id' => $mine, 'leg' => 2, 'tie' => $tie,
            'status' => 'challenge', 'prop_team' => $mine]);
        db()->commit();
        logmsg($id, 'Amistoso: ' . team($mine)['name'] . ' desafiou ' . team($to)['name']);
        return 'Desafio enviado para ' . team($to)['name'] . '. Agora é com ele aceitar.';
    }
    $m = one('SELECT * FROM matches WHERE id = ?', [(int)($in['id'] ?? 0)]);
    $fc = $m ? one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]) : null;
    if (!$m || !is_friendly($fc)) throw new RuntimeException('Amistoso não encontrado.');
    if (!in_array($mine, [(int)$m['home_id'], (int)$m['away_id']], true) && !is_mod()) throw new RuntimeException('Esse amistoso não é do seu time.');
    $legs = friendly_legs($m);
    $open = array_values(array_filter($legs, fn($l) => !in_array($l['status'], PLAYED, true) && $l['status'] !== 'cancelled'));
    $first = $open[0] ?? null;
    $set = function (array $row) use ($open) { foreach ($open as $l) upd('matches', $row, 'id = ?', [$l['id']]); };
    switch ($act) {
        case 'f_tct_add':
            if (!$first || !in_array($first['status'], ['challenge', 'pending'], true)) throw new RuntimeException('As táticas do amistoso são enviadas antes de iniciar.');
            $f = $_FILES['tactic'] ?? null;
            if (!$f || !is_file((string)$f['tmp_name'])) throw new RuntimeException('Escolha o arquivo da tática (.tct).');
            return friendly_tactic_add($first, $mine, (string)$f['tmp_name'], (string)$f['name']);
        case 'f_tct_del':
            $t = one('SELECT * FROM tactics WHERE id = ? AND friendly_tie = ? AND team_id = ?', [(int)($in['tid'] ?? 0), friendly_tie_key($m), $mine]);
            if (!$t) throw new RuntimeException('Tática não encontrada.');
            @unlink(__DIR__ . '/../data/tactics/' . $t['file']);
            q('DELETE FROM tactics WHERE id = ?', [$t['id']]);
            return 'Tática apagada.';
        case 'f_accept':
            if ($m['status'] !== 'challenge' || (int)$m['prop_team'] === $mine) throw new RuntimeException('Não há desafio para aceitar.');
            $set(['status' => 'pending', 'prop_team' => null]);
            logmsg((int)$m['id'], 'Amistoso aceito por ' . team($mine)['name']);
            return 'Desafio aceito! Quando os dois estiverem prontos, qualquer um clica em Iniciar.';
        case 'f_cancel':
            if (!$first || $first['status'] === 'scheduled' && $first['kicked_off']) throw new RuntimeException('A partida já começou: ela vai até o fim.');
            $set(['status' => 'cancelled', 'sched_at' => null]);
            foreach ($open as $l) q('DELETE FROM presence WHERE match_id = ?', [$l['id']]);
            logmsg((int)$m['id'], 'Amistoso ' . ($m['status'] === 'challenge' ? ((int)$m['prop_team'] === $mine ? 'cancelado' : 'recusado') : 'cancelado') . ' por ' . team($mine)['name']);
            return $m['status'] === 'challenge' && (int)$m['prop_team'] !== $mine ? 'Desafio recusado.' : 'Amistoso cancelado.';
        case 'f_start':
            if (!$first || $first['status'] !== 'pending') throw new RuntimeException($first && $first['status'] === 'scheduled' ? 'O amistoso já está aberto.' : 'Este amistoso não pode ser iniciado.');
            $slots = (int)(cfg('mediator_slots') ?: 3);
            if (mediator_busy() >= $slots) throw new RuntimeException("As $slots salas do mediador estão ocupadas agora (jogos da liga ou outros amistosos). Tente daqui a pouco.");
            $set(['status' => 'scheduled', 'sched_at' => date('Y-m-d H:i:00'), 'ok_home' => 1, 'ok_away' => 1, 'prop_team' => $mine, 'interrupt_req' => 0]);
            foreach ($open as $l) q('DELETE FROM presence WHERE match_id = ?', [$l['id']]);
            logmsg((int)$first['id'], 'Amistoso iniciado por ' . team($mine)['name'] . ': o mediador abre o jogo agora');
            return 'Amistoso iniciado! O jogo abre em instantes e fica aberto por ' . FRIENDLY_MIN . ' minutos; o adversário vê o aviso no site. Avise também no WhatsApp.';
    }
    throw new RuntimeException('Ação desconhecida.');
}

/* Avisos para o técnico logado (no topo de todas as páginas): desafio recebido, amistoso aberto para entrar. */
function friendly_alerts(): array
{
    $t = my_team();
    $fc = $t ? friendly_comp(false) : null;
    if (!$fc) return [];
    $out = [];
    foreach (all("SELECT * FROM matches WHERE comp_id = ? AND leg = 1 AND (home_id = ? OR away_id = ?) AND status IN ('challenge','scheduled')", [$fc['id'], $t, $t]) as $m) {
        $opp = team((int)$m['home_id'] === $t ? (int)$m['away_id'] : (int)$m['home_id'])['name'] ?? '';
        if ($m['status'] === 'challenge' && (int)$m['prop_team'] !== $t) $out[] = ['host-manual.php', "🤝 $opp te desafiou para um amistoso. Aceitar?"];
        if ($m['status'] === 'scheduled') {
            $st = match_state($m, $fc);
            if (in_array($st['phase'], ['wait', 'room', 'live', 'paused'], true))
                $out[] = ['jogo.php?id=' . (int)$m['id'] . '#sala', $st['phase'] === 'room' || $st['phase'] === 'wait'
                    ? (room_ready($m) ? "⚽ Host manual contra $opp aberto: entre agora!" : "⏳ Host manual contra $opp: o servidor está preparando o jogo (1 a 3 min)")
                    : "⚽ Host manual contra $opp em andamento"];
        }
    }
    return $out;
}

/* Prints dos amistosos: o administrador escolhe se o mediador tira, guarda e mostra (kv friendly_prints, padrão sim). */
function friendly_prints_on(): bool { return (kv_get('friendly_prints') ?? '1') === '1'; }
