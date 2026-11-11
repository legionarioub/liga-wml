<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_admin();

/* Lê um evento do Copa Fácil (base pública em firebase-database.b-cdn.net) no mesmo formato do arquivo local. */
function copafacil_fetch(string $event): array
{
    $event = preg_replace('#^.*/events/#', '', trim($event));
    if (!preg_match('/^-?[A-Za-z0-9_-]{3,40}$/', $event)) throw new RuntimeException('Código de evento inválido (ex.: -jl4s8).');
    $get = function (string $k) use ($event) {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'liga-cm0102']]);
        $j = @file_get_contents("https://firebase-database.b-cdn.net/events/$event/$k.json?m=0", false, $ctx);
        if ($j === false) throw new RuntimeException("Não consegui baixar '$k' do Copa Fácil (o servidor tem internet?).");
        return json_decode($j, true);
    };
    $info = $get('info');
    $teams = $get('teams') ?: [];
    $msets = $get('m_set') ?: [];
    $matchs = $get('matchs') ?: [];
    if (!$teams || !$matchs) throw new RuntimeException('Evento sem equipes ou jogos.');
    ksort($msets);
    ksort($matchs);
    $tk = array_keys($teams);
    $rk = array_keys($msets);
    $seed = ['name' => $info['info']['title'] ?? 'Importado', 'format' => 'cross_groups', 'teams' => [], 'rounds' => [], 'matches' => [], 'logo' => $info['url'] ?? null];
    foreach ($teams as $t) $seed['teams'][] = [$t['name'], $t['g'] ?? '', $t['url'] ?? ''];
    foreach ($msets as $r) $seed['rounds'][] = $r['title'];
    foreach ($matchs as $m) {
        $done = !empty($m['finished']) || ($m['st'] ?? 0) == 3;
        $seed['matches'][] = [array_search($m['m_set'], $rk), preg_replace('/^JOGO\s*/i', '', $m['title'] ?? ''), array_search($m['team1'], $tk),
            array_search($m['team2'], $tk), $done ? 1 : 0, $done ? (int)($m['dt']['qt_g1'] ?? 0) : null, $done ? (int)($m['dt']['qt_g2'] ?? 0) : null];
    }
    return $seed;
}

/* Copa do Copa Fácil com ida e volta (ex.: Copa Zé Tulipa, -19pqx): vira uma competição "copa". Os times da 1ª fase
 * ficam com as cabeças de chave do Copa Fácil depois dos outros ("1° Colocado" da fase 1 = vaga 29 com 36 times);
 * os outros, pela ordem do Ranking WML. A 1ª fase entra como está (confrontos e placares); as próximas o site gera. */
