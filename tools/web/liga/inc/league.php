<?php
/* Regras da liga: tabelas, classificação, suspensões e o estado de cada jogo. */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const FORMATS = [
    'league' => 'Pontos corridos',
    'groups' => 'Grupos (todos contra todos no grupo)',
    'cross_groups' => 'Grupos cruzados (grupo A joga contra o grupo B)',
    'swiss' => 'Fase de liga estilo Champions (N jogos sorteados, tabela por grupo)',
    'cup' => 'Copa (mata-mata)',
    'copa' => 'Copa pelo ranking (fase 1 dos piores, ida e volta no mesmo save, agregado; empate passa o melhor do ranking)',
];
require_once __DIR__ . '/copa.php';
require_once __DIR__ . '/amistosos.php';
require_once __DIR__ . '/equipe.php';
const STATUS = [
    'challenge' => 'Desafio', 'pending' => 'A marcar', 'proposed' => 'Horário proposto', 'scheduled' => 'Marcado',
    'preliminary' => 'Resultado preliminar', 'approved' => 'Aprovado', 'wo' => 'WO', 'cancelled' => 'Cancelado',
];
const PLAYED = ['preliminary', 'approved', 'wo'];

function teams_by_id(): array
{
    static $t = null;
    if ($t === null) { $t = []; foreach (all('SELECT * FROM teams') as $r) $t[(int)$r['id']] = $r; }
    return $t;
}
function team(int $id): ?array { return teams_by_id()[$id] ?? null; }

function current_comp(): ?array
{
    /* Quem chega de fora do site (sem ?c=, vindo de outro endereço ou digitando o endereço) cai na liga; dentro do
     * site vale a competição escolhida por último. */
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $inside = $ref !== '' && parse_url($ref, PHP_URL_HOST) === preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $slug = $_GET['c'] ?? ($inside ? ($_SESSION['comp'] ?? null) : null);
    $c = $slug ? one("SELECT * FROM comps WHERE slug = ? AND format <> 'amistoso'", [$slug]) : null;
    /* Sem escolha: a liga (pontos corridos, grupos, suíço) antes da copa; entre elas, a mais nova. */
    if (!$c) $c = one("SELECT c.* FROM comps c JOIN seasons s ON s.id = c.season_id WHERE c.status = 'active' AND s.status = 'active' AND c.format <> 'amistoso' ORDER BY (c.format IN ('copa', 'cup')), c.id DESC LIMIT 1")
        ?? one("SELECT * FROM comps WHERE status = 'active' AND format <> 'amistoso' ORDER BY (format IN ('copa', 'cup')), id DESC LIMIT 1") ?? one("SELECT * FROM comps WHERE format <> 'amistoso' ORDER BY (format IN ('copa', 'cup')), id DESC LIMIT 1");
    if ($c) $_SESSION['comp'] = $c['slug'];
    return $c;
}

/* ---------- geração de tabelas ---------- */

/* Todos contra todos (método do círculo). Devolve rodadas de pares [mandante, visitante]. */
function round_robin(array $ids, int $legs = 1): array
{
    if (count($ids) % 2) $ids[] = 0;
    $n = count($ids);
    $rounds = [];
    for ($r = 0; $r < $n - 1; $r++) {
        $pairs = [];
        for ($i = 0; $i < $n / 2; $i++) {
            $a = $ids[$i];
            $b = $ids[$n - 1 - $i];
            if (!$a || !$b) continue;
            $pairs[] = ($i === 0 && $r % 2) || ($i > 0 && $i % 2) ? [$b, $a] : [$a, $b];
        }
        $rounds[] = $pairs;
        $fixed = array_shift($ids);
        array_unshift($ids, array_pop($ids));
        array_unshift($ids, $fixed);
    }
    if ($legs > 1) foreach (array_slice($rounds, 0) as $p) $rounds[] = array_map(fn($x) => [$x[1], $x[0]], $p);
    return $rounds;
}

/* Grupo A contra grupo B: cada time enfrenta uma vez cada time do outro grupo. */
function cross_rounds(array $a, array $b, int $legs = 1): array
{
    $n = max(count($a), count($b));
    $a = array_pad($a, $n, 0);
    $b = array_pad($b, $n, 0);
    $rounds = [];
    for ($r = 0; $r < $n; $r++) {
        $pairs = [];
        for ($i = 0; $i < $n; $i++) {
            $x = $a[$i];
            $y = $b[($i + $r) % $n];
            if (!$x || !$y) continue;
            $pairs[] = ($i + $r) % 2 ? [$y, $x] : [$x, $y];
        }
        $rounds[] = $pairs;
    }
    if ($legs > 1) foreach (array_slice($rounds, 0) as $p) $rounds[] = array_map(fn($x) => [$x[1], $x[0]], $p);
    return $rounds;
}

/* Fase de liga estilo Champions: n rodadas, cada time enfrenta adversários diferentes (de outro grupo, se pedido).
 * Sorteio com recomeço até achar uma tabela completa. */
