<?php
// LAFAMILIIAA - Estadísticas del club EA Sports FC Clubs (versión completa)
// Un solo archivo PHP: resumen, forma del equipo, últimos partidos, MVP y forma
// reciente, próximos hitos, rankings, plantilla con ficha por jugador, comparador
// cara a cara e histórico diario. Se actualiza solo desde los datos públicos de EA,
// con caché de 5 minutos. Súbelo a tu hosting o ejecútalo con: php -S localhost:8000

$CLUB_ID   = '614361';
$PLATFORM  = 'common-gen5';
$CACHE     = __DIR__ . '/cache.json';
$HISTORY   = __DIR__ . '/history.json';
$CACHE_TTL = 300;
$EA_DEBUG = [];
$SYNC_TOKEN = getenv('SYNC_TOKEN') ?: '_uSSFzKA-RzPovJ6cLEcH0KHFAgYAbbk'; // clave del sincronizador de tu PC

// Si EA bloquea al servidor del hosting, el navegador del visitante puede
// traer los datos y guardarlos aqui como cache para todo el grupo.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'save_cache') {
    if (!hash_equals($SYNC_TOKEN, $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '')) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'token']);
        exit;
    }
    $in = json_decode(file_get_contents('php://input'), true);
    $membersIn = $in['members']['members'] ?? null;
    if (is_array($membersIn) && count($membersIn) > 0) {
        $payload = [
            'fetched_at' => time(),
            'overall'    => $in['overall'][0] ?? null,
            'members'    => $membersIn,
            'matches'    => $in['matches'] ?? [],
        ];
        file_put_contents($CACHE, json_encode($payload));
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
    } else {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false]);
    }
    exit;
}

