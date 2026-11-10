<?php
/* Ranking de clubes WML: tudo no banco (rank_clubs, rank_titles) e editado no Painel → Ranking WML. Na primeira vez
 * os dados entram da última versão da planilha da liga (inc/ranking/*.csv); depois a planilha não é mais usada. */

const RANK_FAMS = ['Série A', 'Série B', 'Copa', 'Recopa'];
const RANK_FAM_IC = ['Série A' => '🥇', 'Série B' => '🥈', 'Copa' => '🏆', 'Recopa' => '⭐'];
const RANK_SETS = ['' => 'Geral', 'c_' => 'Casa', 'f_' => 'Fora'];
const RANK_NUMS = ['j' => 'J', 'v' => 'V', 'e' => 'E', 'd' => 'D', 'gp' => 'GP', 'gc' => 'GC'];
/* A tabela de pontos do ranking (só informativa por enquanto; quando for automático, é ela que vale). */
const RANK_RULES_DEFAULT = [
    ['comp' => 'Série A', 'champ' => 20, 'vice' => 10, 'win' => 6, 'draw' => 2, 'adv' => 2],
    ['comp' => 'Copa Zé Tulipa', 'champ' => 20, 'vice' => 10, 'win' => 6, 'draw' => 2, 'adv' => 2],
    ['comp' => 'Série B', 'champ' => 10, 'vice' => 5, 'win' => 3, 'draw' => 1, 'adv' => 1],
    ['comp' => 'Recopa', 'champ' => 10, 'vice' => 5, 'win' => 0, 'draw' => 0, 'adv' => 0],
];

function club_key(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = ascii($s) ?: $s;
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    $s = preg_replace('/\b(fc|ec|cm|club|clube|futebol)\b/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function rank_family(string $comp): string
{
    $k = club_key($comp);
    if (str_starts_with($k, 'recopa')) return 'Recopa';
    if (str_starts_with($k, 'copa')) return 'Copa';
    if (str_contains($k, 'serie b')) return 'Série B';
    return 'Série A';
}

function rank_rules(): array
{
    $r = json_decode(kv_get('rank_rules') ?? '', true);
    return is_array($r) && $r ? $r : RANK_RULES_DEFAULT;
}

/* Saldo e aproveitamento (vitória 3, empate 1, como na planilha). */
function rank_calc(array $c, string $p = ''): array
{
    $j = (int)$c[$p . 'j'];
    return ['s' => (int)$c[$p . 'gp'] - (int)$c[$p . 'gc'], 'pct' => $j ? ((int)$c[$p . 'v'] * 3 + (int)$c[$p . 'e']) * 100 / ($j * 3) : 0.0];
}

function rank_clubs(): array
{
    return all('SELECT * FROM rank_clubs ORDER BY pg DESC, name');
}

function rank_titles(): array
{
    return all("SELECT * FROM rank_titles ORDER BY COALESCE(started, '9999-12-31'), id");
}

/* O time do site (escudo, página) de um clube do ranking: o escolhido no painel, senão pelo nome. */
function rank_team_finder(): callable
{
    $teams = all('SELECT * FROM teams');
    $byid = [];
    $bykey = [];
    foreach ($teams as $t) {
        $byid[(int)$t['id']] = $t;
        $bykey[club_key($t['name'])] = $t;
        if (!empty($t['game_name'])) $bykey[club_key($t['game_name'])] ??= $t;
    }
    return function (string $name, ?int $id = null) use ($byid, $bykey): ?array {
        if ($id && isset($byid[$id])) return $byid[$id];
        $k = club_key($name);
        if (isset($bykey[$k])) return $bykey[$k];
        foreach ($bykey as $lk => $t) if (strlen($k) >= 4 && strlen($lk) >= 4 && (str_contains($lk, $k) || str_contains($k, $lk))) return $t;
        return null;
    };
}

/* Nome do título → nome do clube do ranking ("Fúria" → "Furia FC"); quem saiu da liga fica com o nome do título. */
function rank_club_name_finder(array $clubs): callable
{
    return function (string $name) use ($clubs): string {
        $k = club_key($name);
        if ($k === '') return '';
        foreach ($clubs as $c) if (club_key($c['name']) === $k) return $c['name'];
        foreach ($clubs as $c) { $ck = club_key($c['name']); if (strlen($k) >= 4 && (str_contains($ck, $k) || str_contains($k, $ck))) return $c['name']; }
        return trim($name);
    };
}

/* Primeira vez: carrega a última versão da planilha (inc/ranking/*.csv) no banco. */
function rank_seed(): void
{
    if (kv_get('rank_seeded')) return;
    $dir = __DIR__ . '/ranking';
    $num = fn($v) => (int)round((float)str_replace(['.', ','], ['', '.'], trim((string)$v)));
    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    if (!(int)val('SELECT COUNT(*) FROM rank_clubs') && is_file("$dir/geral.csv")) {
        $h = fopen("$dir/geral.csv", 'r');
        fgetcsv($h, 0, ',', '"', '');
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if (trim($r[1] ?? '') === '') continue;
            $row = ['name' => trim($r[1]), 'coach' => trim($r[2] ?? '') ?: null, 'pg' => $num($r[3])];
            foreach (['' => 4, 'c_' => 12, 'f_' => 20] as $p => $i)
                foreach (array_keys(RANK_NUMS) as $n => $k) $row[$p . $k] = $num($r[$i + $n] ?? 0);
            ins('rank_clubs', $row);
        }
        fclose($h);
    }
    if (!(int)val('SELECT COUNT(*) FROM rank_titles') && is_file("$dir/titulos.csv")) {
        $h = fopen("$dir/titulos.csv", 'r');
        fgetcsv($h, 0, ',', '"', '');
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if (trim($r[1] ?? '') === '' || trim($r[3] ?? '') === '') continue;
            $d = DateTime::createFromFormat('d/m/Y', trim($r[0]));
            ins('rank_titles', ['comp' => trim($r[1]), 'edition' => trim($r[2]) ?: null, 'started' => $d ? $d->format('Y-m-d') : null,
                'champion' => trim($r[3]), 'vice' => trim($r[4] ?? '') ?: null, 'link' => preg_match('#^https?://#', trim($r[5] ?? '')) ? trim($r[5]) : null]);
        }
        fclose($h);
    }
    if ($own) db()->commit();
    kv_set('rank_seeded', '1');
}

