<?php
/* Ranking de clubes da WML: a pontuação acumulada de todas as edições e a galeria de títulos, como na planilha
 * "RANKING WML" (abas RANKING GERAL e TÍTULOS). Por enquanto vem da planilha (inc/ranking/*.csv); a moderação pode
 * puxar de novo da planilha pública com o botão "Atualizar da planilha". */
require __DIR__ . '/inc/layout.php';

const RANK_SHEET = '1w4vW35CTatik_evMYh4uRnp2dQx3jffPQa7m5Pxulkk';
const RANK_GIDS = ['geral' => '1613907923', 'titulos' => '985759240'];
$dir = __DIR__ . '/inc/ranking';
$data = __DIR__ . '/data';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_mod()) {
    check_csrf();
    $ok = 0;
    foreach (RANK_GIDS as $k => $gid) {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'liga-wml']]);
        $csv = @file_get_contents('https://docs.google.com/spreadsheets/d/' . RANK_SHEET . '/export?format=csv&gid=' . $gid, false, $ctx);
        if ($csv !== false && str_contains($csv, ',') && strlen($csv) > 200) { @mkdir($data, 0775, true); file_put_contents("$data/ranking-$k.csv", $csv); $ok++; }
    }
    flash($ok === 2 ? 'Ranking atualizado com a planilha.' : 'Não consegui baixar a planilha (o servidor tem internet? a planilha está pública?).', $ok === 2 ? 'ok' : 'err');
    redirect('ranking-wml.php');
}

