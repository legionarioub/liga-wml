<?php /* Formulário de placar e súmula (envio manual e moderação). Usa $m, $home, $away. */ ?>
<form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
  <div class="row">
    <label><?= h($home['name']) ?><input type="number" name="hg" min="0" max="99" required value="<?= h($m['hg']) ?>"></label>
    <label><?= h($away['name']) ?><input type="number" name="ag" min="0" max="99" required value="<?= h($m['ag']) ?>"></label>
  </div>
  <?php if ($m['tie']): ?>
  <div class="row">
    <label>Pênaltis <?= h($home['name']) ?><input type="number" name="hp" min="0" max="99" value="<?= h($m['hp']) ?>"></label>
    <label>Pênaltis <?= h($away['name']) ?><input type="number" name="ap" min="0" max="99" value="<?= h($m['ap']) ?>"></label>
  </div>
  <?php endif ?>
  <label>Eventos de <?= h($home['name']) ?> (um por linha: <code>Jogador; gol|pen|contra|amarelo|vermelho|lesao; minuto</code>)
    <textarea name="ev_home" rows="3" placeholder="Romário; gol; 23&#10;Edmundo; amarelo; 40"></textarea></label>
  <label>Eventos de <?= h($away['name']) ?><textarea name="ev_away" rows="3"></textarea></label>
  <label>Prints (pode escolher vários)<input type="file" name="shots[]" accept="image/png,image/jpeg,image/webp" multiple></label>
  <button class="btn" name="act" value="result">Enviar resultado</button>
</form>
