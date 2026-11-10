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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $seed = ($_POST['src'] ?? '') === 'online' ? copafacil_fetch($_POST['event'] ?? '') : json_decode(file_get_contents(__DIR__ . '/../data/seriea21.json'), true);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($_POST['slug'] ?? 'seriea21')), '-') ?: 'seriea21';
        [$cid, $nt, $nm] = import_seed($seed, $slug);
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
</div>
<?php page_foot();
