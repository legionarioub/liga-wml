<?php
/* Copa pelo ranking (formato "copa", ex.: Copa Zé Tulipa): mata-mata de ida e volta com cabeças de chave do ranking.
 *  - Playoff: quando o número de times não é potência de 2, os 2E piores (E = times além de 32, 16...) jogam um
 *    mata-mata entre si até a final, como no Copa Fácil (com 8: quartas, semi e final, uma por semana), 1º contra
 *    último deles (1×8, 4×5, 2×7, 3×6). Os E que chegam à rodada de E times (os 4 semifinalistas) completam a Copa nas
 *    vagas 29..32: o campeão do playoff, o vice e os outros dois (o mais bem colocado no ranking primeiro).
 *  - Depois, chaveamento fixo: 1×32, 16×17, 8×25... e os vencedores dos confrontos 1 e 2 se enfrentam, 3 e 4...
 *  - Cada confronto tem dois jogos na mesma rodada: a ida na casa do mais bem colocado e a volta na casa do outro.
 *    Os dois são marcados juntos e jogados no mesmo save: ida em 28/12 e volta em 29/12 (o mediador deixa todos com
 *    100% de condição para a volta). Vence quem fizer mais gols no agregado; empate: passa o mais bem colocado.
 *  - A moderação pode trocar os times de qualquer confronto (Painel → competição). */

/* Ordem do chaveamento para n vagas: 8 → 1,8,4,5,2,7,3,6 (pares consecutivos se enfrentam). */
function bracket_order(int $n): array
{
    $o = [1, 2];
    while (count($o) < $n) {
        $m = count($o) * 2;
        $x = [];
        foreach ($o as $s) { $x[] = $s; $x[] = $m + 1 - $s; }
        $o = $x;
    }
    return $o;
}

function copa_title(int $slots): string
{
    return [2 => 'Final', 4 => 'Semifinal', 8 => 'Quartas de final', 16 => 'Oitavas de final', 32 => '16 avos de final', 64 => '32 avos de final'][$slots] ?? "Fase de $slots";
}

/* Cabeça de chave de cada time da competição (1 = melhor). Sem número: depois de todos, pela ordem do id. */
function copa_seeds(array $comp): array
{
    $out = [];
    foreach (all('SELECT team_id, seed FROM comp_teams WHERE comp_id = ? ORDER BY COALESCE(seed, 9999), team_id', [$comp['id']]) as $i => $r)
        $out[(int)$r['team_id']] = $r['seed'] !== null ? (int)$r['seed'] : 1000 + $i;
    return $out;
}

/* Cabeças de chave pela ordem do Ranking WML (rank_clubs por PG); quem não está no ranking fica no fim. */
function copa_seed_from_ranking(array $comp): int
{
    require_once __DIR__ . '/ranking.php';
    rank_seed();
    rank_recompute();
    $find = rank_team_finder();
    $order = [];
    foreach (rank_clubs() as $c) { $t = $find($c['name'], $c['team_id'] ? (int)$c['team_id'] : null); if ($t && !in_array((int)$t['id'], $order, true)) $order[] = (int)$t['id']; }
    $ids = array_map('intval', array_column(all('SELECT team_id FROM comp_teams WHERE comp_id = ?', [$comp['id']]), 'team_id'));
    usort($ids, function ($a, $b) use ($order) {
        $x = array_search($a, $order, true); $y = array_search($b, $order, true);
        return [$x === false ? 999 : $x, $a] <=> [$y === false ? 999 : $y, $b];
    });
    foreach ($ids as $i => $t) upd('comp_teams', ['seed' => $i + 1], 'comp_id = ? AND team_id = ?', [$comp['id'], $t]);
    return count($ids);
}

