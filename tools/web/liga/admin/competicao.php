<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../inc/admin_forms.php';

require_admin();
$comp = one('SELECT * FROM comps WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$comp) redirect('admin/');
$cid = (int)$comp['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    $has = (int)val('SELECT COUNT(*) FROM matches WHERE comp_id = ?', [$cid]);
    switch ($act) {
        case 'settings':
            upd('comps', ['name' => trim($_POST['name']) ?: $comp['name'], 'format' => isset(FORMATS[$_POST['format']]) ? $_POST['format'] : $comp['format'],
                'logo' => trim($_POST['logo'] ?? '') ?: null, 'status' => $_POST['status'] === 'finished' ? 'finished' : 'active',
                'settings' => json_encode(settings_from_post($_POST))], 'id = ?', [$cid]);
            flash('Configurações salvas.');
            break;
        case 'teams':
            q('DELETE FROM comp_teams WHERE comp_id = ?', [$cid]);
            $n = 0;
            foreach ($_POST['in'] ?? [] as $tid => $on) {
                ins('comp_teams', ['comp_id' => $cid, 'team_id' => (int)$tid, 'grp' => strtoupper(trim($_POST['grp'][$tid] ?? '')) ?: null,
                    'seed' => ($_POST['seed'][$tid] ?? '') === '' ? null : (int)$_POST['seed'][$tid]]);
                $n++;
            }
            flash("$n equipes na competição.");
            break;
        case 'generate':
            if ($has && empty($_POST['wipe'])) { flash('Já existe tabela. Marque "apagar a tabela atual" para gerar de novo.', 'err'); break; }
            if ($has) {
                q('DELETE FROM events WHERE match_id IN (SELECT id FROM matches WHERE comp_id = ?)', [$cid]);
                q('DELETE FROM matches WHERE comp_id = ?', [$cid]);
                q('DELETE FROM rounds WHERE comp_id = ?', [$cid]);
            }
            $comp = one('SELECT * FROM comps WHERE id = ?', [$cid]);
            try { flash(generate_fixtures($comp) . ' jogos criados.'); } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
            break;
        case 'next_ko':
            flash($comp['format'] === 'copa' ? copa_next($comp) : next_ko_stage($comp));
            break;
        case 'seed_rank':
            flash(copa_seed_from_ranking($comp) . ' times com cabeça de chave pela ordem do Ranking WML. Confira e ajuste em "Equipes" se precisar.');
            break;
        case 'tie':
            try {
                copa_set_tie($comp, (string)$_POST['tie'], (int)$_POST['a'], (int)$_POST['b']);
                logmsg(null, 'Moderação: confronto ' . $_POST['tie'] . ' alterado em ' . $comp['name']);
                flash('Confronto alterado.');
            } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
            break;
        case 'rounds':
            foreach ($_POST['r'] ?? [] as $rid => $r) {
                $row = ['title' => trim($r['title']), 'starts' => date('Y-m-d 00:00:00', strtotime($r['starts'])), 'ends' => date('Y-m-d 23:59:00', strtotime($r['ends'])),
                        'game_date' => trim($r['game_date']) ?: null];
                /* a semana mudou: a rodada vai de segunda a domingo dessa semana */
                if (!empty($r['week']) && $r['week'] !== ($r['week0'] ?? '') && ($w = week_of($r['week']))) { $row['starts'] = $w['starts']; $row['ends'] = $w['ends']; }
                upd('rounds', $row, 'id = ? AND comp_id = ?', [(int)$rid, $cid]);
            }
            flash('Rodadas salvas.');
            break;
        case 'phase_weeks':
            /* Copa: a semana de cada fase, também das que ainda não foram criadas */
            $s = comp_settings($comp);
            $s['phase_weeks'] = [];
            foreach ($_POST['pw'] ?? [] as $title => $d) if (trim($d) !== '' && ($w = week_of($d))) $s['phase_weeks'][$title] = substr($w['starts'], 0, 10);
            upd('comps', ['settings' => json_encode($s)], 'id = ?', [$cid]);
            $n = 0;
            foreach (all('SELECT * FROM rounds WHERE comp_id = ?', [$cid]) as $r)
                if (isset($s['phase_weeks'][$r['title']])) { upd('rounds', week_of($s['phase_weeks'][$r['title']]), 'id = ?', [$r['id']]); $n++; }
            flash('Calendário das fases salvo' . ($n ? " ($n fase(s) já criada(s) mudaram de semana)" : '') . '.');
            break;
        case 'this_week':
            /* A rodada escolhida é a desta semana (segunda a domingo); as outras andam junto, uma por intervalo. */
            $n = max(1, (int)($_POST['round_num'] ?? 1));
            $s = comp_settings($comp);
            $s['start'] = date('Y-m-d', strtotime('monday this week') - ($n - 1) * (int)$s['interval_days'] * 86400);
            upd('comps', ['settings' => json_encode($s)], 'id = ?', [$cid]);
            foreach (all('SELECT * FROM rounds WHERE comp_id = ?', [$cid]) as $r) upd('rounds', round_dates($s, (int)$r['num']), 'id = ?', [$r['id']]);
            flash("Calendário ajustado: a rodada $n vai de " . date('d/m', strtotime('monday this week')) . ' a ' . date('d/m', strtotime('sunday this week')) . '; as outras andaram junto.');
            break;
        case 'redate':
            $s = comp_settings($comp);
            foreach (all('SELECT * FROM rounds WHERE comp_id = ?', [$cid]) as $r) upd('rounds', round_dates($s, (int)$r['num']), 'id = ?', [$r['id']]);
            flash('Datas recalculadas a partir do início e do intervalo.');
            break;
        case 'delete':
            if (($_POST['confirm'] ?? '') !== $comp['slug']) { flash('Digite o endereço curto para confirmar.', 'err'); break; }
            delete_comp($cid);
            flash('Competição "' . $comp['name'] . '" excluída.');
            redirect('admin/');
    }
    redirect('admin/competicao.php?id=' . $cid);
}

$s = comp_settings($comp);
$ct = [];
foreach (all('SELECT * FROM comp_teams WHERE comp_id = ?', [$cid]) as $r) $ct[$r['team_id']] = $r;
$teams = all('SELECT * FROM teams ORDER BY name');
$rounds = all('SELECT r.*, (SELECT COUNT(*) FROM matches WHERE round_id = r.id) nm FROM rounds r WHERE comp_id = ? ORDER BY num', [$cid]);
page_head('Painel', $comp);
admin_nav('index.php');
?>
<h1><?= h($comp['name']) ?> <a class="btn ghost small" href="../index.php?c=<?= h($comp['slug']) ?>">Ver no site</a></h1>
<div class="grid2">
<div>
  <div class="card"><h2>Equipes e grupos</h2>
    <form method="post"><?= csrf_field() ?>
      <p class="muted">Marque as equipes. Grupo: A, B, C… (em pontos corridos deixe vazio). Cabeça de chave: 1 = melhor (copa).</p>
      <div class="scroll-x"><table class="tbl">
        <tr><th></th><th class="t">Equipe</th><th>Grupo</th><th>Cabeça</th></tr>
        <?php foreach ($teams as $t): $in = $ct[$t['id']] ?? null; ?>
        <tr><td><input type="checkbox" name="in[<?= (int)$t['id'] ?>]" value="1" <?= $in ? 'checked' : '' ?>></td>
            <td class="t"><?= team_logo($t, 22) ?> <?= h($t['name']) ?></td>
            <td><input name="grp[<?= (int)$t['id'] ?>]" value="<?= h($in['grp'] ?? '') ?>" style="width:56px"></td>
            <td><input type="number" name="seed[<?= (int)$t['id'] ?>]" value="<?= h($in['seed'] ?? '') ?>" style="width:70px"></td></tr>
        <?php endforeach ?>
      </table></div>
      <p><button class="btn" name="act" value="teams">Salvar equipes</button> <a href="equipes.php">Cadastrar equipes</a></p>
    </form>
  </div>
  <?php if ($comp['format'] === 'copa'):
      $cteams = all('SELECT t.id, t.name, ct.seed FROM comp_teams ct JOIN teams t ON t.id = ct.team_id WHERE ct.comp_id = ? ORDER BY COALESCE(ct.seed, 9999), t.name', [$cid]);
      $kor = all("SELECT * FROM rounds WHERE comp_id = ? AND stage IN ('pre','ko') ORDER BY num DESC", [$cid]);
      $cseeds = copa_seeds($comp); ?>
  <div class="card"><h2>Confrontos da copa</h2>
    <p class="muted">Ida na casa do primeiro time, volta na casa do segundo; os dois jogos são marcados juntos e jogados no mesmo save (28/12 e 29/12).
      Agregado decide; empate passa o mais bem colocado (cabeça de chave). Dá para trocar os times de um confronto que ainda não começou.</p>
    <?php foreach ($kor as $r): ?>
      <h3><?= h($r['title']) ?></h3>
      <?php foreach (copa_ties((int)$r['id']) as $tie => $legs): $l = $legs[0]; $agg = copa_aggregate($legs); $w = copa_tie_winner($legs, $cseeds); ?>
        <form method="post" class="row tie-row"><?= csrf_field() ?><input type="hidden" name="tie" value="<?= h($tie) ?>">
          <span class="muted" style="flex:0 0 28px">#<?= (int)$l['num'] ?></span>
          <?php foreach (['a' => $l['home_id'], 'b' => $l['away_id']] as $k => $sel): ?>
            <select name="<?= $k ?>"><?php foreach ($cteams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === (int)$sel ? 'selected' : '' ?>><?= $t['seed'] !== null ? (int)$t['seed'] . 'º ' : '' ?><?= h($t['name']) ?></option><?php endforeach ?></select>
          <?php endforeach ?>
          <span style="flex:0 0 auto"><?= implode(' x ', array_map(fn($g) => $g === null ? '–' : $g, array_values($agg))) ?><?= $w ? ' · passa ' . h(team($w)['name'] ?? '') : '' ?></span>
          <button class="btn ghost small" name="act" value="tie" style="flex:0 0 auto">Salvar</button>
        </form>
      <?php endforeach ?>
    <?php endforeach ?>
    <?php if (!$kor): ?><p class="muted">Escolha os times, clique em "Cabeças de chave pelo ranking" (ou ajuste à mão) e em "Gerar tabela".</p><?php endif ?>
  </div>
  <?php endif ?>
  <div class="card"><h2>Rodadas</h2>
    <form method="post" class="btns" style="margin-bottom:10px"><?= csrf_field() ?>
      <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="wipe" value="1"> apagar a tabela atual</label>
      <button class="btn" name="act" value="generate">Gerar tabela</button>
      <button class="btn ghost" name="act" value="next_ko">Gerar próxima fase do mata-mata</button>
      <?php if ($comp['format'] === 'copa'): ?><button class="btn ghost" name="act" value="seed_rank" data-confirm="Trocar as cabeças de chave pela ordem do Ranking WML?">Cabeças de chave pelo ranking</button><?php endif ?>
      <button class="btn ghost" name="act" value="redate">Recalcular datas</button>
    </form>
    <?php if ($rounds): ?>
    <form method="post" class="row" style="margin-bottom:10px;align-items:end"><?= csrf_field() ?>
      <label>A rodada desta semana (segunda a domingo) é a<select name="round_num"><?php foreach ($rounds as $r): ?><option value="<?= (int)$r['num'] ?>" <?= ts($r['starts']) <= time() && time() <= ts($r['ends']) ? 'selected' : '' ?>><?= h($r['title']) ?></option><?php endforeach ?></select></label>
      <button class="btn ghost" name="act" value="this_week" style="flex:0 0 auto" data-confirm="Mudar as datas de todas as rodadas para que a rodada escolhida seja a desta semana?">Ajustar calendário</button>
    </form>
    <?php endif ?>
    <?php if ($rounds): ?>
    <form method="post"><?= csrf_field() ?>
      <div class="scroll-x"><table class="tbl">
        <tr><th class="t">Rodada</th><th title="Escolha qualquer dia: a rodada vai de segunda a domingo daquela semana">Semana</th><th>Início</th><th>Fim</th><th>Data no jogo</th><th>Jogos</th></tr>
        <?php foreach ($rounds as $r): $k = 'r[' . (int)$r['id'] . ']'; $wk = substr((string)$r['starts'], 0, 10); ?>
        <tr><td class="t"><input name="<?= $k ?>[title]" value="<?= h($r['title']) ?>"></td>
            <td><input type="date" name="<?= $k ?>[week]" value="<?= h($wk) ?>" title="Qualquer dia da semana da rodada"><input type="hidden" name="<?= $k ?>[week0]" value="<?= h($wk) ?>"></td>
            <td><input type="date" name="<?= $k ?>[starts]" value="<?= h(substr((string)$r['starts'], 0, 10)) ?>"></td>
            <td><input type="date" name="<?= $k ?>[ends]" value="<?= h(substr((string)$r['ends'], 0, 10)) ?>"></td>
            <td><input name="<?= $k ?>[game_date]" value="<?= h($r['game_date']) ?>" placeholder="dd/mm/aaaa" style="width:120px"></td>
            <td><a href="../jogos.php?r=<?= (int)$r['id'] ?>&c=<?= h($comp['slug']) ?>"><?= (int)$r['nm'] ?></a></td></tr>
        <?php endforeach ?>
      </table></div>
      <p class="muted" style="margin:6px 0">Semana: escolha qualquer dia e a rodada passa a ir de segunda a domingo daquela semana. Ou ajuste início e fim à mão.</p>
      <button class="btn" name="act" value="rounds">Salvar rodadas</button>
    </form>
    <?php endif ?>
    <?php if ($comp['format'] === 'copa'):
        $pw = comp_settings($comp)['phase_weeks'] ?? [];
        $made = array_column($rounds, 'title'); ?>
      <h3 style="margin-top:16px">Calendário das fases</h3>
      <p class="muted">A semana de cada fase da copa, também das que ainda não foram criadas: ao "Gerar próxima fase", ela já nasce na semana marcada
        (segunda a domingo). A copa pode correr junto com a liga.</p>
      <form method="post"><?= csrf_field() ?>
        <div class="scroll-x"><table class="tbl">
          <tr><th class="t">Fase</th><th>Semana (qualquer dia)</th><th class="t">Vai de</th></tr>
          <?php foreach (copa_phase_titles(count($ct)) as $t): $d = $pw[$t] ?? ''; if (!$d) foreach ($rounds as $r) if ($r['title'] === $t) $d = substr((string)$r['starts'], 0, 10); $w = $d ? week_of($d) : null; ?>
            <tr><td class="t"><?= h($t) ?><?= in_array($t, $made, true) ? ' <small class="muted">(criada)</small>' : '' ?></td>
              <td><input type="date" name="pw[<?= h($t) ?>]" value="<?= h($d) ?>"></td>
              <td class="t"><small><?= $w ? date('d/m', strtotime($w['starts'])) . ' a ' . date('d/m', strtotime($w['ends'])) : '—' ?></small></td></tr>
          <?php endforeach ?>
        </table></div>
        <button class="btn" name="act" value="phase_weeks">Salvar calendário</button>
      </form>
    <?php endif ?>
  </div>
</div>
<div>
  <div class="card"><h2>Configuração</h2>
    <form method="post" class="stack"><?= csrf_field() ?>
      <label>Nome<input name="name" value="<?= h($comp['name']) ?>"></label>
      <div class="row">
        <label>Formato<select name="format"><?php foreach (FORMATS as $k => $v): ?><option value="<?= $k ?>" <?= $comp['format'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach ?></select></label>
        <label>Situação<select name="status"><option value="active">Em andamento</option><option value="finished" <?= $comp['status'] === 'finished' ? 'selected' : '' ?>>Encerrada</option></select></label>
      </div>
      <label>Escudo da competição (URL)<input name="logo" value="<?= h($comp['logo']) ?>"></label>
      <?php settings_fields($s) ?>
      <button class="btn" name="act" value="settings">Salvar</button>
    </form>
  </div>
  <div class="card" id="apagar"><h2>Excluir competição</h2>
    <p class="muted">Apaga a competição com todos os jogos, súmulas, prints, VAR e estatísticas. Não dá para desfazer.</p>
    <form method="post" class="row"><?= csrf_field() ?>
      <label>Para confirmar, digite <code><?= h($comp['slug']) ?></code><input name="confirm" autocomplete="off"></label>
      <button class="btn red" name="act" value="delete" style="flex:0 0 auto" data-confirm="Excluir de vez a competição &quot;<?= h($comp['name']) ?>&quot; e todos os jogos dela? Não dá para desfazer.">Excluir</button>
    </form>
  </div>
</div>
</div>
<?php page_foot();