/* ---------- Ranking automático (Painel → Ranking WML → "Atualizar automaticamente a partir de agora") ----------
 * Ao ligar, guarda a tabela do jeito que a moderação deixou (a base, kv rank_base) e a hora (kv rank_auto). Daí em
 * diante o ranking é sempre base + o que aconteceu depois: cada jogo aprovado (J/V/E/D/GP/GC no geral e em casa ou
 * fora, e os pontos da tabela de pontos: vitória, empate, passar de fase na copa) e cada competição terminada (campeão e
 * vice ganham os pontos e o título entra na lista de títulos). Recalcula tudo a cada vez: corrigir um resultado corrige
 * o ranking. Amistosos não contam. Editar a tabela com o automático ligado ajusta a base. Desligar mantém os números. */
function rank_auto(): int { return (int)(kv_get('rank_auto') ?? 0); }

/* a regra de pontos de uma competição (pela família: Série A, Série B, Copa, Recopa) */
function rank_rule_for(array $comp): array
{
    $fam = rank_family($comp['name']);
    foreach (rank_rules() as $r) if (rank_family($r['comp']) === $fam) return $r;
    return ['comp' => $fam, 'champ' => 0, 'vice' => 0, 'win' => 0, 'draw' => 0, 'adv' => 0];
}

