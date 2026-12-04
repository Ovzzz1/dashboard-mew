<?php
// Chat Mew : boîte aux lettres entre le dashboard (navigateur) et le relais du VPS.
// Le VPS n'a aucun port ouvert : c'est le relais qui vient chercher les messages
// (?a=next) et déposer les réponses (?a=reply). Design et revue de sécurité :
// repo privé mew-hermes, CHAT-DASHBOARD.md.
//
// Navigateur (cookie HttpOnly « mew_code ») : login, logout, poll, send, newconv
// Relais (en-tête X-Relais-Token)           : next, reply
require __DIR__ . '/mew-chat-config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const DIR_ = __DIR__ . '/../data/mew-chat';
const HISTORY_MAX = 50;          // messages gardés ici (l'historique complet vit dans Hermes)
const TEXT_MAX = 2000;           // message de Matéo
const CTX_MAX = 500;             // contexte de page joint
const REPLY_MAX = 20000;         // réponse de Mew
const QUOTA_HOUR = 30;
const QUOTA_DAY = 100;
const EXPIRE_S = 900;            // message non traité / bail du relais
const ONLINE_S = 120;            // relais considéré hors ligne sans battement depuis

function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function body() {
    $raw = file_get_contents('php://input', false, null, 0, 60001);
    $d = strlen($raw) <= 60000 ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}
function sha_ok($secret, $hash) {
    return $hash !== '' && is_string($secret) && $secret !== '' && hash_equals($hash, hash('sha256', $secret));
}
function is_user() { return sha_ok($_COOKIE['mew_code'] ?? '', MEW_CODE_SHA256); }
function is_relais() { return sha_ok($_SERVER['HTTP_X_RELAIS_TOKEN'] ?? '', MEW_RELAIS_SHA256); }
function clean_text($s, $max) {
    if (!is_string($s)) return '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
function today() { return date('Ymd'); }

// État partagé, lu-modifié-écrit sous verrou exclusif, écrit de façon atomique.
function with_state(callable $fn) {
    if (!is_dir(DIR_)) @mkdir(DIR_, 0755, true);
    $lock = fopen(DIR_ . '/.lock', 'c');
    flock($lock, LOCK_EX);
    $file = DIR_ . '/state.json';
    $s = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    if (!is_array($s)) $s = ['history' => [], 'pending' => null, 'heartbeat' => 0, 'conv_day' => '', 'conv_n' => 0, 'quota' => []];
    if ($s['conv_day'] !== today()) { $s['conv_day'] = today(); $s['conv_n'] = 0; }
    expire($s);
    $before = json_encode($s);
    $res = $fn($s);
    if (json_encode($s) !== $before) {
        $s['history'] = array_slice($s['history'], -HISTORY_MAX);
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE));
        rename($tmp, $file);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $res;
}
function conv_name($s) { return 'dashboard-' . $s['conv_day'] . ($s['conv_n'] ? '-' . $s['conv_n'] : ''); }
function add(&$s, $role, $text, $id = null) {
    $s['history'][] = ['id' => $id ?? bin2hex(random_bytes(8)), 'role' => $role, 'text' => $text, 'ts' => time()];
}
function expire(&$s) {
    $p = $s['pending'];
    if (!$p) return;
    $ref = $p['state'] === 'en_cours' ? $p['lease'] : $p['ts'];
    if (time() - $ref > EXPIRE_S) {
        add($s, 'system', $p['state'] === 'en_cours'
            ? 'Mew n\'a pas terminé sa réponse (délai dépassé). Renvoie ta question si besoin.'
            : 'Mew n\'a pas récupéré ce message (relais hors ligne ?). Renvoie-le plus tard.');
        $s['pending'] = null;
    }
}
function public_state($s) {
    return [
        'conv' => conv_name($s),
        'history' => $s['history'],
        'pending' => $s['pending'] ? ['id' => $s['pending']['id'], 'state' => $s['pending']['state'], 'ts' => $s['pending']['ts']] : null,
        'online' => time() - ($s['heartbeat'] ?? 0) < ONLINE_S,
    ];
}