/* Uma rodada de confrontos: $pairs = [[melhor, pior], ...] na ordem do chaveamento. */
function copa_round(array $comp, string $title, string $stage, array $pairs): int
{
    $num = (int)val('SELECT COALESCE(MAX(num), 0) FROM rounds WHERE comp_id = ?', [$comp['id']]) + 1;
    $rid = add_round($comp, $num, $title, $stage);
    /* a semana planejada pela moderação para esta fase (Painel → competição → Calendário das fases) */
    $plan = comp_settings($comp)['phase_weeks'][$title] ?? null;
    if ($plan && ($w = week_of($plan))) upd('rounds', $w, 'id = ?', [$rid]);
    $made = 0;
    foreach ($pairs as $k => [$a, $b]) {
        $tie = "$num-" . ($k + 1);
        if (!$b || !$a) {   /* folga */
            $t = $a ?: $b;
            ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rid, 'num' => (string)($k + 1), 'home_id' => $t, 'away_id' => $t, 'leg' => 1,
                'tie' => $tie, 'status' => 'approved', 'hg' => 0, 'ag' => 0, 'notes' => 'Folga (avança direto)']);
            continue;
        }
        ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rid, 'num' => ($k + 1) . 'A', 'home_id' => $a, 'away_id' => $b, 'leg' => 1, 'tie' => $tie]);
        ins('matches', ['comp_id' => $comp['id'], 'round_id' => $rid, 'num' => ($k + 1) . 'B', 'home_id' => $b, 'away_id' => $a, 'leg' => 2, 'tie' => $tie]);
        $made += 2;
    }
    return $made;
}

/* A primeira rodada: a fase 1 (os piores) ou, com potência de 2, o chaveamento todo. */
function copa_generate(array $comp): int
{
    $seeds = copa_seeds($comp);
    asort($seeds);
    $teams = array_keys($seeds);
    $n = count($teams);
    if ($n < 2) throw new RuntimeException('Escolha os times da copa primeiro.');
    $p = 1;
    while ($p * 2 <= $n) $p *= 2;
    $extra = $n - $p;
    if ($extra > 0) {
        $low = array_slice($teams, $p - $extra);              /* os 2E piores, em ordem */
        $pairs = [];
        $o = bracket_order(2 * $extra);
        for ($i = 0; $i < count($o); $i += 2) $pairs[] = [$low[$o[$i] - 1], $low[$o[$i + 1] - 1]];
        return copa_round($comp, 'Playoff · ' . copa_title(2 * $extra), 'pre', $pairs);
    }
    return copa_round($comp, copa_title($p), 'ko', copa_pairs($teams, $seeds));
}

/* Pares do chaveamento para os times em ordem de vaga (1..P); o mais bem colocado (cabeça de chave) manda a ida. */
function copa_pairs(array $slots, array $seeds): array
{
    $o = bracket_order(count($slots));
    $pairs = [];
    for ($i = 0; $i < count($o); $i += 2) {
        $a = $slots[$o[$i] - 1] ?? 0;
        $b = $slots[$o[$i + 1] - 1] ?? 0;
        if ($a && $b && ($seeds[$b] ?? 9999) < ($seeds[$a] ?? 9999)) [$a, $b] = [$b, $a];
        $pairs[] = [$a, $b];
    }
    return $pairs;
}

/* Vencedor de um confronto: agregado; empate, o mais bem colocado. null enquanto falta jogo. */
function copa_tie_winner(array $legs, array $seeds): ?int
{
    $g = [];
    foreach ($legs as $m) {
        if ($m['home_id'] == $m['away_id']) return (int)$m['home_id'];
        if (!in_array($m['status'], PLAYED, true) || $m['hg'] === null) return null;
        $g[(int)$m['home_id']] = ($g[(int)$m['home_id']] ?? 0) + (int)$m['hg'];
        $g[(int)$m['away_id']] = ($g[(int)$m['away_id']] ?? 0) + (int)$m['ag'];
    }
    if (count($g) !== 2) return null;
    [$x, $y] = array_keys($g);
    if ($g[$x] !== $g[$y]) return $g[$x] > $g[$y] ? $x : $y;
    return ($seeds[$x] ?? 9999) <= ($seeds[$y] ?? 9999) ? $x : $y;
}

