<?php
/* Menu do painel. */
function admin_nav(string $on): void
{
    $items = ['temporadas.php' => 'Temporadas', 'index.php' => 'Competições', 'equipes.php' => 'Equipes', 'usuarios.php' => 'Usuários', 'equipe.php' => 'Equipe da rodada', 'rostos.php' => 'Rostos', 'ranking.php' => 'Ranking WML', 'taticas.php' => 'Táticas',
              'var.php' => 'VAR', 'importar.php' => 'Importar Copa Fácil'];
    if (!is_admin()) $items = array_intersect_key($items, ['var.php' => 1, 'taticas.php' => 1, 'equipe.php' => 1, 'rostos.php' => 1]);
    echo '<nav class="admin-nav">';
    foreach ($items as $f => $l) echo '<a class="' . ($f === $on ? 'on' : '') . '" href="' . base_url() . 'admin/' . $f . '">' . h($l) . '</a>';
    echo '</nav>';
}
