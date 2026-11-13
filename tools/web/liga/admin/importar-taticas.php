<?php
/* Painel → Importar táticas: o pacote de táticas de todos os times (data/import-taticas/manifest.json e os .tct ao
 * lado, montado da pasta "TCT WML 21", uma subpasta por time: "BALBURDIA - ROMULO"). Cada subpasta vai para o time
 * do nome dela (antes do " - "); o administrador confere e corrige o time de cada uma antes de cadastrar. Uma tática
 * de mesmo nome no time é substituída, como no envio pelo Painel → Táticas. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_once __DIR__ . '/../inc/taticas_import.php';

require_admin();
$folders = tactics_import_folders();
$teams = all('SELECT * FROM teams ORDER BY name');
$guess = fn(string $folder): int => tactics_import_guess($folder, $teams);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $map = [];
    foreach ($folders as $folder => $files) $map[$folder] = (int)($_POST['team'][md5($folder)] ?? 0);
    $r = tactics_import($map);
    $ok = $r['ok']; $bad = $r['bad']; $rep = $r['rep']; $per = $r['per'];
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