function swiss_rounds(array $grp, int $n, bool $other): array
{
    $ids = array_keys($grp);
    for ($try = 0; $try < 400; $try++) {
        $met = [];
        $rounds = [];
        $ok = true;
        $home = array_fill_keys($ids, 0);
        for ($r = 0; $r < $n && $ok; $r++) {
            $ok = false;
            for ($t2 = 0; $t2 < 60 && !$ok; $t2++) {
                $free = $ids;
                shuffle($free);
                $pairs = [];
                while (count($free) > 1) {
                    $a = array_shift($free);
                    $pick = null;
                    foreach ($free as $i => $b) if (empty($met[$a][$b]) && (!$other || $grp[$a] !== $grp[$b])) { $pick = $i; break; }
                    if ($pick === null) break;
                    $b = $free[$pick];
                    unset($free[$pick]);
                    $free = array_values($free);
                    $pairs[] = $home[$a] <= $home[$b] ? [$a, $b] : [$b, $a];
                }
                if (count($free) <= 1 && count($pairs) === intdiv(count($ids), 2)) $ok = true;
            }
            if (!$ok) break;
            foreach ($pairs as [$a, $b]) { $met[$a][$b] = $met[$b][$a] = 1; $home[$a]++; }
            $rounds[] = $pairs;
        }
        if ($ok) return $rounds;
    }
    throw new RuntimeException('Não consegui sortear a tabela; diminua o número de rodadas.');
}

function round_dates(array $s, int $num): array
{
    $start = strtotime($s['start'] . ' 00:00:00') + ($num - 1) * $s['interval_days'] * 86400;
    $end = $start + $s['interval_days'] * 86400 - 60;
    $gd = null;
    if (!empty($s['game_start'])) {
        $g = DateTime::createFromFormat('d/m/Y', $s['game_start']);
        if ($g) { $g->modify('+' . (($num - 1) * (int)$s['game_step']) . ' days'); $gd = $g->format('d/m/Y'); }
    }
    return ['starts' => date('Y-m-d H:i:s', $start), 'ends' => date('Y-m-d H:i:s', $end), 'game_date' => $gd];
}

function add_round(array $comp, int $num, string $title, string $stage): int
{
    $s = comp_settings($comp);
    return ins('rounds', ['comp_id' => $comp['id'], 'num' => $num, 'title' => $title, 'stage' => $stage] + round_dates($s, $num));
}

/* Cria as rodadas da fase de grupos/pontos corridos (ou a 1ª fase da copa). */
function generate_fixtures(array $comp): int
{
    $s = comp_settings($comp);
    $ct = all('SELECT team_id, grp, seed FROM comp_teams WHERE comp_id = ? ORDER BY seed, team_id', [$comp['id']]);
    $groups = [];
    foreach ($ct as $r) $groups[$r['grp'] ?: 'A'][] = (int)$r['team_id'];
    ksort($groups);
    $legs = (int)$s['legs'];
    $sets = [];  /* lista de listas de rodadas, juntadas pelo índice */
    switch ($comp['format']) {
        case 'league':
            $sets[] = round_robin(array_merge(...array_values($groups)), $legs);
            break;
        case 'groups':
            foreach ($groups as $ids) $sets[] = round_robin($ids, $legs);
            break;
        case 'cross_groups':
            $pairs = $s['pairs'] ?: [];
            if (!$pairs) { $k = array_keys($groups); for ($i = 0; $i + 1 < count($k); $i += 2) $pairs[] = [$k[$i], $k[$i + 1]]; }
            foreach ($pairs as [$x, $y]) $sets[] = cross_rounds($groups[$x] ?? [], $groups[$y] ?? [], $legs);
            break;
        case 'swiss':
            $grp = [];
            foreach ($ct as $r) $grp[(int)$r['team_id']] = $r['grp'] ?: 'A';
            $sets[] = swiss_rounds($grp, max(1, (int)$s['swiss_rounds']), !empty($s['swiss_other']));
            break;
        case 'cup':
            return generate_ko_round($comp, array_column($ct, 'team_id'));
        case 'copa':
            return copa_generate($comp);
    }
    $n = max(array_map('count', $sets) ?: [0]);
    $made = 0;
    for ($r = 0; $r < $n; $r++) {
        $rid = add_round($comp, $r + 1, ($r + 1) . 'ª Rodada', 'group');
        $k = 1;
        foreach ($sets as $set) foreach ($set[$r] ?? [] as [$h, $a]) {
            ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rid, 'num' => (string)$k++, 'home_id' => $h, 'away_id' => $a]);
            $made++;
        }
    }
    return $made;
}

function ko_title(int $teams): string
{
    return [2 => 'Final', 4 => 'Semifinal', 8 => 'Quartas de final', 16 => 'Oitavas de final', 32 => '16 avos de final'][$teams] ?? "Fase de $teams";
}

/* Cria uma rodada de mata-mata com os times na ordem de cabeça de chave (1º contra último). */
function generate_ko_round(array $comp, array $seeded): int
{
    $s = comp_settings($comp);
    $seeded = array_values(array_map('intval', $seeded));
    $p = 1;
    while ($p < count($seeded)) $p *= 2;
    $slots = array_pad($seeded, $p, 0);
    $num = (int)val('SELECT COALESCE(MAX(num), 0) FROM rounds WHERE comp_id = ?', [$comp['id']]) + 1;
    $legs = $p == 2 ? (int)$s['final_legs'] : (int)$s['ko_legs'];
    $title = ko_title($p);
    $made = 0;
    $rids = [];
    for ($l = 1; $l <= $legs; $l++)
        $rids[$l] = add_round($comp, $num + $l - 1, $title . ($legs > 1 ? " (jogo $l)" : ''), 'ko');
    for ($i = 0; $i < $p / 2; $i++) {
        $a = $slots[$i];
        $b = $slots[$p - 1 - $i];
        $tie = "$num-" . ($i + 1);
        if (!$b) {  /* folga: passa direto */
            ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rids[1], 'num' => (string)($i + 1), 'home_id' => $a, 'away_id' => $a,
                'tie' => $tie, 'status' => 'approved', 'hg' => 0, 'ag' => 0, 'notes' => 'Folga (avança direto)']);
            continue;
        }
        for ($l = 1; $l <= $legs; $l++) {
            [$h, $v] = $l % 2 ? [$b, $a] : [$a, $b];  /* o mais bem colocado decide em casa */
            if ($legs == 1) [$h, $v] = [$a, $b];
            ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rids[$l], 'num' => (string)($i + 1), 'home_id' => $h, 'away_id' => $v,
                'leg' => $l, 'tie' => $tie]);
            $made++;
        }
    }
    return $made;
}

