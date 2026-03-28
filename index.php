<?php
// ─────────────────────────────────────────────────────────────────
// assign_2/index.php — Dashboard with PHP server-side functions
// ─────────────────────────────────────────────────────────────────

// ── DB config ────────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'assign_2');
define('DB_USER', 'root');
define('DB_PASS', '');

// ── Light durations in seconds (must match Arduino sketch) ───────
define('DUR_RED',    10);
define('DUR_YELLOW',  3);
define('DUR_GREEN',  10);

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Open PDO connection
// ─────────────────────────────────────────────────────────────────
function db_connect(): ?PDO {
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        return $pdo;
    } catch (PDOException $e) {
        return null;
    }
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Get current device state row from DB
// ─────────────────────────────────────────────────────────────────
function get_device_state(PDO $pdo): array {
    $stmt = $pdo->query("SELECT * FROM device_state WHERE id = 1");
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Get session stats for the latest session
// ─────────────────────────────────────────────────────────────────
function get_session_stats(PDO $pdo): array {
    $stmt = $pdo->query(
        "SELECT ss.* FROM session_stats ss
         JOIN sessions s ON s.id = ss.session_id
         ORDER BY s.started_at DESC LIMIT 1"
    );
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Get recent light logs
// ─────────────────────────────────────────────────────────────────
function get_recent_logs(PDO $pdo, int $limit = 40): array {
    $stmt = $pdo->prepare(
        "SELECT l.*, s.started_at AS session_start
         FROM light_logs l
         JOIN sessions s ON s.id = l.session_id
         ORDER BY l.logged_at DESC LIMIT ?"
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Format milliseconds to "10.0s"
// ─────────────────────────────────────────────────────────────────
function fmt_ms(mixed $ms): string {
    if ($ms === null || $ms === false) return '—';
    return number_format((float)$ms / 1000, 1) . 's';
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Check if device is online (heartbeat within 10s)
// ─────────────────────────────────────────────────────────────────
function is_online(array $state): bool {
    if (empty($state['last_heartbeat'])) return false;
    return (time() - strtotime($state['last_heartbeat'])) < 10;
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Get max countdown seconds for a given light color
// ─────────────────────────────────────────────────────────────────
function get_max_duration(string $color): int {
    return match ($color) {
        'red'    => DUR_RED,
        'yellow' => DUR_YELLOW,
        'green'  => DUR_GREEN,
        default  => DUR_RED,
    };
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Render a single log row as HTML string
// ─────────────────────────────────────────────────────────────────
function render_log_row(array $log): string {
    $color = htmlspecialchars($log['light_color']);
    $pin   = htmlspecialchars((string)$log['pin']);
    $state = htmlspecialchars($log['state']);
    $dur   = ($log['duration_ms'] !== null)
                ? fmt_ms($log['duration_ms'])
                : ($log['state'] === 'ON' ? '…' : '—');
    $time  = date('h:i:s A', strtotime($log['logged_at']));

    return <<<HTML
    <div class="log-item {$color}">
      <div class="bar"></div>
      <div class="log-body">
        <div class="log-color">{$color} &middot; PIN D{$pin}</div>
        <div class="log-meta">State: <strong>{$state}</strong></div>
      </div>
      <div class="log-right">
        <div class="log-dur">{$dur}</div>
        <div class="log-time">{$time}</div>
      </div>
    </div>
    HTML;
}

// ─────────────────────────────────────────────────────────────────
// FUNCTION: Render a stat card HTML string
// ─────────────────────────────────────────────────────────────────
function render_stat_card(string $color, string $pin, string $value): string {
    $idSuffix = strtolower($color);
    return <<<HTML
    <div class="stat-card {$color}">
      <div class="sc-label">{$color} &middot; {$pin}</div>
      <div class="sc-value" id="stat{$idSuffix}">{$value}</div>
      <div class="sc-sub">total on-time</div>
    </div>
    HTML;
}

// ─────────────────────────────────────────────────────────────────
// BOOTSTRAP — connect and fetch all initial data
// ─────────────────────────────────────────────────────────────────
$pdo   = db_connect();
$state = $pdo ? get_device_state($pdo)    : [];
$stats = $pdo ? get_session_stats($pdo)   : [];
$logs  = $pdo ? get_recent_logs($pdo, 40) : [];

$online      = is_online($state);
$activeLight = $state['active_light'] ?? null;

$sessionId   = $state['session_id']  ?? '—';
$deviceIP    = $state['ip_address']  ?? '—';
$lastUpdate  = !empty($state['last_heartbeat'])
                    ? date('h:i:s A', strtotime($state['last_heartbeat']))
                    : '—';
$totalCycles = $stats['total_cycles'] ?? '—';

$statRed     = fmt_ms($stats['red_total_ms']    ?? null);
$statYellow  = fmt_ms($stats['yellow_total_ms'] ?? null);
$statGreen   = fmt_ms($stats['green_total_ms']  ?? null);

$onlineClass = $online ? 'online' : '';
$phaseText   = $activeLight
                ? '● ' . strtoupper($activeLight) . ' PHASE ACTIVE'
                : '— STANDBY —';

// Pre-render log rows
$logRowsHTML = count($logs) > 0
    ? implode('', array_map('render_log_row', $logs))
    : '<div class="log-empty">Waiting for device events…</div>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>IoT Traffic Light — Dashboard</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Share+Tech+Mono&family=Bebas+Neue&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

  :root {
    --bg:       #0b0e14;
    --panel:    #111620;
    --border:   #1e2535;
    --muted:    #3a4460;
    --text:     #c8d3f0;
    --dim:      #5c6a8a;
    --red:      #ff3b3b;
    --red-glow: rgba(255,59,59,.45);
    --yellow:   #ffd600;
    --yel-glow: rgba(255,214,0,.45);
    --green:    #00e676;
    --grn-glow: rgba(0,230,118,.45);
    --font-mono:'Share Tech Mono', monospace;
    --font-head:'Bebas Neue', sans-serif;
    --font-body:'DM Sans', sans-serif;
  }

  body {
    background: var(--bg);
    color: var(--text);
    font-family: var(--font-body);
    min-height: 100vh;
    display: grid;
    grid-template-rows: auto 1fr;
    overflow-x: hidden;
  }

  /* header */
  header {
    border-bottom: 1px solid var(--border);
    padding: 18px 32px;
    display: flex;
    align-items: center;
    gap: 18px;
    background: var(--panel);
  }
  .logo { font-family: var(--font-head); font-size: 2rem; letter-spacing: .12em; color: #fff; line-height: 1; }
  .logo span { color: var(--green); }
  .status-pill { margin-left: auto; display: flex; align-items: center; gap: 8px; font-family: var(--font-mono); font-size: .75rem; color: var(--dim); }
  .status-pill .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--muted); transition: background .4s; }
  .status-pill.online .dot { background: var(--green); box-shadow: 0 0 6px var(--grn-glow); }
  .status-pill .label { text-transform: uppercase; letter-spacing: .08em; }

  /* layout */
  main { display: grid; grid-template-columns: 1fr 380px; }

  /* left */
  .left { padding: 40px 48px; display: flex; flex-direction: column; gap: 40px; border-right: 1px solid var(--border); }

  /* traffic light */
  .light-housing {
    background: #0d1018;
    border: 1px solid var(--border);
    border-radius: 24px;
    padding: 40px 28px;
    display: flex; flex-direction: column; align-items: center; gap: 28px;
    width: 200px; margin: 0 auto;
    position: relative;
    box-shadow: 0 0 60px rgba(0,0,0,.5);
  }
  .light-housing::before {
    content: '';
    position: absolute; inset: -1px; border-radius: 24px;
    background: linear-gradient(180deg,#1e2535 0%,transparent 60%);
    pointer-events: none; z-index: 0;
  }
  .bulb-wrap { position: relative; z-index: 1; width: 80px; height: 80px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
  .bulb { width: 64px; height: 64px; border-radius: 50%; transition: background .3s, box-shadow .3s; position: relative; }
  .bulb::after { content: ''; position: absolute; top: 10px; left: 12px; width: 18px; height: 12px; border-radius: 50%; background: rgba(255,255,255,.18); transform: rotate(-30deg); }
  .bulb.red    { background: #2a1010; }
  .bulb.yellow { background: #1e1a08; }
  .bulb.green  { background: #081a0f; }
  .bulb.red.active    { background: var(--red);    box-shadow: 0 0 28px var(--red-glow), 0 0 60px var(--red-glow); }
  .bulb.yellow.active { background: var(--yellow); box-shadow: 0 0 28px var(--yel-glow), 0 0 60px var(--yel-glow); }
  .bulb.green.active  { background: var(--green);  box-shadow: 0 0 28px var(--grn-glow), 0 0 60px var(--grn-glow); }

  @keyframes pulse-ring { 0% { transform: scale(1); opacity: .7; } 100% { transform: scale(1.9); opacity: 0; } }
  .bulb-wrap .ring { position: absolute; inset: 0; border-radius: 50%; border: 2px solid transparent; display: none; }
  .bulb-wrap.active .ring              { display: block; animation: pulse-ring 1.4s ease-out infinite; }
  .bulb-wrap.active.red    .ring       { border-color: var(--red); }
  .bulb-wrap.active.yellow .ring       { border-color: var(--yellow); }
  .bulb-wrap.active.green  .ring       { border-color: var(--green); }
  .light-label { font-family: var(--font-mono); font-size: .68rem; letter-spacing: .12em; color: var(--dim); text-transform: uppercase; margin-top: -12px; }

  /* countdown ring */
  .timer-block { display: flex; flex-direction: column; align-items: center; gap: 14px; }
  .phase-label { font-family: var(--font-mono); font-size: .75rem; text-transform: uppercase; letter-spacing: .14em; color: var(--dim); }

  .ring-wrap { position: relative; width: 180px; height: 180px; }
  .ring-wrap svg { position: absolute; inset: 0; transform: rotate(-90deg); }
  .ring-bg   { fill: none; stroke: var(--border); stroke-width: 7; }
  .ring-fill {
    fill: none; stroke-width: 7; stroke-linecap: round;
    stroke-dasharray: 502;
    stroke-dashoffset: 502;
    transition: stroke-dashoffset 1s linear, stroke .3s;
  }
  .ring-fill.red    { stroke: var(--red); }
  .ring-fill.yellow { stroke: var(--yellow); }
  .ring-fill.green  { stroke: var(--green); }

  .ring-inner { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; }
  .timer-display { font-family: var(--font-head); font-size: 5rem; line-height: 1; letter-spacing: .04em; color: #fff; transition: color .3s; }
  .timer-display.red    { color: var(--red);    text-shadow: 0 0 20px var(--red-glow); }
  .timer-display.yellow { color: var(--yellow); text-shadow: 0 0 20px var(--yel-glow); }
  .timer-display.green  { color: var(--green);  text-shadow: 0 0 20px var(--grn-glow); }
  .timer-unit { font-family: var(--font-mono); font-size: .68rem; color: var(--dim); letter-spacing: .1em; text-transform: uppercase; }

  /* progress bar */
  .progress-bar-wrap { width: 180px; height: 5px; background: var(--border); border-radius: 3px; overflow: hidden; }
  .progress-bar { height: 100%; border-radius: 3px; transition: width 1s linear, background .3s; background: var(--muted); }
  .progress-bar.red    { background: var(--red); }
  .progress-bar.yellow { background: var(--yellow); }
  .progress-bar.green  { background: var(--green); }

  /* stat cards */
  .stat-row { display: grid; grid-template-columns: repeat(3,1fr); gap: 16px; }
  .stat-card { background: var(--panel); border: 1px solid var(--border); border-radius: 14px; padding: 20px 18px; display: flex; flex-direction: column; gap: 6px; }
  .stat-card .sc-label { font-family: var(--font-mono); font-size: .65rem; letter-spacing: .1em; text-transform: uppercase; color: var(--dim); }
  .stat-card .sc-value { font-family: var(--font-head); font-size: 1.9rem; letter-spacing: .04em; }
  .stat-card.red    .sc-value { color: var(--red); }
  .stat-card.yellow .sc-value { color: var(--yellow); }
  .stat-card.green  .sc-value { color: var(--green); }
  .stat-card .sc-sub { font-size: .72rem; color: var(--dim); }

  /* right panel */
  .right { display: flex; flex-direction: column; overflow: hidden; }
  .right-header { padding: 24px 28px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; }
  .right-header h2 { font-family: var(--font-head); font-size: 1.4rem; letter-spacing: .1em; color: #fff; }
  .right-header .badge { background: var(--border); border-radius: 20px; padding: 4px 12px; font-family: var(--font-mono); font-size: .68rem; color: var(--dim); letter-spacing: .06em; }

  .log-list { flex: 1; overflow-y: auto; padding: 8px 0; scrollbar-width: thin; scrollbar-color: var(--border) transparent; }
  .log-list::-webkit-scrollbar { width: 4px; }
  .log-list::-webkit-scrollbar-thumb { background: var(--border); border-radius: 4px; }

  @keyframes slide-in { from { transform: translateX(14px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
  .log-item { display: grid; grid-template-columns: 6px 1fr auto; align-items: center; gap: 14px; padding: 12px 28px; border-bottom: 1px solid rgba(30,37,53,.6); animation: slide-in .25s ease; transition: background .2s; }
  .log-item:hover { background: rgba(255,255,255,.02); }
  .log-item .bar { width: 4px; height: 36px; border-radius: 2px; align-self: stretch; }
  .log-item.red    .bar { background: var(--red); }
  .log-item.yellow .bar { background: var(--yellow); }
  .log-item.green  .bar { background: var(--green); }
  .log-body .log-color { font-family: var(--font-mono); font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .1em; }
  .log-item.red    .log-color { color: var(--red); }
  .log-item.yellow .log-color { color: var(--yellow); }
  .log-item.green  .log-color { color: var(--green); }
  .log-body .log-meta { font-size: .73rem; color: var(--dim); margin-top: 2px; }
  .log-right { text-align: right; }
  .log-right .log-dur { font-family: var(--font-mono); font-size: .82rem; color: var(--text); }
  .log-right .log-time { font-size: .68rem; color: var(--muted); margin-top: 2px; }
  .log-empty { padding: 60px 28px; text-align: center; color: var(--muted); font-family: var(--font-mono); font-size: .78rem; letter-spacing: .08em; }

  /* device info */
  .device-info { border-top: 1px solid var(--border); padding: 20px 28px; display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
  .di-item .di-label { font-family: var(--font-mono); font-size: .6rem; letter-spacing: .1em; text-transform: uppercase; color: var(--muted); margin-bottom: 4px; }
  .di-item .di-value { font-family: var(--font-mono); font-size: .82rem; color: var(--text); }

  @media (max-width: 900px) {
    main { grid-template-columns: 1fr; }
    .left { padding: 28px 20px; border-right: none; border-bottom: 1px solid var(--border); }
    .right { max-height: 460px; }
  }
</style>
</head>
<body>

<header>
  <div class="logo">IOT <span>LIGHT</span> CTRL</div>
  <div class="status-pill <?= $onlineClass ?>" id="statusPill">
    <div class="dot"></div>
    <span class="label"><?= $online ? 'ONLINE' : 'OFFLINE' ?></span>
  </div>
</header>

<main>

  <!-- ══ LEFT ══════════════════════════════════════════════════ -->
  <div class="left">

    <!-- Traffic light bulbs — rendered by PHP -->
    <div class="light-housing">
      <?php foreach (['red' => 'D2', 'yellow' => 'D4', 'green' => 'D5'] as $color => $pin):
            $isActive = ($activeLight === $color); ?>
        <div class="bulb-wrap <?= $isActive ? "active $color" : '' ?>" id="wrap-<?= $color ?>">
          <div class="ring"></div>
          <div class="bulb <?= $color ?><?= $isActive ? ' active' : '' ?>" id="bulb-<?= $color ?>"></div>
        </div>
        <div class="light-label"><?= $pin ?> &middot; <?= strtoupper($color) ?></div>
      <?php endforeach; ?>
    </div>

    <!-- Countdown ring — PHP sets initial state -->
    <div class="timer-block">
      <div class="phase-label" id="phaseLabel"><?= htmlspecialchars($phaseText) ?></div>

      <div class="ring-wrap">
        <svg viewBox="0 0 180 180" xmlns="http://www.w3.org/2000/svg">
          <circle class="ring-bg"   cx="90" cy="90" r="80"/>
          <circle class="ring-fill <?= $activeLight ?? '' ?>" id="ringFill" cx="90" cy="90" r="80"/>
        </svg>
        <div class="ring-inner">
          <div class="timer-display <?= $activeLight ?? '' ?>" id="timerDisplay">
            <?= $activeLight ? get_max_duration($activeLight) : '—' ?>
          </div>
          <div class="timer-unit">seconds left</div>
        </div>
      </div>

      <div class="progress-bar-wrap">
        <div class="progress-bar <?= $activeLight ?? '' ?>"
             id="progressBar"
             style="width:0%"></div>
      </div>
    </div>

    <!-- Stat cards — PHP renders initial values -->
    <div class="stat-row">
      <?= render_stat_card('red',    'D2', $statRed)    ?>
      <?= render_stat_card('yellow', 'D4', $statYellow) ?>
      <?= render_stat_card('green',  'D5', $statGreen)  ?>
    </div>

  </div>

  <!-- ══ RIGHT ═════════════════════════════════════════════════ -->
  <div class="right">

    <div class="right-header">
      <h2>EVENT LOG</h2>
      <div class="badge" id="logCount"><?= count($logs) ?> events</div>
    </div>

    <!-- PHP pre-renders initial log rows -->
    <div class="log-list" id="logList">
      <?= $logRowsHTML ?>
    </div>

    <!-- PHP renders device info on load -->
    <div class="device-info">
      <div class="di-item">
        <div class="di-label">Device IP</div>
        <div class="di-value" id="devIP"><?= htmlspecialchars($deviceIP) ?></div>
      </div>
      <div class="di-item">
        <div class="di-label">Session ID</div>
        <div class="di-value" id="devSession"><?= htmlspecialchars((string)$sessionId) ?></div>
      </div>
      <div class="di-item">
        <div class="di-label">Last Update</div>
        <div class="di-value" id="devHeartbeat"><?= htmlspecialchars($lastUpdate) ?></div>
      </div>
      <div class="di-item">
        <div class="di-label">Total Cycles</div>
        <div class="di-value" id="devCycles"><?= htmlspecialchars((string)$totalCycles) ?></div>
      </div>
    </div>

  </div>
</main>

<script>
// ── Durations passed from PHP (seconds) ─────────────────────────
const DURATIONS = {
  red:    <?= DUR_RED ?>,
  yellow: <?= DUR_YELLOW ?>,
  green:  <?= DUR_GREEN ?>
};
const CIRCUMFERENCE = 502; // 2π × r(80)
const API = 'api.php';

// ── State seeded by PHP ─────────────────────────────────────────
let lastActive   = <?= json_encode($activeLight) ?>;
let lastLogCount = <?= count($logs) ?>;
let tickInterval = null;

// ── DOM refs ────────────────────────────────────────────────────
const statusPill  = document.getElementById('statusPill');
const phaseLabel  = document.getElementById('phaseLabel');
const timerEl     = document.getElementById('timerDisplay');
const ringFill    = document.getElementById('ringFill');
const progressBar = document.getElementById('progressBar');
const logList     = document.getElementById('logList');
const logCountEl  = document.getElementById('logCount');

// ── Helpers ─────────────────────────────────────────────────────
const ms2s  = ms => ms != null ? (ms/1000).toFixed(1)+'s' : '—';
const fmtTs = ts => ts ? new Date(ts).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',second:'2-digit'}) : '—';

// ── Update SVG ring + progress bar ──────────────────────────────
function updateRing(color, cd) {
  const max    = DURATIONS[color] ?? 10;
  const ratio  = Math.max(0, Math.min(cd / max, 1));
  ringFill.style.strokeDashoffset = CIRCUMFERENCE * (1 - ratio);
  ringFill.className  = `ring-fill ${color}`;
  progressBar.style.width     = ((1 - ratio) * 100) + '%';
  progressBar.className       = `progress-bar ${color}`;
}

// ── Activate / deactivate bulbs ──────────────────────────────────
function setLight(color) {
  ['red','yellow','green'].forEach(c => {
    document.getElementById('bulb-'+c).classList.remove('active');
    const w = document.getElementById('wrap-'+c);
    w.classList.remove('active', c);
  });
  if (color) {
    document.getElementById('bulb-'+color).classList.add('active');
    const wrap = document.getElementById('wrap-'+color);
    wrap.classList.add('active', color);
  }
}

// ── Start local 1-second countdown tick ─────────────────────────
function startTick(color, fromCD) {
  clearInterval(tickInterval);
  countdown = fromCD;
  timerEl.className   = `timer-display ${color}`;
  timerEl.textContent = Math.max(0, countdown);
  updateRing(color, countdown);

  tickInterval = setInterval(() => {
    countdown = Math.max(0, countdown - 1);
    timerEl.textContent = countdown;
    updateRing(color, countdown);
  }, 1000);
}

// ── Reset timer to standby ───────────────────────────────────────
function resetTimer() {
  clearInterval(tickInterval);
  timerEl.className   = 'timer-display';
  timerEl.textContent = '—';
  ringFill.style.strokeDashoffset = CIRCUMFERENCE;
  ringFill.className  = 'ring-fill';
  progressBar.style.width = '0%';
  progressBar.className   = 'progress-bar';
}

// ── Poll: live device state ──────────────────────────────────────
async function fetchState() {
  try {
    const d   = await fetch(`${API}?action=get_state`).then(r=>r.json());
    const ago = (Date.now() - new Date(d.last_heartbeat)) / 1000;

    // Online indicator
    if (ago < 10) {
      statusPill.className = 'status-pill online';
      statusPill.querySelector('.label').textContent = 'ONLINE';
    } else {
      statusPill.className = 'status-pill';
      statusPill.querySelector('.label').textContent =
        ago < 60 ? `${Math.round(ago)}s ago` : 'OFFLINE';
    }

    const color = d.active_light;

    // Phase changed — restart countdown from full fixed duration
    if (color !== lastActive) {
      lastActive = color;
      setLight(color);
      phaseLabel.textContent = color
        ? `● ${color.toUpperCase()} PHASE ACTIVE`
        : '— STANDBY —';
      color ? startTick(color, DURATIONS[color]) : resetTimer();
    }

    // Device info
    document.getElementById('devIP').textContent        = d.ip_address || '—';
    document.getElementById('devSession').textContent   = d.session_id || '—';
    document.getElementById('devHeartbeat').textContent = fmtTs(d.last_heartbeat);

  } catch(e) {
    statusPill.className = 'status-pill';
    statusPill.querySelector('.label').textContent = 'ERROR';
  }
}

// ── Poll: event log ──────────────────────────────────────────────
async function fetchLogs() {
  try {
    const logs = await fetch(`${API}?action=get_logs&limit=40`).then(r=>r.json());
    if (!Array.isArray(logs) || logs.length === lastLogCount) return;
    lastLogCount = logs.length;
    logCountEl.textContent = `${logs.length} events`;
    logList.innerHTML = '';
    if (!logs.length) {
      logList.innerHTML = '<div class="log-empty">Waiting for device events…</div>';
      return;
    }
    logs.forEach(l => {
      const dur = l.duration_ms
        ? (l.duration_ms/1000).toFixed(1)+'s'
        : (l.state==='ON' ? '…' : '—');
      const d = document.createElement('div');
      d.className = `log-item ${l.light_color}`;
      d.innerHTML = `
        <div class="bar"></div>
        <div class="log-body">
          <div class="log-color">${l.light_color} &middot; PIN D${l.pin}</div>
          <div class="log-meta">State: <strong>${l.state}</strong></div>
        </div>
        <div class="log-right">
          <div class="log-dur">${dur}</div>
          <div class="log-time">${fmtTs(l.logged_at)}</div>
        </div>`;
      logList.appendChild(d);
    });
  } catch(e) {}
}

// ── Poll: session stats ──────────────────────────────────────────
async function fetchStats() {
  try {
    const s = await fetch(`${API}?action=get_stats`).then(r=>r.json());
    if (!s) return;
    document.getElementById('statred').textContent    = ms2s(s.red_total_ms);
    document.getElementById('statyellow').textContent = ms2s(s.yellow_total_ms);
    document.getElementById('statgreen').textContent  = ms2s(s.green_total_ms);
    document.getElementById('devCycles').textContent  = s.total_cycles ?? '—';
  } catch(e) {}
}

// ── Init ring with PHP-seeded values ─────────────────────────────
if (lastActive) startTick(lastActive, DURATIONS[lastActive]);

// ── Begin polling ─────────────────────────────────────────────────
fetchState(); fetchLogs(); fetchStats();
setInterval(fetchState, 1000);
setInterval(fetchLogs,  2000);
setInterval(fetchStats, 3000);
</script>
</body>
</html>