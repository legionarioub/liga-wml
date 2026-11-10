<?php
/* Painel → Ranking WML: os clubes do ranking (pontos e números geral, casa e fora), os títulos de cada edição e a
 * tabela de pontos. A página pública é ranking-wml.php. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../inc/ranking.php';

require_admin();
rank_seed();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    /* As tabelas grandes chegam como JSON (form.json-form, no fim da página): não esbarram no max_input_vars do PHP. */
    if (isset($_POST['payload'])) foreach (json_decode($_POST['payload'], true) ?: [] as $k => $v) $_POST[$k] = $v;
    $int = fn($v) => (int)preg_replace('/[^0-9\-]/', '', (string)$v);
    if ($act === 'auto_on') {
        rank_auto_start();
        flash('Ranking automático ligado: a partir de agora cada resultado aprovado e cada campeão entram sozinhos no ranking.');
        redirect('admin/ranking.php');
    }
    if ($act === 'auto_off') {
        rank_recompute();
        kv_set('rank_auto', null);
        flash('Atualização automática cancelada. Os números ficam como estão e voltam a ser editados à mão.');
        redirect('admin/ranking.php');
    }
    db()->beginTransaction();
    if ($act === 'clubs') {
        $n = 0;
        foreach ($_POST['c'] ?? [] as $id => $c) {
            $name = trim($c['name'] ?? '');
            if (!empty($c['del'])) { if ($id !== 'new') q('DELETE FROM rank_clubs WHERE id = ?', [(int)$id]); continue; }
            if ($name === '') continue;
            $row = ['name' => mb_substr($name, 0, 100), 'coach' => mb_substr(trim($c['coach'] ?? ''), 0, 100) ?: null,
                    'team_id' => (int)($c['team_id'] ?? 0) ?: null, 'pg' => $int($c['pg'] ?? 0)];
            foreach (array_keys(RANK_SETS) as $p) foreach (array_keys(RANK_NUMS) as $k) $row[$p . $k] = $int($c[$p . $k] ?? 0);
            if ($id === 'new') ins('rank_clubs', $row); else upd('rank_clubs', $row, 'id = ?', [(int)$id]);
            $n++;
        }
        rank_rebase();   /* com o automático ligado, o que foi editado vale como o número de agora */
        flash("Ranking salvo ($n clubes). A posição sai da pontuação (PG).");
    } elseif ($act === 'titles') {
        $n = 0;
        foreach ($_POST['t'] ?? [] as $id => $t) {
            if (!empty($t['del'])) { if (!str_starts_with((string)$id, 'new')) q('DELETE FROM rank_titles WHERE id = ?', [(int)$id]); continue; }
            $comp = trim($t['comp'] ?? '');
            $champ = trim($t['champion'] ?? '');
            if ($comp === '' || $champ === '') continue;
            $d = trim($t['started'] ?? '');
            $row = ['comp' => mb_substr($comp, 0, 60), 'edition' => mb_substr(trim($t['edition'] ?? ''), 0, 10) ?: null,
                    'started' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null, 'champion' => mb_substr($champ, 0, 100),
                    'vice' => mb_substr(trim($t['vice'] ?? ''), 0, 100) ?: null,
                    'link' => preg_match('#^https?://#', trim($t['link'] ?? '')) ? mb_substr(trim($t['link']), 0, 300) : null];
            if (str_starts_with((string)$id, 'new')) ins('rank_titles', $row); else upd('rank_titles', $row, 'id = ?', [(int)$id]);
            $n++;
        }
        flash("Títulos salvos ($n).");
    } elseif ($act === 'rules') {
        $rules = [];
        foreach ($_POST['r'] ?? [] as $r) {
            if (!empty($r['del']) || trim($r['comp'] ?? '') === '') continue;
            $rules[] = ['comp' => mb_substr(trim($r['comp']), 0, 60), 'champ' => $int($r['champ'] ?? 0), 'vice' => $int($r['vice'] ?? 0),
                        'win' => $int($r['win'] ?? 0), 'draw' => $int($r['draw'] ?? 0), 'adv' => $int($r['adv'] ?? 0)];
        }
        kv_set('rank_rules', json_encode($rules, JSON_UNESCAPED_UNICODE));
        flash('Tabela de pontos salva.');
    }
    db()->commit();
    redirect('admin/ranking.php' . ($act === 'titles' ? '#titulos' : ($act === 'rules' ? '#pontos' : '')));
}