/* campeão e vice de uma competição terminada (null enquanto não terminou) */
function rank_comp_result(array $comp): ?array
{
    if (is_friendly($comp)) return null;
    $open = (int)val("SELECT COUNT(*) FROM matches WHERE comp_id = ? AND home_id <> away_id AND status NOT IN ('approved','wo','cancelled')", [$comp['id']]);
    if ($open || !(int)val('SELECT COUNT(*) FROM matches WHERE comp_id = ?', [$comp['id']])) return null;
    /* com mata-mata: a final */
    $last = one("SELECT * FROM rounds WHERE comp_id = ? AND stage IN ('ko','pre') ORDER BY num DESC LIMIT 1", [$comp['id']]);
    if ($last) {
        $legs = all('SELECT * FROM matches WHERE round_id = ? ORDER BY leg, id', [$last['id']]);
        $ties = [];
        foreach ($legs as $m) $ties[$m['tie'] ?: $m['id']][] = $m;
        if (count($ties) !== 1) return null;   /* a final ainda não foi criada */
        $legs = reset($ties);
        $w = $comp['format'] === 'copa' ? copa_tie_winner($legs, copa_seeds($comp)) : tie_winner($legs);
        if (!$w) return null;
        $o = (int)$legs[0]['home_id'] === $w ? (int)$legs[0]['away_id'] : (int)$legs[0]['home_id'];
        return [$w, $o];
    }
    /* pontos corridos / grupos: o primeiro e o segundo (todos os grupos juntos, pelos critérios da tabela) */
    $all = [];
    foreach (standings($comp) as $rows) foreach ($rows as $r) $all[] = $r;
    usort($all, fn($a, $b) => [$b['p'], $b['v'], $b['gp'] - $b['gc'], $b['gp']] <=> [$a['p'], $a['v'], $a['gp'] - $a['gc'], $a['gp']]);
    return count($all) >= 2 ? [(int)$all[0]['team_id'], (int)$all[1]['team_id']] : null;
}