/* Os confrontos de uma rodada, na ordem: [tie => [jogos]]. */
function copa_ties(int $round_id): array
{
    $ties = [];
    foreach (all('SELECT * FROM matches WHERE round_id = ? ORDER BY leg, id', [$round_id]) as $m) $ties[$m['tie']][] = $m;
    uksort($ties, fn($a, $b) => (int)explode('-', $a)[1] <=> (int)explode('-', $b)[1]);
    return $ties;
}

/* Agregado de um confronto para mostrar: [time => gols] na ordem da ida (null sem jogo). */
function copa_aggregate(array $legs): array
{
    $first = $legs[0];
    $g = [(int)$first['home_id'] => null, (int)$first['away_id'] => null];
    foreach ($legs as $m) {
        if (!in_array($m['status'], PLAYED, true) || $m['hg'] === null) continue;
        $g[(int)$m['home_id']] = ($g[(int)$m['home_id']] ?? 0) + (int)$m['hg'];
        $g[(int)$m['away_id']] = ($g[(int)$m['away_id']] ?? 0) + (int)$m['ag'];
    }
    return $g;
}

/* O playoff (os 2E piores, E = times além de 32): vai até a final, como no Copa Fácil (quartas, semi e final, uma por
 * semana). Entram na Copa os E que chegaram à rodada de E times (com 8 no playoff, os 4 semifinalistas), em ordem:
 * campeão, vice, depois quem caiu antes (o mais bem colocado no ranking primeiro). Devolve os times nessa ordem, ou null
 * enquanto o playoff não terminou. */
function copa_playoff_qualifiers(array $comp): ?array
{
    $seeds = copa_seeds($comp);
    $pre = all("SELECT * FROM rounds WHERE comp_id = ? AND stage = 'pre' ORDER BY num", [$comp['id']]);
    if (!$pre) return [];
    $last = end($pre);
    $lt = copa_ties((int)$last['id']);
    if (count($lt) !== 1) return null;                     /* a final do playoff ainda não existe */
    $w = copa_tie_winner(reset($lt), $seeds);
    if (!$w) return null;
    $e = count(copa_ties((int)$pre[0]['id']));             /* confrontos da 1ª rodada = vagas na Copa */
    /* quem caiu em cada rodada, da final para trás, até completar as vagas */
    $order = [$w];
    for ($i = count($pre) - 1; $i >= 0 && count($order) < $e; $i--) {
        $out = [];
        foreach (copa_ties((int)$pre[$i]['id']) as $legs) {
            $win = copa_tie_winner($legs, $seeds);
            foreach ([(int)$legs[0]['home_id'], (int)$legs[0]['away_id']] as $t) if ($t !== $win && !in_array($t, $order, true)) $out[] = $t;
        }
        usort($out, fn($x, $y) => ($seeds[$x] ?? 9999) <=> ($seeds[$y] ?? 9999));
        foreach ($out as $t) if (count($order) < $e) $order[] = $t;
    }
    return $order;
}