function copafacil_cup_import(string $event, string $slug): array
{
    $event = preg_replace('#^.*/events/#', '', trim($event));
    if (!preg_match('/^-?[A-Za-z0-9_-]{3,40}$/', $event)) throw new RuntimeException('Código de evento inválido (ex.: -19pqx).');
    $get = function (string $k) use ($event) {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'liga-cm0102']]);
        $j = @file_get_contents("https://firebase-database.b-cdn.net/events/$event/$k.json?m=0", false, $ctx);
        if ($j === false) throw new RuntimeException("Não consegui baixar '$k' do Copa Fácil (o servidor tem internet?).");
        return json_decode($j, true);
    };
    $info = $get('info');
    $teams = $get('teams') ?: [];
    $msets = $get('m_set') ?: [];
    $matchs = $get('matchs') ?: [];
    if (!$teams || !$matchs) throw new RuntimeException('Evento sem equipes ou jogos.');
    ksort($msets);
    ksort($matchs);
    db()->beginTransaction();
    $ids = [];
    foreach ($teams as $k => $t) {
        $id = val('SELECT id FROM teams WHERE name = ?', [$t['name']]);
        if (!$id) $id = ins('teams', ['name' => $t['name'], 'logo' => $t['url'] ?? null]);
        elseif (!empty($t['url']) && !val('SELECT logo FROM teams WHERE id = ?', [$id])) upd('teams', ['logo' => $t['url']], 'id = ?', [$id]);
        $ids[$k] = (int)$id;
    }
    if (val('SELECT id FROM comps WHERE slug = ?', [$slug])) $slug .= '-' . date('His');
    $settings = ['legs' => 2, 'start' => date('Y-m-d', strtotime('monday this week')), 'interval_days' => 7];
    $cid = ins('comps', ['name' => $info['info']['title'] ?? 'Copa', 'slug' => $slug, 'format' => 'copa', 'logo' => $info['url'] ?? null,
        'season_id' => current_season()['id'], 'settings' => json_encode($settings + comp_settings(['settings' => ''])), 'created' => now()]);
    $comp = one('SELECT * FROM comps WHERE id = ?', [$cid]);
    foreach ($ids as $tid) ins('comp_teams', ['comp_id' => $cid, 'team_id' => $tid]);
    copa_seed_from_ranking($comp);
    /* 1ª fase: o primeiro grupo de rodadas (fs) com os dois times definidos */
    $first = null;
    foreach ($matchs as $m) if (!empty($m['team1']) && !empty($m['team2'])) { $first = $m['m_set']; break; }
    $ties = [];
    foreach ($matchs as $m) {
        if (($m['m_set'] ?? '') !== $first || empty($m['team1']) || empty($m['team2'])) continue;
        $key = min($m['team1'], $m['team2']) . '|' . max($m['team1'], $m['team2']);
        $ida = (int)($m['pos_eli'] ?? 0) === 0;
        $ties[$key][$ida ? 0 : 1] = $m;
    }
    if (!$ties) throw new RuntimeException('Não achei os confrontos da 1ª fase no evento.');
    $n = count($ids);
    $p = 1; while ($p * 2 <= $n) $p *= 2;
    $base = $n === $p ? 0 : $p - ($n - $p);      /* 36 times: vagas 29..36 para a fase 1 */
    $pairs = [];
    $seedset = [];
    foreach ($ties as $legs) {
        $ida = $legs[0] ?? $legs[1];
        $a = $ids[$ida['team1']]; $b = $ids[$ida['team2']];
        if (preg_match('/^(\d+)/', (string)($ida['name1'] ?? ''), $x)) $seedset[$a] = $base + (int)$x[1];
        if (preg_match('/^(\d+)/', (string)($ida['name2'] ?? ''), $x)) $seedset[$b] = $base + (int)$x[1];
        $pairs[] = [$a, $b, $legs];
    }
    if ($base && count($seedset) === 2 * count($pairs)) {
        /* os da fase 1 com as vagas do Copa Fácil; os outros 1..base pela ordem do ranking */
        $others = all('SELECT team_id FROM comp_teams WHERE comp_id = ? ORDER BY seed', [$cid]);
        $i = 1;
        foreach ($others as $r) if (!isset($seedset[(int)$r['team_id']])) upd('comp_teams', ['seed' => $i++], 'comp_id = ? AND team_id = ?', [$cid, $r['team_id']]);
        foreach ($seedset as $t => $sd) upd('comp_teams', ['seed' => $sd], 'comp_id = ? AND team_id = ?', [$cid, $t]);
    }
    $title = $base ? 'Playoff · ' . copa_title(2 * ($n - $p)) : copa_title($p);
    copa_round($comp, $title, $base ? 'pre' : 'ko', array_map(fn($x) => [$x[0], $x[1]], $pairs));
    $rid = (int)val('SELECT MAX(id) FROM rounds WHERE comp_id = ?', [$cid]);
    /* placares já disputados */
    foreach ($pairs as [$a, $b, $legs])
        foreach ([0, 1] as $l) {
            $m = $legs[$l] ?? null;
            if (!$m || !(!empty($m['finished']) || ($m['st'] ?? 0) == 3)) continue;
            $home = $ids[$m['team1']];
            $row = one('SELECT * FROM matches WHERE round_id = ? AND home_id = ? AND leg = ?', [$rid, $home, $l + 1]);
            if ($row) upd('matches', ['hg' => (int)($m['dt']['qt_g1'] ?? 0), 'ag' => (int)($m['dt']['qt_g2'] ?? 0), 'status' => 'approved',
                'finished_at' => now(), 'approved_at' => now()], 'id = ?', [$row['id']]);
        }
    db()->commit();
    $_SESSION['comp'] = $slug;
    return [$cid, count($ids), 2 * count($pairs)];
}

