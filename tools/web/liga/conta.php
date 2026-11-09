<?php
require __DIR__ . '/inc/layout.php';

$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $row = ['name' => trim($_POST['name'] ?? '') ?: $u['name'], 'phone' => trim($_POST['phone'] ?? '') ?: null];
    if (($_POST['pass'] ?? '') !== '') {
        if (!password_verify((string)($_POST['old'] ?? ''), $u['pass'])) { flash('Senha atual incorreta.', 'err'); redirect('conta.php'); }
        if (strlen($_POST['pass']) < 6) { flash('A nova senha precisa de 6+ caracteres.', 'err'); redirect('conta.php'); }
        $row['pass'] = password_hash($_POST['pass'], PASSWORD_DEFAULT);
    }
    upd('users', $row, 'id = ?', [$u['id']]);
    flash('Conta atualizada.');
    redirect('conta.php');
}
page_head('Minha conta', current_comp());
$t = $u['team_id'] ? team((int)$u['team_id']) : null;
?>
<div class="card" style="max-width:520px">
  <h1>Minha conta</h1>
  <p>Usuário <b><?= h($u['login']) ?></b> · <?= h(['admin' => 'Administrador', 'mod' => 'Moderador', 'owner' => 'Técnico'][$u['role']] ?? $u['role']) ?>
    <?= $t ? ' · ' . team_logo($t, 22) . ' ' . h($t['name']) : '' ?></p>
  <form method="post" class="stack"><?= csrf_field() ?>
    <label>Nome<input name="name" value="<?= h($u['name']) ?>"></label>
    <label>WhatsApp (aparece para o adversário do jogo)<input name="phone" value="<?= h($u['phone']) ?>" placeholder="+55 53 9...."></label>
    <label>Senha atual (só para trocar a senha)<input type="password" name="old" autocomplete="current-password"></label>
    <label>Nova senha<input type="password" name="pass" autocomplete="new-password"></label>
    <button class="btn">Salvar</button>
  </form>
</div>
<?php page_foot();