/* A próxima fase, com os vencedores da última rodada. */
function copa_next(array $comp): string
{
    $last = one("SELECT * FROM rounds WHERE comp_id = ? AND stage IN ('pre','ko') ORDER BY num DESC LIMIT 1", [$comp['id']]);
    if (!$last) return 'Gere a tabela primeiro.';
    $seeds = copa_seeds($comp);
    $ties = copa_ties((int)$last['id']);
    $win = [];
    foreach ($ties as $t => $legs) {
        $w = copa_tie_winner($legs, $seeds);
        if (!$w) return "O confronto {$legs[0]['num']} ({$last['title']}) ainda não terminou.";
        $win[] = $w;
    }
    $pairs_of = function (array $win) use ($seeds): array {
        $pairs = [];
        for ($i = 0; $i + 1 < count($win); $i += 2) {
            [$a, $b] = [$win[$i], $win[$i + 1]];
            if (($seeds[$b] ?? 9999) < ($seeds[$a] ?? 9999)) [$a, $b] = [$b, $a];
            $pairs[] = [$a, $b];
        }
        return $pairs;
    };
    if ($last['stage'] === 'pre' && count($win) > 1) {
        /* o playoff segue: semifinal, final */
        $title = 'Playoff · ' . copa_title(count($win));
        $n = copa_round($comp, $title, 'pre', $pairs_of($win));
        return "$title criada ($n jogos).";
    }
    if ($last['stage'] === 'pre') {
        /* fim do playoff: vagas 1..P-E pela cabeça de chave; as últimas, os classificados do playoff na ordem (campeão, vice...) */
        $q = copa_playoff_qualifiers($comp) ?: [];
        $played = [];
        foreach (all("SELECT m.home_id, m.away_id FROM matches m JOIN rounds r ON r.id = m.round_id WHERE r.comp_id = ? AND r.stage = 'pre'", [$comp['id']]) as $m) {
            $played[(int)$m['home_id']] = 1; $played[(int)$m['away_id']] = 1;
        }
        asort($seeds);
        $direct = array_values(array_filter(array_keys($seeds), fn($t) => !isset($played[$t])));
        $slots = array_merge($direct, $q);
        $slotseed = [];
        foreach ($slots as $i => $t) $slotseed[$t] = $i + 1;
        $n = copa_round($comp, copa_title(count($slots)), 'ko', copa_pairs($slots, $slotseed));
        return copa_title(count($slots)) . " criada ($n jogos).";
    }
    if (count($win) < 2) return 'Campeão: ' . (team($win[0])['name'] ?? '') . '.';
    $n = copa_round($comp, copa_title(count($win)), 'ko', $pairs_of($win));
    return copa_title(count($win)) . " criada ($n jogos).";
}

/* O outro jogo do confronto (ida ↔ volta), na copa. */
function copa_sibling(array $m): ?array
{
    if (empty($m['tie'])) return null;
    $c = one('SELECT format FROM comps WHERE id = ?', [$m['comp_id']]);
    if (!in_array($c['format'] ?? '', ['copa', 'amistoso'], true)) return null;   /* amistoso também é ida e volta */
    return one('SELECT * FROM matches WHERE comp_id = ? AND tie = ? AND id <> ? AND home_id <> away_id', [$m['comp_id'], $m['tie'], $m['id']]);
}

/* O jogo que comanda a marcação do confronto: a ida, ou a volta se a ida já foi jogada. */
function copa_primary(array $m): array
{
    $sib = copa_sibling($m);
    if (!$sib) return $m;
    $first = (int)$m['leg'] === 1 ? $m : $sib;
    $second = (int)$m['leg'] === 1 ? $sib : $m;
    return in_array($first['status'], PLAYED, true) ? $second : $first;
}

/* Depois de marcar, confirmar, remarcar ou WO num jogo da copa: o outro jogo do confronto acompanha (os dois são
 * marcados juntos e jogados no mesmo save). */
function copa_sync(int $id): void
{
    $m = one('SELECT * FROM matches WHERE id = ?', [$id]);
    $sib = $m ? copa_sibling($m) : null;
    if (!$sib || in_array($sib['status'], ['preliminary', 'approved'], true) || $sib['status'] === 'wo' && $m['status'] !== 'wo') return;
    if (in_array($m['status'], ['preliminary', 'approved'], true)) return;   /* um resultado não leva o outro jogo junto */
    $row = ['status' => $m['status'], 'sched_at' => $m['sched_at'], 'prop_team' => $m['prop_team'], 'deadline_until' => $m['deadline_until'],
            'ok_home' => $m['ok_away'], 'ok_away' => $m['ok_home'], 'reschedules' => $m['reschedules'], 'interrupt_req' => 0];
    if ($m['status'] === 'wo') {
        $g = max((int)$m['hg'], (int)$m['ag']);
        $row += ['wo_team' => $m['wo_team'], 'hg' => (int)$m['wo_team'] === (int)$sib['home_id'] ? $g : 0,
                 'ag' => (int)$m['wo_team'] === (int)$sib['away_id'] ? $g : 0, 'finished_at' => $m['finished_at']];
    }
    upd('matches', $row, 'id = ?', [$sib['id']]);
}

