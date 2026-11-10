<?php
/* Ranking de clubes WML: tudo no banco (rank_clubs, rank_titles) e editado no Painel → Ranking WML. Na primeira vez
 * os dados entram da última versão da planilha da liga (inc/ranking/*.csv); depois a planilha não é mais usada. */

const RANK_FAMS = ['Série A', 'Série B', 'Copa', 'Recopa'];
const RANK_FAM_IC = ['Série A' => '🥇', 'Série B' => '🥈', 'Copa' => '🏆', 'Recopa' => '⭐'];
const RANK_SETS = ['' => 'Geral', 'c_' => 'Casa', 'f_' => 'Fora'];
const RANK_NUMS = ['j' => 'J', 'v' => 'V', 'e' => 'E', 'd' => 'D', 'gp' => 'GP', 'gc' => 'GC'];
/* A tabela de pontos do ranking (só informativa por enquanto; quando for automático, é ela que vale). */
const RANK_RULES_DEFAULT = [
    ['comp' => 'Série A', 'champ' => 20, 'vice' => 10, 'win' => 6, 'draw' => 2, 'adv' => 2],
    ['comp' => 'Copa Zé Tulipa', 'champ' => 20, 'vice' => 10, 'win' => 6, 'draw' => 2, 'adv' => 2],
    ['comp' => 'Série B', 'champ' => 10, 'vice' => 5, 'win' => 3, 'draw' => 1, 'adv' => 1],
    ['comp' => 'Recopa', 'champ' => 10, 'vice' => 5, 'win' => 0, 'draw' => 0, 'adv' => 0],
];

function club_key(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: $s;
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    $s = preg_replace('/\b(fc|ec|cm|club|clube|futebol)\b/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function rank_family(string $comp): string
{
    $k = club_key($comp);
    if (str_starts_with($k, 'recopa')) return 'Recopa';
    if (str_starts_with($k, 'copa')) return 'Copa';
    if (str_contains($k, 'serie b')) return 'Série B';
    return 'Série A';
}

function rank_rules(): array
{
    $r = json_decode(kv_get('rank_rules') ?? '', true);
    return is_array($r) && $r ? $r : RANK_RULES_DEFAULT;
}

/* Saldo e aproveitamento (vitória 3, empate 1, como na planilha). */
function rank_calc(array $c, string $p = ''): array
{
    $j = (int)$c[$p . 'j'];
    return ['s' => (int)$c[$p . 'gp'] - (int)$c[$p . 'gc'], 'pct' => $j ? ((int)$c[$p . 'v'] * 3 + (int)$c[$p . 'e']) * 100 / ($j * 3) : 0.0];
}

function rank_clubs(): array
{
    return all('SELECT * FROM rank_clubs ORDER BY pg DESC, name');
}

function rank_titles(): array
{
    return all("SELECT * FROM rank_titles ORDER BY COALESCE(started, '9999-12-31'), id");
}

/* O time do site (escudo, página) de um clube do ranking: o escolhido no painel, senão pelo nome. */
function rank_team_finder(): callable
{
    $teams = all('SELECT * FROM teams');
    $byid = [];
    $bykey = [];
    foreach ($teams as $t) {
        $byid[(int)$t['id']] = $t;
        $bykey[club_key($t['name'])] = $t;
        if (!empty($t['game_name'])) $bykey[club_key($t['game_name'])] ??= $t;
    }
    return function (string $name, ?int $id = null) use ($byid, $bykey): ?array {
        if ($id && isset($byid[$id])) return $byid[$id];
        $k = club_key($name);
        if (isset($bykey[$k])) return $bykey[$k];
        foreach ($bykey as $lk => $t) if (strlen($k) >= 4 && strlen($lk) >= 4 && (str_contains($lk, $k) || str_contains($k, $lk))) return $t;
        return null;
    };
}

/* Nome do título → nome do clube do ranking ("Fúria" → "Furia FC"); quem saiu da liga fica com o nome do título. */
function rank_club_name_finder(array $clubs): callable
{
    return function (string $name) use ($clubs): string {
        $k = club_key($name);
        if ($k === '') return '';
        foreach ($clubs as $c) if (club_key($c['name']) === $k) return $c['name'];
        foreach ($clubs as $c) { $ck = club_key($c['name']); if (strlen($k) >= 4 && (str_contains($ck, $k) || str_contains($k, $ck))) return $c['name']; }
        return trim($name);
    };
}

/* Primeira vez: carrega a última versão da planilha (inc/ranking/*.csv) no banco. */
function rank_seed(): void
{
    if (kv_get('rank_seeded')) return;
    $dir = __DIR__ . '/ranking';
    $num = fn($v) => (int)round((float)str_replace(['.', ','], ['', '.'], trim((string)$v)));
    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    if (!(int)val('SELECT COUNT(*) FROM rank_clubs') && is_file("$dir/geral.csv")) {
        $h = fopen("$dir/geral.csv", 'r');
        fgetcsv($h, 0, ',', '"', '');
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if (trim($r[1] ?? '') === '') continue;
            $row = ['name' => trim($r[1]), 'coach' => trim($r[2] ?? '') ?: null, 'pg' => $num($r[3])];
            foreach (['' => 4, 'c_' => 12, 'f_' => 20] as $p => $i)
                foreach (array_keys(RANK_NUMS) as $n => $k) $row[$p . $k] = $num($r[$i + $n] ?? 0);
            ins('rank_clubs', $row);
        }
        fclose($h);
    }
    if (!(int)val('SELECT COUNT(*) FROM rank_titles') && is_file("$dir/titulos.csv")) {
        $h = fopen("$dir/titulos.csv", 'r');
        fgetcsv($h, 0, ',', '"', '');
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if (trim($r[1] ?? '') === '' || trim($r[3] ?? '') === '') continue;
            $d = DateTime::createFromFormat('d/m/Y', trim($r[0]));
            ins('rank_titles', ['comp' => trim($r[1]), 'edition' => trim($r[2]) ?: null, 'started' => $d ? $d->format('Y-m-d') : null,
                'champion' => trim($r[3]), 'vice' => trim($r[4] ?? '') ?: null, 'link' => preg_match('#^https?://#', trim($r[5] ?? '')) ? trim($r[5]) : null]);
        }
        fclose($h);
    }
    if ($own) db()->commit();
    kv_set('rank_seeded', '1');
}