/* Vencedor de um confronto de mata-mata (null se ainda não decidido). */
function tie_winner(array $legs): ?int
{
    $goals = [];
    $last = end($legs);
    foreach ($legs as $m) {
        if (!in_array($m['status'], PLAYED, true) && $m['status'] !== 'approved') return null;
        if ($m['home_id'] == $m['away_id']) return (int)$m['home_id'];
        $goals[$m['home_id']] = ($goals[$m['home_id']] ?? 0) + (int)$m['hg'];
        $goals[$m['away_id']] = ($goals[$m['away_id']] ?? 0) + (int)$m['ag'];
    }
    [$x, $y] = array_keys($goals);
    if ($goals[$x] != $goals[$y]) return $goals[$x] > $goals[$y] ? $x : $y;
    if ($last['hp'] !== null && $last['ap'] !== null && $last['hp'] != $last['ap'])
        return (int)($last['hp'] > $last['ap'] ? $last['home_id'] : $last['away_id']);
    return null;
}

/* Próxima fase do mata-mata: dos grupos (classificados) ou da rodada anterior (vencedores). */
function next_ko_stage(array $comp): string
{
    $s = comp_settings($comp);
    $lastko = one("SELECT * FROM rounds WHERE comp_id = ? AND stage = 'ko' ORDER BY num DESC LIMIT 1", [$comp['id']]);
    if (!$lastko) {
        $q = (int)$s['ko_qualify'];
        if ($comp['format'] === 'cup' || $q < 1) return 'Esta competição não tem mata-mata depois dos grupos.';
        $tables = standings($comp);
        $by = [];
        for ($pos = 0; $pos < $q; $pos++) foreach ($tables as $g => $rows) if (isset($rows[$pos])) $by[] = $rows[$pos]['team_id'];
        generate_ko_round($comp, $by);
        return 'Mata-mata criado com ' . count($by) . ' classificados.';
    }
    $title = preg_replace('/ \(jogo \d\)$/', '', $lastko['title']);
    $rids = array_column(all('SELECT id FROM rounds WHERE comp_id = ? AND stage = ? AND title LIKE ?', [$comp['id'], 'ko', $title . '%']), 'id');
    $ms = all('SELECT * FROM matches WHERE round_id IN (' . implode(',', array_map('intval', $rids)) . ') ORDER BY leg, id');
    $ties = [];
    foreach ($ms as $m) $ties[$m['tie']][] = $m;
    uksort($ties, fn($a, $b) => (int)explode('-', $a)[1] <=> (int)explode('-', $b)[1]);
    if (count($ties) < 2) return 'A final já foi criada.';
    $win = [];
    foreach ($ties as $t => $legs) {
        $w = tie_winner($legs);
        if (!$w) return "O confronto $t ainda não tem vencedor (placar ou pênaltis).";
        $win[] = $w;
    }
    /* Vencedor do confronto 1 enfrenta o do último (1×8 contra 4×5), o chaveamento continua. */
    generate_ko_round($comp, $win);
    return ko_title(count($win)) . ' criada.';
}

/* ---------- classificação ---------- */

