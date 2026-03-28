<?php
// assign_2/api.php  — ESP32 talks to this endpoint
header('Content-Type: application/json');

$host = 'localhost';
$db   = 'assign_2';
$user = 'root';
$pass = '';          // change to your MySQL password

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {

    // ── ESP32 starts a new session ──────────────────────────────────────────
    case 'start_session':
        $stmt = $pdo->prepare("INSERT INTO sessions (started_at) VALUES (NOW())");
        $stmt->execute();
        $sid = $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO session_stats (session_id) VALUES (?)")->execute([$sid]);
        $pdo->prepare("UPDATE device_state SET session_id=?, active_light=NULL, elapsed_ms=0, ip_address=? WHERE id=1")
            ->execute([$sid, $_SERVER['REMOTE_ADDR']]);

        echo json_encode(['ok' => true, 'session_id' => (int)$sid]);
        break;

    // ── ESP32 logs a light turning ON or OFF ───────────────────────────────
    case 'log_light':
        $sid      = (int)($_POST['session_id'] ?? 0);
        $color    = $_POST['color']    ?? '';
        $state    = strtoupper($_POST['state'] ?? '');
        $dur      = isset($_POST['duration_ms']) ? (int)$_POST['duration_ms'] : null;
        $pin      = ['red' => 2, 'yellow' => 4, 'green' => 5][$color] ?? 0;

        if (!$sid || !in_array($color, ['red','yellow','green']) || !in_array($state, ['ON','OFF'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid params']);
            break;
        }

        $pdo->prepare("INSERT INTO light_logs (session_id,light_color,pin,state,duration_ms) VALUES (?,?,?,?,?)")
            ->execute([$sid, $color, $pin, $state, $dur]);

        // Update live device state
        if ($state === 'ON') {
            $pdo->prepare("UPDATE device_state SET active_light=?, elapsed_ms=0 WHERE id=1")->execute([$color]);
        } else {
            $pdo->prepare("UPDATE device_state SET active_light=NULL, elapsed_ms=? WHERE id=1")->execute([$dur]);
            // Update aggregate stats
            $col = $color . '_total_ms';
            $pdo->prepare("UPDATE session_stats SET $col = $col + ?, total_cycles = total_cycles + ? WHERE session_id=?")
                ->execute([$dur, ($color === 'green' ? 1 : 0), $sid]);
        }

        echo json_encode(['ok' => true]);
        break;

    // ── ESP32 heartbeat / elapsed timer update ─────────────────────────────
    case 'heartbeat':
        $elapsed = (int)($_POST['elapsed_ms'] ?? 0);
        $pdo->prepare("UPDATE device_state SET elapsed_ms=?, last_heartbeat=NOW() WHERE id=1")->execute([$elapsed]);
        echo json_encode(['ok' => true]);
        break;

    // ── Dashboard polls this for live state ────────────────────────────────
    case 'get_state':
        $row = $pdo->query("SELECT * FROM device_state WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        echo json_encode($row);
        break;

    // ── Dashboard polls recent logs ────────────────────────────────────────
    case 'get_logs':
        $limit = min((int)($_GET['limit'] ?? 20), 100);
        $rows  = $pdo->prepare("SELECT l.*, s.started_at AS session_start
                                 FROM light_logs l
                                 JOIN sessions s ON s.id = l.session_id
                                 ORDER BY l.logged_at DESC LIMIT ?");
        $rows->execute([$limit]);
        echo json_encode($rows->fetchAll(PDO::FETCH_ASSOC));
        break;

    // ── Dashboard: session stats ───────────────────────────────────────────
    case 'get_stats':
        $sid  = (int)($_GET['session_id'] ?? 0);
        if ($sid) {
            $stmt = $pdo->prepare("SELECT * FROM session_stats WHERE session_id=?");
            $stmt->execute([$sid]);
        } else {
            $stmt = $pdo->query("SELECT ss.* FROM session_stats ss
                                  JOIN sessions s ON s.id=ss.session_id
                                  ORDER BY s.started_at DESC LIMIT 1");
        }
        echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
}