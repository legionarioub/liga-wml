<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/match_actions.php';

$m = one('SELECT * FROM matches WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$m) redirect('jogos.php');
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
$fr = is_friendly($comp);
if ($fr) { friendly_expire(); $m = one('SELECT * FROM matches WHERE id = ?', [$m['id']]); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if ($fr && in_array($_POST['act'] ?? '', ['h_reopen', 'h_cancel'], true) && can_host()) {
        try { flash(host_manual_action($_POST['act'], (int)$m['id'])); } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
        redirect('jogo.php?id=' . $m['id']);
    }
    try { $msg = match_action($m, $comp, $_POST['act'] ?? '', $_POST, $_FILES); copa_sync((int)$m['id']); flash($msg); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
    redirect('jogo.php?id=' . $m['id']);
}

$s = comp_settings($comp);
$st = match_state($m, $comp);
$tb = teams_by_id();
$home = $tb[$m['home_id']];
$away = $tb[$m['away_id']];
$side = user_side($m);
$mine = $side === 'home' ? (int)$m['home_id'] : ($side === 'away' ? (int)$m['away_id'] : 0);
$other = $mine ? ($mine == $m['home_id'] ? (int)$m['away_id'] : (int)$m['home_id']) : 0;
$events = all('SELECT * FROM events WHERE match_id = ? ORDER BY COALESCE(minute, 999), id', [$m['id']]);
$shots = all('SELECT * FROM shots WHERE match_id = ? ORDER BY id', [$m['id']]);
$vars = all('SELECT * FROM vars WHERE match_id = ? ORDER BY id', [$m['id']]);
$log = all('SELECT l.*, u.name FROM log l LEFT JOIN users u ON u.id = l.user_id WHERE l.match_id = ? ORDER BY l.id DESC LIMIT 30', [$m['id']]);
$sus = suspensions($comp);
$now = time();
$at = ts($m['sched_at']);
$played = in_array($m['status'], PLAYED, true);

page_head($home['name'] . ' x ' . $away['name'], $comp, $fr ? 'host-manual.php' : 'jogos.php');
?>
<p><a href="<?= $fr ? 'host-manual.php' : 'jogos.php?r=' . (int)$round['id'] ?>">‹ <?= h($round['title']) ?></a></p>
<div class="card big-match">
  <div class="match-top"><?= h($round['title']) ?> · <?= $fr ? (copa_sibling($m) ? ((int)$m['leg'] === 1 ? 'IDA · ' : 'VOLTA · ') : '') . 'NÃO CONTA PARA NADA' : (!empty($m['tie']) && preg_match('/^(\d+)([AB])$/', (string)$m['num'], $mm) ? 'CONFRONTO ' . $mm[1] . ' · ' . ($mm[2] === 'A' ? 'IDA' : 'VOLTA')
      : 'JOGO ' . h($m['num']) . ($m['leg'] > 1 ? ' · volta' : '')) ?><?= $round['game_date'] ? ' · data no jogo ' . h($round['game_date']) : '' ?></div>
  <div class="match-row">
    <a class="side" href="time.php?id=<?= (int)$home['id'] ?>"><?= team_logo($home, 84) ?><span><?= h($home['name']) ?></span></a>
    <div class="mid"><?= status_badge($m) ?><?= score_html($m) ?><small><?= $m['sched_at'] ? h(fmt_dt($m['sched_at'])) : 'Data a combinar' ?></small></div>
    <a class="side" href="time.php?id=<?= (int)$away['id'] ?>"><?= team_logo($away, 84) ?><span><?= h($away['name']) ?></span></a>
  </div>
  <?php if ($m['status'] === 'preliminary'): ?><p class="note warn" style="margin-top:12px">Resultado preliminar: aguardando a moderação conferir gols, cartões, lesões e suspensões.</p><?php endif ?>
  <?php if ($m['status'] === 'wo'): ?><p class="note warn" style="margin-top:12px">WO a favor de <b><?= h($tb[$m['wo_team']]['name'] ?? '') ?></b>.</p><?php endif ?>
  <?php if ($m['notes']): ?><p class="note" style="margin-top:12px"><?= nl2br(h($m['notes'])) ?></p><?php endif ?>
</div>

<?php /* ---------- dois caminhos: quem vai jogar entra pela sala (Entrar no jogo); quem é de fora, logado ou não, assiste
 * pela página da transmissão (aovivo.php). Durante o jogo, e depois dele com o que o mediador mandou. ---------- */
$has_live = is_file(__DIR__ . '/data/aovivo/' . (int)$m['id'] . '.json');
$show_live = $has_live || ($m['status'] === 'scheduled' && in_array($st['phase'], ['room', 'live', 'paused'], true));
if ($show_live): ?>
  <div class="card" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:center">
    <?php if ($mine && $m['status'] === 'scheduled'): ?><a class="btn big green" href="#sala">▶ Entrar no jogo</a><?php endif ?>
    <a class="btn big<?= $mine && $m['status'] === 'scheduled' ? ' ghost' : ' red' ?>" href="aovivo.php?id=<?= (int)$m['id'] ?>">📺 <?= $played ? 'Ver a tela da partida' : 'Assistir ao vivo' ?></a>
  </div>
<?php endif ?>

<?php /* ---------- copa: ida e volta no mesmo save ---------- */
$sib = copa_sibling($m);
$primary = $sib ? copa_primary($m) : $m;
$secondary = $sib && (int)$primary['id'] !== (int)$m['id'] && !$played;
if ($sib):
    $legs = (int)$m['leg'] === 1 ? [$m, $sib] : [$sib, $m];
    $agg = copa_aggregate($legs); $cw = copa_tie_winner($legs, copa_seeds($comp)); ?>
  <div class="card tie-card">
    <h2><?= $fr ? 'Amistoso' : 'Confronto' ?> (ida e volta)</h2>
    <div class="tie-legs">
      <?php foreach ($legs as $l): ?><a class="<?= (int)$l['id'] === (int)$m['id'] ? 'on' : '' ?>" href="jogo.php?id=<?= (int)$l['id'] ?>">
        <small><?= (int)$l['leg'] === 1 ? 'Ida · 28/12 no jogo' : 'Volta · 29/12 no jogo' ?></small>
        <b><?= h($tb[$l['home_id']]['name'] ?? '') ?> <?= in_array($l['status'], PLAYED, true) && $l['hg'] !== null ? (int)$l['hg'] . ' x ' . (int)$l['ag'] : 'x' ?> <?= h($tb[$l['away_id']]['name'] ?? '') ?></b></a><?php endforeach ?>
    </div>
    <p class="muted" style="margin:8px 0 0">Agregado: <?php $i = 0; foreach ($agg as $tid => $g): ?><?= $i++ ? ' x ' : '' ?><?= h($tb[$tid]['name'] ?? '') ?> <b><?= $g === null ? '–' : $g ?></b><?php endforeach ?>.
      <?php if (!$fr): ?><?= $cw ? 'Classificado: <b>' . h($tb[$cw]['name'] ?? '') . '</b>.' : 'Empate no agregado: passa o mais bem colocado no ranking.' ?><?php endif ?>
      Os dois jogos são <?= $fr ? 'iniciados' : 'marcados' ?> juntos e jogados no mesmo save (ida em 28/12, volta em 29/12, todos com 100% de condição na volta).
      <?= $fr ? 'Amistoso: não conta para classificação, estatísticas, suspensões nem ranking.' : '' ?></p>
  </div>
<?php endif ?>

<div class="grid2">
<div>
<?php if ($secondary): ?>
  <div class="card"><h2>Data e hora</h2>
    <p class="note">Este é o jogo de volta: ele é <?= $fr ? 'iniciado' : 'marcado' ?> e jogado junto com a ida, no mesmo dia e no mesmo save.
      <a href="jogo.php?id=<?= (int)$primary['id'] ?>"><?= $fr ? 'Inicie' : 'Marque' ?> e entre pela página da ida ›</a></p>
  </div>
<?php endif ?>
<?php /* ---------- host manual (jogo único): fechou sem terminar, o admin abre de novo ---------- */ if ($fr && !$sib && in_array($m['status'], ['challenge', 'pending', 'scheduled'], true) && (can_host() || $m['status'] !== 'scheduled')): ?>
  <div class="card">
    <h2>Host Manual</h2>
    <?php if ($m['status'] === 'scheduled'): ?>
      <p class="muted">Host aberto pelo administrador. Fica aberto até <?= date('H:i', $st['deadline']) ?>.</p>
    <?php else: ?>
      <p>O host fechou sem a partida terminar. <?= can_host() ? '' : 'O administrador pode abrir de novo.' ?></p>
    <?php endif ?>
    <?php if (can_host()): ?><form method="post" class="btns"><?= csrf_field() ?>
      <?php if ($m['status'] !== 'scheduled'): ?><button class="btn green" name="act" value="h_reopen" data-confirm="Abrir o host deste jogo de novo agora (1 hora para jogar)?">▶ Abrir de novo</button><?php endif ?>
      <button class="btn ghost" name="act" value="h_cancel" data-confirm="<?= h($m['kicked_off'] ? 'A partida já começou. Cancelar mesmo assim? O mediador fecha o host e nada fica registrado.' : 'Cancelar este jogo? O mediador fecha o host.') ?>">✕ Cancelar este jogo</button>
    </form><?php endif ?>
  </div>
<?php endif ?>
<?php /* ---------- amistoso de ida e volta (os de antes): desafio, iniciar ---------- */ if ($fr && $sib && !$secondary && in_array($m['status'], ['challenge', 'pending'], true)):
    $opp_coach = $mine ? team_coach($other) : null; ?>
  <div class="card">
    <h2>Amistoso</h2>
    <?php if ($m['status'] === 'challenge'): ?>
      <p><b><?= h($tb[$m['prop_team']]['name'] ?? '') ?></b> desafiou <b><?= h($tb[(int)$m['prop_team'] === (int)$m['home_id'] ? $m['away_id'] : $m['home_id']]['name'] ?? '') ?></b>.</p>
      <?php if ($mine): ?><form method="post" class="btns"><?= csrf_field() ?>
        <?php if ((int)$m['prop_team'] !== $mine): ?><button class="btn green" name="act" value="f_accept">Aceitar o desafio</button>
          <button class="btn ghost" name="act" value="f_cancel" data-confirm="Recusar o desafio?">Recusar</button>
        <?php else: ?><span class="muted">Esperando <?= h($tb[$other]['name'] ?? '') ?> aceitar.</span>
          <button class="btn ghost small" name="act" value="f_cancel" data-confirm="Cancelar o desafio?">Cancelar desafio</button><?php endif ?>
      </form><?php endif ?>
    <?php else: ?>
      <p>Desafio aceito. Não tem horário: quando os dois estiverem prontos, qualquer um clica em <b>Iniciar</b> e o jogo abre na hora.</p>
      <?php if ($mine): ?><form method="post" class="btns"><?= csrf_field() ?>
        <button class="btn big green" name="act" value="f_start" data-confirm="Iniciar o amistoso agora? O jogo abre em instantes e o adversário é avisado no site.">▶ Iniciar amistoso</button>
        <button class="btn ghost small" name="act" value="f_cancel" data-confirm="Cancelar o amistoso?">Cancelar amistoso</button>
      </form><?php endif ?>
    <?php endif ?>
    <?php if ($mine): $myt = friendly_tactics($m, $mine); ?>
      <h3 style="margin-top:14px">Suas táticas para este amistoso</h3>
      <p class="muted" style="margin:0 0 6px">Além das táticas cadastradas pela liga, mande até <?= FRIENDLY_TACTICS ?> táticas suas (.tct). Elas só valem neste amistoso
        e são apagadas quando ele acaba; nunca aparecem em jogo oficial.</p>
      <?php foreach ($myt as $t): ?>
        <form method="post" class="row" style="gap:6px;align-items:center"><?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
          <span class="grow">📋 <?= h($t['name']) ?></span><button class="btn ghost small" name="act" value="f_tct_del" style="flex:0 0 auto" data-confirm="Apagar esta tática?">✕</button></form>
      <?php endforeach ?>
      <?php if (count($myt) < FRIENDLY_TACTICS): ?>
        <form method="post" enctype="multipart/form-data" class="row" style="align-items:end"><?= csrf_field() ?>
          <label>Tática (.tct)<input type="file" name="tactic" accept=".tct" required></label>
          <button class="btn ghost" name="act" value="f_tct_add" style="flex:0 0 auto">Enviar tática</button></form>
      <?php endif ?>
    <?php endif ?>
    <?php if ($mine && $opp_coach && ($wa = wa_link($opp_coach, 'Bora jogar o amistoso? ' . base_url() . 'jogo.php?id=' . (int)$m['id']))): ?>
      <p>Técnico do adversário: <b><?= h($opp_coach['name']) ?></b> · <a href="<?= h($wa) ?>" target="_blank" rel="noopener">Chamar no WhatsApp</a></p>
    <?php endif ?>
  </div>
<?php endif ?>
<?php /* ---------- marcação de data e hora ---------- */ if (!$fr && !$secondary && in_array($m['status'], ['pending', 'proposed', 'scheduled'], true)): ?>
  <div class="card">
    <h2>Data e hora</h2>
    <?php if ($mine): foreach (all('SELECT name, phone FROM users WHERE team_id = ? AND phone IS NOT NULL', [$other]) as $o):
        $wa = preg_replace('/\D/', '', $o['phone']); ?>
      <p>Técnico do adversário: <b><?= h($o['name']) ?></b> · <a href="https://wa.me/<?= h($wa) ?>" target="_blank" rel="noopener">WhatsApp <?= h($o['phone']) ?></a></p>
    <?php endforeach; endif ?>
    <?php if ($m['status'] === 'pending'): ?>
      <p>Combinem o dia e a hora no WhatsApp. Um dos técnicos informa aqui e o outro confirma.</p>
    <?php elseif ($m['status'] === 'proposed'): ?>
      <p class="note">Proposto por <b><?= h($tb[$m['prop_team']]['name'] ?? '') ?></b>: <b><?= h(fmt_dt($m['sched_at'])) ?></b>.
        <?= $m['ok_home'] ? '✅' : '⏳' ?> <?= h($home['name']) ?> · <?= $m['ok_away'] ? '✅' : '⏳' ?> <?= h($away['name']) ?></p>
    <?php else: ?>
      <p class="note ok">Marcado para <b><?= h(fmt_dt($m['sched_at'])) ?></b> (os dois confirmaram).</p>
      <?php if ($m['change_at']): ?>
        <div class="note warn"><b><?= h($tb[$m['change_team']]['name'] ?? '') ?></b> pediu para mudar para <b><?= h(fmt_dt($m['change_at'])) ?></b>.
          Até o outro aceitar, continua valendo <?= h(fmt_dt($m['sched_at'])) ?>.
          <?php if ($mine): ?><form method="post" class="btns" style="margin-top:8px"><?= csrf_field() ?>
            <?php if ((int)$m['change_team'] !== $mine): ?><button class="btn green" name="act" value="change_ok">OK, mudar para <?= h(fmt_dt($m['change_at'])) ?></button><?php endif ?>
            <button class="btn ghost" name="act" value="change_no"><?= (int)$m['change_team'] === $mine ? 'Cancelar meu pedido' : 'Não, fica o horário marcado' ?></button>
          </form><?php endif ?>
        </div>
      <?php endif ?>
    <?php endif ?>
    <?php if ($mine && $m['status'] === 'proposed' && $m['prop_team'] != $mine): ?>
      <form method="post" class="btns"><?= csrf_field() ?>
        <button class="btn green" name="act" value="confirm">OK, confirmo <?= h(fmt_dt($m['sched_at'])) ?></button>
        <button class="btn ghost" name="act" value="reject">Não posso nesse horário</button>
      </form>
    <?php endif ?>
    <?php $mw = match_window($m, $round); $pb = in_array($m['status'], ['pending', 'proposed'], true) ? pending_before($m) : []; ?>
    <?php foreach ($pb as $p): ?><p class="note warn">⚠ <?= h(pending_before_msg($p)) ?></p><?php endforeach ?>
    <?php if ($mine && !$pb && ($m['status'] !== 'scheduled' || $now < $st['opens_at'])): ?>
      <form method="post" class="row" style="margin-top:10px"><?= csrf_field() ?>
        <label>Dia e hora combinados<input type="datetime-local" name="when" required value="<?= $m['sched_at'] ? date('Y-m-d\TH:i', $at) : '' ?>"
          min="<?= date('Y-m-d\TH:i', max($now, $mw['start'])) ?>" max="<?= date('Y-m-d\TH:i', $mw['end']) ?>"></label>
        <button class="btn" name="act" value="propose" style="flex:0 0 auto"><?= $m['status'] === 'pending' ? 'Informar horário' : ($m['status'] === 'scheduled' ? 'Pedir mudança de horário' : 'Propor outro horário') ?></button>
      </form>
    <?php endif ?>
    <?php if (in_array($m['status'], ['pending', 'proposed', 'scheduled'], true)): ?>
      <p class="muted">Prazo da rodada: <?= date('d/m/Y', $mw['start']) ?> a <?= date('d/m/Y', $mw['round_end']) ?><?= $mw['extended'] ? ' · <b>prorrogado pela moderação até ' . date('d/m/Y', $mw['end']) . '</b>' : '' ?>.
        Não dá para marcar antes do início da rodada.</p>
    <?php elseif (!$mine && !me()): ?>
      <p class="muted"><a href="login.php">Entre</a> para marcar se você é técnico de um dos times.</p>
    <?php endif ?>
  </div>
<?php endif ?>

<?php /* ---------- sala do jogo ---------- */ if ($m['status'] === 'scheduled' && !$secondary):
    $absent_names = implode(' e ', array_map(fn($t) => $tb[$t]['name'] ?? '', $st['absent']));
    $hm = fn($t) => date('H:i', $t);
    $resched_note = $m['kicked_off'] ? 'a partida é encerrada no minuto em que parou (placar, estatísticas e prints dessa parte ficam guardados) e o jogo volta para "a marcar"; no jogo remarcado valem só os minutos que faltam'
                                     : 'o jogo volta para "a marcar"'; ?>
  <div class="card" <?= $mine && $st['open'] && in_array($st['phase'], ['room', 'live', 'paused'], true) ? 'data-presence="' . (int)$m['id'] . '" data-url="api/presence.php"' : '' ?>>
    <h2 id="sala">Sala do jogo</h2>

    <?php if ($fr && $st['deadline'] && in_array($st['phase'], ['room', 'live', 'paused'], true)): ?>
      <p class="note warn">⏱ <?= $sib ? 'Amistoso' : 'Host manual' ?>: vocês têm até <b><?= date('H:i', $st['deadline']) ?></b> para jogar<?= $sib ? ' ida e volta' : '' ?>
        (<span class="countdown" data-until="<?= $st['deadline'] ?>" data-done="acabou" data-reload="1"></span>). Às <?= date('H:i', $st['deadline']) ?> o jogo fecha, terminado ou não.
        Quando a partida acaba, quem ficar no jogo é desconectado em até 60 segundos (para os prints).</p>
    <?php endif ?>
    <?php if (in_array($st['phase'], ['room', 'live', 'paused'], true) && !$m['interrupt_req']): $ip = room_addr($m); ?>
      <div class="note" style="font-size:1.05em">🖧 <b>Endereço do host</b>:
        <?php if ($ip['radmin']): ?>CM do PC (Radmin VPN): <b class="addr" style="font-size:1.15em"><?= h($ip['radmin']) ?></b> · <?php endif ?>
        CM no navegador: <b class="addr"><?= h($ip['web']) ?></b>
        <br><small class="muted">Jogo em Rede → Juntar-se → digite o endereço. Para jogar, entre com o login do seu time.</small></div>
    <?php endif ?>
    <?php if ((int)$m['part_min'] > 0): ?>
      <p class="note warn">Continuação de partida interrompida: valem só os minutos <b>1 a <?= part_limit((int)$m['part_min']) ?></b> deste jogo
        (<?= (int)$m['part_min'] + 1 ?>' a <?= part_end((int)$m['part_min']) ?>' na súmula, com 3 de acréscimo). O mediador encerra a partida nesse minuto. Placar até aqui: <b><?= (int)$m['part_hg'] ?> x <?= (int)$m['part_ag'] ?></b>.</p>
    <?php endif ?>
    <?php if ($st['phase'] === 'wait'): ?>
      <p>A sala abre na hora marcada (<?= $hm($st['opens_at']) ?>): em <span class="countdown" data-until="<?= $st['opens_at'] ?>" data-done="agora" data-reload="1"></span>.</p>
      <p class="muted">Os dois técnicos têm até <?= $hm($st['wo_at']) ?> para entrar. A partida precisa começar até <?= $hm($st['deadline']) ?>; depois disso o host fecha.</p>
    <?php else: ?>
      <?php if ($m['interrupt_req']): ?>
        <p class="note warn">Remarcação pedida: o mediador está encerrando a partida no minuto em que parou e guardando o placar parcial. Em instantes o jogo volta para "a marcar".</p>
      <?php elseif ($st['phase'] === 'live'): ?>
        <p class="note ok">⚽ Partida em andamento<?= !empty($st['live']['minute']) ? ' — ' . (int)$st['live']['minute'] . "'" : '' ?>. Ela vai até o fim.</p>
      <?php elseif ($st['phase'] === 'paused'): ?>
        <div class="note warn">⏸ Partida pausada<?= !empty($st['live']['minute']) ? ' aos ' . (int)$st['live']['minute'] . "'" : '' ?>: <b><?= h($absent_names) ?></b> desconectou.
          <?php if ($mine && in_array($mine, $st['absent'], true)): ?>
            <br>Entre de novo no jogo e reassuma seu treinador (Gerir → seu nome): você volta direto para a partida; clique em "Começar jogo" e ela continua.
            Você tem até <b><?= $hm($st['drop_wo_at']) ?></b>.
          <?php else: ?>
            <br>Ele tem até <b><?= $hm($st['drop_wo_at']) ?></b> para voltar<?= $now < $st['drop_wo_at'] ? ' (<span class="countdown" data-until="' . $st['drop_wo_at'] . '" data-done="agora" data-reload="1"></span>)' : '' ?>.
            Se não voltar, quem ficou pode pedir o WO ou remarcar.
          <?php endif ?>
        </div>
      <?php elseif ($st['phase'] === 'expired'): ?>
        <p class="note warn">Passou 1 hora do horário e a partida não começou: o host do jogo fechou.</p>
      <?php endif ?>

      <?php if ($mine && $st['phase'] === 'room' && !$m['interrupt_req'] && !room_ready($m)): ?>
        <p class="note warn">⏳ O mediador está preparando o jogo no servidor (levando o save até o dia do jogo e abrindo o jogo de rede).
          Isso leva de 1 a 3 minutos. <b>Ainda não dá para entrar</b>: o botão aparece aqui quando o jogo estiver aberto.</p>
        <meta http-equiv="refresh" content="15">
      <?php elseif ($mine && in_array($st['phase'], ['room', 'live', 'paused'], true) && !$m['interrupt_req']): ?>
        <p><a class="btn big green" href="<?= h(cfg('client_url')) ?>?m=<?= (int)$m['id'] ?>&t=<?= h(user_token((int)me()['id'])) ?>" target="_blank" rel="noopener">▶ Entrar no jogo</a></p>
        <?php $ra = room_addr($m); ?>
        <p class="note">No navegador (botão acima): Jogo em Rede → Juntar-se → digite <b class="addr"><?= h($ra['web']) ?></b>.</p>
        <?php if ($ra['slot'] > 1 && !$ra['router']): ?><p class="note warn">Este jogo abriu junto com outro, então pelo CM do PC não dá: entre pelo navegador com o endereço
          <b><?= h($ra['web']) ?></b>.</p><?php endif ?>
        <?php if ($ra['router'] && empty(me()['radmin_ips'])): ?><p class="note warn">Vai jogar pelo CM do PC? Cadastre o IP do seu Radmin (26.x.x.x) em
          <a href="conta.php">Minha conta</a>: quando tem dois jogos no mesmo horário, é por ele que o servidor te coloca no jogo certo.</p><?php endif ?>
        <?php if ($ra['radmin']): ?><p class="note">Prefere o CM do seu PC? Ligue o Radmin VPN e entre no jogo de rede do endereço
          <b><?= h($ra['radmin']) ?></b>. O site vê que você entrou do mesmo jeito (não leva WO). O mediador (ABC) espera os dois técnicos e só avança quando os dois times do jogo estiverem lá.
          No jogo: Adicionar Treinador → seu nome → nacionalidade → seu time (só os dois times do jogo aparecem) → Assumir Controlo → Terminar.</p><?php endif ?>
        <?php if ($st['phase'] === 'room'): ?><p class="muted">O jogo já abre na partida <?= h($home['name']) ?> x <?= h($away['name']) ?><?= $round['game_date'] ? ', no dia ' . h($round['game_date']) : '' ?>, esperando os dois técnicos.</p><?php endif ?>
      <?php endif ?>

      <?php if (!$mine && !is_mod() && in_array($st['phase'], ['room', 'live', 'paused'], true)): ?>
        <p class="note">Você está assistindo. Para entrar e jogar, o técnico de cada time precisa <a href="login.php">entrar com o login dele</a>.</p>
      <?php endif ?>
      <?php if ($st['phase'] === 'room' || $st['phase'] === 'expired'): ?>
        <h3>Presentes</h3>
        <ul class="list" id="presence-list">
          <?php foreach ($st['phase'] === 'expired' ? $st['seen'] : $st['present'] as $tid => $p): ?><li>✅ <?= h($tb[$tid]['name']) ?></li><?php endforeach ?>
          <?php if (!($st['phase'] === 'expired' ? $st['seen'] : $st['present'])): ?><li class="muted">Ninguém na sala<?= $st['phase'] === 'expired' ? '' : ' ainda' ?>.</li><?php endif ?>
        </ul>
        <?php if ($fr && $st['phase'] === 'room'): ?>
          <p class="muted">O jogo fica aberto até <?= $hm($st['deadline']) ?> (1 hora depois de aberto).</p>
        <?php elseif ($st['phase'] === 'room' && $now < $st['wo_at']): ?>
          <p class="muted">Prazo para os dois entrarem: <?= $hm($st['wo_at']) ?> (<span class="countdown" data-until="<?= $st['wo_at'] ?>" data-done="agora" data-reload="1"></span>).
            Depois disso, quem estiver na sala pode pedir o WO, remarcar ou esperar até <?= $hm($st['deadline']) ?>.</p>
        <?php elseif ($st['phase'] === 'room'): ?>
          <p class="muted">A partida precisa começar até <?= $hm($st['deadline']) ?> (<span class="countdown" data-until="<?= $st['deadline'] ?>" data-done="agora" data-reload="1"></span>); depois o host fecha.</p>
        <?php endif ?>
      <?php endif ?>

      <?php if ($fr && $mine && !$m['interrupt_req'] && $st['phase'] !== 'live'): ?>
        <form method="post" class="btns" style="margin-top:10px"><?= csrf_field() ?>
          <button class="btn ghost" name="act" value="reschedule" data-confirm="<?= h($m['kicked_off'] ? 'Encerrar a partida no minuto em que parou e deixar o resto para depois?' : 'Fechar o jogo agora? O administrador pode abrir de novo.') ?>">Fechar e deixar para depois</button>
        </form>
        <p class="muted">Este jogo não tem WO.</p>
      <?php elseif ($mine && !$m['interrupt_req'] && ($st['can_wo'] || $st['can_resched'])): ?>
        <?php $wo_ok = wo_team_ok($st, $mine); ?>
        <div class="note" style="margin-top:10px"><b>O que fazer?</b>
          <?php if ($wo_ok): ?><br>• <b>Pedir WO</b>: vitória por <?= (int)$s['wo_goals'] ?> x 0<?= $m['kicked_off'] ? ' (o placar parcial é descartado)' : '' ?>; o host fecha.<?php endif ?>
          <br>• <b>Remarcar</b>: <?= h($resched_note) ?>; o host fecha.
          <?php if ($st['phase'] === 'room'): ?><br>• <b>Esperar</b>: o host fica aberto até <?= $hm($st['deadline']) ?>.<?php elseif ($st['phase'] === 'paused'): ?><br>• <b>Esperar</b>: a partida segue pausada até ele voltar.<?php endif ?>
        </div>
        <form method="post" class="btns" style="margin-top:10px"><?= csrf_field() ?>
          <?php if ($wo_ok): ?><button class="btn red" name="act" value="wo" data-confirm="Confirmar WO a favor do seu time?">Pedir WO</button><?php endif ?>
          <button class="btn ghost" name="act" value="reschedule" data-confirm="<?= h($m['kicked_off'] ? 'Encerrar a partida no minuto em que parou e remarcar o restante?' : "Voltar o jogo para 'a marcar'?") ?>">Remarcar</button>
        </form>
      <?php endif ?>
    <?php endif ?>
    <?php if ((is_mod() || $mine) && !empty($st['live']['drops'])): ?>
      <h3>Desconexões</h3>
      <ul class="list"><?php foreach ($st['live']['drops'] as $d): ?>
        <li>🔌 <span class="grow"><?= h($d['who']) ?> <small><?= h(($d['side'] === 'home' ? $home : $away)['name']) ?></small></span>
          <small><?= $d['minute'] > 0 ? (int)$d['minute'] . "'" : 'antes do início' ?> · <?= $d['back_s'] >= 0 ? 'voltou em ' . intdiv($d['back_s'], 60) . ' min' : 'não voltou' ?></small></li>
      <?php endforeach ?></ul>
    <?php endif ?>
  </div>
<?php endif ?>

<?php if ($m['status'] === 'pending' && (int)$m['part_min'] > 0): ?>
  <div class="card"><h2>Partida interrompida</h2>
    <p>A partida parou aos <b><?= (int)$m['part_min'] ?>'</b> por desconexão. Placar parcial: <b><?= h($home['name']) ?> <?= (int)$m['part_hg'] ?> x <?= (int)$m['part_ag'] ?> <?= h($away['name']) ?></b>.</p>
    <p>Marquem um novo horário: no jogo remarcado valem só os minutos <b>1 a <?= part_limit((int)$m['part_min']) ?></b> (<?= (int)$m['part_min'] + 1 ?>' a <?= part_end((int)$m['part_min']) ?>' na súmula, com 3 de acréscimo);
      o mediador encerra a partida nesse minuto, tira os prints e soma ao placar parcial.</p>
    <?php $pev = (json_decode($m['part_data'] ?? '', true) ?: [])['events'] ?? []; if ($pev): ?>
    <table class="tbl events"><tr><th>Min</th><th class="t">Time</th><th class="t">Jogador</th><th class="t">Evento</th></tr>
      <?php foreach ($pev as $e): $et = ($e['side'] ?? '') === 'home' ? $home : $away; ?>
        <tr><td><?= isset($e['minute']) && $e['minute'] !== null ? (int)$e['minute'] . "'" : '' ?></td><td class="t"><?= h($et['name']) ?></td>
          <td class="t"><?= h($e['player'] ?? '') ?></td><td class="t"><?= h(EVENT_TYPES[$e['type'] ?? ''] ?? ($e['type'] ?? '')) ?></td></tr>
      <?php endforeach ?></table>
    <?php endif ?>
  </div>
<?php endif ?>

<?php if (can_end_here($m) && ($mine || is_mod())): $eok = array_filter(explode(',', (string)$m['end_ok'])); ?>
  <div class="card"><h2>Terminar aqui?</h2>
    <p>Se os dois técnicos aceitarem, a partida termina com o placar parcial dos <?= (int)$m['part_min'] ?>':
      <b><?= h($home['name']) ?> <?= (int)$m['part_hg'] ?> x <?= (int)$m['part_ag'] ?> <?= h($away['name']) ?></b>, sem jogar o resto. Gols, cartões e estatísticas ficam como estão e o resultado vai para a moderação.</p>
    <p class="muted"><?= h($home['name']) ?>: <?= in_array('home', $eok, true) ? '✅ aceitou' : '⏳ ainda não' ?> · <?= h($away['name']) ?>: <?= in_array('away', $eok, true) ? '✅ aceitou' : '⏳ ainda não' ?></p>
    <form method="post" class="btns"><?= csrf_field() ?>
      <?php if ($mine && !in_array($side, $eok, true)): ?>
        <button class="btn amber" name="act" value="end_here" data-confirm="Aceitar terminar a partida com o placar parcial? Se o adversário também aceitar, vale esse resultado.">🤝 Aceito terminar aqui</button>
      <?php elseif ($mine): ?>
        <button class="btn ghost" name="act" value="end_here_no">Retirar meu aceite</button>
      <?php endif ?>
      <?php if (is_mod() && !$mine): ?>
        <button class="btn red" name="act" value="end_here" data-confirm="Encerrar a partida com o placar parcial (decisão da moderação)?">Moderação: encerrar com o placar parcial</button>
      <?php endif ?>
    </form>
  </div>
<?php endif ?>

<?php /* ---------- súmula ---------- */ if ($played || $events): ?>
  <div class="card">
    <h2>Súmula</h2>
    <?php if (!$events): ?><p class="muted">Sem eventos registrados.</p><?php else: ?>
    <table class="tbl events">
      <tr><th>Min</th><th class="t">Time</th><th class="t">Jogador</th><th class="t">Evento</th><?php if (is_mod()): ?><th></th><?php endif ?></tr>
      <?php foreach ($events as $e): ?>
      <?php $manual = in_array($e['type'], ['suspend', 'injury_out', 'clear'], true); ?>
      <tr><td><?= $manual ? '' : ($e['minute'] !== null ? (int)$e['minute'] . "'" : '') ?></td>
          <td class="t"><?= team_logo($tb[$e['team_id']] ?? null, 20) ?> <?= h($tb[$e['team_id']]['name'] ?? '') ?></td>
          <td class="t"><?= h($e['player']) ?></td>
          <td class="t"><?= h(EVENT_TYPES[$e['type']] ?? $e['type']) ?><?= $e['type'] === 'suspend' || $e['type'] === 'injury_out' ? ' (' . max(1, (int)$e['minute']) . ' jogo/s)' : '' ?><?= $e['info'] ? ' <small>' . h($e['info']) . '</small>' : '' ?></td>
          <?php if (is_mod()): ?><td><form method="post"><?= csrf_field() ?><input type="hidden" name="eid" value="<?= (int)$e['id'] ?>"><button class="btn ghost small" name="act" value="del_event">✕</button></form></td><?php endif ?>
      </tr>
      <?php endforeach ?>
    </table>
    <?php endif ?>
  </div>
<?php endif ?>

<?php if ($shots && (!$fr || friendly_prints_on())): ?>
  <div class="card"><h2>Prints da partida</h2>
    <div class="shots"><?php foreach ($shots as $sh): ?>
      <figure><a href="<?= h($sh['file']) ?>" target="_blank"><img loading="lazy" src="<?= h($sh['file']) ?>" alt=""></a>
        <figcaption><?= h($sh['label']) ?><?php if (is_mod()): ?>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="sid" value="<?= (int)$sh['id'] ?>"><button class="btn ghost small" name="act" value="del_shot" style="color:#fff">✕</button></form><?php endif ?></figcaption></figure>
    <?php endforeach ?></div>
  </div>
<?php endif ?>
</div>

<div>
<?php /* ---------- suspensos e pendurados de cada lado ---------- */ if (!$played): ?>
  <div class="card"><h2>Desfalques</h2>
    <?php foreach ([$home, $away] as $t): $x = $sus[$t['id']] ?? []; ?>
      <h3><?= h($t['name']) ?></h3>
      <ul class="list">
        <?php foreach ($x['suspended'] ?? [] as $p): ?><li><span class="grow">🟥 <?= h($p['player']) ?> <small><?= h($p['why']) ?></small></span><span class="badge red">suspenso</span></li><?php endforeach ?>
        <?php foreach ($x['yellows'] ?? [] as $p): if ($p['yellow'] + 1 < $s['yellow_limit']) continue; ?><li><span class="grow">🟨 <?= h($p['player']) ?></span><span class="badge amber">pendurado</span></li><?php endforeach ?>
        <?php if (empty($x['suspended'])): ?><li class="muted">Nenhum suspenso.</li><?php endif ?>
      </ul>
    <?php endforeach ?>
    <p class="muted">Só ficam de fora os suspensos por cartão (amarelos acumulados ou vermelho): eles entram barrados no próprio motor.
      A liga não considera lesões: cada jogo é criado novo e as lesões do save são curadas para o jogo.</p>
  </div>
<?php endif ?>

<?php /* ---------- VAR: checar a tática do adversário (o mediador salva a tática em uso na hora) ---------- */ if ($vars || ($mine && $m['status'] === 'scheduled')): ?>
  <div class="card"><h2>VAR</h2>
    <?php foreach ($vars as $v): ?>
      <div class="note <?= $v['status'] === 'open' ? 'warn' : '' ?>" style="margin-bottom:8px">
        <b><?= h($tb[$v['team_id']]['name'] ?? '') ?></b> pediu VAR <?= h(fmt_dt($v['created'])) ?><?= $v['note'] ? ': ' . h($v['note']) : '' ?>
        <br><small><?= $v['file'] ? '✓ tática em uso salva pelo mediador' : ($v['tct_at'] ? 'a partida não estava em andamento: o mediador não pegou a tática' : '⏳ esperando o mediador salvar a tática') ?></small>
        <?php if ($v['file'] && is_mod()): ?><br><a href="admin/var.php?id=<?= (int)$v['id'] ?>&dl=1">Baixar tática salva (<?= h($tb[$v['target_team']]['name'] ?? '') ?>)</a><?php endif ?>
        <?php if ($v['decision']): ?><br>Decisão: <?= h($v['decision']) ?><?php endif ?>
      </div>
    <?php endforeach ?>
    <?php if ($mine && $m['status'] === 'scheduled'): ?>
      <p class="muted">Durante a partida: o mediador salva a tática que o adversário está usando naquele momento e manda para a moderação conferir
        com as táticas cadastradas.</p>
      <form method="post" class="stack"><?= csrf_field() ?>
        <label>O que aconteceu? (opcional)<textarea name="note" rows="2" placeholder="Ex.: tática do adversário com '*' (editada)"></textarea></label>
        <button class="btn amber" name="act" value="var" data-confirm="Pedir VAR agora? O mediador salva a tática que o adversário está usando.">🚩 Pedir VAR</button>
      </form>
    <?php endif ?>
  </div>
<?php endif ?>

<?php /* ---------- envio manual do resultado (quando o cliente não enviou) ---------- */
if ($mine && in_array($m['status'], ['scheduled'], true) && $at && $now >= $at): ?>
  <div class="card"><h2>Enviar resultado</h2>
    <p class="muted">O cliente da liga envia sozinho o placar e os prints. Use isto só se ele falhar.</p>
    <?php include __DIR__ . '/inc/result_form.php'; ?>
  </div>
<?php endif ?>

<?php if (is_mod()): ?>
  <div class="card"><h2>Moderação</h2>
    <p><a class="btn ghost small" href="admin/ocr.php?m=<?= (int)$m['id'] ?>">📷 Resultado pelos prints (jogo feito fora do mediador)</a></p>
    <?php if (is_admin() && $m['status'] === 'scheduled' && $m['kicked_off']): ?>
      <form method="post" class="stack" style="margin:.5rem 0 1rem"><?= csrf_field() ?>
        <button class="btn amber" name="act" value="live_resume" data-confirm="O host caiu no meio da partida? Guarda o placar, os gols, os cartões e as estatísticas até o minuto em que parou e abre o jogo de novo só com os minutos que faltam (a súmula soma as partes). O host atual, se ainda estiver aberto, fecha.">♻ O host caiu: continuar do minuto em que parou</button>
        <small class="muted">O mediador já faz isso sozinho quando o jogo fecha no meio; use se ele não fez.</small>
      </form>
    <?php endif ?>
    <?php if (is_admin() && !in_array($m['status'], PLAYED, true) && !is_friendly($comp)): ?>
      <form method="post" class="stack" style="margin:.5rem 0 1rem"><?= csrf_field() ?>
        <?php if (!empty($m['quick_until']) && $m['status'] === 'scheduled' && time() < ts($m['quick_until'])): ?>
          <p class="badge green" style="align-self:flex-start">⚡ Aberto pelo administrador até <?= date('H:i', ts($m['quick_until'])) ?></p>
          <button class="btn red" name="act" value="quick_cancel" data-confirm="<?= h($m['kicked_off'] ? 'A partida já começou! Cancelar mesmo assim? Ela é descartada, o host fecha e o jogo volta para \'a marcar\'.' : 'Cancelar este jogo aberto agora? O host fecha e o jogo volta para \'a marcar\'.') ?>">✕ Cancelar este jogo aberto</button>
          <?php $qu = quick_url($m); ?>
            <label>Link do jogo (público: quem abre assiste ao vivo; para jogar, cada técnico entra com o login dele)
              <input type="text" readonly value="<?= h($qu) ?>" onclick="this.select()"></label>
            <div class="btns"><button type="button" class="btn ghost small" onclick="navigator.clipboard.writeText('<?= h($qu) ?>');this.textContent='Copiado ✓'">Copiar link</button>
              <a class="btn ghost small" href="https://wa.me/?text=<?= rawurlencode(team((int)$m['home_id'])['name'] . ' x ' . team((int)$m['away_id'])['name'] . ' – ao vivo e sala do jogo: ' . $qu) ?>" target="_blank" rel="noopener">Mandar no WhatsApp</a></div>
        <?php else: ?>
          <button class="btn amber" name="act" value="quick_open" data-confirm="Abrir este jogo AGORA por 1 hora? O mediador prepara o jogo de rede e fecha sozinho depois de 1 hora, jogado ou não.">⚡ Abrir agora por 1 hora</button>
          <small class="muted">O jogo abre já (sem esperar data, rodada anterior nem confirmação dos técnicos) e fica 1 hora no mediador. Para entrar e jogar, cada técnico usa o login dele.</small>
        <?php endif ?>
      </form>
    <?php endif ?>
    <?php include __DIR__ . '/inc/mod_form.php'; ?>
  </div>
<?php endif ?>

<?php if ($log && (is_mod() || $mine)): ?>
  <div class="card"><h2>Histórico</h2>
    <ul class="list"><?php foreach ($log as $l): ?><li><small><?= h(fmt_dt($l['created'])) ?></small><span class="grow"><?= h($l['msg']) ?> <small><?= h($l['name'] ?? 'sistema') ?></small></span></li><?php endforeach ?></ul>
  </div>
<?php endif ?>
</div>
</div>
<?php include __DIR__ . '/inc/match_stats.php'; ?>
<?php page_foot();
