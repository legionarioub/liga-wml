<?php
/* Equipe da rodada: 11 da rodada numa tática, banco, jogador e treinador da rodada. A moderação monta em
 * Painel → Equipe da rodada (com sugestão pelas notas do mediador) e publica; o site mostra em equipe-da-rodada.php.
 * Guardada em team_week (uma por rodada), data JSON:
 *   {slots: [{name, team_id, rating}], bench: [{pos, name, team_id, rating}],
 *    star: {name, team_id, pos, rating, stat_label, stat_value, result}, coach: {team_id, text}} */

declare(strict_types=1);

/* As táticas: as posições (sigla, x e y em % do campo, o ataque em cima) na ordem do formulário. */
const TW_FORMATIONS = [
    '4-4-2' => [['GR', 50, 89], ['DR', 85, 70], ['DC', 62, 74], ['DC', 38, 74], ['DL', 15, 70], ['MR', 85, 45], ['MC', 62, 49], ['MC', 38, 49], ['ML', 15, 45], ['SC', 62, 17], ['SC', 38, 17]],
    '4-3-3' => [['GR', 50, 89], ['DR', 85, 70], ['DC', 62, 74], ['DC', 38, 74], ['DL', 15, 70], ['MC', 74, 49], ['MC', 50, 53], ['MC', 26, 49], ['AMR', 82, 24], ['SC', 50, 16], ['AML', 18, 24]],
    '4-1-2-1-2' => [['GR', 50, 89], ['DR', 85, 70], ['DC', 62, 74], ['DC', 38, 74], ['DL', 15, 70], ['DMC', 50, 58], ['MC', 72, 45], ['MC', 28, 45], ['AMC', 50, 32], ['SC', 66, 15], ['SC', 34, 15]],
    '4-2-3-1' => [['GR', 50, 89], ['DR', 85, 70], ['DC', 62, 74], ['DC', 38, 74], ['DL', 15, 70], ['DMC', 63, 56], ['DMC', 37, 56], ['AMR', 82, 33], ['AMC', 50, 34], ['AML', 18, 33], ['SC', 50, 14]],
    '3-5-2' => [['GR', 50, 89], ['DC', 72, 73], ['DC', 50, 76], ['DC', 28, 73], ['MR', 88, 46], ['MC', 66, 50], ['DMC', 50, 58], ['MC', 34, 50], ['ML', 12, 46], ['SC', 62, 16], ['SC', 38, 16]],
    '5-3-2' => [['GR', 50, 89], ['DR', 88, 62], ['DC', 69, 75], ['DC', 50, 77], ['DC', 31, 75], ['DL', 12, 62], ['MC', 72, 47], ['MC', 50, 50], ['MC', 28, 47], ['SC', 62, 16], ['SC', 38, 16]],
];
const TW_BENCH = ['GR', 'DR', 'DC', 'DL', 'DMC', 'MC', 'AMR', 'AML', 'SC'];

/* A sigla de uma posição do elenco (team_players.position, como o jogo escreve). */
function tw_pos(?string $p): string
{
    $k = mb_strtolower(trim((string)$p));
    $k = iconv('UTF-8', 'ASCII//TRANSLIT', $k) ?: $k;
    $dir = str_contains($k, 'dir') || preg_match('/\br\b/', $k);
    $esq = str_contains($k, 'esq') || preg_match('/\bl\b/', $k);
    $side = fn($c, $r, $l) => $dir ? $r : ($esq ? $l : $c);
    if ($k === '' ) return '';
    if (str_contains($k, 'gol') || $k === 'gk' || str_contains($k, 'gr')) return 'GR';
    if (str_contains($k, 'lateral') || str_contains($k, 'ala')) return $side('DC', 'DR', 'DL');
    if (str_contains($k, 'zague') || str_contains($k, 'libero') || str_starts_with($k, 'd')) return $side('DC', 'DR', 'DL');
    if (str_contains($k, 'volante')) return 'DMC';
    if (str_contains($k, 'meia-atac') || str_contains($k, 'meia atac')) return 'AMC';
    if (str_contains($k, 'ponta')) return $side('AMC', 'AMR', 'AML');
    if (str_contains($k, 'atacante') || str_contains($k, 'centroav') || $k === 'sc' || str_starts_with($k, 'f')) return 'SC';
    if (str_contains($k, 'meia') || str_starts_with($k, 'm')) return $side('MC', 'MR', 'ML');
    return '';
}