function ea_get($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Accept: application/json, text/plain, */*',
            'Accept-Language: es-ES,es;q=0.9',
            'Referer: https://www.ea.com/es-es/games/ea-sports-fc/clubs',
            'Origin: https://www.ea.com',
        ],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    global $EA_DEBUG;
    $EA_DEBUG[] = ['url' => $url, 'code' => $code, 'error' => $err, 'bytes' => $body ? strlen($body) : 0];
    if ($code !== 200 || !$body) return null;
    return json_decode($body, true);
}

function fetch_all($clubId, $platform) {
    $base = 'https://proclubs.ea.com/api/fc';
    $overall = ea_get("$base/clubs/overallStats?platform=$platform&clubIds=$clubId");
    $members = ea_get("$base/members/stats?platform=$platform&clubId=$clubId");
    $matches = ea_get("$base/clubs/matches?platform=$platform&clubIds=$clubId&matchType=leagueMatch&maxResultCount=10");
    if (!$members && !$overall) return null;
    return [
        'fetched_at' => time(),
        'overall'    => $overall[0] ?? null,
        'members'    => $members['members'] ?? [],
        'matches'    => $matches ?? [],
    ];
}

$data = null; $stale = false; $cached = null;
if (file_exists($CACHE)) {
    $cached = json_decode(file_get_contents($CACHE), true);
    if ($cached && (time() - ($cached['fetched_at'] ?? 0)) < $CACHE_TTL && !isset($_GET['refresh'])) {
        $data = $cached;
    }
}
if (!$data) {
    $fresh = fetch_all($CLUB_ID, $PLATFORM);
    if ($fresh) {
        $data = $fresh;
        @file_put_contents($CACHE, json_encode($data));
    } elseif ($cached) {
        $data = $cached; $stale = true;
    }
}

// Histórico: una foto de los datos por día.
$history = [];
if (file_exists($HISTORY)) $history = json_decode(file_get_contents($HISTORY), true) ?: [];
if ($data && !$stale) {
    $today = date('Y-m-d');
    $snap = [
        'date'    => $today,
        'overall' => $data['overall'],
        'members' => array_map(fn($p) => [
            'name' => $p['name'] ?? '', 'gamesPlayed' => (int)($p['gamesPlayed'] ?? 0),
            'goals' => (int)($p['goals'] ?? 0), 'assists' => (int)($p['assists'] ?? 0),
        ], $data['members'] ?? []),
    ];
    $found = false;
    foreach ($history as $i => $h) { if (($h['date'] ?? '') === $today) { $history[$i] = $snap; $found = true; } }
    if (!$found) $history[] = $snap;
    $history = array_slice($history, -90);
    @file_put_contents($HISTORY, json_encode($history));
}
$prevSnap = count($history) >= 2 ? $history[count($history) - 2] : null;
$prevByName = [];
if ($prevSnap) foreach ($prevSnap['members'] ?? [] as $pm) $prevByName[$pm['name']] = $pm;

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function num($p, $k) { return (float)($p[$k] ?? 0); }

$ov = $data['overall'] ?? null;
$members = $data['members'] ?? [];
$matches = $data['matches'] ?? [];

// Forma del equipo y últimos partidos.
$form = []; $matchRows = []; $gfForm = 0; $gaForm = 0;
foreach ($matches as $m) {
    $clubs = $m['clubs'] ?? [];
    $us = $clubs[$CLUB_ID] ?? null; $rival = null;
    foreach ($clubs as $id => $c) { if ((string)$id !== $CLUB_ID) $rival = $c; }
    if (!$us || !$rival) continue;
    $gf = (int)($us['goals'] ?? 0); $ga = (int)($us['goalsAgainst'] ?? 0);
    $letra = $gf > $ga ? 'V' : ($gf === $ga ? 'E' : 'D');
    $form[] = $letra; $gfForm += $gf; $gaForm += $ga;
    $matchRows[] = ['rival' => $rival['details']['name'] ?? 'Rival', 'gf' => $gf, 'ga' => $ga, 'letra' => $letra];
}

// MVP y forma reciente desde las notas por partido.
$ratings = []; $mvpLast = null;
foreach ($matches as $i => $m) {
    $players = $m['players'][$CLUB_ID] ?? [];
    $best = null;
    foreach ($players as $pl) {
        $name = $pl['playername'] ?? null; $rating = (float)($pl['rating'] ?? 0);
        if (!$name || $rating <= 0) continue;
        $ratings[$name][] = $rating;
        if (!$best || $rating > $best['rating']) $best = ['name' => $name, 'rating' => $rating];
        if (!empty($pl['mom']) && (int)$pl['mom'] === 1) $best = ['name' => $name, 'rating' => $rating];
    }
    if ($i === 0) $mvpLast = $best;
}
$formPlayers = [];
foreach ($ratings as $name => $rs) {
    $formPlayers[] = ['name' => $name, 'avg' => array_sum($rs) / count($rs), 'games' => count($rs), 'best' => max($rs)];
}
usort($formPlayers, fn($a, $b) => $b['avg'] <=> $a['avg']);

// Próximos hitos.
$milestones = [];
function next_round($value, $step) { return (floor($value / $step) + 1) * $step; }
foreach ($members as $p) {
    $name = $p['name'] ?? '';
    foreach ([['goals', 'goles', 50], ['assists', 'asistencias', 50], ['gamesPlayed', 'partidos', 50]] as [$k, $label, $step]) {
        $v = (int)num($p, $k); $target = next_round($v, $step); $left = $target - $v;
        if ($left <= 25) $milestones[] = ['left' => $left, 'text' => "$name: a $left de los $target $label (lleva $v)"];
    }
    $ga = (int)num($p, 'goals') + (int)num($p, 'assists');
    $target = next_round($ga, 100); $left = $target - $ga;
    if ($left <= 25) $milestones[] = ['left' => $left, 'text' => "$name: a $left de los $target goles+asistencias (lleva $ga)"];
}
if ($ov) {
    foreach ([['goals', 'goles del club', 100], ['wins', 'victorias del club', 50], ['gamesPlayed', 'partidos del club', 50]] as [$k, $label, $step]) {
        $v = (int)($ov[$k] ?? 0); $target = next_round($v, $step); $left = $target - $v;
        if ($left <= 30) $milestones[] = ['left' => $left, 'text' => "Club: a $left de los $target $label (lleva $v)"];
    }
}
usort($milestones, fn($a, $b) => $a['left'] <=> $b['left']);

// Rankings.
function ranking($members, $key, $label, $suffix = '') {
    $sorted = $members;
    usort($sorted, fn($a, $b) => num($b, $key) <=> num($a, $key));
    $medals = ['🥇', '🥈', '🥉'];
    echo '<div class="rank"><h3>' . h($label) . '</h3><ol>';
    foreach (array_slice($sorted, 0, 3) as $i => $p) {
        echo '<li>' . $medals[$i] . ' ' . h($p['name'] ?? '') . ' <b>' . h($p[$key] ?? '-') . h($suffix) . '</b></li>';
    }
    echo '</ol></div>';
}

$sortedMembers = $members;
usort($sortedMembers, fn($a, $b) => (num($b, 'goals') + num($b, 'assists')) <=> (num($a, 'goals') + num($a, 'assists')));
$totalGA = array_sum(array_map(fn($p) => num($p, 'goals') + num($p, 'assists'), $members)) ?: 1;
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="300">
<title>LAFAMILIIAA · Estadísticas</title>
<style>
  body{font-family:system-ui,sans-serif;background:#111;color:#f5f5f5;margin:0;padding:16px;max-width:1100px;margin:auto}
  h1{color:#ffd400;margin:0 0 4px} h2{margin-top:28px;color:#ffd400}
  .sub{color:#aaa;margin-bottom:16px}
  .cards{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:8px}
  .card{background:#1c1c1c;border:1px solid #333;border-top:3px solid #ffd400;border-radius:10px;padding:12px 16px;min-width:110px}
  .card b{display:block;font-size:24px} .card span{color:#aaa;font-size:13px}
  table{border-collapse:collapse;width:100%;background:#1c1c1c;border-radius:10px;overflow:hidden}
  th,td{padding:8px 10px;text-align:right;border-bottom:1px solid #2a2a2a}
  th{background:#000;color:#ffd400} td:first-child,th:first-child{text-align:left}
  .warn{background:#5a1010;border:1px solid #a33;padding:10px 14px;border-radius:10px;margin-bottom:16px}
  .v{color:#4caf50}.e{color:#ffb300}.d{color:#ef5350}
  .form span{display:inline-block;width:30px;height:30px;line-height:30px;text-align:center;border-radius:50%;margin-right:5px;font-weight:bold;background:#222}
  .form .v{background:#1b5e20;color:#fff}.form .e{background:#8d6e00;color:#fff}.form .d{background:#7f1d1d;color:#fff}
  .ranks{display:flex;gap:12px;flex-wrap:wrap}
  .rank{background:#1c1c1c;border:1px solid #333;border-radius:10px;padding:6px 16px;min-width:200px;flex:1}
  .rank ol{list-style:none;padding:0}.rank li{padding:4px 0}
  details summary{cursor:pointer;color:#ffd400}
  .detail{color:#ccc;font-size:14px;text-align:left;padding:6px 0}
  select{background:#1c1c1c;color:#f5f5f5;border:1px solid #444;border-radius:8px;padding:8px;font-size:16px}
  .bar{height:10px;background:#333;border-radius:5px;overflow:hidden;display:flex}
  .bar i{background:#ffd400;display:block}.bar b{background:#c62828;display:block}
  a{color:#ffd400}
</style>
</head>
<body>
<h1>LAFAMILIIAA</h1>
<div class="sub">EA Sports FC Clubs · se actualiza sola cada 5 minutos · <a href="?refresh=1">actualizar ahora</a></div>

<?php if (!$data): ?>
  <div class="warn" id="ea-status">EA no ha respondido al servidor del hosting y todavía no hay datos guardados. El sincronizador de tu PC los traerá en cuanto se ejecute.</div>
  <?php if (isset($_GET['debug'])): ?><pre><?= h(json_encode($EA_DEBUG, JSON_PRETTY_PRINT)) ?></pre><?php endif; ?>
<?php else: ?>
  <?php if ($stale): ?><div class="warn">EA está bloqueando la actualización; estás viendo los últimos datos guardados (<?= date('d/m/Y H:i', $data['fetched_at']) ?>).</div><?php endif; ?>

  <?php if ($ov): ?>
  <div class="cards">
    <div class="card"><b><?= h($ov['wins'] ?? '-') ?>-<?= h($ov['ties'] ?? '-') ?>-<?= h($ov['losses'] ?? '-') ?></b><span>Victorias-Empates-Derrotas</span></div>
    <div class="card"><b><?= h($ov['skillRating'] ?? '-') ?></b><span>Valoración</span></div>
    <div class="card"><b><?= h($ov['goals'] ?? '-') ?></b><span>Goles a favor</span></div>
    <div class="card"><b><?= h($ov['goalsAgainst'] ?? '-') ?></b><span>Goles en contra</span></div>
    <div class="card"><b><?= h($ov['gamesPlayed'] ?? '-') ?></b><span>Partidos</span></div>
  </div>
  <?php endif; ?>

  <h2>Forma del equipo</h2>
  <p class="form"><?php foreach ($form as $f): ?><span class="<?= strtolower($f) ?>"><?= $f ?></span><?php endforeach; ?></p>
  <p class="sub">Últimos <?= count($form) ?> partidos: <?= $gfForm ?> goles a favor, <?= $gaForm ?> en contra.</p>

  <h2>Últimos partidos</h2>
  <table>
    <tr><th>Rival</th><th>Resultado</th><th></th></tr>
    <?php foreach ($matchRows as $r): ?>
    <tr><td><?= h($r['rival']) ?></td><td><?= $r['gf'] ?> - <?= $r['ga'] ?></td><td class="<?= strtolower($r['letra']) ?>"><b><?= $r['letra'] ?></b></td></tr>
    <?php endforeach; ?>
  </table>

  <h2>MVP y forma reciente</h2>
  <?php if ($mvpLast): ?><p>⭐ MVP del último partido: <b><?= h($mvpLast['name']) ?></b> (nota <?= number_format($mvpLast['rating'], 2, ',', '.') ?>)</p><?php endif; ?>
  <?php if ($formPlayers): ?>
  <table>
    <tr><th>Jugador</th><th>Nota media</th><th>Partidos</th><th>Mejor nota</th></tr>
    <?php foreach ($formPlayers as $fp): ?>
    <tr><td><?= h($fp['name']) ?></td><td><?= number_format($fp['avg'], 2, ',', '.') ?></td><td><?= $fp['games'] ?></td><td><?= number_format($fp['best'], 2, ',', '.') ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php else: ?><p class="sub">EA no ha devuelto notas por partido en esta actualización.</p><?php endif; ?>

  <h2>Próximos hitos</h2>
  <?php if ($milestones): ?>
  <table><tr><th>Hito</th><th>Faltan</th></tr>
    <?php foreach (array_slice($milestones, 0, 10) as $ms): ?>
    <tr><td><?= h($ms['text']) ?></td><td><b><?= $ms['left'] ?></b></td></tr>
    <?php endforeach; ?>
  </table>
  <?php else: ?><p class="sub">Ningún hito cerca ahora mismo.</p><?php endif; ?>

  <h2>Rankings del club</h2>
  <div class="ranks">
    <?php
      ranking($members, 'goals', '⚽ Máximo goleador');
      ranking($members, 'assists', '🎯 Máximo asistente');
      ranking($members, 'tacklesMade', '🛡️ Más entradas');
      ranking($members, 'passSuccessRate', '🧭 Mejor % de pase', '%');
      ranking($members, 'gamesPlayed', '👕 Más partidos');
      ranking($members, 'winRate', '🏆 Mejor % de victorias', '%');
    ?>
  </div>

  <h2>Plantilla</h2>
  <table>
    <tr><th>Jugador</th><th>Pos</th><th>Media</th><th>PJ</th><th>Goles</th><th>Asist.</th><th>Pases</th><th>% pase</th><th>Entradas</th><th>% entr.</th><th>% vict.</th></tr>
    <?php foreach ($sortedMembers as $p):
        $pj = max(1, (int)num($p, 'gamesPlayed'));
        $ga = (int)num($p, 'goals') + (int)num($p, 'assists');
        $prev = $prevByName[$p['name'] ?? ''] ?? null;
    ?>
    <tr>
      <td><details><summary><?= h($p['name'] ?? '') ?></summary>
        <div class="detail">
          Goles+asistencias: <?= $ga ?> (<?= number_format($ga / $pj, 2, ',', '.') ?> por partido) ·
          Peso en el equipo: <?= number_format($ga / $totalGA * 100, 1, ',', '.') ?>% de las participaciones de gol ·
          Pases por partido: <?= number_format(num($p, 'passesMade') / $pj, 1, ',', '.') ?> ·
          Entradas por partido: <?= number_format(num($p, 'tacklesMade') / $pj, 1, ',', '.') ?>
          <?php if ($prev): ?> · Desde la foto anterior: +<?= (int)num($p, 'goals') - $prev['goals'] ?> goles, +<?= (int)num($p, 'assists') - $prev['assists'] ?> asistencias en <?= (int)num($p, 'gamesPlayed') - $prev['gamesPlayed'] ?> partidos<?php endif; ?>
        </div></details></td>
      <td><?= h($p['favoritePosition'] ?? '') ?></td>
      <td><?= h($p['proOverall'] ?? '') ?></td>
      <td><?= h($p['gamesPlayed'] ?? '') ?></td>
      <td><?= h($p['goals'] ?? '') ?></td>
      <td><?= h($p['assists'] ?? '') ?></td>
      <td><?= h($p['passesMade'] ?? '') ?></td>
      <td><?= h($p['passSuccessRate'] ?? '') ?></td>
      <td><?= h($p['tacklesMade'] ?? '') ?></td>
      <td><?= h($p['tackleSuccessRate'] ?? '') ?></td>
      <td><?= h($p['winRate'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  </table>

  <h2>Comparador cara a cara</h2>
  <p>
    <select id="playerA"></select> vs <select id="playerB"></select>
  </p>
  <div id="compare"></div>
  <script>
    const members = <?= json_encode(array_values($members)) ?>;
    const fields = [['gamesPlayed','Partidos'],['goals','Goles'],['assists','Asistencias'],
      ['passesMade','Pases'],['passSuccessRate','% de pase'],['tacklesMade','Entradas'],
      ['tackleSuccessRate','% de entrada'],['winRate','% de victorias'],['proOverall','Media']];
    const selA = document.getElementById('playerA'), selB = document.getElementById('playerB');
    members.forEach((m,i)=>{ selA.add(new Option(m.name,i)); selB.add(new Option(m.name,i)); });
    if (members.length > 1) selB.selectedIndex = 1;
    function render(){
      const a = members[selA.value], b = members[selB.value];
      let html = '<table><tr><th>'+a.name+'</th><th></th><th>'+b.name+'</th></tr>';
      fields.forEach(([k,label])=>{
        const va = parseFloat(a[k]||0), vb = parseFloat(b[k]||0), total = (va+vb)||1;
        html += '<tr><td>'+va+'</td><td style="min-width:180px">'+label+
          '<div class="bar"><i style="width:'+(va/total*100)+'%"></i><b style="width:'+(vb/total*100)+'%"></b></div></td><td>'+vb+'</td></tr>';
      });
      document.getElementById('compare').innerHTML = html + '</table>';
    }
    selA.onchange = selB.onchange = render; render();
  </script>

  <h2>Evolución del club</h2>
  <?php if (count($history) >= 2): ?>
  <table>
    <tr><th>Fecha</th><th>V-E-D</th><th>Valoración</th><th>Goles</th><th>Partidos</th></tr>
    <?php foreach (array_reverse(array_slice($history, -14)) as $snap): $o = $snap['overall'] ?? []; ?>
    <tr><td><?= h($snap['date']) ?></td>
      <td><?= h($o['wins'] ?? '-') ?>-<?= h($o['ties'] ?? '-') ?>-<?= h($o['losses'] ?? '-') ?></td>
      <td><?= h($o['skillRating'] ?? '-') ?></td><td><?= h($o['goals'] ?? '-') ?></td><td><?= h($o['gamesPlayed'] ?? '-') ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php else: ?><p class="sub">El histórico se irá llenando solo: la página guarda una foto de los datos cada día.</p><?php endif; ?>

  <p class="sub">Datos públicos de EA Sports FC Clubs · última actualización: <?= date('d/m/Y H:i', $data['fetched_at'] ?? time()) ?></p>
<?php endif; ?>
<?php if (!$data || $stale): ?>
<script>
(async () => {
  const status = document.getElementById('ea-status');
  if (Date.now() - (+sessionStorage.getItem('ea-tried') || 0) < 240000) { if (status) status.textContent = 'EA sigue sin responder ni al hosting ni a tu navegador. Prueba a recargar en unos minutos.'; return; }
  sessionStorage.setItem('ea-tried', String(Date.now()));
  const base = 'https://proclubs.ea.com/api/fc';
  const club = '<?= $CLUB_ID ?>', platform = '<?= $PLATFORM ?>';
  try {
    const [overall, members, matches] = await Promise.all([
      fetch(base + '/clubs/overallStats?platform=' + platform + '&clubIds=' + club).then(r => r.json()),
      fetch(base + '/members/stats?platform=' + platform + '&clubId=' + club).then(r => r.json()),
      fetch(base + '/clubs/matches?platform=' + platform + '&clubIds=' + club + '&matchType=leagueMatch&maxResultCount=10').then(r => r.json())
    ]);
    const res = await fetch('?action=save_cache', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({overall, members, matches})});
    if (res.ok) location.reload();
    else if (status) status.textContent = 'Tu navegador sí trajo los datos de EA, pero el hosting no dejó guardarlos.';
  } catch (e) {
    if (status) status.textContent = 'EA tampoco ha dejado traer los datos desde tu navegador. Prueba a recargar en unos minutos.';
  }
})();
</script>
<?php endif; ?>
</body>
</html>