/* A moderação troca os times de um confronto (a ida em casa de $a). */
function copa_set_tie(array $comp, string $tie, int $a, int $b): void
{
    $legs = all('SELECT * FROM matches WHERE comp_id = ? AND tie = ? ORDER BY leg, id', [$comp['id'], $tie]);
    if (!$legs) throw new RuntimeException('Confronto não encontrado.');
    if (!$a || !$b || $a === $b) throw new RuntimeException('Escolha dois times diferentes.');
    foreach ($legs as $m) if (in_array($m['status'], PLAYED, true) && $m['home_id'] != $m['away_id']) throw new RuntimeException('Este confronto já tem jogo disputado.');
    foreach ($legs as $m) upd('matches', (int)$m['leg'] === 2 ? ['home_id' => $b, 'away_id' => $a] : ['home_id' => $a, 'away_id' => $b, 'status' => 'pending', 'notes' => null], 'id = ?', [$m['id']]);
    if (count($legs) === 1) {   /* era folga: cria a volta */
        $l = $legs[0];
        upd('matches', ['num' => (int)$l['num'] . 'A', 'hg' => null, 'ag' => null], 'id = ?', [$l['id']]);
        ins('matches', ['comp_id' => $comp['id'], 'round_id' => $l['round_id'], 'num' => (int)$l['num'] . 'B', 'home_id' => $b, 'away_id' => $a, 'leg' => 2, 'tie' => $tie]);
    }
}

/* ---------- O chaveamento para mostrar (como no Copa Fácil): o playoff e a copa inteira até a final. As fases ainda
 * não criadas aparecem em aberto com as posições do ranking que se enfrentam ("Venc. 1º x 32º"), e cada fase com a
 * sua semana (uma fase por semana). Cada coluna: ['title', 'when', 'boxes' => [caixa]]; caixa: ['label', 'href',
 * 'key' => [melhor posição de cada lado], 'rows' => [[team, seed, text, ida, volta, win], ...]]. ---------- */