/* o que mudou desde que o automático foi ligado: [clube => [coluna => +n]] e os títulos [[comp, edição, início, campeão, vice]] */
function rank_contrib(int $since, array &$clubs): array
{
    $find = rank_team_finder();
    /* time do site → clube do ranking (o ligado no painel, senão pelo nome); time sem clube: clube novo */
    $club_of = function (int $team) use (&$clubs, $find): int {
        foreach ($clubs as $c) if ((int)$c['team_id'] === $team) return (int)$c['id'];
        foreach ($clubs as $c) { $t = $find($c['name'], $c['team_id'] ? (int)$c['team_id'] : null); if ($t && (int)$t['id'] === $team) return (int)$c['id']; }
        $t = team($team);
        $id = ins('rank_clubs', ['name' => mb_substr($t['name'] ?? ('Time ' . $team), 0, 100), 'team_id' => $team, 'pg' => 0]);
        $clubs[] = one('SELECT * FROM rank_clubs WHERE id = ?', [$id]);
        return $id;
    };
    $add = [];
    $plus = function (int $club, string $k, int $n) use (&$add) { if ($n) $add[$club][$k] = ($add[$club][$k] ?? 0) + $n; };
    $after = date('Y-m-d H:i:s', $since);
    $titles = [];
    foreach (all("SELECT * FROM comps WHERE format <> 'amistoso'") as $comp) {
        $rule = rank_rule_for($comp);
        $ms = all("SELECT * FROM matches WHERE comp_id = ? AND status IN ('approved','wo') AND home_id <> away_id AND hg IS NOT NULL
                   AND COALESCE(approved_at, finished_at) >= ?", [$comp['id'], $after]);
        foreach ($ms as $m) {
            $h = $club_of((int)$m['home_id']); $a = $club_of((int)$m['away_id']);
            foreach ([[$h, 'c_', (int)$m['hg'], (int)$m['ag']], [$a, 'f_', (int)$m['ag'], (int)$m['hg']]] as [$c, $p, $f, $s]) {
                $r = $f > $s ? 'v' : ($f < $s ? 'd' : 'e');
                foreach (['', $p] as $pre) { $plus($c, $pre . 'j', 1); $plus($c, $pre . $r, 1); $plus($c, $pre . 'gp', $f); $plus($c, $pre . 'gc', $s); }
                $plus($c, 'pg', $r === 'v' ? (int)$rule['win'] : ($r === 'e' ? (int)$rule['draw'] : 0));
            }
        }
        /* passar de fase no mata-mata (confronto inteiro aprovado depois de ligar) */
        if ((int)$rule['adv'] && in_array($comp['format'], ['copa', 'cup'], true)) {
            $seeds = $comp['format'] === 'copa' ? copa_seeds($comp) : [];
            foreach (all("SELECT * FROM rounds WHERE comp_id = ? AND stage IN ('ko','pre')", [$comp['id']]) as $rd) {
                $ties = [];
                foreach (all('SELECT * FROM matches WHERE round_id = ? ORDER BY leg, id', [$rd['id']]) as $m) $ties[$m['tie'] ?: $m['id']][] = $m;
                foreach ($ties as $legs) {
                    if ((int)$legs[0]['home_id'] === (int)$legs[0]['away_id']) continue;
                    $lastAt = max(array_map(fn($m) => (string)($m['approved_at'] ?? $m['finished_at'] ?? ''), $legs));
                    if ($lastAt < $after) continue;
                    $w = $comp['format'] === 'copa' ? copa_tie_winner($legs, $seeds) : tie_winner($legs);
                    if ($w) $plus($club_of($w), 'pg', (int)$rule['adv']);
                }
            }
        }
        /* campeão e vice de competição que terminou depois de ligar */
        $res = rank_comp_result($comp);
        $endAt = (string)val("SELECT MAX(COALESCE(approved_at, finished_at)) FROM matches WHERE comp_id = ?", [$comp['id']]);
        if ($res && $endAt >= $after) {
            [$w, $v] = $res;
            $cw = $club_of($w); $cv = $club_of($v);
            $plus($cw, 'pg', (int)$rule['champ']);
            $plus($cv, 'pg', (int)$rule['vice']);
            $name = fn($id) => (string)(array_values(array_filter($clubs, fn($c) => (int)$c['id'] === $id))[0]['name'] ?? '');
            preg_match('/(\d+)\s*[ªº°]?\s*Edi/u', $comp['name'], $ed);
            $titles[] = ['comp' => rank_family($comp['name']), 'edition' => $ed[1] ?? null,
                         'started' => substr((string)val('SELECT MIN(starts) FROM rounds WHERE comp_id = ?', [$comp['id']]), 0, 10) ?: null,
                         'champion' => $name($cw), 'vice' => $name($cv), 'key' => 'comp-' . $comp['id']];
        }
    }
    return [$add, $titles];
}

const RANK_COLS = ['pg', 'j', 'v', 'e', 'd', 'gp', 'gc', 'c_j', 'c_v', 'c_e', 'c_d', 'c_gp', 'c_gc', 'f_j', 'f_v', 'f_e', 'f_d', 'f_gp', 'f_gc'];

/* Liga: a tabela de agora vira a base. */
function rank_auto_start(): void
{
    $base = [];
    foreach (all('SELECT * FROM rank_clubs') as $c) foreach (RANK_COLS as $k) $base[(int)$c['id']][$k] = (int)$c[$k];
    kv_set('rank_base', json_encode($base));
    kv_set('rank_auto', (string)time());
}

/* Com o automático ligado: base + o que aconteceu depois, nos clubes; e os títulos novos. */
function rank_recompute(): void
{
    $since = rank_auto();
    if (!$since) return;
    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    $clubs = all('SELECT * FROM rank_clubs');
    [$add, $titles] = rank_contrib($since, $clubs);
    $base = json_decode(kv_get('rank_base') ?? '', true) ?: [];
    foreach ($clubs as $c) {
        $id = (int)$c['id'];
        $row = [];
        foreach (RANK_COLS as $k) $row[$k] = (int)($base[$id][$k] ?? 0) + (int)($add[$id][$k] ?? 0);
        upd('rank_clubs', $row, 'id = ?', [$id]);
    }
    /* os títulos automáticos: um por competição (a moderação pode editar depois na lista) */
    $done = json_decode(kv_get('rank_auto_titles') ?? '', true) ?: [];
    foreach ($titles as $t) {
        if (isset($done[$t['key']]) && one('SELECT id FROM rank_titles WHERE id = ?', [$done[$t['key']]])) continue;
        $k = $t['key']; unset($t['key']);
        $done[$k] = ins('rank_titles', $t);
    }
    kv_set('rank_auto_titles', json_encode($done));
    if ($own) db()->commit();
}

/* Editar a tabela com o automático ligado: o que a moderação deixou passa a ser o valor de agora (a base se ajusta). */
function rank_rebase(): void
{
    $since = rank_auto();
    if (!$since) return;
    $clubs = all('SELECT * FROM rank_clubs');
    [$add] = rank_contrib($since, $clubs);
    $base = [];
    foreach (all('SELECT * FROM rank_clubs') as $c) foreach (RANK_COLS as $k) $base[(int)$c['id']][$k] = (int)$c[$k] - (int)($add[(int)$c['id']][$k] ?? 0);
    kv_set('rank_base', json_encode($base));
}
