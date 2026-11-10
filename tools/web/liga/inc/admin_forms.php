<?php
/* Campos de configuração de uma competição (criar e editar). */

declare(strict_types=1);

function settings_from_post(array $p): array
{
    $pairs = [];
    foreach (preg_split('/[,;\s]+/', strtoupper($p['pairs'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $pp)
        if (preg_match('/^([A-Z0-9]+)[-X]([A-Z0-9]+)$/', $pp, $mm)) $pairs[] = [$mm[1], $mm[2]];
    return [
        'legs' => max(1, min(2, (int)($p['legs'] ?? 1))), 'pairs' => $pairs,
        'swiss_rounds' => max(1, (int)($p['swiss_rounds'] ?? 8)), 'swiss_other' => !empty($p['swiss_other']) ? 1 : 0, 'ko_qualify' => max(0, (int)($p['ko_qualify'] ?? 0)),
        'ko_legs' => max(1, min(2, (int)($p['ko_legs'] ?? 1))), 'final_legs' => max(1, min(2, (int)($p['final_legs'] ?? 1))),
        'start' => $p['start'] ?: date('Y-m-d'), 'interval_days' => max(1, (int)($p['interval_days'] ?? 7)),
        'game_start' => trim($p['game_start'] ?? ''), 'game_step' => max(0, (int)($p['game_step'] ?? 7)),
        'open_before_min' => 0, 'wo_after_min' => (int)($p['wo_after_min'] ?? 20),
        'wo_goals' => (int)($p['wo_goals'] ?? 3), 'yellow_limit' => max(1, (int)($p['yellow_limit'] ?? 3)), 'red_games' => max(1, (int)($p['red_games'] ?? 1)),
        'count_preliminary' => !empty($p['count_preliminary']) ? 1 : 0,
    ];
}

function settings_fields(array $s): void
{ ?>
  <div class="row">
    <label>Turnos (1 = só ida, 2 = ida e volta)<input type="number" name="legs" min="1" max="2" value="<?= (int)$s['legs'] ?>"></label>
    <label>Grupos que se cruzam (grupos cruzados)<input name="pairs" placeholder="A-B, C-D" value="<?= h(implode(', ', array_map(fn($p) => implode('-', $p), $s['pairs']))) ?>"></label>
  </div>
  <div class="row">
    <label>Estilo Champions: rodadas (jogos por time)<input type="number" name="swiss_rounds" min="1" value="<?= (int)$s['swiss_rounds'] ?>"></label>
    <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="swiss_other" value="1" <?= $s['swiss_other'] ? 'checked' : '' ?>>
      Só contra times de outros grupos</label>
  </div>
  <div class="row">
    <label>Classificados por grupo para o mata-mata (0 = sem)<input type="number" name="ko_qualify" min="0" value="<?= (int)$s['ko_qualify'] ?>"></label>
    <label>Mata-mata: jogos por confronto<input type="number" name="ko_legs" min="1" max="2" value="<?= (int)$s['ko_legs'] ?>"></label>
    <label>Final: jogos<input type="number" name="final_legs" min="1" max="2" value="<?= (int)$s['final_legs'] ?>"></label>
  </div>
  <div class="row">
    <label>Início da 1ª rodada<input type="date" name="start" value="<?= h($s['start']) ?>"></label>
    <label>Dias por rodada<input type="number" name="interval_days" min="1" value="<?= (int)$s['interval_days'] ?>"></label>
  </div>
  <div class="row">
    <label>Data no jogo da 1ª rodada (dd/mm/aaaa)<input name="game_start" placeholder="28/08/2002" value="<?= h($s['game_start']) ?>"></label>
    <label>Dias no jogo entre rodadas<input type="number" name="game_step" min="0" value="<?= (int)$s['game_step'] ?>"></label>
  </div>
  <p class="muted" style="margin:0">WO, gols do WO e suspensões vêm das regras da temporada (Painel → Temporadas); aqui dá para mudar só nesta competição.</p>
  <div class="row">
    <label>WO após X min<input type="number" name="wo_after_min" value="<?= (int)$s['wo_after_min'] ?>"></label>
    <label>Gols do WO<input type="number" name="wo_goals" value="<?= (int)$s['wo_goals'] ?>"></label>
  </div>
  <div class="row">
    <label>Amarelos para suspensão<input type="number" name="yellow_limit" min="1" value="<?= (int)$s['yellow_limit'] ?>"></label>
    <label>Jogos de suspensão por vermelho<input type="number" name="red_games" min="1" value="<?= (int)$s['red_games'] ?>"></label>
  </div>
  <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="count_preliminary" value="1" <?= $s['count_preliminary'] ? 'checked' : '' ?>>
    Classificação conta resultados preliminares (antes da aprovação)</label>
<?php }
