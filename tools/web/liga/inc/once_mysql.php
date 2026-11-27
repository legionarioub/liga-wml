<?php
/* Uma vez (pedido do Thiago, 2026-11-27): o root do MySQL do XAMPP estava sem senha. Põe uma senha aleatória em todas as
 * contas root, grava no config.php do site (db_pass) e muda o phpMyAdmin para pedir login. Se algo falhar no meio, volta
 * a senha vazia, para o site não parar. O resultado (e a senha, para o Thiago) vai para C:\liga-deploy\resultado.
 * Chamado pelo api/jobs.php; o arquivo se apaga depois de rodar. */
function once_mysql(): void
{
    $out = is_dir('C:\\liga-deploy\\resultado') ? 'C:\\liga-deploy\\resultado\\mysql-senha.txt' : __DIR__ . '/../data/mysql-senha.txt';
    $say = function (string $m) use ($out) { @file_put_contents($out, date('d/m H:i:s') . '  ' . $m . "\r\n", FILE_APPEND); };
    $self = __FILE__;
    register_shutdown_function(fn() => @unlink($self));   /* roda uma vez só, dê certo ou não */
    try {
        if (!str_starts_with((string)cfg('dsn'), 'mysql:')) { $say('o site não usa MySQL: nada feito'); @unlink($self); return; }
        if ((string)cfg('db_pass') !== '') { $say('o site já usa uma senha no MySQL: nada feito'); @unlink($self); return; }
        $cfgFile = __DIR__ . '/../config.php';
        $src = is_file($cfgFile) ? (string)file_get_contents($cfgFile) : (string)file_get_contents(__DIR__ . '/../config.sample.php');
        $pass = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(24))), 0, 20);
        $n = 0;
        $new = preg_replace("/('db_pass'\\]?\\s*(?:=>|=)\\s*)''/", '${1}\'' . $pass . '\'', $src, 1, $n);
        if (!$n) { $say("ERRO: não achei 'db_pass' => '' no config.php: nada feito"); return; }
        $pdo = db();
        $hosts = array_column($pdo->query("SELECT Host FROM mysql.user WHERE User = 'root'")->fetchAll(), 'Host');
        if (!$hosts) { $say('ERRO: nenhuma conta root encontrada: nada feito'); return; }
        $set = function (string $p) use ($pdo, $hosts) {
            foreach ($hosts as $h) {
                $q = $pdo->quote($h); $pp = $pdo->quote($p);
                try { $pdo->exec("ALTER USER 'root'@$q IDENTIFIED BY $pp"); }
                catch (Throwable $e) { $pdo->exec("SET PASSWORD FOR 'root'@$q = PASSWORD($pp)"); }
            }
            $pdo->exec('FLUSH PRIVILEGES');
        };
        $set($pass);
        /* o config novo; e confere que a senha nova entra antes de deixar assim */
        $ok = file_put_contents("$cfgFile.novo", $new) !== false && @rename("$cfgFile.novo", $cfgFile);
        if ($ok) {
            try { new PDO((string)cfg('dsn'), (string)cfg('db_user'), $pass); }
            catch (Throwable $e) { $ok = false; $say('ERRO: a senha nova não entrou: ' . $e->getMessage()); }
        }
        if (!$ok) {
            $set('');
            if (is_file($cfgFile)) @file_put_contents($cfgFile, $src);
            $say('ERRO: não consegui gravar o config.php; a senha do MySQL voltou a ser vazia (o site segue funcionando)');
            return;
        }
        $say('OK: senha do root do MySQL trocada (' . implode(', ', $hosts) . ') e gravada no config.php do site.');
        $say("SENHA DO ROOT DO MYSQL: $pass");
        /* phpMyAdmin do XAMPP: entrava sem senha (auth "config"); agora pede usuário e senha */
        $pma = 'C:\\xampp\\phpMyAdmin\\config.inc.php';
        if (is_file($pma)) {
            $t = (string)file_get_contents($pma);
            $t2 = preg_replace("/(\\['auth_type'\\]\\s*=\\s*)'config'/", "\${1}'cookie'", $t);
            if (preg_match("/\\['blowfish_secret'\\]\\s*=\\s*''/", $t2))
                $t2 = preg_replace("/(\\['blowfish_secret'\\]\\s*=\\s*)''/", '${1}\'' . bin2hex(random_bytes(16)) . '\'', $t2);
            if ($t2 !== $t && @file_put_contents($pma, $t2) !== false) $say('phpMyAdmin: agora pede login (usuário root e a senha acima).');
        }
    } catch (Throwable $e) {
        $say('ERRO: ' . $e->getMessage());
    }
    @unlink($self);
}
once_mysql();
