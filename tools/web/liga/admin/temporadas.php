<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_admin();
$cur = current_season();

/* As regras do formulário; ao salvar, valem também para as competições da temporada (WO, suspensões). */
function rules_from_post(array $p): array
{
    $r = [];
    foreach (RULES_DEFAULT as $k => $v) $r[$k] = isset($p['rules'][$k]) && $p['rules'][$k] !== '' ? max(0, (int)$p['rules'][$k]) : $v;
    $r['host_window_min'] = max($r['host_window_min'], $r['wo_after_min']);
    return $r;
}
function apply_rules(int $season, array $r): int
{
    $n = 0;
    foreach (all('SELECT id, settings FROM comps WHERE season_id = ?', [$season]) as $c) {
        $s = json_decode($c['settings'] ?? '', true) ?: [];
        foreach (['wo_after_min', 'wo_goals', 'yellow_limit', 'red_games'] as $k) $s[$k] = $r[$k];
        upd('comps', ['settings' => json_encode($s)], 'id = ?', [$c['id']]);
        $n++;
    }
    return $n;
}
function rules_fields(array $r): void
{
    echo '<div class="rules">';
    foreach (RULES_LABELS as $k => $l) echo '<label>' . h($l) . '<input type="number" min="0" name="rules[' . $k . ']" value="' . (int)$r[$k] . '"></label>';
    echo '</div>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    if ($act === 'router') {
        kv_set('router_enabled', !empty($_POST['on']) ? '1' : '0');
        flash(!empty($_POST['on']) ? 'Roteador pedido: o mediador liga na próxima vez que não tiver jogo aberto (em até 20 s se estiver livre).'
                                   : 'Roteador desligado: o mediador desliga na próxima vez que não tiver jogo aberto. O segundo jogo do mesmo horário volta a ser só pelo navegador.');
        redirect('admin/temporadas.php');
    }
    if ($act === 'new') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') { flash('Dê um nome à temporada.', 'err'); redirect('admin/temporadas.php'); }
        q("UPDATE seasons SET status = 'closed', closed = ? WHERE status = 'active'", [now()]);
        q("UPDATE comps SET status = 'finished' WHERE season_id IN (SELECT id FROM seasons WHERE status = 'closed') AND status = 'active'");
        $id = ins('seasons', ['name' => $name, 'status' => 'active', 'save_file' => trim($_POST['save_file'] ?? '') ?: null, 'created' => now(),
            'rules' => json_encode(rules_from_post($_POST))]);
        kv_set('roster_request', (string)$id);
        unset($_SESSION['comp']);
        flash("Temporada \"$name\" criada; a anterior foi encerrada. Crie ou importe as competições dela e os elencos serão lidos do save.");
    } elseif ($act === 'save') {
        $r = rules_from_post($_POST);
        upd('seasons', ['name' => trim($_POST['name'] ?? '') ?: $cur['name'], 'save_file' => trim($_POST['save_file'] ?? '') ?: null,
            'rules' => json_encode($r)], 'id = ?', [(int)$_POST['id']]);
        $n = apply_rules((int)$_POST['id'], $r);
        flash("Temporada salva. Regras aplicadas a $n competição(ões) dela; os jogos marcados passam a seguir os novos prazos.");
    } elseif ($act === 'close') {
        q("UPDATE seasons SET status = 'closed', closed = ? WHERE id = ?", [now(), (int)$_POST['id']]);
        q("UPDATE comps SET status = 'finished' WHERE season_id = ?", [(int)$_POST['id']]);
        flash('Temporada encerrada: as competições dela ficam como encerradas, com as estatísticas guardadas.');
    } elseif ($act === 'reopen') {
        q("UPDATE seasons SET status = 'closed', closed = ? WHERE status = 'active' AND id <> ?", [now(), (int)$_POST['id']]);
        q("UPDATE seasons SET status = 'active', closed = NULL WHERE id = ?", [(int)$_POST['id']]);
        q("UPDATE comps SET status = 'active' WHERE season_id = ?", [(int)$_POST['id']]);
        flash('Temporada reaberta, com as competições dela em andamento de novo.');
    } elseif ($act === 'logo') {
        kv_set('site_logo', trim($_POST['site_logo'] ?? '') ?: null);
        flash('Logo da liga salvo.');
    } elseif ($act === 'cache_logos') {
        /* escudos dos times, logos das competições e o da liga: baixados para uploads/logos, sem depender do Copa Fácil */
        $n = $f = 0;
        foreach (all('SELECT id, logo FROM teams WHERE logo LIKE ?', ['http%']) as $t) { $l = cache_logo($t['logo']); $l !== $t['logo'] ? (upd('teams', ['logo' => $l], 'id = ?', [$t['id']]) || true) && $n++ : $f++; }
        foreach (all('SELECT id, logo FROM comps WHERE logo LIKE ?', ['http%']) as $c) { $l = cache_logo($c['logo']); $l !== $c['logo'] ? (upd('comps', ['logo' => $l], 'id = ?', [$c['id']]) || true) && $n++ : $f++; }
        $sl = site_logo(); $l = cache_logo($sl); if ($l !== $sl) { kv_set('site_logo', $l); $n++; } elseif (preg_match('#^https?://#', $sl)) $f++;
        flash("$n imagens guardadas no servidor" . ($f ? "; $f não baixaram (o servidor tem internet?)" : '') . '.', $f ? 'warn' : 'ok');
    } elseif ($act === 'roster') {
        kv_set('roster_request', (string)(int)$_POST['id']);
        flash('Pedido enviado: o mediador lê os elencos do save na próxima volta (cerca de 1 minuto, se não houver jogo rodando).');
    }
    redirect('admin/temporadas.php');
}

