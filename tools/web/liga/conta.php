<?php
require __DIR__ . '/inc/layout.php';

$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $must = !empty($u['must_change']);
    $row = ['name' => trim($_POST['name'] ?? '') ?: $u['name'], 'phone' => trim($_POST['phone'] ?? '') ?: null];
    try { $row['radmin_ips'] = radmin_ips_clean((array)($_POST['radmin'] ?? [])); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'err'); redirect('conta.php'); }
    if ($must) {
        if (($_POST['pass'] ?? '') === '' || trim($_POST['name'] ?? '') === '' || $row['phone'] === null) { flash('Preencha seu nome, WhatsApp e uma senha nova.', 'err'); redirect('conta.php'); }
        if (password_verify((string)$_POST['pass'], $u['pass'])) { flash('A senha nova tem que ser diferente da senha padrão.', 'err'); redirect('conta.php'); }
    }
    if (($_POST['pass'] ?? '') !== '') {
        if (!$must && !password_verify((string)($_POST['old'] ?? ''), $u['pass'])) { flash('Senha atual incorreta.', 'err'); redirect('conta.php'); }
        if (strlen($_POST['pass']) < 6) { flash('A nova senha precisa de 6+ caracteres.', 'err'); redirect('conta.php'); }
        $row['pass'] = password_hash($_POST['pass'], PASSWORD_DEFAULT);
        $row['must_change'] = 0;
    }
    upd('users', $row, 'id = ?', [$u['id']]);
    flash($must ? 'Pronto! Da próxima vez entre com o nome do time e a sua senha nova.' : 'Conta atualizada.');
    redirect($must ? 'meus-jogos.php' : 'conta.php');
}
page_head('Minha conta', current_comp());
$t = $u['team_id'] ? team((int)$u['team_id']) : null;
?>
<div class="card" style="max-width:520px">
  <h1>Minha conta</h1>
  <p>Usuário <b><?= h($u['login']) ?></b> · <?= h(['admin' => 'Administrador', 'mod' => 'Moderador', 'owner' => 'Técnico'][$u['role']] ?? $u['role']) ?>
    <?= $t ? ' · ' . team_logo($t, 22) . ' ' . h($t['name']) : '' ?></p>
  <form method="post" class="stack"><?= csrf_field() ?>
    <?php $must = !empty($u['must_change']); ?>
    <?php if ($must): ?><p style="background:#fef3c7;border:1px solid #f59e0b;padding:8px 10px;border-radius:6px;margin:0">Primeiro acesso: troque a senha padrão e informe seu nome e WhatsApp para continuar.</p><?php endif ?>
    <label>Nome<input name="name" value="<?= h($must && $t && $u['name'] === $t['name'] ? '' : $u['name']) ?>" <?= $must ? 'required placeholder="Seu nome"' : '' ?>></label>
    <label>WhatsApp (aparece para o adversário do jogo)<input name="phone" value="<?= h($u['phone']) ?>" placeholder="+55 53 9...." <?= $must ? 'required' : '' ?>></label>
    <?php $rips = array_pad(array_filter(explode(',', (string)($u['radmin_ips'] ?? ''))), 3, ''); ?>
    <fieldset style="border:1px solid #ddd;border-radius:6px;padding:8px 10px"><legend>IP do Radmin (para jogar pelo CM do PC)</legend>
      <p class="muted" style="margin:0 0 6px">O IP que aparece no Radmin VPN (26.x.x.x). Com ele o servidor sabe em qual jogo te colocar quando tem dois
        jogos no mesmo horário. Joga de mais de um aparelho? Coloque o IP de cada um (até 3).</p>
      <?php for ($i = 0; $i < 3; $i++): ?><label>Aparelho <?= $i + 1 ?><input name="radmin[]" value="<?= h($rips[$i]) ?>" placeholder="26.x.x.x" inputmode="decimal"></label><?php endfor ?>
    </fieldset>
    <?php if (!$must): ?><label>Senha atual (só para trocar a senha)<input type="password" name="old" autocomplete="current-password"></label><?php endif ?>
    <label>Nova senha<input type="password" name="pass" autocomplete="new-password" minlength="6" <?= $must ? 'required' : '' ?>></label>
    <button class="btn">Salvar</button>
  </form>
</div>
<?php page_foot();
