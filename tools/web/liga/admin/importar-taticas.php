<?php
/* Painel → Importar táticas: o pacote de táticas de todos os times (data/import-taticas/manifest.json e os .tct ao
 * lado, montado da pasta "TCT WML 21", uma subpasta por time: "BALBURDIA - ROMULO"). Cada subpasta vai para o time
 * do nome dela (antes do " - "); o administrador confere e corrige o time de cada uma antes de cadastrar. Uma tática
 * de mesmo nome no time é substituída, como no envio pelo Painel → Táticas. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';
require_once __DIR__ . '/../inc/ranking.php';

require_admin();
$src = __DIR__ . '/../data/import-taticas';
$dst = __DIR__ . '/../data/tactics';
$man = is_file("$src/manifest.json") ? (json_decode((string)file_get_contents("$src/manifest.json"), true) ?: []) : [];

/* folders: nome da subpasta → [arquivos] */
$folders = [];
foreach ($man as $f) $folders[$f['folder']][] = $f;
ksort($folders);

/* o time de uma subpasta: a parte antes do " - ", comparada sem acento, caixa, "FC"/"EC"... com os times do site */
$teams = all('SELECT * FROM teams ORDER BY name');
$guess = function (string $folder) use ($teams): int {
    $k = club_key(preg_split('/\s+-\s*|\s*-\s+/u', $folder)[0]);
    $best = 0; $score = 0;
    foreach ($teams as $t) {
        $tk = club_key($t['name']);
        if ($tk === '' || $k === '') continue;
        $sc = $tk === $k ? 4 : (str_starts_with($tk, $k) || str_starts_with($k, $tk) ? 3 : (str_contains($tk, $k) || str_contains($k, $tk) ? 2
            : (levenshtein($tk, $k) <= max(1, intdiv(min(strlen($tk), strlen($k)), 6)) ? 1 : 0)));   /* "brejo da cruz" ~ "brejo do cruz" */
        if ($sc > $score) { $score = $sc; $best = (int)$t['id']; }
    }
    return $best;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $ok = $bad = $rep = 0;
    $per = [];
    foreach ($folders as $folder => $files) {
        $team = (int)($_POST['team'][md5($folder)] ?? 0);
        if (!$team || !team($team)) continue;
        if (!is_dir("$dst/$team")) mkdir("$dst/$team", 0775, true);
        foreach ($files as $f) {
            $path = "$src/" . basename($f['file']);
            $data = is_file($path) ? (string)file_get_contents($path) : '';
            if (strlen($data) < 100 || strlen($data) > 65536 || substr($data, 0, 4) !== "\x5e\xec\x98\x00") { $bad++; continue; }
            $name = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ._()\-!@,+]+/u', '', preg_replace('/\.tct$/i', '', $f['name']))), 0, 60) ?: 'tatica';
            foreach (all('SELECT * FROM tactics WHERE team_id = ? AND name = ? AND friendly_tie IS NULL', [$team, $name]) as $old) {
                @unlink("$dst/{$old['file']}");
                q('DELETE FROM tactics WHERE id = ?', [$old['id']]);
                $rep++;
            }
            $file = "$team/" . substr(md5($name . microtime() . $f['file']), 0, 8) . '.tct';
            if (file_put_contents("$dst/$file", $data) === false) { $bad++; continue; }
            ins('tactics', ['team_id' => $team, 'name' => $name, 'file' => $file, 'size' => strlen($data), 'created' => now()]);
            $ok++;
            $per[$team] = ($per[$team] ?? 0) + 1;
        }
    }
    flash("$ok tática(s) cadastrada(s) em " . count($per) . ' time(s)' . ($rep ? " ($rep de mesmo nome substituída(s))" : '') . ($bad ? "; $bad arquivo(s) recusado(s) (não é .tct do CM 01/02)" : '') . '.', $bad ? 'warn' : 'ok');
    redirect('admin/taticas.php');
}

page_head('Importar táticas', current_comp());
admin_nav('taticas.php');
?>
<div class="card"><h1>Importar táticas da pasta</h1>
<?php if (!$folders): ?>
  <p class="muted">Nenhum pacote de táticas no servidor (data/import-taticas).</p>
<?php else: ?>
  <p class="muted">Cada subpasta da pasta de táticas vai para o time do nome dela. Confira o time de cada linha (o site sugere pelo nome)
    e corrija o que estiver errado; deixe "— não importar —" para pular. Uma tática de mesmo nome que o time já tem é substituída.</p>
  <form method="post"><?= csrf_field() ?>
    <table class="tbl">
      <tr><th>Pasta</th><th>Táticas</th><th>Time do site</th><th>Já tem</th></tr>
      <?php foreach ($folders as $folder => $files): $g = $guess($folder); ?>
        <tr>
          <td><?= h($folder) ?></td>
          <td><small><?= h(implode(', ', array_map(fn($f) => preg_replace('/\.tct$/i', '', $f['name']), $files))) ?></small></td>
          <td><select name="team[<?= md5($folder) ?>]"><option value="0">— não importar —</option>
            <?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $g ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select>
            <?php if (!$g): ?><br><small style="color:#b45309">não achei o time: escolha</small><?php endif ?></td>
          <td><?= $g ? (int)val('SELECT COUNT(*) FROM tactics WHERE team_id = ? AND friendly_tie IS NULL', [$g]) : '-' ?></td>
        </tr>
      <?php endforeach ?>
    </table>
    <p style="margin-top:12px"><button class="btn green" data-confirm="Cadastrar as táticas nos times escolhidos?">Cadastrar as táticas</button></p>
  </form>
<?php endif ?>
</div>
<?php page_foot();
