<?php
require __DIR__ . '/inc/layout.php';

$first = !val('SELECT COUNT(*) FROM users');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $login = trim($_POST['login'] ?? '');
    $pass = (string)($_POST['pass'] ?? '');
    if ($first) {
        if (strlen($login) < 3 || strlen($pass) < 6) { flash('Usuário com 3+ letras e senha com 6+ caracteres.', 'err'); redirect('login.php'); }
        $id = ins('users', ['login' => $login, 'pass' => password_hash($pass, PASSWORD_DEFAULT), 'name' => trim($_POST['name'] ?? '') ?: $login,
            'role' => 'admin', 'created' => now()]);
        $_SESSION['uid'] = $id;
        flash('Administrador criado. Agora importe ou crie a competição.');
        redirect('admin/');
    }
    $u = find_login($login);
    if ($u && password_verify($pass, $u['pass'])) {
        session_regenerate_id(true);
        $_SESSION['uid'] = $u['id'];
        if (!empty($u['must_change'])) { flash('Bem-vindo! Troque a senha padrão e informe seu nome e WhatsApp.', 'warn'); redirect('conta.php'); }
        $next = $_POST['next'] ?? '';
        redirect(preg_match('#^/[^/]#', $next) ? $next : ($u['role'] === 'host' ? 'host-manual.php' : 'meus-jogos.php'));
    }
    usleep(400000);
    flash('Usuário ou senha incorretos.', 'err');
    redirect('login.php');
}
page_head('Entrar', current_comp());
?>
<div class="card" style="max-width:440px;margin:20px auto">
  <h1><?= $first ? 'Criar o administrador' : 'Entrar' ?></h1>
  <?php if ($first): ?><p class="muted">Primeiro acesso: este usuário será o administrador da liga.</p><?php endif ?>
  <form method="post" class="stack"><?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= h($_GET['next'] ?? '') ?>">
    <?php if ($first): ?><label>Seu nome<input name="name" required></label><?php endif ?>
    <label><?= $first ? 'Usuário' : 'Usuário (técnicos: o nome do time)' ?><input name="login" required autocomplete="username" autofocus<?= $first ? '' : ' list="times"' ?>></label>
    <?php if (!$first): ?><datalist id="times"><?php foreach (all("SELECT login FROM users WHERE role = 'owner' ORDER BY login") as $l): ?><option value="<?= h($l['login']) ?>"><?php endforeach ?></datalist><?php endif ?>
    <label>Senha<input type="password" name="pass" required autocomplete="<?= $first ? 'new-password' : 'current-password' ?>"></label>
    <button class="btn"><?= $first ? 'Criar e entrar' : 'Entrar' ?></button>
  </form>
  <?php if (!$first): ?><p class="muted">Sem conta? Peça ao administrador da liga.</p><?php endif ?>
</div>
<?php page_foot();
