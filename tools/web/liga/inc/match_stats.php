<?php
/* Estatísticas completas da partida enviadas pelo mediador (api/stats.php): equipes, jogadores e narração.
 * Usado por jogo.php com $m, $home, $away. */
$ms_row = one('SELECT * FROM match_stats WHERE match_id = ?', [$m['id']]);
if (!$ms_row) return;
$ms = json_decode($ms_row['data'], true) ?: [];
if (!isset($ms['parts'])) $ms = ['parts' => ['0' => $ms]];          /* formato antigo: uma parte */
/* Jogo em partes (interrompido por desconexão e remarcado): cada parte com seus números; a narração junta todas com os
 * minutos da súmula (minutos já jogados + minuto da parte). */
$ms_parts = [];
$ms_lines = [];
$offs = array_map('intval', array_keys($ms['parts']));
foreach ($ms['parts'] as $off => $pt) {
    $off = (int)$off;
    $next = array_values(array_filter($offs, fn($o) => $o > $off));
    $to = $next ? $next[0] : ((int)($m['part_min'] ?? 0) > $off && $m['status'] === 'pending' ? (int)$m['part_min'] : ((int)($pt['to'] ?? 0) ?: part_end($off)));
    $players = ['home' => [], 'away' => []];
    foreach (all('SELECT * FROM match_players WHERE match_id = ? AND part = ? ORDER BY id', [$m['id'], $off + 1]) as $r) {
        $p = json_decode($r['data'], true) ?: [];
        $players[$r['team_id'] == $m['home_id'] ? 'home' : 'away'][] = $p + ['name' => $r['player']];
    }
    $ms_parts[] = ['off' => $off, 'to' => $to, 'teams' => $pt['teams'] ?? [], 'players' => $players];
    if (count($ms['parts']) > 1 || $off > 0) $ms_lines[] = [$off + 1, -1, $off ? "— Jogo remarcado: valem os minutos " . ($off + 1) . " a $to —" : "— Minutos 1 a $to (partida interrompida por desconexão) —"];
    foreach ($pt['lines'] ?? [] as $l) { $l[0] = (int)($l[0] ?? 0) + $off; $ms_lines[] = $l; }
}
/* Posição de cada jogador pelo elenco da temporada (o jogo não guarda a posição na partida). */
$season_id = (int)val('SELECT season_id FROM comps WHERE id = ?', [$m['comp_id']]);
$ms_pos = [];
foreach (all('SELECT team_id, player, position FROM team_players WHERE season_id = ? AND team_id IN (?, ?)', [$season_id, $m['home_id'], $m['away_id']]) as $r)
    $ms_pos[$r['team_id'] . '|' . $r['player']] = $r['position'];