/* A cópia baixada pela moderação (data/) vale sobre a que vem com o site (inc/ranking/). */
function rank_csv(string $k, string $dir, string $data): array
{
    $f = is_file("$data/ranking-$k.csv") ? "$data/ranking-$k.csv" : "$dir/" . ($k === 'geral' ? 'geral' : 'titulos') . '.csv';
    $rows = [];
    $h = fopen($f, 'r');
    while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) $rows[] = $r;
    fclose($h);
    return $rows;
}
function num($v): float { return (float)str_replace(['.', ','], ['', '.'], trim((string)$v)); }
/* Nome comparável: sem acento, caixa, "FC/EC/CM" e pontuação ("Fúria" = "Furia FC", "RW" = "RW FC"). */
function club_key(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: $s;
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    $s = preg_replace('/\b(fc|ec|cm|club|clube|futebol)\b/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

$geral = rank_csv('geral', $dir, $data);
$clubs = [];
foreach (array_slice($geral, 1) as $r) {
    if (trim($r[1] ?? '') === '') continue;
    $c = ['pos' => (int)$r[0], 'name' => trim($r[1]), 'coach' => trim($r[2] ?? ''), 'key' => club_key($r[1])];
    foreach (['g' => 4, 'c' => 12, 'f' => 20] as $p => $i)
        $c[$p] = ['j' => num($r[$i]), 'v' => num($r[$i + 1]), 'e' => num($r[$i + 2]), 'd' => num($r[$i + 3]), 'gp' => num($r[$i + 4]),
                  'gc' => num($r[$i + 5]), 's' => num($r[$i + 6]), 'pct' => num($r[$i + 7])];
    $c['pg'] = num($r[3]);
    $clubs[] = $c;
}

/* Escudos: os times cadastrados no site, pelo nome. */
$logos = [];
foreach (all('SELECT * FROM teams') as $t) { $logos[club_key($t['name'])] = $t; if ($t['game_name']) $logos[club_key($t['game_name'])] ??= $t; }
$team_of = function (string $name) use ($logos): ?array {
    $k = club_key($name);
    if (isset($logos[$k])) return $logos[$k];
    foreach ($logos as $lk => $t) if (strlen($k) >= 4 && strlen($lk) >= 4 && (str_contains($lk, $k) || str_contains($k, $lk))) return $t;
    return null;
};
/* Um título com o nome escrito de outro jeito ("Fúria", "Devils") vai para o clube do ranking. */
$club_of = function (string $name) use ($clubs): string {
    $k = club_key($name);
    foreach ($clubs as $c) if ($c['key'] === $k) return $c['name'];
    foreach ($clubs as $c) if (strlen($k) >= 4 && (str_contains($c['key'], $k) || str_contains($k, $c['key']))) return $c['name'];
    return trim($name);
};

$titles = [];
foreach (array_slice(rank_csv('titulos', $dir, $data), 1) as $r) {
    if (trim($r[1] ?? '') === '' || trim($r[3] ?? '') === '') continue;
    $comp = trim($r[1]);
    $fam = str_starts_with($comp, 'Recopa') ? 'Recopa' : (str_starts_with($comp, 'Copa') ? 'Copa' : $comp);
    $titles[] = ['date' => trim($r[0]), 'comp' => $comp, 'fam' => $fam, 'ed' => trim($r[2]), 'champ' => $club_of($r[3]), 'vice' => $club_of($r[4] ?? ''),
                 'link' => preg_match('#^https?://#', trim($r[5] ?? '')) ? trim($r[5]) : ''];
}
$fams = ['Série A', 'Série B', 'Copa', 'Recopa'];
$cab = [];   /* clube => [família => títulos], vices */
foreach ($titles as $t) {
    $cab[$t['champ']]['t'][$t['fam']] = ($cab[$t['champ']]['t'][$t['fam']] ?? 0) + 1;
    $cab[$t['champ']]['n'] = ($cab[$t['champ']]['n'] ?? 0) + 1;
    if ($t['vice'] !== '') $cab[$t['vice']]['v'] = ($cab[$t['vice']]['v'] ?? 0) + 1;
}
$gallery = array_filter($cab, fn($x) => !empty($x['n']));
uksort($gallery, function ($a, $b) use ($gallery, $fams) {
    $ka = [$gallery[$a]['n']]; $kb = [$gallery[$b]['n']];
    foreach ($fams as $f) { $ka[] = $gallery[$a]['t'][$f] ?? 0; $kb[] = $gallery[$b]['t'][$f] ?? 0; }
    return $kb <=> $ka ?: strcmp($a, $b);
});
$fam_ic = ['Série A' => '🥇', 'Série B' => '🥈', 'Copa' => '🏆', 'Recopa' => '⭐'];

page_head('Ranking de clubes', current_comp(), 'ranking-wml.php');
$top = array_slice($clubs, 0, 3);
?>
<div class="rk-hero">
  <div>
    <h1>Ranking de Clubes WML</h1>
    <p>Pontuação acumulada de todas as edições: jogos, títulos e fases avançadas. <?= count($clubs) ?> clubes · <?= count($titles) ?> títulos disputados.</p>
  </div>
  <?php if (is_mod()): ?>
    <form method="post"><?= csrf_field() ?><button class="btn ghost small rk-upd" title="Baixa de novo as abas RANKING GERAL e TÍTULOS da planilha">↻ Atualizar da planilha</button></form>
  <?php endif ?>
</div>

<div class="rk-podium">
  <?php foreach ([1, 0, 2] as $i): if (!isset($top[$i])) continue; $c = $top[$i]; $t = $team_of($c['name']); ?>
    <div class="rk-step p<?= $i + 1 ?>">
      <div class="rk-medal"><?= ['🥇', '🥈', '🥉'][$i] ?></div>
      <?= team_logo($t ?? ['name' => $c['name'], 'logo' => ''], $i ? 64 : 84) ?>
      <b><?= h($c['name']) ?></b>
      <small><?= h($c['coach']) ?></small>
      <div class="rk-pts"><?= number_format($c['pg'], 0, ',', '.') ?> <span>pts</span></div>
      <?php if (!empty($cab[$c['name']]['n'])): ?><div class="rk-cups"><?= str_repeat('🏆', min(8, $cab[$c['name']]['n'])) ?></div><?php endif ?>
    </div>
  <?php endforeach ?>
</div>

<div class="grid2">
  <div class="card">
    <div class="rk-head">
      <h2>Ranking geral</h2>
      <div class="btns rk-split">
        <button type="button" class="btn small" data-p="g">Geral</button>
        <button type="button" class="btn ghost small" data-p="c">Casa</button>
        <button type="button" class="btn ghost small" data-p="f">Fora</button>
      </div>
    </div>
    <div class="scroll-x">
    <table class="tbl rk-table">
      <thead><tr><th>#</th><th class="t">Clube</th><th title="Pontos do ranking">PG</th><th title="Jogos">J</th><th title="Vitórias">V</th><th title="Empates">E</th>
        <th title="Derrotas">D</th><th title="Gols pró">GP</th><th title="Gols contra">GC</th><th title="Saldo">S</th><th title="Aproveitamento">%</th><th title="Títulos">🏆</th></tr></thead>
      <tbody>
      <?php foreach ($clubs as $c): $t = $team_of($c['name']); $n = $cab[$c['name']]['n'] ?? 0; ?>
        <tr class="<?= $c['pos'] <= 3 ? 'top' . $c['pos'] : '' ?>">
          <td><span class="pos <?= $c['pos'] <= 3 ? 'm' . $c['pos'] : '' ?>"><?= $c['pos'] ?></span></td>
          <td class="t"><?php if ($t): ?><a href="time.php?id=<?= (int)$t['id'] ?>"><?php else: ?><span class="rk-club"><?php endif ?>
            <?= team_logo($t ?? ['name' => $c['name'], 'logo' => ''], 30) ?><span><b><?= h($c['name']) ?></b><br><small><?= h($c['coach']) ?></small></span>
            <?= $t ? '</a>' : '</span>' ?></td>
          <td><b class="pts"><?= number_format($c['pg'], 0, ',', '.') ?></b></td>
          <?php foreach (['j', 'v', 'e', 'd', 'gp', 'gc', 's', 'pct'] as $k): ?>
            <td data-g="<?= h($k === 'pct' ? number_format($c['g'][$k], 1, ',', '') : (int)$c['g'][$k]) ?>"
                data-c="<?= h($k === 'pct' ? number_format($c['c'][$k], 1, ',', '') : (int)$c['c'][$k]) ?>"
                data-f="<?= h($k === 'pct' ? number_format($c['f'][$k], 1, ',', '') : (int)$c['f'][$k]) ?>"
                class="<?= $k === 's' ? ($c['g'][$k] > 0 ? 'pos-s' : ($c['g'][$k] < 0 ? 'neg-s' : '')) : '' ?>"><?= $k === 'pct' ? number_format($c['g'][$k], 1, ',', '') : (int)$c['g'][$k] ?></td>
          <?php endforeach ?>
          <td><?= $n ? '<span class="badge amber">' . $n . '</span>' : '' ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
    </div>
  </div>

  <div>
    <div class="card rk-rules">
      <h2>Como pontua</h2>
      <div class="rk-rule a"><b>Série A</b><span>Campeão <em>20 pts</em></span><span>Vice <em>10 pts</em></span><span>Vitória <em>6</em> · Empate <em>2</em></span></div>
      <div class="rk-rule c"><b>Copa Zé Tulipa</b><span>Campeão <em>20 pts</em></span><span>Vice <em>10 pts</em></span><span>Vitória <em>6</em> · Empate <em>2</em></span></div>
      <div class="rk-rule b"><b>Série B</b><span>Campeão <em>10 pts</em></span><span>Vice <em>5 pts</em></span><span>Vitória <em>3</em> · Empate <em>1</em></span></div>
      <div class="rk-rule r"><b>Recopa</b><span>Campeão <em>10 pts</em></span><span>Vice <em>5 pts</em></span></div>
      <div class="rk-rule f"><b>Fases avançadas</b><span>Série A <em>2 pts</em></span><span>Copa <em>2 pts</em></span><span>Série B <em>1 pt</em></span></div>
    </div>

    <div class="card">
      <h2>Galeria de títulos</h2>
      <ul class="list rk-gallery">
        <?php foreach ($gallery as $name => $x): $t = $team_of($name); ?>
          <li><?= team_logo($t ?? ['name' => $name, 'logo' => ''], 34) ?>
            <span class="grow"><b><?= h($name) ?></b><br>
              <small><?php $parts = []; foreach ($fams as $f) if (!empty($x['t'][$f])) $parts[] = $fam_ic[$f] . ' ' . $x['t'][$f] . '× ' . $f; echo h(implode('  ·  ', $parts)) ?><?= !empty($x['v']) ? ' · ' . (int)$x['v'] . ' vice' : '' ?></small></span>
            <span class="num"><?= (int)$x['n'] ?></span></li>
        <?php endforeach ?>
      </ul>
    </div>
  </div>
</div>

<div class="card">
  <div class="rk-head">
    <h2>Campeões de cada edição</h2>
    <div class="btns rk-fam">
      <button type="button" class="btn small" data-fam="">Todos</button>
      <?php foreach ($fams as $f): ?><button type="button" class="btn ghost small" data-fam="<?= h($f) ?>"><?= $fam_ic[$f] ?> <?= h($f) ?></button><?php endforeach ?>
    </div>
  </div>
  <div class="rk-titles">
    <?php foreach (array_reverse($titles) as $t): $ct = $team_of($t['champ']); ?>
      <div class="rk-title f-<?= h(club_key($t['fam'])) ?>" data-fam="<?= h($t['fam']) ?>">
        <div class="rk-tag"><?= $fam_ic[$t['fam']] ?? '🏆' ?> <?= h($t['comp']) ?> · <?= h($t['ed']) ?>ª</div>
        <div class="rk-champ"><?= team_logo($ct ?? ['name' => $t['champ'], 'logo' => ''], 40) ?><span><b><?= h($t['champ']) ?></b><small>Vice: <?= h($t['vice'] ?: '—') ?></small></span></div>
        <div class="rk-foot"><small><?= $t['date'] !== '?' ? h($t['date']) : '' ?></small><?php if ($t['link']): ?><a href="<?= h($t['link']) ?>" target="_blank" rel="noopener">Copa Fácil ↗</a><?php endif ?></div>
      </div>
    <?php endforeach ?>
  </div>
</div>

<script>
(function () {
  document.querySelectorAll('.rk-split [data-p]').forEach(function (b) {
    b.onclick = function () {
      document.querySelectorAll('.rk-split [data-p]').forEach(function (x) { x.classList.toggle('ghost', x !== b); });
      var p = b.dataset.p;
      document.querySelectorAll('.rk-table td[data-g]').forEach(function (td) { td.textContent = td.dataset[p]; });
    };
  });
  document.querySelectorAll('.rk-fam [data-fam]').forEach(function (b) {
    b.onclick = function () {
      document.querySelectorAll('.rk-fam [data-fam]').forEach(function (x) { x.classList.toggle('ghost', x !== b); });
      var f = b.dataset.fam;
      document.querySelectorAll('.rk-title').forEach(function (el) { el.hidden = !!f && el.dataset.fam !== f; });
    };
  });
})();
</script>
<?php page_foot();