function import_seed(array $seed, string $slug): array
{
    db()->beginTransaction();
    $ids = [];
    foreach ($seed['teams'] as [$name, $grp, $logo]) {
        if ($logo && !preg_match('#^https?://#', $logo)) $logo = ($seed['logo_base'] ?? '') . $logo;
        $id = val('SELECT id FROM teams WHERE name = ?', [$name]);
        if (!$id) $id = ins('teams', ['name' => $name, 'logo' => $logo ?: null]);
        elseif ($logo && !val('SELECT logo FROM teams WHERE id = ?', [$id])) upd('teams', ['logo' => $logo], 'id = ?', [$id]);
        $ids[] = (int)$id;
    }
    /* Descobre o formato pelos jogos: grupos cruzados (A×B), grupos, ou fase de liga estilo Champions. */
    $grp = array_column($seed['teams'], 1);
    $pairs = [];
    $same = 0;
    foreach ($seed['matches'] as $m) {
        $p = [$grp[$m[2]], $grp[$m[3]]];
        sort($p);
        if ($p[0] === $p[1]) $same++; else $pairs[implode('-', $p)] = $p;
    }
    $ng = count(array_unique($grp));
    if ($ng <= 1) $format = 'league';
    elseif (!$pairs) $format = 'groups';
    elseif (!$same && count($pairs) * 2 === $ng) $format = 'cross_groups';
    else { $format = 'swiss'; $pairs = []; }
    /* A rodada em andamento cai na semana atual; as anteriores ficam nas semanas passadas. */
    $open = array_column(array_filter($seed['matches'], fn($m) => !$m[4]), 0);
    $first_open = $open ? min($open) : max(0, count($seed['rounds']) - 1);  /* a primeira rodada com jogo em aberto é a da semana atual */
    $monday = strtotime('monday this week');   /* as rodadas vão de segunda a domingo */
    $start = date('Y-m-d', $monday - $first_open * 7 * 86400);
    $settings = ['legs' => 1, 'pairs' => array_values($pairs), 'start' => $start, 'interval_days' => 7, 'swiss_rounds' => count($seed['rounds'])];
    if (val('SELECT id FROM comps WHERE slug = ?', [$slug])) $slug .= '-' . date('His');
    $cid = ins('comps', ['name' => $seed['name'], 'slug' => $slug, 'format' => $format, 'logo' => $seed['logo'] ?? null,
        'season_id' => current_season()['id'],
        'settings' => json_encode($settings + comp_settings(['settings' => ''])), 'created' => now()]);
    $comp = one('SELECT * FROM comps WHERE id = ?', [$cid]);
    foreach ($ids as $i => $tid) ins('comp_teams', ['comp_id' => $cid, 'team_id' => $tid, 'grp' => $grp[$i] ?: null]);
    $rids = [];
    foreach ($seed['rounds'] as $i => $title) $rids[$i] = add_round($comp, $i + 1, $title, 'group');
    $n = 0;
    foreach ($seed['matches'] as [$r, $num, $h, $a, $done, $g1, $g2]) {
        $row = ['comp_id' => $cid, 'round_id' => $rids[$r], 'num' => (string)$num, 'home_id' => $ids[$h], 'away_id' => $ids[$a]];
        if ($done) {
            $row += ['hg' => (int)$g1, 'ag' => (int)$g2, 'status' => 'approved', 'finished_at' => date('Y-m-d 22:00:00', strtotime($start) + $r * 7 * 86400 + 3 * 86400),
                     'approved_at' => now()];
            if (stripos((string)$num, 'WO') !== false || stripos((string)$num, 'WXO') !== false) {
                $row['status'] = 'wo';
                $row['wo_team'] = $g1 > $g2 ? $ids[$h] : ($g2 > $g1 ? $ids[$a] : null);
            }
        }
        ins('matches', $row);
        $n++;
    }
    db()->commit();
    $_SESSION['comp'] = $slug;
    return [$cid, count($ids), $n];
}