$team_rows = [
    ['possession', 'Posse de bola', '%'], ['shots', 'Chutes', ''], ['on_target', 'No alvo', ''], ['off_target', 'Para fora', ''],
    ['corners', 'Escanteios', ''], ['free_kicks', 'Faltas a favor (cobranças)', ''], ['throw_ins', 'Laterais', ''], ['fouls', 'Faltas cometidas', ''],
    ['offsides', 'Impedimentos', ''], ['yellow', 'Cartões amarelos', ''], ['red', 'Cartões vermelhos', ''],
    ['pass_pct', 'Passes certos', '%'], ['tackle_pct', 'Desarmes ganhos', '%'], ['header_pct', 'Cabeceios ganhos', '%'],
];
/* Colunas da tabela de jogadores: chave, título, descrição. */
$pcols = [
    ['goals', 'G', 'Gols'], ['assists', 'Ast', 'Assistências'], ['shots', 'Chu', 'Chutes'], ['on_target', 'Alv', 'Chutes no alvo'],
    ['passes', 'Pas', 'Passes'], ['passes_completed', 'PaC', 'Passes certos'], ['key_passes', 'PChv', 'Passes-chave'],
    ['tackles', 'Des', 'Desarmes'], ['tackles_won', 'DGnh', 'Desarmes ganhos'], ['key_tackles', 'DChv', 'Desarmes-chave'],
    ['headers', 'Cab', 'Cabeceios'], ['headers_won', 'CGnh', 'Cabeceios ganhos'], ['key_headers', 'CChv', 'Cabeceios-chave'],
    ['interceptions', 'Int', 'Interceptações'], ['runs', 'Fnt', 'Fintas / arrancadas com a bola'], ['offsides', 'Fdj', 'Impedimentos (fora de jogo)'],
    ['fouls', 'Faf', 'Faltas feitas'], ['fouled', 'Fas', 'Faltas sofridas'],
];
function ms_minutes(array $p): string
{
    $out = [];
    if (($p['sub_on'] ?? 0) > 0) $out[] = '▲' . $p['sub_on'] . "'";
    if (($p['injury_min'] ?? -1) > 0) $out[] = '🚑' . $p['injury_min'] . "'";
    elseif (($p['red_min'] ?? -1) > 0) $out[] = '🟥' . $p['red_min'] . "'";
    elseif (($p['sub_off'] ?? -1) > 0) $out[] = '▼' . $p['sub_off'] . "'";
    return implode(' ', $out);
}
function ms_kind(string $t): string
{
    if (preg_match('/marcou para|!!\s*$/u', $t)) return 'gol';
    if (preg_match('/amarelo|vermelho|expuls|cart[ãa]o/iu', $t)) return 'cartao';
    if (preg_match('/chut|cabece(ou a bola|ar para|ar ao)|remat|p[êe]n[aá]lti|rechaç|desvi|segurar|trave|poste|do gol|substitu|entrou|Intervalo|apito|Apita|les[ãa]o|lesion|maca|grande defesa/iu', $t)) return 'lance';
    return '';
}
?>
<?php foreach ($ms_parts as $pi => $pt): $ms_teams = $pt['teams']; $ms_players = $pt['players'];
    $ms_label = count($ms_parts) > 1 || $pt['off'] > 0 || $pt['to'] < 90 ? ' · minutos ' . ($pt['off'] + 1) . '–' . $pt['to'] : ''; ?>
<div class="card"<?= $pi ? '' : ' id="estatisticas"' ?>>
  <h2>Estatísticas da partida<?= h($ms_label) ?></h2>
  <div class="stat-head"><span><?= team_logo($home, 28) ?> <?= h($home['name']) ?></span><span><?= h($away['name']) ?> <?= team_logo($away, 28) ?></span></div>
  <?php foreach ($team_rows as [$k, $label, $suf]):
      $a = $ms_teams['home'][$k] ?? null; $b = $ms_teams['away'][$k] ?? null;
      if ($a === null && $b === null) continue;
      $a = (int)$a; $b = (int)$b;
      if ($suf === '%') { $fa = $a < 0 ? 0 : $a; $fb = $b < 0 ? 0 : $b; } else { $fa = $a; $fb = $b; }
      $tot = max(1, $fa + $fb); ?>
    <div class="stat-row">
      <b><?= $a < 0 ? '–' : $a . $suf ?></b><span><?= h($label) ?></span><b><?= $b < 0 ? '–' : $b . $suf ?></b>
      <div class="stat-bar"><i style="width:<?= round($fa * 100 / $tot) ?>%"></i><i class="b" style="width:<?= round($fb * 100 / $tot) ?>%"></i></div>
    </div>
  <?php endforeach ?>
</div>

<?php foreach (['home' => $home, 'away' => $away] as $side => $t): $rows = $ms_players[$side]; if (!$rows) continue;
    usort($rows, fn($x, $y) => ($x['slot'] ?? 0) <=> ($y['slot'] ?? 0));
    $sum = array_fill_keys(array_column($pcols, 0), 0); ?>