/* O grupo de uma sigla, para a sugestão (quem joga numa posição do mesmo grupo serve). */
function tw_group(string $p): string
{
    return match ($p) { 'GR' => 'G', 'DR', 'DL', 'DC' => 'D', 'DMC', 'MC', 'MR', 'ML' => 'M', 'AMC', 'AMR', 'AML' => 'A', 'SC' => 'S', default => '' };
}

/* Os jogadores da rodada (das estatísticas do mediador): nome, time, nota, posição e números, o melhor jogo de cada um. */
function tw_candidates(array $round): array
{
    $season = (int)val('SELECT season_id FROM comps WHERE id = ?', [$round['comp_id']]);
    $pos = [];
    foreach (all('SELECT team_id, player, position FROM team_players WHERE season_id = ?', [$season]) as $r) $pos[$r['team_id'] . '|' . $r['player']] = $r['position'];
    $out = [];
    foreach (all("SELECT x.*, m.home_id, m.away_id, m.hg, m.ag FROM match_players x JOIN matches m ON m.id = x.match_id
                  WHERE m.round_id = ? AND m.status IN ('preliminary','approved') AND x.rating IS NOT NULL", [$round['id']]) as $r) {
        $k = $r['team_id'] . '|' . $r['player'];
        $d = json_decode($r['data'] ?? '', true) ?: [];
        $home = (int)$r['team_id'] === (int)$r['home_id'];
        $c = ['name' => $r['player'], 'team_id' => (int)$r['team_id'], 'rating' => (int)$r['rating'], 'pos' => tw_pos($pos[$k] ?? ''),
              'pos_text' => $pos[$k] ?? '', 'goals' => (int)$r['goals'], 'assists' => (int)$r['assists'], 'd' => $d,
              'result' => $home ? $r['hg'] . '-' . $r['ag'] : $r['ag'] . '-' . $r['hg'],
              'opp' => $home ? (int)$r['away_id'] : (int)$r['home_id']];
        if (!isset($out[$k]) || $c['rating'] > $out[$k]['rating']) $out[$k] = $c;
    }
    $list = array_values($out);
    usort($list, fn($a, $b) => [$b['rating'], $b['goals'] + $b['assists'], $a['name']] <=> [$a['rating'], $a['goals'] + $a['assists'], $b['name']]);
    return $list;
}

/* O número que mais chama atenção de um jogador (para o jogador da rodada). */
function tw_highlight(array $c): array
{
    $d = $c['d'];
    if ($c['goals'] > 0) return ['Gols', $c['goals']];
    if ($c['pos'] === 'GR') return ['Defesas / nota', $c['rating']];
    if ($c['assists'] > 0) return ['Assistências', $c['assists']];
    $best = ['Desarmes ganhos' => (int)($d['tackles_won'] ?? 0), 'Passes-chave' => (int)($d['key_passes'] ?? 0),
             'Cabeceios ganhos' => (int)($d['headers_won'] ?? 0), 'Passes certos' => (int)($d['passes_completed'] ?? 0) / 4];
    arsort($best);
    $k = array_key_first($best);
    return [$k, $k === 'Passes certos' ? (int)($d['passes_completed'] ?? 0) : $best[$k]];
}

/* A sugestão pelas notas: os melhores de cada posição na tática, o banco, o jogador e o treinador da rodada. */
function tw_suggest(array $round, string $formation): array
{
    $cands = tw_candidates($round);
    $used = [];
    $take = function (string $pos, bool $strict) use (&$cands, &$used) {
        foreach ([true, false] as $exact) foreach ($cands as $i => $c) {
            if (isset($used[$i])) continue;
            $ok = $exact ? $c['pos'] === $pos : tw_group($c['pos']) === tw_group($pos);
            if ($ok) { $used[$i] = 1; return $c; }
        }
        if ($strict) return null;
        foreach ($cands as $i => $c) if (!isset($used[$i]) && $c['pos'] !== 'GR') { $used[$i] = 1; return $c; }
        return null;
    };
    $slot = fn(?array $c) => $c ? ['name' => $c['name'], 'team_id' => $c['team_id'], 'rating' => $c['rating']] : ['name' => '', 'team_id' => 0, 'rating' => ''];
    $slots = [];
    foreach (TW_FORMATIONS[$formation] ?? TW_FORMATIONS['4-4-2'] as [$p]) $slots[] = $slot($take($p, $p === 'GR'));
    $bench = [];
    foreach (TW_BENCH as $p) { $c = $take($p, true); if ($c) $bench[] = ['pos' => $p] + $slot($c); }
    $star = [];
    if ($cands) {
        $c = $cands[0];
        [$lab, $val] = tw_highlight($c);
        $star = ['name' => $c['name'], 'team_id' => $c['team_id'], 'pos' => $c['pos'], 'rating' => $c['rating'], 'stat_label' => $lab, 'stat_value' => $val, 'result' => $c['result']];
    }
    /* treinador: a maior vitória da rodada (saldo, depois gols marcados) */
    $coach = ['team_id' => 0, 'text' => ''];
    $best = null;
    foreach (all("SELECT * FROM matches WHERE round_id = ? AND status IN ('preliminary','approved') AND hg IS NOT NULL AND hg <> ag", [$round['id']]) as $m) {
        $w = $m['hg'] > $m['ag'] ? [(int)$m['home_id'], (int)$m['hg'], (int)$m['ag'], (int)$m['away_id']] : [(int)$m['away_id'], (int)$m['ag'], (int)$m['hg'], (int)$m['home_id']];
        if (!$best || [$w[1] - $w[2], $w[1]] > [$best[1] - $best[2], $best[1]]) $best = $w;
    }
    if ($best) $coach = ['team_id' => $best[0], 'text' => "Vitória por {$best[1]}–{$best[2]} sobre " . (team($best[3])['name'] ?? '')];
    return ['slots' => $slots, 'bench' => $bench, 'star' => $star, 'coach' => $coach];
}

function tw_get(int $round_id): ?array
{
    $r = one('SELECT * FROM team_week WHERE round_id = ?', [$round_id]);
    if (!$r) return null;
    $r['data'] = json_decode($r['data'] ?? '', true) ?: [];
    return $r;
}

/* ---------- Rostos (Painel → Rostos): imagens que a liga envia, uma por jogador, com o nome do jogador como no jogo
 * ("Dave Barnett.png"). Ficam em uploads/faces/<chave>.<ext>; sem rosto, o site mostra o escudo do time. ---------- */
const FACE_EXT = ['png', 'jpg', 'jpeg', 'webp'];

function face_key(string $name): string
{
    $k = mb_strtolower(trim($name));
    $k = iconv('UTF-8', 'ASCII//TRANSLIT', $k) ?: $k;
    return trim(preg_replace('/[^a-z0-9]+/', '-', $k), '-');
}

function face_dir(): string { return __DIR__ . '/../uploads/faces'; }

/* O endereço do rosto de um jogador, ou null. */
function face_url(string $name): ?string
{
    static $have = null;
    if ($have === null) {
        $have = [];
        foreach (glob(face_dir() . '/*.*') ?: [] as $f) {
            $e = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            if (in_array($e, FACE_EXT, true)) $have[pathinfo($f, PATHINFO_FILENAME)] = basename($f);
        }
    }
    $k = face_key($name);
    return $k !== '' && isset($have[$k]) ? base_url() . 'uploads/faces/' . rawurlencode($have[$k]) . '?v=' . @filemtime(face_dir() . '/' . $have[$k]) : null;
}

/* O rosto (ou o escudo do time) de um jogador. */
function face_or_logo(string $name, ?array $team, int $size): string
{
    $u = face_url($name);
    if (!$u) return team_logo($team, $size);
    return '<span class="face" style="width:' . $size . 'px;height:' . $size . 'px"><img loading="lazy" src="' . h($u) . '" alt="">'
        . ($team ? team_logo($team, max(14, intdiv($size, 3))) : '') . '</span>';
}

/* Guarda uma imagem de rosto com o nome do jogador (o nome do arquivo sem extensão). Devolve a chave ou null. */
function face_save(string $tmp, string $filename): ?string
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, FACE_EXT, true) || filesize($tmp) > 2 * 1024 * 1024) return null;
    $info = @getimagesize($tmp);
    if (!$info) return null;
    $key = face_key(pathinfo($filename, PATHINFO_FILENAME));
    if ($key === '') return null;
    if (!is_dir(face_dir())) mkdir(face_dir(), 0775, true);
    foreach (FACE_EXT as $e) @unlink(face_dir() . "/$key.$e");
    $ext = $ext === 'jpeg' ? 'jpg' : $ext;
    return (is_uploaded_file($tmp) ? move_uploaded_file($tmp, face_dir() . "/$key.$ext") : rename($tmp, face_dir() . "/$key.$ext")) ? $key : null;
}