function copa_bracket(array $comp): array
{
    $seeds = copa_seeds($comp);
    $s = comp_settings($comp);
    $rounds = all("SELECT * FROM rounds WHERE comp_id = ? AND stage IN ('pre','ko') ORDER BY num", [$comp['id']]);
    $pres = []; $ko = [];
    foreach ($rounds as $r) { if ($r['stage'] === 'pre') $pres[] = $r; else $ko[] = $r; }
    $pre = $pres[0] ?? null;
    $sd = fn(int $t) => $t && ($seeds[$t] ?? 9999) < 1000 ? $seeds[$t] : null;
    $row = fn(int $t, string $text = '', $g1 = null, $g2 = null, $win = null) =>
        ['team' => $t, 'seed' => $sd($t), 'text' => $text, 'g1' => $g1, 'g2' => $g2, 'win' => $win];
    $week = fn(?int $t) => $t ? date('d/m', $t) . ' a ' . date('d/m', $t + 6 * 86400) : '';
    $last_start = 0;
    $when = function (?array $r, string $title) use ($s, &$last_start, $week): string {
        if ($r && $r['starts']) { $last_start = ts($r['starts']); return $week($last_start); }
        $plan = $s['phase_weeks'][$title] ?? null;
        if ($plan && ($w = week_of($plan))) { $last_start = ts($w['starts']); return $week($last_start); }
        if ($last_start) { $last_start += 7 * 86400; return $week($last_start); }   /* a semana seguinte à fase anterior */
        return '';
    };
    /* as caixas de uma rodada criada; também o vencedor e as posições de cada confronto */
    $real = function (array $r) use ($seeds, $row): array {
        $boxes = []; $win = [];
        $k = 0;
        foreach (copa_ties((int)$r['id']) as $legs) {
            $k++;
            $w = copa_tie_winner($legs, $seeds);
            $win[] = $w;
            $l1 = $legs[0]; $l2 = $legs[1] ?? null;
            $played = fn($m) => $m && in_array($m['status'], PLAYED, true) && $m['hg'] !== null;
            $a = (int)$l1['home_id']; $b = (int)$l1['away_id'];
            if ($a === $b) {
                $rows = [$row($a, '', null, null, true), $row(0, 'Folga')];
            } else {
                $rows = [$row($a, '', $played($l1) ? (int)$l1['hg'] : null, $played($l2) ? (int)$l2['ag'] : null, $w ? $w === $a : null),
                         $row($b, '', $played($l1) ? (int)$l1['ag'] : null, $played($l2) ? (int)$l2['hg'] : null, $w ? $w === $b : null)];
            }
            $boxes[] = ['label' => $r['title'] . " #$k", 'href' => 'jogo.php?id=' . (int)$l1['id'], 'rows' => $rows,
                        'key' => [$seeds[$a] ?? 999, $a === $b ? 999 : ($seeds[$b] ?? 999)]];
        }
        return [$boxes, $win];
    };
    $pos = fn(int $n) => $n < 999 ? $n . 'º' : '?';
    $out = ['pre' => [], 'ko' => []];
    /* o playoff até a final (quartas, semi, final, uma por semana), as fases ainda não criadas em aberto; e a coluna das
     * vagas que ele dá na Copa (campeão, vice, semifinalistas) */
    $q = [];
    if ($pre) {
        $win = [];
        foreach ($pres as $i => $r) {
            [$boxes, $nwin] = $real($r);
            $out['pre'][] = ['title' => $r['title'], 'when' => $when($r, $r['title']), 'boxes' => $boxes];
            $win = $nwin;
        }
        $size = count(end($out['pre'])['boxes']);
        while ($size > 1) {
            $size = intdiv($size, 2);
            $title = 'Playoff · ' . copa_title($size * 2);
            $prevb = end($out['pre'])['boxes'];
            $boxes = []; $nwin = [];
            for ($j = 0; $j < $size; $j++) {
                $fa = $prevb[2 * $j] ?? null; $fb = $prevb[2 * $j + 1] ?? null;
                $wa = $win[2 * $j] ?? null; $wb = $win[2 * $j + 1] ?? null;
                $boxes[] = ['label' => $title . ' #' . ($j + 1), 'href' => null, 'key' => [$fa ? min($fa['key']) : 999, $fb ? min($fb['key']) : 999],
                            'rows' => [$row((int)$wa, $wa ? '' : 'Venc. ' . $pos($fa['key'][0] ?? 999) . ' x ' . $pos($fa['key'][1] ?? 999)),
                                       $row((int)$wb, $wb ? '' : 'Venc. ' . $pos($fb['key'][0] ?? 999) . ' x ' . $pos($fb['key'][1] ?? 999))]];
                $nwin[] = null;
            }
            $out['pre'][] = ['title' => $title, 'when' => $when(null, $title), 'boxes' => $boxes];
            $win = $nwin;
        }
        $e = count($out['pre'][0]['boxes']);
        $qual = copa_playoff_qualifiers($comp) ?: [];
        $lab = fn(int $k) => $k === 0 ? 'Campeão do playoff' : ($k === 1 ? 'Vice do playoff' : ($k < 4 ? 'Semifinalista do playoff' : 'Classificado do playoff'));
        $first = $n0 = 0;
        $n0 = count($seeds); $p0 = 1; while ($p0 * 2 <= $n0) $p0 *= 2;
        for ($k = 0; $k < $e; $k++) {
            $t = (int)($qual[$k] ?? 0);
            $q[] = ['t' => $t, 'text' => $lab($k)];
        }
        $boxes = [];
        foreach ($q as $k => $x)
            $boxes[] = ['label' => 'Vaga ' . ($p0 - $e + $k + 1) . 'º na Copa', 'href' => null, 'key' => [999, 999],
                        'rows' => [$row($x['t'], $x['t'] ? '' : $x['text'], null, null, $x['t'] ? true : null)]];
        $out['pre'][] = ['title' => 'Classificados para a Copa', 'when' => '', 'boxes' => $boxes, 'single' => true];
        /* a final do playoff liga a esta coluna 1 a 1 */
        $out['pre'][count($out['pre']) - 2]['single'] = true;
    }
    /* a primeira fase da copa: a criada, ou a planejada (vagas diretas + vencedores do playoff) */
    $n = count($seeds);
    $p = 1; while ($p * 2 <= $n) $p *= 2;
    if ($ko) {
        [$boxes, $win] = $real($ko[0]);
        $out['ko'][] = ['title' => $ko[0]['title'], 'when' => $when($ko[0], $ko[0]['title']), 'boxes' => $boxes];
    } else {
        if ($n < 2) return $out;
        asort($seeds);
        $teams = array_keys($seeds);
        $direct = $pre ? array_slice($teams, 0, $p - ($n - $p)) : $teams;
        $slots = array_merge(array_map(fn($t) => ['t' => (int)$t, 'text' => ''], $direct), $q);
        $o = bracket_order($p);
        $boxes = []; $win = [];
        for ($i = 0; $i < count($o); $i += 2) {
            $a = $slots[$o[$i] - 1] ?? ['t' => 0, 'text' => '—'];
            $b = $slots[$o[$i + 1] - 1] ?? ['t' => 0, 'text' => '—'];
            $boxes[] = ['label' => copa_title($p) . ' #' . (count($boxes) + 1), 'href' => null, 'key' => [$o[$i], $o[$i + 1]],
                        'rows' => [$row($a['t'], $a['t'] ? '' : $a['text']), $row($b['t'], $b['t'] ? '' : $b['text'])]];
            $win[] = null;
        }
        $out['ko'][] = ['title' => copa_title($p), 'when' => $when(null, copa_title($p)), 'boxes' => $boxes];
    }
    /* as fases seguintes: as criadas; depois, em aberto até a final, com as posições que se enfrentam */
    $size = count($out['ko'][0]['boxes']);
    $ri = 1;
    while ($size > 1) {
        $size = intdiv($size, 2);
        $title = copa_title($size * 2);
        $prevb = end($out['ko'])['boxes'];
        if (isset($ko[$ri])) {
            [$boxes, $nwin] = $real($ko[$ri]);
            $out['ko'][] = ['title' => $ko[$ri]['title'], 'when' => $when($ko[$ri], $ko[$ri]['title']), 'boxes' => $boxes];
            $win = $nwin;
        } else {
            $boxes = []; $nwin = [];
            for ($j = 0; $j < $size; $j++) {
                $fa = $prevb[2 * $j] ?? null; $fb = $prevb[2 * $j + 1] ?? null;
                $wa = $win[2 * $j] ?? null; $wb = $win[2 * $j + 1] ?? null;
                $ta = $fa ? 'Venc. ' . $pos($fa['key'][0]) . ' x ' . $pos($fa['key'][1]) : '—';
                $tb2 = $fb ? 'Venc. ' . $pos($fb['key'][0]) . ' x ' . $pos($fb['key'][1]) : '—';
                $boxes[] = ['label' => $title . ' #' . ($j + 1), 'href' => null,
                            'key' => [$fa ? min($fa['key']) : 999, $fb ? min($fb['key']) : 999],
                            'rows' => [$row((int)$wa, $wa ? '' : $ta), $row((int)$wb, $wb ? '' : $tb2)]];
                $nwin[] = null;
            }
            $out['ko'][] = ['title' => $title, 'when' => $when(null, $title), 'boxes' => $boxes];
            $win = $nwin;
        }
        $ri++;
    }
    return $out;
}