<div class="card">
  <h2><?= team_logo($t, 28) ?> Jogadores – <?= h($t['name']) ?><?= h($ms_label) ?></h2>
  <div class="scroll-x">
  <table class="tbl players">
    <tr><th title="Número da camisa">Nº</th><th class="t">Jogador</th><th title="Posição no elenco da temporada">Pos</th><th title="Nota">Nota</th>
      <th title="Entrada / saída">Min</th>
      <?php foreach ($pcols as [$k, $l, $d]): ?><th title="<?= h($d) ?>"><?= h($l) ?></th><?php endforeach ?>
      <th title="Condição física ao fim do jogo">Con</th><th title="Cartões">Cart</th></tr>
    <?php foreach ($rows as $i => $p):
        foreach ($sum as $k => $_) $sum[$k] += (int)($p[$k] ?? 0); ?>
    <tr class="<?= ($p['slot'] ?? 0) == 11 || (($p['slot'] ?? 0) > 10 && $i && ($rows[$i - 1]['slot'] ?? 0) <= 10) ? 'bench' : '' ?>">
      <td><?= (int)($p['shirt'] ?? 0) ?></td>
      <td class="t nowrap"><?= h($p['name']) ?><?= !empty($p['captain']) ? ' <small>(c)</small>' : '' ?><?= ($p['goals'] ?? 0) > 0 ? ' ' . str_repeat('⚽', min(5, (int)$p['goals'])) : '' ?></td>
      <td><small><?= h($ms_pos[$t['id'] . '|' . $p['name']] ?? '') ?></small></td>
      <td><b class="rating r<?= max(0, min(10, (int)($p['rating'] ?? 0))) ?>"><?= (int)($p['rating'] ?? 0) ?: '–' ?></b></td>
      <td class="nowrap"><small><?= ms_minutes($p) ?></small></td>
      <?php foreach ($pcols as [$k]): $v = (int)($p[$k] ?? 0); ?><td class="<?= $v ? '' : 'zero' ?>"><?= $v ?></td><?php endforeach ?>
      <td><?= isset($p['condition']) ? (int)$p['condition'] . '%' : '' ?></td>
      <td class="nowrap"><?= str_repeat('🟨', (int)($p['yellow'] ?? 0)) . str_repeat('🟥', (int)($p['red'] ?? 0)) ?></td>
    </tr>
    <?php endforeach ?>
    <tr class="total"><td></td><td class="t">Total</td><td></td><td></td><td></td>
      <?php foreach ($pcols as [$k]): ?><td><?= $sum[$k] ?></td><?php endforeach ?><td></td><td></td></tr>
  </table>
  </div>
</div>
<?php endforeach ?>
<?php endforeach /* partes */ ?>

<?php if ($ms_lines): ?>
<div class="card narr">
  <h2>Narração</h2>
  <div class="row narr-filter">
    <div class="btns">
      <button type="button" class="btn small" data-f="">Tudo</button>
      <button type="button" class="btn ghost small" data-f="lance">Lances principais</button>
      <button type="button" class="btn ghost small" data-f="gol">Gols e cartões</button>
    </div>
    <input type="search" placeholder="Buscar jogador ou lance..." data-q>
  </div>
  <ol class="narr-list">
    <?php $prev = null; foreach ($ms_lines as $l): [$min, $ev, $txt] = $l + [0, 0, '']; $k = $ev == -1 ? 'sep' : ms_kind((string)$txt); ?>
      <li data-k="<?= $k ?>"<?= $k === 'gol' || $k === 'cartao' || $k === 'sep' ? ' class="hl ' . $k . '"' : '' ?>><span class="min<?= $min === $prev ? ' rep' : '' ?>"><?= (int)$min ?>'</span><span><?= h($txt) ?></span></li>
    <?php $prev = $min; endforeach ?>
  </ol>
  <p class="muted narr-empty" hidden>Nenhum lance encontrado.</p>
</div>
<script>
(function () {
  var box = document.querySelector('.narr'), f = '', q = '';
  function apply() {
    var n = 0, items = box.querySelectorAll('.narr-list li');
    items.forEach(function (li) {
      var k = li.dataset.k, ok = !f || k === 'sep' || (f === 'gol' ? (k === 'gol' || k === 'cartao') : k !== '');
      if (ok && q) ok = li.textContent.toLowerCase().indexOf(q) >= 0;
      li.hidden = !ok; if (ok) n++;
    });
    box.querySelector('.narr-empty').hidden = n > 0;
  }
  box.querySelectorAll('[data-f]').forEach(function (b) {
    b.onclick = function () {
      f = b.dataset.f;
      box.querySelectorAll('[data-f]').forEach(function (x) { x.classList.toggle('ghost', x !== b); });
      apply();
    };
  });
  box.querySelector('[data-q]').oninput = function (e) { q = e.target.value.trim().toLowerCase(); apply(); };
})();
</script>
<?php endif;