/* Os lances de cada jogo do Copa Fácil (gols, assistências, cartões, gols contra) para uma competição do site que já
 * tem os mesmos jogos (a importada de lá): a primeira migração, para a artilharia e as suspensões ficarem certas.
 * No Copa Fácil cada jogo tem details/<jogo>/list com "ac" (1 gol, 213 assistência, 3 amarelo, 4 vermelho, 8 gol contra)
 * e o jogador (player/<id>). Jogos do site que já têm lances do mediador ficam como estão. Pode rodar de novo: os lances
 * vindos do Copa Fácil são trocados pelos atuais. */
/* O código do evento do Copa Fácil de uma competição do site: o guardado nela (settings cf_event, posto na importação),
 * senão o das duas competições que vieram antes disso existir. */
function cf_event_of(array $comp): string
{
    $s = json_decode($comp['settings'] ?? '', true) ?: [];
    if (!empty($s['cf_event'])) return (string)$s['cf_event'];
    if (str_starts_with((string)$comp['slug'], 'copaze')) return '-19pqx';
    if (str_starts_with((string)$comp['slug'], 'seriea21')) return '-jl4s8';
    return '';
}
function cf_event_save(int $cid, string $event): void
{
    $c = one('SELECT settings FROM comps WHERE id = ?', [$cid]);
    $s = json_decode($c['settings'] ?? '', true) ?: [];
    $s['cf_event'] = $event;
    upd('comps', ['settings' => json_encode($s)], 'id = ?', [$cid]);
}

