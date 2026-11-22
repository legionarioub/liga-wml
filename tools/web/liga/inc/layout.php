<?php
/* Cabeçalho e rodapé das páginas (visual no estilo do Copa Fácil). */

declare(strict_types=1);

require_once __DIR__ . '/league.php';

function page_head(string $title, ?array $comp = null, string $tab = ''): void
{
    $u = me();
    $b = base_url();
    $comps = all("SELECT c.name, c.slug, s.name season FROM comps c LEFT JOIN seasons s ON s.id = c.season_id WHERE c.format <> 'amistoso' ORDER BY c.season_id DESC, c.id DESC");
    $cname = $comp['name'] ?? cfg('site_name');
    $tabs = ['index.php' => ['Início', 'home'], 'classificacao.php' => ['Classificação', 'table'], 'jogos.php' => ['Jogos', 'ball'],
             'rankings.php' => ['Rankings', 'trophy'], 'suspensos.php' => ['Suspensos', 'card'], 'equipe-da-rodada.php' => ['Equipe da rodada', 'shirt'], 'ranking-wml.php' => ['Ranking WML', 'medal'], 'host-manual.php' => ['Host Manual', 'ball']];
    ?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · <?= h($cname) ?></title>
<link rel="stylesheet" href="<?= $b ?>assets/style.css?v=19">
<script defer src="<?= $b ?>assets/app.js?v=2"></script>
</head>
<body>
<header class="top">
  <a class="brand" href="<?= $b ?>index.php">
    <?php $lg = $comp['logo'] ?? '' ?: site_logo(); if ($lg && !preg_match('#^(https?:)?/#', $lg)) $lg = $b . $lg; ?>
    <?php if ($lg): ?><img src="<?= h($lg) ?>" alt=""><?php else: ?><span class="brand-dot">⚽</span><?php endif ?>
    <span><?= h($cname) ?></span>
  </a>
  <?php if (count($comps) > 1): ?>
  <form class="comp-switch" method="get" action="<?= $b ?>index.php">
    <select name="c" onchange="this.form.submit()">
      <?php $sg = false; foreach ($comps as $c): if ($c['season'] !== $sg): ?><?= $sg !== false ? '</optgroup>' : '' ?><optgroup label="<?= h($c['season'] ?? 'Sem temporada') ?>"><?php $sg = $c['season']; endif ?>
        <option value="<?= h($c['slug']) ?>" <?= ($comp['slug'] ?? '') === $c['slug'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach ?></optgroup>
    </select>
  </form>
  <?php endif ?>
  <nav class="user">
    <?php if ($u): ?>
      <?php if (is_mod()): ?><a href="<?= $b ?>admin/">Painel</a><?php endif ?>
      <a href="<?= $b ?>meus-jogos.php">Meus jogos</a>
      <a href="<?= $b ?>conta.php" title="Minha conta"><?= h($u['name']) ?></a>
      <a href="<?= $b ?>logout.php">Sair</a>
    <?php else: ?>
      <a href="<?= $b ?>login.php">Entrar</a>
    <?php endif ?>
  </nav>
</header>
<nav class="tabs">
  <?php foreach ($tabs as $f => [$label, $ic]): ?>
    <a href="<?= $b . $f ?>" class="<?= $tab === $f ? 'on' : '' ?>"><i class="ic ic-<?= $ic ?>"></i><span><?= h($label) ?></span></a>
  <?php endforeach ?>
  <?php /* o CM no navegador sem a liga: para um jogo com host manual (Radmin) */ ?>
    <a href="<?= h(cfg('plain_client_url') ?: '/cm0102/') ?>" target="_blank" rel="noopener" title="Abre o CM 01/02 no navegador, sem a liga (para host manual)"><i class="ic ic-screen"></i><span>Abrir CM0102</span></a>
</nav>
<main>
<?php foreach ($u ? friendly_alerts() : [] as [$href, $txt]): ?><a class="flash ok alert-link" href="<?= $b . h($href) ?>"><?= h($txt) ?></a><?php endforeach ?>
<?php foreach (live_matches() as $lm): ?><a class="flash ok alert-link" href="<?= $b ?>aovivo.php?id=<?= (int)$lm['id'] ?>">🔴 Ao vivo: <?= h($lm['home']) ?> x <?= h($lm['away']) ?> — assistir</a><?php endforeach ?>
<?php foreach (flash() as [$k, $msg]): ?><div class="flash <?= h($k) ?>"><?= h($msg) ?></div><?php endforeach;
}

function page_foot(): void
{
    ?>
</main>
<footer class="foot">Liga CM 01/02</footer>
</body>
</html>
<?php
}

function match_card(array $m, bool $round = false): string
{
    $t = teams_by_id();
    $h = $t[$m['home_id']] ?? ['name' => '?'];
    $a = $t[$m['away_id']] ?? ['name' => '?'];
    $when = $m['sched_at'] ? fmt_dt($m['sched_at']) : (in_array($m['status'], PLAYED, true) ? 'Encerrado' : 'Data a combinar');
    $b = base_url();
    ob_start(); ?>
<a class="match" href="<?= $b ?>jogo.php?id=<?= (int)$m['id'] ?>">
  <div class="match-top"><?= $round ? h($m['round_title'] ?? '') . ' · ' : '' ?><?= !empty($m['tie']) && preg_match('/^(\d+)([AB])$/', (string)$m['num'], $mm)
      ? 'CONFRONTO ' . $mm[1] . ' · ' . ($mm[2] === 'A' ? 'IDA' : 'VOLTA') : 'JOGO ' . h($m['num']) ?></div>
  <div class="match-row">
    <div class="side"><?= team_logo($h, 44) ?><span><?= h($h['name']) ?></span></div>
    <div class="mid"><?= status_badge($m) ?><?= score_html($m) ?><small><?= h($when) ?></small></div>
    <div class="side"><?= team_logo($a, 44) ?><span><?= h($a['name']) ?></span></div>
  </div>
</a>
<?php return ob_get_clean();
}