$a = $_GET['a'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

// ---------------- navigateur ----------------
if ($a === 'login' && $post) {
    if (MEW_CODE_SHA256 === '') out(['error' => 'chat non configuré'], 503);
    $code = trim((string)(body()['code'] ?? ''));
    if (!sha_ok($code, MEW_CODE_SHA256)) out(['error' => 'code invalide'], 401);
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie('mew_code', $code, ['expires' => time() + 365 * 86400, 'path' => '/api/',
        'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    out(['ok' => true]);
}
if ($a === 'logout' && $post) {
    setcookie('mew_code', '', ['expires' => 1, 'path' => '/api/', 'httponly' => true, 'samesite' => 'Strict']);
    out(['ok' => true]);
}
if (in_array($a, ['poll', 'send', 'newconv'], true)) {
    if (MEW_CODE_SHA256 === '') out(['error' => 'chat non configuré'], 503);
    if (!is_user()) out(['error' => 'auth'], 401);

    if ($a === 'poll') out(with_state(fn(&$s) => public_state($s)));

    if ($a === 'send' && $post) {
        $b = body();
        $id = (string)($b['id'] ?? '');
        $text = clean_text($b['text'] ?? '', TEXT_MAX);
        $ctx = clean_text($b['ctx'] ?? '', CTX_MAX);
        if (!preg_match('/^[a-f0-9-]{16,40}$/', $id) || $text === '') out(['error' => 'message invalide'], 400);
        [$res, $code] = with_state(function (&$s) use ($id, $text, $ctx) {
            if (($s['pending']['id'] ?? null) === $id || in_array($id, array_column($s['history'], 'id'), true))
                return [public_state($s), 200];                       // renvoi du même message : idempotent
            if ($s['pending']) return [['error' => 'Mew répond encore au message précédent'], 409];
            $h = date('YmdH');
            $q = $s['quota'];
            $qh = ($q['h_key'] ?? '') === $h ? $q['h'] : 0;
            $qd = ($q['d_key'] ?? '') === today() ? $q['d'] : 0;
            if ($qh >= QUOTA_HOUR || $qd >= QUOTA_DAY) return [['error' => 'quota atteint (30/h, 100/jour)'], 429];
            $s['quota'] = ['h_key' => $h, 'h' => $qh + 1, 'd_key' => today(), 'd' => $qd + 1];
            add($s, 'user', $text, $id);
            $s['pending'] = ['id' => $id, 'conv' => conv_name($s), 'text' => $text, 'ctx' => $ctx,
                'ts' => time(), 'state' => 'attente', 'lease' => 0];
            return [public_state($s), 200];
        });
        out($res, $code);
    }
    if ($a === 'newconv' && $post) {
        [$res, $code] = with_state(function (&$s) {
            if ($s['pending']) return [['error' => 'attends la réponse en cours'], 409];
            $s['conv_n']++;
            add($s, 'system', 'Nouvelle conversation.');
            return [public_state($s), 200];
        });
        out($res, $code);
    }
}

// ---------------- relais du VPS ----------------
if ($a === 'next' || $a === 'reply') {
    if (MEW_RELAIS_SHA256 === '') out(['error' => 'relais non configuré'], 503);
    if (!is_relais()) out(['error' => 'auth'], 401);

    if ($a === 'next') {
        out(with_state(function (&$s) {
            $s['heartbeat'] = time();
            $p = &$s['pending'];
            $last = $s['history'] ? $s['history'][count($s['history']) - 1]['ts'] : 0;
            if (!$p || $p['state'] !== 'attente') return ['message' => null, 'actif' => time() - $last < 600];
            $p['state'] = 'en_cours';
            $p['lease'] = time();
            return ['message' => ['id' => $p['id'], 'conv' => $p['conv'], 'text' => $p['text'], 'ctx' => $p['ctx']], 'actif' => true];
        }));
    }
    if ($a === 'reply' && $post) {
        $b = body();
        $id = (string)($b['id'] ?? '');
        $text = clean_text($b['text'] ?? '', REPLY_MAX);
        $erreur = clean_text($b['erreur'] ?? '', 300);
        [$res, $code] = with_state(function (&$s) use ($id, $text, $erreur) {
            $s['heartbeat'] = time();
            if (($s['pending']['id'] ?? null) !== $id) return [['error' => 'aucun message en cours avec cet id'], 409];
            if ($erreur !== '' || $text === '') add($s, 'system', 'Mew n\'a pas pu répondre : ' . ($erreur ?: 'réponse vide') . '.');
            else add($s, 'mew', $text);
            $s['pending'] = null;
            return [['ok' => true], 200];
        });
        out($res, $code);
    }
}

out(['error' => 'action inconnue'], 400);