function copafacil_events_import(string $event, array $comp): array
{
    $event = preg_replace('#^.*/events/#', '', trim($event));
    if (!preg_match('/^-?[A-Za-z0-9_-]{3,40}$/', $event)) throw new RuntimeException('Código de evento inválido (ex.: -jl4s8).');
    require_once __DIR__ . '/../inc/ranking.php';
    @set_time_limit(600);
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'liga-cm0102']]);
    $base = getenv('CF_BASE') ?: 'https://firebase-database.b-cdn.net';   /* CF_BASE: testes */
    $get = function (string $k) use ($event, $ctx, $base) {
        $j = @file_get_contents("$base/events/$event/$k.json?m=0", false, $ctx);
        if ($j === false) throw new RuntimeException("Não consegui baixar '$k' do Copa Fácil (o servidor tem internet?).");
        return json_decode($j, true);
    };
    $teams = $get('teams') ?: [];
    $sets = $get('m_set') ?: [];
    $matchs = $get('matchs') ?: [];
    $players = $get('player') ?: [];
    $types = [1 => 'goal', 213 => 'assist', 3 => 'yellow', 4 => 'red', 8 => 'own'];
    $tb = teams_by_id();
    $bykey = [];
    foreach ($tb as $t) $bykey[club_key($t['name'])] = (int)$t['id'];
    /* O evento é desta competição? Os times inscritos no evento e os da competição do site têm de ser quase os mesmos
     * (um evento de outra competição com alguns times em comum registraria resultados errados). */
    $evt = [];
    foreach ($teams as $t) {                    /* todos os times inscritos no evento */
        $n = (string)($t['name'] ?? '');
        if ($n !== '') $evt[club_key($n)] = $n;
    }
    $mine = array_map('intval', array_column(all('SELECT team_id FROM comp_teams WHERE comp_id = ?', [$comp['id']]), 'team_id'));
    $common = 0;
    foreach ($evt as $k => $n) if (in_array($bykey[$k] ?? 0, $mine, true)) $common++;
    if (count($evt) >= 4 && $mine && ($common < 0.8 * count($evt) || $common < 0.8 * count($mine)))
        throw new RuntimeException("O evento $event não é de {$comp['name']}: ele tem " . count($evt) . ' times, a competição do site tem ' . count($mine) . " e só $common são os mesmos. Confira o código do evento"
            . (cf_event_of($comp) && cf_event_of($comp) !== $event ? ' (o desta competição é ' . cf_event_of($comp) . ')' : '') . '.');
    $rounds = [];
    foreach (all('SELECT * FROM rounds WHERE comp_id = ?', [$comp['id']]) as $r) $rounds[(int)preg_replace('/\D/', '', $r['title']) ?: (int)$r['num']] = $r;
    $done = $skip = $ev = $miss = $res = 0;
    $notes = $used = [];
    db()->beginTransaction();
    /* Copa: registrar um resultado cria os jogos da fase seguinte (copa_sync), que os jogos seguintes do Copa Fácil
     * então encontram; por isso a lista é percorrida de novo enquanto houver jogo novo encontrado. */
    $proc = $details = [];
    for ($pass = 0; $pass < 5; $pass++) {
    $progress = 0; $miss = 0; $notes = [];
    foreach ($matchs as $id => $m) {
        if (isset($proc[$id])) continue;
        $details[$id] ??= $get('details/' . rawurlencode((string)$id));
        $list = (array)($details[$id]['list'] ?? []);
        if (!$list) { $proc[$id] = 1; continue; }
        $rn = (int)preg_replace('/\D/', '', (string)($sets[$m['m_set'] ?? '']['title'] ?? ''));
        $num = (int)preg_replace('/\D.*$/', '', preg_replace('/^\D*/', '', (string)($m['title'] ?? '')));
        $h = $bykey[club_key((string)($teams[$m['team1'] ?? '']['name'] ?? ''))] ?? 0;
        $a = $bykey[club_key((string)($teams[$m['team2'] ?? '']['name'] ?? ''))] ?? 0;
        $r = $rounds[$rn] ?? null;
        $n1 = (string)($teams[$m['team1'] ?? '']['name'] ?? '?');
        $n2 = (string)($teams[$m['team2'] ?? '']['name'] ?? '?');
        if (!$h || !$a) { $miss++; $notes[] = "$n1 x $n2: time sem cadastro no site (" . (!$h ? $n1 : $n2) . ')'; continue; }
        $sm = $r && $comp['format'] !== 'copa' ? one('SELECT * FROM matches WHERE round_id = ? AND ((home_id = ? AND away_id = ?) OR (home_id = ? AND away_id = ?))', [$r['id'], $h, $a, $a, $h]) : null;
        if (!$sm) {
            /* copa (as fases têm nome, não número, e há ida e volta) ou rodada com outro número: o jogo desses dois
             * times na competição; primeiro o de mesmo mando, depois os ainda sem resultado, e cada jogo do site só
             * uma vez por importação (a ida e a volta ficam cada uma no seu) */
            foreach (all('SELECT x.* FROM matches x JOIN rounds r ON r.id = x.round_id WHERE x.comp_id = ? AND ((x.home_id = ? AND x.away_id = ?) OR (x.home_id = ? AND x.away_id = ?))
                          ORDER BY (x.home_id = ?) DESC, r.num, x.leg, x.id', [$comp['id'], $h, $a, $a, $h, $h]) as $c)
                if (empty($used[(int)$c['id']])) { $sm = $c; break; }
        }
        if (!$sm) { $miss++; $notes[] = "$n1 x $n2: esse confronto não existe nesta competição do site"; continue; }
        $used[(int)$sm['id']] = 1;
        $proc[$id] = 1;
        $progress++;
        /* jogo com lances do mediador (ou lançados à mão): fica como está */
        if (val("SELECT COUNT(*) FROM events WHERE match_id = ? AND type IN ('goal','pen','own','assist','yellow','red') AND COALESCE(info, '') <> 'Copa Fácil'", [$sm['id']])) { $skip++; continue; }
        q("DELETE FROM events WHERE match_id = ? AND info = 'Copa Fácil'", [$sm['id']]);
        $swap = (int)$sm['home_id'] !== $h;
        /* o placar: o do Copa Fácil, ou (jogo encerrado lá sem placar salvo) pela contagem dos gols; o jogo ainda não
         * registrado no site fica registrado (aprovado) */
        if (!in_array($sm['status'], PLAYED, true)) {
            $dt = (array)($m['dt'] ?? []);
            if (isset($dt['qt_g1']) || isset($dt['qt_g2'])) { $g1 = (int)($dt['qt_g1'] ?? 0); $g2 = (int)($dt['qt_g2'] ?? 0); }
            else {
                $g1 = $g2 = 0;
                foreach ($list as $e) {
                    $ac = (int)($e['ac'] ?? 0);
                    $mine = ($e['team1'] ?? '') === ($m['team1'] ?? '');
                    if ($ac === 1) $mine ? $g1++ : $g2++;
                    if ($ac === 8) $mine ? $g2++ : $g1++;     /* gol contra conta para o outro */
                }
            }
            [$hg, $ag] = $swap ? [$g2, $g1] : [$g1, $g2];
            upd('matches', ['hg' => $hg, 'ag' => $ag, 'status' => 'approved', 'finished_at' => now(), 'approved_at' => now(),
                'sched_at' => null, 'prop_team' => null], 'id = ?', [$sm['id']]);
            logmsg((int)$sm['id'], "Resultado importado do Copa Fácil: $hg x $ag");
            if ($comp['format'] === 'copa') copa_sync((int)$sm['id']);
            $res++;
        }
        foreach ($list as $e) {
            $type = $types[(int)($e['ac'] ?? 0)] ?? null;
            $name = trim((string)($players[$e['pl_id1'] ?? '']['name'] ?? ''));
            if (!$type || $name === '') continue;
            $side = ($e['team1'] ?? '') === ($m['team1'] ?? '') ? 'h' : 'a';
            $tid = ($side === 'h') !== $swap ? (int)$sm['home_id'] : (int)$sm['away_id'];
            ins('events', ['match_id' => $sm['id'], 'team_id' => $tid, 'player' => mb_substr($name, 0, 100), 'type' => $type, 'minute' => null, 'info' => 'Copa Fácil']);
            $ev++;
        }
        $done++;
    }
    if (!$progress) break;
    }
    db()->commit();
    return [$done, $ev, $skip, $miss, $notes, $res];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['src'] ?? '') === 'events') {
    check_csrf();
    try {
        $c = one('SELECT * FROM comps WHERE id = ?', [(int)($_POST['comp'] ?? 0)]);
        if (!$c) throw new RuntimeException('Escolha a competição.');
        [$done, $ev, $skip, $miss, $notes, $res] = copafacil_events_import($_POST['event'] ?? '', $c);
        $code = preg_replace('#^.*/events/#', '', trim((string)($_POST['event'] ?? '')));
        if (!$done && !$skip && $miss) throw new RuntimeException("Nenhum jogo desse evento ($code) existe em {$c['name']}: o código do evento é de outra competição? (" . implode('; ', array_slice($notes, 0, 3)) . ')'
            . (cf_event_of($c) && cf_event_of($c) !== $code ? ' O código desta competição é ' . cf_event_of($c) . '.' : ''));
        if ($done) cf_event_save((int)$c['id'], $code);
        flash("{$c['name']}: $ev lance(s) em $done jogo(s) do Copa Fácil" . ($res ? "; $res resultado(s) que faltavam no site registrados" : '') . ($skip ? "; $skip jogo(s) com lances do mediador ficaram como estavam" : '') .
              ($miss ? "; $miss jogo(s) não encontrados no site (" . implode('; ', array_slice($notes, 0, 5)) . ')' : '') . '. Artilharia e suspensões já contam.', $miss ? 'warn' : 'ok');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash($e->getMessage(), 'err');
    }
    redirect('admin/importar.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($_POST['slug'] ?? 'seriea21')), '-') ?: 'seriea21';
        if (($_POST['src'] ?? '') === 'cup') [$cid, $nt, $nm] = copafacil_cup_import($_POST['event'] ?? '', $slug);
        else {
            $seed = ($_POST['src'] ?? '') === 'online' ? copafacil_fetch($_POST['event'] ?? '') : json_decode(file_get_contents(__DIR__ . '/../data/seriea21.json'), true);
            [$cid, $nt, $nm] = import_seed($seed, $slug);
        }
        if (in_array($_POST['src'] ?? '', ['cup', 'online'], true)) cf_event_save((int)$cid, preg_replace('#^.*/events/#', '', trim((string)($_POST['event'] ?? ''))));
        flash("Importado: $nt equipes e $nm jogos. Ajuste os prazos das rodadas se precisar.");
        redirect('admin/competicao.php?id=' . $cid);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash($e->getMessage(), 'err');
        redirect('admin/importar.php');
    }
}