/* $geral: todos os times numa tabela só (a "Geral" do Copa Fácil), com os mesmos critérios de desempate. */
function standings(array $comp, bool $geral = false): array
{
    $s = comp_settings($comp);
    $ok = $s['count_preliminary'] ? PLAYED : ['approved', 'wo'];
    $rows = [];
    foreach (all('SELECT team_id, grp FROM comp_teams WHERE comp_id = ?', [$comp['id']]) as $r)
        $rows[(int)$r['team_id']] = ['team_id' => (int)$r['team_id'], 'grp' => $r['grp'] ?: '', 'p' => 0, 'j' => 0, 'v' => 0, 'e' => 0,
            'd' => 0, 'gp' => 0, 'gc' => 0, 'form' => []];
    $ms = all("SELECT m.* FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND r.stage = 'group'
               AND m.status IN ('" . implode("','", $ok) . "') AND m.hg IS NOT NULL ORDER BY r.num, m.id", [$comp['id']]);
    foreach ($ms as $m) {
        foreach ([[$m['home_id'], $m['hg'], $m['ag']], [$m['away_id'], $m['ag'], $m['hg']]] as [$t, $f, $a]) {
            if (!isset($rows[$t])) continue;
            $r = &$rows[$t];
            $r['j']++; $r['gp'] += $f; $r['gc'] += $a;
            if ($f > $a) { $r['v']++; $r['p'] += 3; $r['form'][] = 'V'; }
            elseif ($f == $a) { $r['e']++; $r['p'] += 1; $r['form'][] = 'E'; }
            else { $r['d']++; $r['form'][] = 'D'; }
            unset($r);
        }
    }
    $tb = teams_by_id();
    $groups = [];
    foreach ($rows as $r) $groups[$geral || $comp['format'] === 'league' ? '' : $r['grp']][] = $r;
    ksort($groups);
    foreach ($groups as &$g) usort($g, fn($a, $b) => [$b['p'], $b['v'], $b['gp'] - $b['gc'], $b['gp'], $tb[$a['team_id']]['name'] ?? '']
        <=> [$a['p'], $a['v'], $a['gp'] - $a['gc'], $a['gp'], $tb[$b['team_id']]['name'] ?? '']);
    return $groups;
}

/* ---------- suspensões ---------- */

/* Para cada time da competição: jogadores suspensos para o próximo jogo e os cartões acumulados. */
/* Para cada time da competição: suspensos e lesionados para o próximo jogo, e os cartões acumulados.
 * Tudo é por rodada, não por dias do jogo. Só suspensão (amarelos acumulados, vermelho, ou decisão da moderação) tira
 * alguém do próximo jogo: a liga não considera lesões ("injury", "injury_out" não contam). "clear" (Liberar) zera. */
/* $round: a situação para os jogos da rodada de número $round (só contam os jogos das rodadas anteriores e o que a
 * moderação lançou nos jogos dessa rodada); sem ela, para o próximo jogo de cada time (tudo o que já foi jogado). */
function suspensions(array $comp, ?int $round = null): array
{
    $s = comp_settings($comp);
    $out = [];
    if (is_friendly($comp)) return $out;   /* amistoso não suspende ninguém */
    $ms = all("SELECT m.* FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND m.status IN ('preliminary','approved','wo')
               AND m.home_id <> m.away_id" . ($round !== null ? ' AND r.num < ' . (int)$round : '') . " ORDER BY r.num, m.finished_at, m.id", [$comp['id']]);
    $played = array_flip(array_map('intval', array_column($ms, 'id')));
    $ev = [];
    $later = [];   /* "clear" lançado num jogo ainda não disputado: vale já */
    foreach (all("SELECT e.*, r.num rnum FROM events e JOIN matches m ON m.id = e.match_id JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ?
                  AND e.type IN ('yellow','red','suspend','injury','injury_out','clear') ORDER BY e.id", [$comp['id']]) as $e) {
        if (isset($played[(int)$e['match_id']])) $ev[$e['match_id']][] = $e;
        elseif (($e['type'] === 'clear' || $e['type'] === 'suspend' || $e['type'] === 'injury_out') && ($round === null || (int)$e['rnum'] === $round)) $later[] = $e;
    }
    $state = [];  /* time => jogador => amarelos, jogos de suspensão, rodadas de lesão */
    $season = (int)($comp['season_id'] ?? 0) ?: null;
    $apply = function (array $e) use (&$state, $s, $season) {
        $e['player'] = canon_player((int)$e['team_id'], (string)$e['player'], $season);   /* "Wilcox" e "Jason Wilcox" são um só */
        $st = &$state[$e['team_id']][$e['player']];
        $st ??= ['yellow' => 0, 'games' => 0, 'why' => '', 'injury' => 0, 'injury_why' => ''];
        switch ($e['type']) {
            case 'yellow':
                if (++$st['yellow'] >= $s['yellow_limit']) { $st['yellow'] = 0; $st['games']++; $st['why'] = $s['yellow_limit'] . ' amarelos'; }
                break;
            case 'red': $st['games'] += (int)$s['red_games']; $st['why'] = 'Vermelho'; break;
            case 'suspend': $st['games'] += max(1, (int)$e['minute']); $st['why'] = $e['info'] ?: 'Decisão da moderação'; break;
            case 'injury':
                /* a liga não considera lesões: cada jogo é criado novo e o mediador cura as lesões do save para o jogo */
                break;
            case 'injury_out': break;   /* lesão em rodadas (antiga, da moderação): também não conta */
            case 'clear': $st['games'] = 0; $st['injury'] = 0; break;
        }
        unset($st);
    };
    $pre = ['suspend', 'injury_out', 'clear'];   /* lançados na página do jogo: valem para esse jogo */
    foreach ($ms as $m) {
        foreach ($ev[$m['id']] ?? [] as $e) if (in_array($e['type'], $pre, true)) $apply($e);
        foreach ([$m['home_id'], $m['away_id']] as $t)
            foreach ($state[$t] ?? [] as $p => $st) {
                if ($st['games'] > 0) $state[$t][$p]['games']--;
                if ($st['injury'] > 0) $state[$t][$p]['injury']--;
            }
        foreach ($ev[$m['id']] ?? [] as $e) if (!in_array($e['type'], $pre, true)) $apply($e);
    }
    foreach ($later as $e) $apply($e);
    foreach ($state as $t => $players) foreach ($players as $p => $st) {
        if ($st['games'] > 0) $out[$t]['suspended'][] = ['player' => $p, 'games' => $st['games'], 'why' => $st['why']];
        if ($st['injury'] > 0) $out[$t]['injured'][] = ['player' => $p, 'games' => $st['injury'], 'why' => $st['injury_why']];
        if ($st['yellow'] > 0) $out[$t]['yellows'][] = ['player' => $p, 'yellow' => $st['yellow']];
    }
    return $out;
}

/* ---------- estado do jogo (horário, janela, WO) ---------- */

/* Regras da sala do jogo (config.php pode mudar): o mediador prepara uns minutos antes; o host fica aberto até 1 h
 * depois do horário se a partida não começar; quem cai durante a partida tem 20 min para voltar. */
function room_cfg(string $k, ?array $comp = null): int
{
    if ($k !== 'host_lead_min') return season_rules($comp ? comp_season($comp) : current_season())[$k];
    return (int)(cfg($k) ?? 5);
}

/* A situação da sala de um jogo marcado:
 *   phase: wait (antes do horário), room (sala aberta, partida não começou), expired (passou 1 h sem começar: host
 *          fechado), live (partida em andamento), paused (pausada: um técnico caiu), off (não está marcado);
 *   present: times na sala agora; seen: times que estiveram na sala desde o horário;
 *   can_wo / can_resched para o técnico presente; absent: times que caíram durante a partida. */
function match_state(array $m, array $comp): array
{
    $s = comp_settings($comp);
    $now = time();
    $at = ts($m['sched_at']);
    $st = ['open' => false, 'can_wo' => false, 'can_resched' => false, 'present' => [], 'seen' => [], 'opens_at' => null, 'wo_at' => null,
           'deadline' => null, 'phase' => 'off', 'live' => [], 'absent' => [], 'paused_since' => null, 'drop_wo_at' => null];
    if ($m['status'] !== 'scheduled' || !$at) return $st;
    $st['opens_at'] = $at;
    $st['wo_at'] = $at + (int)$s['wo_after_min'] * 60;
    $st['deadline'] = $at + (is_friendly($comp) ? FRIENDLY_MIN : room_cfg('host_window_min', $comp)) * 60;
    if (!empty($m['quick_until'])) $st['deadline'] = $st['wo_at'] = ts($m['quick_until']);   /* aberto pelo admin: 1 h, sem WO */
    $st['open'] = $now >= $at;
    $st['live'] = json_decode($m['live'] ?? '', true) ?: [];
    foreach (all('SELECT * FROM presence WHERE match_id = ?', [$m['id']]) as $p) {
        if (ts($p['seen']) < $at - room_cfg('host_lead_min') * 60) continue;
        $st['seen'][(int)$p['team_id']] = $p;
        if ($now - ts($p['seen']) < 120) $st['present'][(int)$p['team_id']] = $p;
    }
    foreach ($st['live']['absent'] ?? [] as $side) $st['absent'][] = $side === 'home' ? (int)$m['home_id'] : (int)$m['away_id'];
    if (!$st['open']) $st['phase'] = 'wait';
    elseif ($m['kicked_off']) {
        $st['phase'] = !empty($st['live']['paused']) && $st['absent'] ? 'paused' : 'live';
        if ($st['phase'] === 'paused') {
            $st['paused_since'] = ts($st['live']['paused_since'] ?? null) ?: $now;
            $st['drop_wo_at'] = $st['paused_since'] + room_cfg('drop_wait_min', $comp) * 60;
            $ok = $now >= $st['drop_wo_at'] && count($st['absent']) === 1;
            $st['can_wo'] = $st['can_resched'] = $ok;
        }
    } else {
        $st['phase'] = $now > $st['deadline'] ? 'expired' : 'room';
        $here = $st['phase'] === 'expired' ? $st['seen'] : $st['present'];
        $st['can_wo'] = $now >= $st['wo_at'] && count($here) === 1;
        $st['can_resched'] = $now >= $st['wo_at'];
    }
    return $st;
}

/* O mediador já abriu o jogo de rede deste jogo? Ele avisa (api/live.php) assim que o host está no ar, esperando
 * os técnicos; antes disso (preparando o save) não adianta tentar entrar. */
function room_ready(array $m): bool
{
    $live = json_decode($m['live'] ?? '', true) ?: [];
    return !empty($m['kicked_off']) || (!empty($live['updated']) && ts($live['updated']) >= ts($m['sched_at']) - room_cfg('host_lead_min') * 60 - 60);
}

/* Quem pode pedir o WO: o técnico do time que ficou (o outro faltou ou caiu). */
function wo_team_ok(array $st, int $team): bool
{
    if (!$st['can_wo'] || !$team) return false;
    if ($st['phase'] === 'paused') return !in_array($team, $st['absent'], true);
    $here = $st['phase'] === 'expired' ? $st['seen'] : $st['present'];
    return isset($here[$team]);
}

function user_side(array $m): ?string
{
    $t = my_team();
    if (!$t) return null;
    if ($t == $m['home_id']) return 'home';
    if ($t == $m['away_id']) return 'away';
    return null;
}

function status_badge(array $m): string
{
    $cls = ['challenge' => 'amber', 'pending' => 'gray', 'proposed' => 'amber', 'scheduled' => 'blue', 'preliminary' => 'amber', 'approved' => 'green', 'wo' => 'red', 'cancelled' => 'gray'][$m['status']] ?? 'gray';
    return '<span class="badge ' . $cls . '">' . h(STATUS[$m['status']] ?? $m['status']) . '</span>';
}

function score_html(array $m): string
{
    if ($m['hg'] === null || !in_array($m['status'], PLAYED, true)) return '<span class="vs">x</span>';
    $p = ($m['hp'] !== null && $m['ap'] !== null) ? '<small>(' . (int)$m['hp'] . '–' . (int)$m['ap'] . ' pên.)</small>' : '';
    return '<span class="score">' . (int)$m['hg'] . ' : ' . (int)$m['ag'] . '</span>' . $p;
}

/* Números de cada jogador nas competições dadas (as da temporada, ou uma só): J, G, ASS, C.AM, C.V, FAL.
 * Gols e cartões vêm da súmula (a moderação corrige lá); jogos, assistências e faltas vêm das estatísticas do
 * mediador (match_players). Uma assistência lançada à mão na súmula vale no lugar da do mediador naquele jogo.
 * Retorna [team_id => [jogador => [j, g, a, ya, r, f]]]. */
/* ---------- o nome de um jogador como está no elenco do save ----------
 * Súmulas importadas (Copa Fácil, digitadas) trazem o nome curto ("Wilcox", "Van Bommel", "Frederico Guillermo"); o
 * mediador e o elenco do save trazem o completo ("Jason Wilcox", "Mark van Bommel", "Federico Guillermo Lussenhoff").
 * Sem juntar os dois, o mesmo jogador vira duas linhas e os cartões e gols se dividem (suspensões erradas). O nome é
 * trocado pelo do elenco do time quando só um jogador do elenco combina: igual; o nome é o fim do nome do elenco
 * ("Wilcox" → "Jason Wilcox"); todas as palavras estão no nome do elenco; ou quase igual (um erro de digitação). */
/* Jogo em partes: a continuação de uma partida interrompida (desconexão ou o host caiu) tem os minutos que faltavam e
 * mais 3 de acréscimo. Devolve quantos minutos a continuação dura (0: partida inteira). */
const PART_EXTRA = 3;
function part_limit(int $part_min): int { return $part_min > 0 ? 90 - $part_min + PART_EXTRA : 0; }
function part_end(int $part_min): int { return $part_min > 0 ? 90 + PART_EXTRA : 90; }

function player_key(string $s): string
{
    /* Sem depender do iconv (no Windows o TRANSLIT troca "ó" por "?" e "Valerón" vira "valer n"). */
    static $map = null;
    $map ??= ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','æ'=>'ae','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ú'=>'u','ù'=>'u',
        'û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y','ß'=>'ss','š'=>'s','ž'=>'z','č'=>'c','ć'=>'c','đ'=>'d','ł'=>'l','ğ'=>'g','ş'=>'s',
        'ı'=>'i','ř'=>'r','ň'=>'n','ě'=>'e','ő'=>'o','ű'=>'u','ą'=>'a','ę'=>'e','ś'=>'s','ź'=>'z','ż'=>'z','ń'=>'n','œ'=>'oe','ð'=>'d','þ'=>'th'];
    $s = mb_strtolower(trim(utf8($s)));
    $s = strtr($s, $map);
    $s = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z ]+/', ' ', $s)));
    return preg_replace('/\bjr\b/', 'junior', $s);   /* "Roque Jr" = "Roque Júnior" */
}
function team_roster(int $team, ?int $season = null): array
{
    static $cache = [];
    $season ??= (int)(current_season()['id'] ?? 0);
    $k = "$season|$team";
    if (!isset($cache[$k])) $cache[$k] = array_column(all('SELECT player FROM team_players WHERE season_id = ? AND team_id = ?', [$season, $team]), 'player');
    return $cache[$k];
}
function canon_player(int $team, string $name, ?int $season = null): string
{
    static $memo = [];
    $mk = "$season|$team|$name";
    if (isset($memo[$mk])) return $memo[$mk];
    $roster = team_roster($team, $season);
    $k = player_key($name);
    if ($k === '' || !$roster || in_array($name, $roster, true)) return $memo[$mk] = $name;
    $keys = [];
    foreach ($roster as $r) $keys[$r] = player_key($r);
    $one = function (callable $f) use ($keys) { $c = array_keys(array_filter($keys, $f)); return count($c) === 1 ? $c[0] : null; };
    $toks = explode(' ', $k);
    $hit = $one(fn($rk) => $rk === $k)
        ?? $one(fn($rk) => str_ends_with(' ' . $rk, ' ' . $k))
        ?? $one(fn($rk) => !array_diff($toks, explode(' ', $rk)))
        ?? $one(function ($rk) use ($k, $toks) {
            $rt = explode(' ', $rk);
            if (count($rt) < count($toks)) return false;
            foreach (count($toks) > 1 ? [array_slice($rt, 0, count($toks)), array_slice($rt, -count($toks))] : [array_slice($rt, -1)] as $part)
                if (levenshtein(implode(' ', $part), $k) <= max(1, intdiv(strlen($k), 6))) return true;
            return false;
        })
        ?? $one(function ($rk) use ($toks) {
            /* palavra a palavra, na ordem: inicial ("J. Zanetti") ou erro de digitação ("Pannuci", "Killy", "Inzagui") */
            $rt = explode(' ', $rk); $i = 0; $exact = 0;
            foreach ($toks as $t) {
                for (; $i < count($rt); $i++) {
                    $r = $rt[$i];
                    if ($t === $r) { $exact++; break; }
                    if (strlen($t) === 1 && $r[0] === $t) break;
                    if (strlen($t) >= 4 && levenshtein($t, $r) <= max(1, intdiv(strlen($t), 3))) break;
                }
                if ($i++ >= count($rt)) return false;
            }
            return $i === count($rt);   /* a última palavra tem de ser o sobrenome do elenco ("Ronaldo" não vira "Rónald Gómez") */
        });
    return $memo[$mk] = $hit ?? $name;
}

function player_stats(array $comp_ids, ?int $team = null): array
{
    $out = [];
    if (!$comp_ids) return $out;
    $in = implode(',', array_map('intval', $comp_ids));
    $tw = $team ? ' AND x.team_id = ' . (int)$team : '';
    $season = (int)val('SELECT season_id FROM comps WHERE id = ?', [(int)$comp_ids[0]]) ?: null;
    $add = function (int $tid, string $p, string $k, int $n) use (&$out, $season) {
        if ($p === '' || !$n) return;
        $p = canon_player($tid, $p, $season);
        $out[$tid][$p] ??= ['j' => 0, 'g' => 0, 'a' => 0, 'ya' => 0, 'r' => 0, 'f' => 0];
        $out[$tid][$p][$k] += $n;
    };
    $manual_ast = [];
    foreach (all("SELECT x.team_id, x.player, x.type, x.match_id FROM events x JOIN matches m ON m.id = x.match_id
                  WHERE m.comp_id IN ($in) AND m.status IN ('preliminary','approved') AND x.type IN ('goal','pen','assist','yellow','red')$tw") as $e) {
        $k = ['goal' => 'g', 'pen' => 'g', 'assist' => 'a', 'yellow' => 'ya', 'red' => 'r'][$e['type']];
        $add((int)$e['team_id'], $e['player'], $k, 1);
        if ($k === 'a') $manual_ast[$e['match_id'] . '|' . $e['team_id']] = 1;
    }
    $played = [];
    foreach (all("SELECT x.* FROM match_players x JOIN matches m ON m.id = x.match_id
                  WHERE m.comp_id IN ($in) AND m.status IN ('preliminary','approved')$tw") as $r) {
        $tid = (int)$r['team_id'];
        $k = $r['match_id'] . '|' . $tid . '|' . $r['player'];
        if (!isset($played[$k])) { $played[$k] = 1; $add($tid, $r['player'], 'j', 1); }   /* um jogo em duas partes conta 1 */
        $add($tid, $r['player'], 'f', (int)$r['fouls']);
        if (!isset($manual_ast[$r['match_id'] . '|' . $tid])) $add($tid, $r['player'], 'a', (int)$r['assists']);
    }
    return $out;
}

function season_comp_ids(int $season): array
{
    return array_map('intval', array_column(all("SELECT id FROM comps WHERE season_id = ? AND format <> 'amistoso'", [$season]), 'id'));
}

/* Apaga uma competição com tudo dela: jogos, rodadas, súmulas, prints (arquivos também), VAR, estatísticas, presença,
 * histórico e votações. */
function delete_comp(int $cid): void
{
    $ids = array_map('intval', array_column(all('SELECT id FROM matches WHERE comp_id = ?', [$cid]), 'id'));
    foreach (all('SELECT file FROM shots WHERE match_id IN (SELECT id FROM matches WHERE comp_id = ?)', [$cid]) as $f) {
        $p = __DIR__ . '/../' . ltrim((string)$f['file'], '/');
        if (is_file($p)) @unlink($p);
    }
    db()->beginTransaction();
    foreach (['events', 'shots', 'vars', 'presence', 'match_stats', 'match_players', 'log'] as $t)
        q("DELETE FROM $t WHERE match_id IN (SELECT id FROM matches WHERE comp_id = ?)", [$cid]);
    q('DELETE FROM votes WHERE poll_id IN (SELECT id FROM polls WHERE comp_id = ?)', [$cid]);
    foreach (['polls', 'matches', 'rounds', 'comp_teams'] as $t) q("DELETE FROM $t WHERE comp_id = ?", [$cid]);
    q('DELETE FROM comps WHERE id = ?', [$cid]);
    db()->commit();
    unset($_SESSION['comp']);
}

/* O prazo de um jogo: de o início da rodada até o fim dela, ou até a data que a moderação prorrogou para este jogo.
 * Antes do início da rodada o jogo não pode ser marcado, em hipótese nenhuma. */
function match_window(array $m, ?array $round = null): array
{
    $round ??= one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
    $start = ts($round['starts'] ?? null);
    $end = ts($round['ends'] ?? null);
    $ext = ts($m['deadline_until'] ?? null);
    return ['start' => $start, 'end' => max($end, $ext), 'round_end' => $end, 'extended' => $ext > $end];
}

/* Jogos de rodadas anteriores que um dos dois times ainda não jogou (na mesma competição): enquanto houver, o jogo
 * desta rodada não pode ser marcado. Devolve [['team' => id, 'match' => jogo, 'round' => título], ...]. */
function pending_before(array $m): array
{
    $num = (int)val('SELECT num FROM rounds WHERE id = ?', [$m['round_id']]);
    $out = [];
    foreach ([(int)$m['home_id'], (int)$m['away_id']] as $t)
        foreach (all("SELECT x.*, r.title round_title FROM matches x JOIN rounds r ON r.id = x.round_id
                      WHERE x.comp_id = ? AND r.num < ? AND (x.home_id = ? OR x.away_id = ?) AND x.home_id <> x.away_id
                      AND x.status NOT IN ('preliminary','approved','wo','cancelled') ORDER BY r.num", [$m['comp_id'], $num, $t, $t]) as $x)
            $out[] = ['team' => $t, 'match' => $x, 'round' => $x['round_title']];
    return $out;
}

function pending_before_msg(array $p): string
{
    $tb = teams_by_id();
    $x = $p['match'];
    $opp = (int)$x['home_id'] === $p['team'] ? (int)$x['away_id'] : (int)$x['home_id'];
    return ($tb[$p['team']]['name'] ?? '') . ' ainda tem o jogo da ' . $p['round'] . ' contra ' . ($tb[$opp]['name'] ?? '') .
           ' para jogar. O time precisa jogar a rodada anterior antes de marcar dia para a rodada nova.';
}

/* A semana (segunda 00:00 a domingo 23:59) de um dia qualquer. */
function week_of(string $date): ?array
{
    $t = strtotime(substr($date, 0, 10));
    if (!$t) return null;
    $mon = strtotime('monday this week', $t);
    return ['starts' => date('Y-m-d 00:00:00', $mon), 'ends' => date('Y-m-d 23:59:00', strtotime('sunday this week', $t))];
}

/* Copa: as fases que existem para N times (para planejar a semana de cada uma antes de criá-las). */
function copa_phase_titles(int $n): array
{
    $p = 1;
    while ($p * 2 <= $n) $p *= 2;
    $out = [];
    if ($n > $p) for ($s = 2 * ($n - $p); $s >= 2; $s /= 2) $out[] = 'Playoff · ' . copa_title($s);   /* o playoff até a final */
    for ($s = $p; $s >= 2; $s /= 2) $out[] = copa_title($s);
    return $out;
}

/* O endereço que se digita no jogo para entrar na sala deste jogo: o do mediador (10.66.0.1), ou o da vaga em que o
 * mediador abriu o jogo quando há jogos ao mesmo tempo (10.66.0.2...; o mediador informa em api/live.php). */
function room_addr(array $m): array
{
    $live = json_decode($m['live'] ?? '', true) ?: [];
    $web = $live['addr'] ?? (cfg('mediator_web') ?: '10.66.0.1');
    $slot = (int)($live['slot'] ?? 1);
    /* com o roteador do mediador, o CM do PC entra em qualquer jogo pelo mesmo IP (ele vê o time pelo IP do Radmin) */
    $router = kv_get('mediator_router') === '1';
    return ['web' => $web, 'slot' => $slot, 'radmin' => $slot <= 1 || $router ? (string)cfg('mediator_ip') : '', 'router' => $router];
}

/* As regras de horário entre jogos (em qualquer competição, o Host Manual fora): até 2 jogos no mesmo horário; um
 * horário diferente precisa de 30 min de folga de qualquer outro jogo marcado; e o mediador abre no máximo
 * mediator_slots jogos ao mesmo tempo (3), contando os que começam até 1 h antes ou depois. Os dois jogos de um
 * confronto de copa (ida e volta, no mesmo host) contam como um. */
const SAME_TIME_MAX = 2;
const SCHEDULE_GAP = 1800;
const SCHEDULE_RULE = 'Pode ter até 2 jogos no mesmo horário; horários diferentes precisam de pelo menos 30 minutos de diferença.';
function schedule_clash(array $m, int $t): ?array
{
    $sib = copa_sibling($m);
    $same = $near = [];
    foreach (all("SELECT x.* FROM matches x JOIN comps c ON c.id = x.comp_id WHERE x.status IN ('proposed','scheduled') AND x.sched_at IS NOT NULL
                  AND x.id <> ? AND c.format <> 'amistoso'", [$m['id']]) as $o) {   /* o Host Manual abre na hora, sem marcar */
        if ($sib && (int)$o['id'] === (int)$sib['id']) continue;
        $key = $o['tie'] ? $o['comp_id'] . '-' . $o['tie'] : 'm' . $o['id'];
        $d = abs(ts($o['sched_at']) - $t);
        if ($d === 0) $same[$key] = $o;
        elseif ($d < SCHEDULE_GAP) return $o + ['clash' => 'perto'];
        if ($d < 3600) $near[$key] = $o;
    }
    if (count($same) >= SAME_TIME_MAX) return reset($same) + ['clash' => 'cheio'];
    $slots = (int)(cfg('mediator_slots') ?: 3);
    if (count($near) >= $slots) return reset($near) + ['clash' => 'servidor'];
    return null;
}

/* O motivo de um horário recusado por schedule_clash, para o técnico. */
function schedule_clash_msg(array $o): string
{
    $at = date('H:i', ts($o['sched_at']));
    $game = (team((int)$o['home_id'])['name'] ?? '') . ' x ' . (team((int)$o['away_id'])['name'] ?? '');
    return match ($o['clash'] ?? '') {
        'cheio' => "Já tem " . SAME_TIME_MAX . " jogos marcados às $at desse dia. " . SCHEDULE_RULE,
        'servidor' => 'O servidor abre no máximo ' . (int)(cfg('mediator_slots') ?: 3) . ' jogos ao mesmo tempo, e já tem jogos marcados até 1 hora antes ou depois desse horário. Escolha outro.',
        default => "Já tem jogo marcado às $at desse dia ($game). " . SCHEDULE_RULE,
    };
}

/* Os jogos com a partida rolando agora no mediador (começada, e com notícia dele nos últimos 3 minutos). */
function live_matches(): array
{
    $out = [];
    foreach (all("SELECT m.id, m.live, h.name home, a.name away FROM matches m JOIN teams h ON h.id = m.home_id JOIN teams a ON a.id = m.away_id
                  WHERE m.status = 'scheduled' AND m.kicked_off IS NOT NULL") as $r) {
        $live = json_decode($r['live'] ?? '', true) ?: [];
        if (!empty($live['updated']) && time() - ts($live['updated']) < 180) $out[] = $r;
    }
    return $out;
}