page_head('Temporadas', current_comp());
admin_nav('temporadas.php');
$seasons = all('SELECT s.*, (SELECT COUNT(*) FROM comps WHERE season_id = s.id) nc, (SELECT COUNT(*) FROM team_players WHERE season_id = s.id) np
                FROM seasons s ORDER BY id DESC');
$pending = kv_get('roster_request');
$seen = (int)kv_get('mediator_seen');
$ver = kv_get('mediator_version');
$rerr = kv_get('roster_error');
?>
<div class="card">
  <?php if (!$seen || time() - $seen > 120): ?>
    <p class="note warn"><b>Mediador sem contato com o site</b><?= $seen ? ' desde ' . h(date('d/m H:i', $seen)) : '' ?>. Os elencos e os jogos só andam com a janela
      "Liga - Mediador" aberta no servidor (atalho na área de trabalho), com a mesma chave do config.php.</p>
  <?php elseif ($ver === 'antiga'): ?>
    <p class="note warn"><b>O mediador aberto é de uma versão antiga</b> e não lê elencos. Rode o atualizar.bat do pacote novo e abra de novo o atalho "Liga - Mediador".</p>
  <?php else: ?>
    <p class="note ok">Mediador conectado (visto há <?= time() - $seen ?> s, versão <?= h($ver) ?>).</p>
  <?php endif ?>
  <?php $rw = kv_get('router_enabled') === '1'; $ron = kv_get('mediator_router') === '1'; ?>
  <form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap"><?= csrf_field() ?>
    <input type="hidden" name="act" value="router"><input type="hidden" name="on" value="<?= $rw ? '' : '1' ?>">
    <span><b>Roteador do CM do PC</b> (dois jogos no mesmo horário pelo mesmo IP do Radmin, cada técnico vai para o jogo do time pelo IP do Radmin dele):
      <?= $ron ? '<span class="badge green">ligado</span>' : '<span class="badge gray">desligado</span>' ?><?= $rw !== $ron ? ' <small class="muted">(' . ($rw ? 'liga' : 'desliga') . ' quando o mediador estiver sem jogo aberto)</small>' : '' ?></span>
    <button class="btn small <?= $rw ? 'ghost' : 'green' ?>"><?= $rw ? 'Desligar' : 'Ligar' ?></button>
  </form>
  <?php if ($pending && $rerr): ?><p class="note warn">Última tentativa de ler os elencos falhou: <?= h($rerr) ?>. O mediador tenta de novo a cada 10 minutos.</p><?php endif ?>
</div>
<div class="grid2">
  <div>
  <?php foreach ($seasons as $s): ?>
    <div class="card">
      <h2><?= h($s['name']) ?> <span class="badge <?= $s['status'] === 'active' ? 'green' : 'gray' ?>"><?= $s['status'] === 'active' ? 'Em andamento' : 'Encerrada' ?></span></h2>
      <p class="muted"><?= (int)$s['nc'] ?> competição(ões) · <?= (int)$s['np'] ?> jogadores nos elencos
        <?= $pending === (string)$s['id'] ? ' · <b>leitura dos elencos pendente</b>' : '' ?></p>
      <ul class="list"><?php foreach (all('SELECT name, slug, format FROM comps WHERE season_id = ? ORDER BY id', [$s['id']]) as $c): ?>
        <li><span class="grow"><?= h($c['name']) ?> <small><?= h(FORMATS[$c['format']] ?? $c['format']) ?></small></span><a class="btn ghost small" href="../index.php?c=<?= h($c['slug']) ?>">Ver</a></li>
      <?php endforeach ?></ul>
      <form method="post" class="stack" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
        <div class="row">
          <label>Nome<input name="name" value="<?= h($s['name']) ?>"></label>
          <label>Save da temporada (arquivo na pasta do GS Mod)<input name="save_file" value="<?= h($s['save_file']) ?>" placeholder="WML ED22 Oficial.sav"></label>
        </div>
        <h3 style="margin:6px 0 0">Regras da temporada</h3>
        <?php rules_fields(season_rules($s)) ?>
        <div class="btns">
          <button class="btn" name="act" value="save">Salvar</button>
          <button class="btn ghost" name="act" value="roster">Atualizar elencos do save</button>
          <?php if ($s['status'] === 'active'): ?>
            <button class="btn red" name="act" value="close" data-confirm="Encerrar esta temporada?">Encerrar temporada</button>
          <?php else: ?>
            <button class="btn ghost" name="act" value="reopen">Reabrir</button>
          <?php endif ?>
        </div>
      </form>
    </div>
  <?php endforeach ?>
  </div>
  <div>
  <div class="card"><h2>Logos</h2>
    <?php $sl = site_logo(); $src = preg_match('#^(https?:)?/#', $sl) ? $sl : '../' . $sl; ?>
    <div class="row" style="align-items:center"><img src="<?= h($src) ?>" alt="" style="width:64px;height:64px;object-fit:contain;flex:0 0 64px">
      <p class="muted" style="margin:0">Logo da liga: aparece no topo do site quando a competição não tem escudo. O escudo de cada competição fica na
        configuração dela (a Série A e a Copa Zé Tulipa já vêm do Copa Fácil).</p></div>
    <form method="post" class="stack" style="margin-top:8px"><?= csrf_field() ?>
      <label>Logo da liga (URL ou caminho no site)<input name="site_logo" value="<?= h($sl) ?>"></label>
      <div class="btns"><button class="btn" name="act" value="logo">Salvar logo</button>
        <button class="btn ghost" name="act" value="cache_logos" title="Baixa os escudos e logos que ainda estão no Copa Fácil">Guardar escudos e logos no servidor</button></div>
    </form>
  </div>
  <div class="card"><h2>Nova temporada</h2>
    <p>Encerra a temporada atual (as estatísticas dela ficam guardadas) e começa outra, com estatísticas zeradas. Depois crie as
      competições dela (liga, copa, recopa...) em Competições ou Importar. Os elencos vêm do save novo (com os drafts).</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <label>Nome<input name="name" required placeholder="Temporada 22"></label>
      <label>Save da temporada (arquivo na pasta do GS Mod)<input name="save_file" placeholder="WML ED22 Oficial.sav"></label>
      <h3 style="margin:6px 0 0">Regras</h3>
      <p class="muted" style="margin:0">Começam iguais às da temporada atual; mude o que quiser para a nova.</p>
      <?php rules_fields(season_rules($cur)) ?>
      <button class="btn" name="act" value="new" data-confirm="Encerrar a temporada atual e começar uma nova?">Criar temporada</button>
    </form>
    <p class="muted">O mediador usa o save da temporada da competição de cada jogo. Coloque o arquivo na pasta do GS Mod do servidor.</p>
  </div>
</div>
</div>
<?php page_foot();