rank_recompute();
page_head('Ranking WML', current_comp());
admin_nav('ranking.php');
$clubs = rank_clubs();
$titles = rank_titles();
$teams = all('SELECT id, name FROM teams ORDER BY name');
$names = array_unique(array_merge(array_column($clubs, 'name'), array_column($titles, 'champion'), array_column($titles, 'vice')));
sort($names);
$comps = array_unique(array_merge(['Série A', 'Série B', 'Copa', 'Recopa (A + Copa)'], array_column($titles, 'comp')));
$num = fn($name, $v) => '<input class="n" type="number" name="' . $name . '" value="' . (int)$v . '">';
?>
<datalist id="rk-names"><?php foreach ($names as $n) if ($n) echo '<option value="' . h($n) . '">' ?></datalist>
<datalist id="rk-comps"><?php foreach ($comps as $n) echo '<option value="' . h($n) . '">' ?></datalist>

<div class="card">
  <div class="rk-head">
    <h2>Clubes do ranking</h2>
    <a class="btn ghost small" href="../ranking-wml.php">Ver a página ↗</a>
  </div>
  <?php $auto = rank_auto(); ?>
  <form method="post" class="rk-auto <?= $auto ? 'on' : '' ?>"><?= csrf_field() ?>
    <?php if ($auto): ?>
      <span>🟢 <b>Atualização automática ligada</b> desde <?= h(date('d/m/Y H:i', $auto)) ?>: cada resultado aprovado (jogos, vitórias, gols, pontos da
        tabela de pontos, passar de fase) e cada campeão/vice entram sozinhos. Corrigir um resultado corrige o ranking.
        Editar a tabela aqui continua valendo (vira o número de agora).</span>
      <button class="btn ghost small" name="act" value="auto_off" data-confirm="Cancelar a atualização automática? Os números ficam como estão.">Cancelar atualização automática</button>
    <?php else: ?>
      <span>Ajuste toda a pontuação aqui e, quando estiver certa, ligue a atualização automática: dali em diante os resultados aprovados e os
        campeões das competições entram sozinhos no ranking (e o título na lista de títulos).</span>
      <button class="btn green small" name="act" value="auto_on" data-confirm="Ligar a atualização automática a partir de agora? A tabela de agora vira a base.">▶ Atualizar ranking automaticamente a partir de agora</button>
    <?php endif ?>
  </form>
  <p class="muted">A posição é pela pontuação (PG). Saldo e aproveitamento são calculados (vitória 3, empate 1). "Time no site" liga o clube
    ao escudo e à página do time (se ficar vazio, o site procura pelo nome). Linha vazia no fim: novo clube.</p>
  <form method="post" class="json-form"><?= csrf_field() ?>
    <div class="scroll-x">
    <table class="tbl rk-edit">
      <thead>
        <tr><th colspan="5"></th><th colspan="6" class="grp">Geral</th><th colspan="6" class="grp c">Casa</th><th colspan="6" class="grp f">Fora</th><th></th></tr>
        <tr><th>#</th><th class="t">Clube</th><th class="t">Treinador</th><th class="t">Time no site</th><th>PG</th>
          <?php foreach (RANK_SETS as $p => $l) foreach (RANK_NUMS as $k => $h): ?><th><?= $h ?></th><?php endforeach ?><th title="Excluir">✕</th></tr>
      </thead>
      <tbody>
      <?php foreach (array_merge($clubs, [['id' => 'new', 'name' => '', 'coach' => '', 'team_id' => null, 'pg' => 0]]) as $i => $c): $k = $c['id']; ?>
        <tr<?= $k === 'new' ? ' class="new"' : '' ?>>
          <td><?= $k === 'new' ? '+' : $i + 1 ?></td>
          <td><input name="c[<?= $k ?>][name]" value="<?= h($c['name']) ?>" placeholder="<?= $k === 'new' ? 'Novo clube' : '' ?>" style="min-width:150px"></td>
          <td><input name="c[<?= $k ?>][coach]" value="<?= h($c['coach']) ?>" style="min-width:120px"></td>
          <td><select name="c[<?= $k ?>][team_id]" style="min-width:130px"><option value="">(pelo nome)</option>
            <?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($c['team_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></td>
          <td><?= $num("c[$k][pg]", $c['pg']) ?></td>
          <?php foreach (array_keys(RANK_SETS) as $p) foreach (array_keys(RANK_NUMS) as $f): ?><td><?= $num("c[$k][$p$f]", $c[$p . $f] ?? 0) ?></td><?php endforeach ?>
          <td><?php if ($k !== 'new'): ?><input type="checkbox" name="c[<?= $k ?>][del]" value="1" title="Excluir este clube do ranking"><?php endif ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
    </div>
    <p><button class="btn" name="act" value="clubs" data-ask="Salvar o ranking? Clubes marcados com ✕ serão excluídos.">Salvar clubes</button></p>
  </form>
</div>

<div>
  <div class="card" id="titulos">
    <h2>Títulos de cada edição</h2>
    <p class="muted">Campeão e vice: o nome como no ranking (ou de um clube que saiu da liga). As linhas vazias no fim são para novos títulos.</p>
    <form method="post" class="json-form"><?= csrf_field() ?>
      <div class="scroll-x">
      <table class="tbl rk-edit">
        <thead><tr><th class="t">Início</th><th class="t">Campeonato</th><th>Ed.</th><th class="t">Campeão</th><th class="t">Vice</th><th class="t">Link</th><th>✕</th></tr></thead>
        <tbody>
        <?php foreach (array_merge(array_reverse($titles), [['id' => 'new1'], ['id' => 'new2'], ['id' => 'new3']]) as $t): $k = $t['id']; ?>
          <tr<?= str_starts_with((string)$k, 'new') ? ' class="new"' : '' ?>>
            <td><input type="date" name="t[<?= $k ?>][started]" value="<?= h($t['started'] ?? '') ?>"></td>
            <td><input name="t[<?= $k ?>][comp]" list="rk-comps" value="<?= h($t['comp'] ?? '') ?>" style="min-width:140px"></td>
            <td><input class="n" name="t[<?= $k ?>][edition]" value="<?= h($t['edition'] ?? '') ?>"></td>
            <td><input name="t[<?= $k ?>][champion]" list="rk-names" value="<?= h($t['champion'] ?? '') ?>" style="min-width:130px"></td>
            <td><input name="t[<?= $k ?>][vice]" list="rk-names" value="<?= h($t['vice'] ?? '') ?>" style="min-width:130px"></td>
            <td><input name="t[<?= $k ?>][link]" value="<?= h($t['link'] ?? '') ?>" placeholder="https://" style="min-width:160px"></td>
            <td><?php if (!str_starts_with((string)$k, 'new')): ?><input type="checkbox" name="t[<?= $k ?>][del]" value="1"><?php endif ?></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
      </div>
      <p><button class="btn" name="act" value="titles" data-ask="Salvar os títulos? Os marcados com ✕ serão excluídos.">Salvar títulos</button></p>
    </form>
  </div>

  <div class="card" id="pontos" style="max-width:760px">
    <h2>Tabela de pontos</h2>
    <p class="muted">Aparece em "Como pontua" na página do ranking. Por enquanto o PG de cada clube é lançado acima; quando o ranking
      ficar automático, é esta tabela que vai calcular.</p>
    <form method="post" class="json-form"><?= csrf_field() ?>
      <div class="scroll-x">
      <table class="tbl rk-edit">
        <thead><tr><th class="t">Competição</th><th>Campeão</th><th>Vice</th><th>Vitória</th><th>Empate</th><th title="Fases avançadas">Fases av.</th><th>✕</th></tr></thead>
        <tbody>
        <?php foreach (array_merge(rank_rules(), [['comp' => '', 'champ' => 0, 'vice' => 0, 'win' => 0, 'draw' => 0, 'adv' => 0]]) as $i => $r): ?>
          <tr>
            <td><input name="r[<?= $i ?>][comp]" value="<?= h($r['comp']) ?>" placeholder="<?= $r['comp'] === '' ? 'Nova competição' : '' ?>" style="min-width:130px"></td>
            <?php foreach (['champ', 'vice', 'win', 'draw', 'adv'] as $f): ?><td><?= $num("r[$i][$f]", $r[$f]) ?></td><?php endforeach ?>
            <td><?php if ($r['comp'] !== ''): ?><input type="checkbox" name="r[<?= $i ?>][del]" value="1"><?php endif ?></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
      </div>
      <p><button class="btn" name="act" value="rules">Salvar tabela de pontos</button></p>
    </form>
  </div>
</div>
<script>
/* Junta os campos "a[b][c]" num JSON só (um campo enviado), mantendo o csrf e o botão. */
document.querySelectorAll('form.json-form').forEach(function (f) {
  f.addEventListener('submit', function (e) {
    var ask = e.submitter && e.submitter.dataset.ask;
    if (ask && !window.confirm(ask)) { e.preventDefault(); return; }
    var data = {};
    f.querySelectorAll('input[name], select[name]').forEach(function (el) {
      if (el.name === 'csrf' || el.name === 'payload') return;
      if (el.type === 'checkbox' && !el.checked) return;
      var keys = el.name.replace(/\]/g, '').split('['), o = data;
      for (var i = 0; i < keys.length - 1; i++) o = o[keys[i]] = o[keys[i]] || {};
      o[keys[keys.length - 1]] = el.value;
      el.disabled = true;
    });
    var h = document.createElement('input'); h.type = 'hidden'; h.name = 'payload'; h.value = JSON.stringify(data); f.appendChild(h);
    var b = e.submitter; if (b && b.name) { var a = document.createElement('input'); a.type = 'hidden'; a.name = b.name; a.value = b.value; f.appendChild(a); }
  });
});
</script>
<?php page_foot();
