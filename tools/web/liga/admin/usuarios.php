<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_admin();
const ROLES = ['owner' => 'Técnico', 'mod' => 'Moderador', 'admin' => 'Administrador (poder total)'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    $uid = (int)($_POST['id'] ?? 0);
    if ($act === 'save') {
        $login = trim($_POST['login'] ?? '');
        $row = ['login' => $login, 'name' => trim($_POST['name'] ?? '') ?: $login, 'role' => isset(ROLES[$_POST['role'] ?? '']) ? $_POST['role'] : 'owner',
                'team_id' => (int)($_POST['team_id'] ?? 0) ?: null, 'phone' => trim($_POST['phone'] ?? '') ?: null];
        $pass = (string)($_POST['pass'] ?? '');
        if ($login === '') { flash('Usuário obrigatório.', 'err'); redirect('admin/usuarios.php'); }
        $dup = val('SELECT id FROM users WHERE login = ? AND id <> ?', [$login, $uid]);
        if ($dup) { flash('Esse usuário já existe.', 'err'); redirect('admin/usuarios.php'); }
        if ($pass !== '') $row['pass'] = password_hash($pass, PASSWORD_DEFAULT);
        if ($uid) upd('users', $row, 'id = ?', [$uid]);
        else {
            if ($pass === '') { flash('Defina uma senha.', 'err'); redirect('admin/usuarios.php'); }
            $row['created'] = now();
            $uid = ins('users', $row);
        }
        flash('Usuário salvo.' . ($pass !== '' ? " Senha: $pass (passe para ele pelo WhatsApp)." : ''));
    } elseif ($act === 'delete' && $uid !== (int)me()['id']) {
        q('DELETE FROM users WHERE id = ?', [$uid]);
        flash('Usuário apagado.');
    } elseif ($act === 'token') {
        upd('users', ['token' => null], 'id = ?', [$uid]);
        flash('Chave do cliente trocada (o link antigo de "Entrar no jogo" para de funcionar).');
    }
    redirect('admin/usuarios.php');
}

page_head('Usuários', current_comp());
admin_nav('usuarios.php');
$edit = isset($_GET['id']) ? one('SELECT * FROM users WHERE id = ?', [(int)$_GET['id']]) : null;
$users = all('SELECT * FROM users ORDER BY role, name');
$teams = all('SELECT id, name FROM teams ORDER BY name');
$tb = teams_by_id();
$sug = substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 8);
?>
<div class="grid2">
  <div class="card"><h2>Usuários (<?= count($users) ?>)</h2>
    <ul class="list"><?php foreach ($users as $u): ?>
      <li><?= $u['team_id'] ? team_logo($tb[$u['team_id']] ?? null, 30) : '' ?><span class="grow"><b><?= h($u['name']) ?></b> <small>@<?= h($u['login']) ?></small><br>
        <small><?= h(ROLES[$u['role']] ?? $u['role']) ?><?= $u['team_id'] ? ' · ' . h($tb[$u['team_id']]['name'] ?? '') : '' ?></small></span>
        <a class="btn ghost small" href="?id=<?= (int)$u['id'] ?>">Editar</a></li>
    <?php endforeach ?></ul>
  </div>
  <div class="card"><h2><?= $edit ? 'Editar ' . h($edit['name']) : 'Novo usuário' ?></h2>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="row">
        <label>Usuário (login)<input name="login" required value="<?= h($edit['login'] ?? '') ?>"></label>
        <label>Nome<input name="name" value="<?= h($edit['name'] ?? '') ?>"></label>
      </div>
      <div class="row">
        <label>Papel<select name="role"><?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>" <?= ($edit['role'] ?? 'owner') === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach ?></select></label>
        <p class="muted" style="margin:0"><b>Moderador</b>: confere e aprova resultados, corrige súmulas, VAR, táticas, prints, resultado pelos prints, equipe da rodada e rostos.
          Não cria nem apaga competições, não muda datas do calendário nem dá prazo extra a jogos, não mexe em temporadas, equipes, usuários e ranking.
          <b>Administrador</b>: tudo.</p>
        <label>Time<select name="team_id"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= ($edit['team_id'] ?? 0) == $t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></label>
      </div>
      <label>WhatsApp<input name="phone" value="<?= h($edit['phone'] ?? '') ?>"></label>
      <label><?= $edit ? 'Nova senha (vazio = manter)' : 'Senha' ?><input name="pass" value="<?= $edit ? '' : $sug ?>" autocomplete="off"></label>
      <div class="btns"><button class="btn" name="act" value="save">Salvar</button>
        <?php if ($edit): ?>
          <button class="btn ghost" name="act" value="token">Trocar chave do cliente</button>
          <button class="btn red" name="act" value="delete" data-confirm="Apagar este usuário?">Apagar</button>
          <a class="btn ghost" href="usuarios.php">Novo</a>
        <?php endif ?></div>
    </form>
  </div>
</div>
<?php page_foot();
