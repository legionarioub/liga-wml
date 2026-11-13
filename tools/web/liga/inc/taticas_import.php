<?php
/* O pacote de táticas de todos os times (data/import-taticas: manifest.json e os .tct, uma subpasta por time,
 * "BALBURDIA - ROMULO"): o time de cada subpasta pelo nome dela e o cadastro (admin/importar-taticas.php, e uma vez
 * sozinho pelo api/jobs.php, tactics_import_auto). */
require_once __DIR__ . '/ranking.php';

function tactics_import_dir(): string { return __DIR__ . '/../data/import-taticas'; }

/* subpasta → [arquivos do manifest] */
function tactics_import_folders(): array
{
    $src = tactics_import_dir();
    $man = is_file("$src/manifest.json") ? (json_decode((string)file_get_contents("$src/manifest.json"), true) ?: []) : [];
    $folders = [];
    foreach ($man as $f) $folders[$f['folder']][] = $f;
    ksort($folders);
    return $folders;
}

/* o time de uma subpasta: a parte antes do " - ", comparada sem acento, caixa, "FC"/"EC"... com os times do site */
function tactics_import_guess(string $folder, array $teams): int
{
    $k = club_key(preg_split('/\s+-\s*|\s*-\s+/u', $folder)[0]);
    $best = 0; $score = 0;
    foreach ($teams as $t) {
        $tk = club_key($t['name']);
        if ($tk === '' || $k === '') continue;
        $sc = $tk === $k ? 4 : (str_starts_with($tk, $k) || str_starts_with($k, $tk) ? 3 : (str_contains($tk, $k) || str_contains($k, $tk) ? 2
            : (levenshtein($tk, $k) <= max(1, intdiv(min(strlen($tk), strlen($k)), 6)) ? 1 : 0)));   /* "brejo da cruz" ~ "brejo do cruz" */
        if ($sc > $score) { $score = $sc; $best = (int)$t['id']; }
    }
    return $best;
}

/* Cadastra as táticas: [subpasta => time]. Uma tática de mesmo nome no time é substituída. */
function tactics_import(array $map): array
{
    $src = tactics_import_dir();
    $dst = __DIR__ . '/../data/tactics';
    $ok = $bad = $rep = 0;
    $per = [];
    foreach (tactics_import_folders() as $folder => $files) {
        $team = (int)($map[$folder] ?? 0);
        if (!$team || !team($team)) continue;
        if (!is_dir("$dst/$team")) mkdir("$dst/$team", 0775, true);
        foreach ($files as $f) {
            $path = "$src/" . basename($f['file']);
            $data = is_file($path) ? (string)file_get_contents($path) : '';
            if (strlen($data) < 100 || strlen($data) > 65536 || substr($data, 0, 4) !== "\x5e\xec\x98\x00") { $bad++; continue; }
            $name = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ._()\-!@,+]+/u', '', preg_replace('/\.tct$/i', '', $f['name']))), 0, 60) ?: 'tatica';
            foreach (all('SELECT * FROM tactics WHERE team_id = ? AND name = ? AND friendly_tie IS NULL', [$team, $name]) as $old) {
                @unlink("$dst/{$old['file']}");
                q('DELETE FROM tactics WHERE id = ?', [$old['id']]);
                $rep++;
            }
            $file = "$team/" . substr(md5($name . microtime() . $f['file']), 0, 8) . '.tct';
            if (file_put_contents("$dst/$file", $data) === false) { $bad++; continue; }
            ins('tactics', ['team_id' => $team, 'name' => $name, 'file' => $file, 'size' => strlen($data), 'created' => now()]);
            $ok++;
            $per[$team] = ($per[$team] ?? 0) + 1;
        }
    }
    return ['ok' => $ok, 'bad' => $bad, 'rep' => $rep, 'per' => $per];
}

/* Uma vez: o pacote todo, cada subpasta no time sugerido pelo nome; as que não acharam time ficam para o Painel.
 * O relatório vai para C:\liga-deploy\resultado (volta ao PC pelo Syncthing) e para data/import-taticas. */
function tactics_import_auto(): void
{
    if (kv_get('tactics_auto_wml21') || !is_file(tactics_import_dir() . '/manifest.json')) return;
    kv_set('tactics_auto_wml21', date('Y-m-d H:i:s'));
    $teams = all('SELECT * FROM teams ORDER BY name');
    $byId = array_column($teams, 'name', 'id');
    $map = [];
    $lines = [];
    foreach (tactics_import_folders() as $folder => $files) {
        $g = tactics_import_guess($folder, $teams);
        $map[$folder] = $g;
        $lines[] = sprintf('%-50s -> %s (%d tatica(s))', $folder, $g ? $byId[$g] : 'NAO ACHEI O TIME (cadastre pelo Painel)', count($files));
    }
    $r = tactics_import($map);
    $lines[] = '';
    $lines[] = "{$r['ok']} tatica(s) cadastrada(s) em " . count($r['per']) . " time(s); {$r['rep']} substituida(s); {$r['bad']} recusada(s)";
    $txt = date('d/m H:i:s') . "  tacticas do pacote TCT WML 21\r\n" . implode("\r\n", $lines) . "\r\n";
    @file_put_contents(tactics_import_dir() . '/resultado.txt', $txt);
    if (is_dir('C:\\liga-deploy\\resultado')) @file_put_contents('C:\\liga-deploy\\resultado\\taticas-importadas.txt', $txt);
}
