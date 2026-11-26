<?php /* Painel de moderação de um jogo. Usa $m, $home, $away, $vars. */ ?>
<?php if (in_array($m['status'], ['preliminary', 'wo'], true) && !$m['approved_at']): ?>
  <form method="post" class="btns" style="margin-bottom:12px"><?= csrf_field() ?>
    <button class="btn green" name="act" value="approve">✔ Aprovar resultado</button>
  </form>
<?php endif ?>
<form method="post" class="stack"><?= csrf_field() ?>
  <div class="row">
    <label>Situação<select name="status"><?php foreach (STATUS as $k => $v): ?><option value="<?= $k ?>" <?= $m['status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach ?></select></label>
    <?php if (is_admin()): /* mudar data e prazo: só o administrador */ ?><label>Horário<input type="datetime-local" name="sched_at" value="<?= $m['sched_at'] ? date('Y-m-d\TH:i', ts($m['sched_at'])) : '' ?>"></label><?php endif ?>
  </div>
  <div class="row">
    <label>Gols <?= h($home['name']) ?><input type="number" name="hg" min="0" value="<?= h($m['hg']) ?>"></label>
    <label>Gols <?= h($away['name']) ?><input type="number" name="ag" min="0" value="<?= h($m['ag']) ?>"></label>
    <label>Pên. casa<input type="number" name="hp" min="0" value="<?= h($m['hp']) ?>"></label>
    <label>Pên. fora<input type="number" name="ap" min="0" value="<?= h($m['ap']) ?>"></label>
  </div>
  <label>WO a favor de (se a situação for WO)<select name="wo_team"><option value="">—</option>
    <?php foreach ([$home, $away] as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $m['wo_team'] == $t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></label>
  <label>Observação pública<textarea name="notes" rows="2"><?= h($m['notes']) ?></textarea></label>
  <button class="btn" name="act" value="mod_save">Salvar</button>
</form>
<?php if (is_admin()): ?>
<h3 style="margin-top:16px">Prazo do jogo</h3>
<?php $mw = match_window($m); ?>
<p class="muted" style="margin:0 0 6px">Prazo da rodada: até <?= date('d/m/Y', $mw['round_end']) ?><?= $mw['extended'] ? ' · <b>prorrogado até ' . date('d/m/Y', $mw['end']) . '</b>' : '' ?>.
  Prorrogando, o jogo pode ser marcado até a nova data; os dois times só marcam jogos das rodadas seguintes depois de jogar este.</p>
<form method="post" class="row"><?= csrf_field() ?>
  <label>Prorrogar até (vazio = prazo da rodada)<input type="date" name="until" value="<?= $mw['extended'] ? date('Y-m-d', $mw['end']) : '' ?>"></label>
  <button class="btn ghost" name="act" value="extend" style="flex:0 0 auto">Salvar prazo</button>
</form>
<?php endif ?>
<h3 style="margin-top:16px">Adicionar evento</h3>
<form method="post" class="stack"><?= csrf_field() ?>
  <div class="row">
    <label>Time<select name="team"><?php foreach ([$home, $away] as $t): ?><option value="<?= (int)$t['id'] ?>"><?= h($t['name']) ?></option><?php endforeach ?></select></label>
    <label>Tipo<select name="type"><?php foreach (EVENT_TYPES as $k => $v): if ($k === 'injury_out') continue; ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach ?></select></label>
  </div>
  <div class="row">
    <label>Jogador<input name="player" required></label>
    <label>Minuto (suspensão/lesão em rodadas: nº de jogos)<input type="number" name="minute" min="0"></label>
  </div>
  <label>Detalhe (lesão: tempo fora; suspensão: motivo)<input name="info"></label>
  <button class="btn ghost" name="act" value="add_event">Adicionar</button>
</form>
<h3 style="margin-top:16px">Prints</h3>
<form method="post" enctype="multipart/form-data" class="row"><?= csrf_field() ?>
  <input type="file" name="shots[]" accept="image/png,image/jpeg,image/webp" multiple>
  <button class="btn ghost" name="act" value="add_shots" style="flex:0 0 auto">Enviar prints</button>
</form>
<?php foreach (['home' => $home, 'away' => $away] as $sd => $t): if (is_file(__DIR__ . "/../uploads/var/{$m['id']}/mediador-$sd.tct")): ?>
  <p style="margin-top:8px"><a href="admin/var.php?tct=1&m=<?= (int)$m['id'] ?>&side=<?= $sd ?>">⬇ Tática usada por <?= h($t['name']) ?> (salva pelo mediador no pontapé inicial)</a></p>
<?php endif; endforeach ?>
<?php if ($vars): ?><p style="margin-top:12px"><a href="admin/var.php">Abrir pedidos de VAR</a></p><?php endif ?>