page_head('Importar', current_comp());
admin_nav('importar.php');
?>
<div class="grid2">
  <div class="card"><h2>Série A WML – 21ª edição (demonstração)</h2>
    <p>Cria a competição com as 36 equipes, escudos, os 4 grupos (A×B e C×D), as 8 rodadas e os 144 jogos, com os placares já disputados no Copa Fácil.
      A rodada em aberto fica na semana atual, para testar marcação, sala do jogo, WO e moderação.</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="src" value="local">
      <label>Endereço curto<input name="slug" value="seriea21"></label>
      <button class="btn">Importar do arquivo incluído</button>
    </form>
  </div>
  <div class="card"><h2>Outro evento do Copa Fácil (online)</h2>
    <p class="muted">Baixa direto da base pública do Copa Fácil. Informe o código do evento (o da Série A 21 é <code>-jl4s8</code>).</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="src" value="online">
      <label>Código do evento<input name="event" required placeholder="-jl4s8"></label>
      <label>Endereço curto<input name="slug" required placeholder="seriea22"></label>
      <button class="btn">Importar online</button>
    </form>
  </div>
  <div class="card"><h2>Lances dos jogos (gols, cartões…) do Copa Fácil</h2>
    <p class="muted">Primeira migração: para cada jogo já disputado no Copa Fácil, traz quem fez gol, assistências, amarelos, vermelhos e gols contra
      para o mesmo jogo da competição escolhida aqui. A artilharia, os cartões e as <b>suspensões</b> passam a contar na hora.
      Jogos que já têm lances do mediador ficam como estão. Pode rodar de novo (os lances do Copa Fácil são substituídos).</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="src" value="events">
      <label>Competição do site<select name="comp" id="ev-comp" onchange="document.getElementById('ev-code').value = this.selectedOptions[0].dataset.ev || ''"><?php foreach (all("SELECT * FROM comps WHERE format <> 'amistoso' ORDER BY id DESC") as $c): ?><option value="<?= (int)$c['id'] ?>" data-ev="<?= h(cf_event_of($c)) ?>"><?= h($c['name']) ?> (<?= h($c['slug']) ?>)</option><?php endforeach ?></select></label>
      <label>Código do evento no Copa Fácil (muda sozinho com a competição; Série A 21: <code>-jl4s8</code>, Copa Zé Tulipa 14: <code>-19pqx</code>)
        <input name="event" id="ev-code" required placeholder="-jl4s8"></label>
      <script>document.getElementById('ev-comp').onchange();</script>
      <button class="btn" data-confirm="Trazer os lances dos jogos do Copa Fácil para esta competição?">Trazer os lances</button>
    </form>
  </div>
  <div class="card"><h2>Copa do Copa Fácil (ida e volta)</h2>
    <p class="muted">Ex.: Copa Zé Tulipa 14ª, código <code>-19pqx</code>. Cria a competição no formato "Copa pelo ranking" com os 36 times, as cabeças
      de chave (os da 1ª fase como no Copa Fácil, os outros pelo Ranking WML) e os confrontos da 1ª fase. As próximas fases o site gera
      (Painel → competição → Gerar próxima fase), e a moderação pode trocar times de qualquer confronto.</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="src" value="cup">
      <label>Código do evento<input name="event" required value="-19pqx"></label>
      <label>Endereço curto<input name="slug" required value="copaze14"></label>
      <button class="btn">Importar a copa</button>
    </form>
  </div>
</div>
<?php page_foot();
