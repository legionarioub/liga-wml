<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');

page_head('Rankings', $comp, 'rankings.php');
$tb = teams_by_id();
$cid = $comp['id'];
/* Tudo da competição escolhida no topo do site: a copa mostra os números da copa, a liga os da liga. */
$sids = [$cid];
$in = (string)(int)$cid;
/* o nome de cada jogador como no elenco do save: "Wilcox" e "Jason Wilcox" somam juntos (canon_player) */
$rank = function (string $types) use ($in, $comp) {
    $sum = [];
    foreach (all("SELECT e.player, e.team_id, COUNT(*) n FROM events e JOIN matches m ON m.id = e.match_id
        WHERE m.comp_id IN ($in) AND e.type IN ($types) AND m.status IN ('preliminary','approved') GROUP BY e.player, e.team_id") as $r) {
        $p = canon_player((int)$r['team_id'], (string)$r['player'], (int)$comp['season_id'] ?: null);
        $k = $r['team_id'] . '|' . $p;
        $sum[$k] ??= ['player' => $p, 'team_id' => $r['team_id'], 'n' => 0];
        $sum[$k]['n'] += (int)$r['n'];
    }
    $sum = array_values($sum);
    usort($sum, fn($a, $b) => [$b['n'], $a['player']] <=> [$a['n'], $b['player']]);
    return array_slice($sum, 0, 20);
};
$scorers = $rank("'goal','pen'");
$assists = [];
foreach (player_stats($sids ?: [$cid]) as $tid => $ps) foreach ($ps as $pl => $x) if ($x['a']) $assists[] = ['player' => $pl, 'team_id' => $tid, 'n' => $x['a']];
usort($assists, fn($a, $b) => [$b['n'], $a['player']] <=> [$a['n'], $b['player']]);
$assists = array_slice($assists, 0, 20);
$yellows = $rank("'yellow'");
$reds = $rank("'red'");
$injured = all("SELECT e.*, m.finished_at FROM events e JOIN matches m ON m.id = e.match_id WHERE m.comp_id IN ($in) AND e.type = 'injury'
                AND m.status IN ('preliminary','approved') ORDER BY m.finished_at DESC LIMIT 15");
$sus = suspensions($comp);
/* ataque e defesa pelos jogos disputados da competição (serve para liga e copa) */
$gf = [];
foreach (all("SELECT * FROM matches WHERE comp_id = ? AND status IN ('preliminary','approved','wo') AND hg IS NOT NULL AND home_id <> away_id", [$cid]) as $m) {
    foreach ([[(int)$m['home_id'], (int)$m['hg'], (int)$m['ag']], [(int)$m['away_id'], (int)$m['ag'], (int)$m['hg']]] as [$t, $f, $a]) {
        $gf[$t] ??= ['team_id' => $t, 'gp' => 0, 'gc' => 0, 'j' => 0];
        $gf[$t]['gp'] += $f; $gf[$t]['gc'] += $a; $gf[$t]['j']++;
    }
}
$attack = $defense = array_values($gf);
usort($attack, fn($a, $b) => [$b['gp'], $a['j']] <=> [$a['gp'], $b['j']]);
usort($defense, fn($a, $b) => [$a['gc'], -$a['j']] <=> [$b['gc'], -$b['j']]);

function rank_list(array $rows, array $tb, string $unit, string $empty): void
{
    echo '<ul class="list">';
    foreach ($rows as $i => $r) {
        $t = $tb[$r['team_id']] ?? null;
        echo '<li><span class="n">' . ($i + 1) . '</span>' . team_logo($t, 28) . '<span class="grow">' . h($r['player']) . '<br><small>' . h($t['name'] ?? '') .
             '</small></span><span class="num">' . (int)$r['n'] . '</span><small>' . h($unit) . '</small></li>';
    }
    if (!$rows) echo '<li class="muted">' . h($empty) . '</li>';
    echo '</ul>';
}
?>
<h1>Rankings <small class="muted"><?= h($comp['name']) ?></small></h1>
<p class="muted">Os números de <?= h($comp['name']) ?>. Para ver os de outra competição, troque no topo do site.</p>
<div class="grid-auto">
  <div class="card"><h2>Suspensos</h2>
    <ul class="list">
    <?php $any = false; foreach ($sus as $tid => $x) foreach ($x['suspended'] ?? [] as $p): $any = true; ?>
      <li><?= team_logo($tb[$tid] ?? null, 28) ?><span class="grow"><?= h($p['player']) ?><br><small><?= h($tb[$tid]['name'] ?? '') ?> · <?= h($p['why']) ?></small></span><span class="badge red"><?= $p['games'] ?> jogo(s)</span></li>
    <?php endforeach ?>
    <?php if (!$any): ?><li class="muted">Ninguém suspenso.</li><?php endif ?>
    </ul>
  </div>
  <div class="card"><h2>Pendurados</h2>
    <p class="muted">Mais um amarelo e o jogador cumpre suspensão (<?= (int)comp_settings($comp)['yellow_limit'] ?> amarelos = 1 jogo).</p>
    <ul class="list">
    <?php $lim = (int)comp_settings($comp)['yellow_limit']; $any = false;
      foreach ($sus as $tid => $x) foreach ($x['yellows'] ?? [] as $p): if ($p['yellow'] + 1 < $lim) continue; $any = true; ?>
      <li><?= team_logo($tb[$tid] ?? null, 28) ?><span class="grow"><?= h($p['player']) ?><br><small><?= h($tb[$tid]['name'] ?? '') ?></small></span><span class="badge amber"><?= (int)$p['yellow'] ?> 🟨</span></li>
    <?php endforeach ?>
    <?php if (!$any): ?><li class="muted">Ninguém pendurado.</li><?php endif ?>
    </ul>
  </div>
  <div class="card"><h2>Artilharia</h2><?php rank_list($scorers, $tb, 'gols', 'Sem gols registrados ainda.') ?></div>
  <div class="card"><h2>Assistências</h2><?php rank_list($assists, $tb, 'assist.', 'Sem assistências registradas.') ?></div>
  <div class="card"><h2>Cartões amarelos</h2><?php rank_list($yellows, $tb, '🟨', 'Sem cartões.') ?></div>
  <div class="card"><h2>Cartões vermelhos</h2><?php rank_list($reds, $tb, '🟥', 'Sem expulsões.') ?></div>
  <div class="card"><h2>Melhor ataque</h2>
    <ul class="list"><?php if (!$attack): ?><li class="muted">Sem jogos disputados ainda.</li><?php endif ?><?php foreach (array_slice($attack, 0, 5) as $i => $r): ?><li><span class="n"><?= $i + 1 ?></span><?= team_logo($tb[$r['team_id']], 28) ?><span class="grow"><?= h($tb[$r['team_id']]['name']) ?></span><span class="num"><?= $r['gp'] ?></span><small>gols</small></li><?php endforeach ?></ul>
  </div>
  <div class="card"><h2>Melhor defesa</h2>
    <ul class="list"><?php if (!$defense): ?><li class="muted">Sem jogos disputados ainda.</li><?php endif ?><?php foreach (array_slice($defense, 0, 5) as $i => $r): ?><li><span class="n"><?= $i + 1 ?></span><?= team_logo($tb[$r['team_id']], 28) ?><span class="grow"><?= h($tb[$r['team_id']]['name']) ?></span><span class="num"><?= $r['gc'] ?></span><small>sofridos</small></li><?php endforeach ?></ul>
  </div>
</div>

<?php page_foot();
