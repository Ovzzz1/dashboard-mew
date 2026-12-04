<?php
header('Content-Type: application/json; charset=utf-8');

// Stockage des niveaux de maîtrise du vocabulaire (vert/orange/rouge),
// partagé entre tous les appareils — un fichier JSON par livre (3A, 3B, 4A, 4B...).
// Clé : "{chapitre}_{한글}" -> "green" | "orange" | "red" | "none"

$book = (string)($_GET['book'] ?? ($_POST['book'] ?? ''));
// Livres du manifest (3A…5B) ou deck hebdo "W{AAAA-MM-JJ}" : rien d'autre ne crée de fichier.
if (!preg_match('/^([1-6][AB]|W\d{4}-\d{2}-\d{2})$/', $book)) {
    http_response_code(400);
    echo json_encode(['error' => 'missing or invalid "book" parameter']);
    exit;
}

$dataDir = __DIR__ . '/../data/levels';
$file = "$dataDir/$book.json";

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (file_exists($file)) {
        readfile($file);
    } else {
        echo '{}';
    }
    exit;
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 200001);
    $data = strlen($raw) <= 200000 ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid JSON body']);
        exit;
    }
    // Endpoint public et anonyme : ces données sont relues par l'agent Mew (k-sync →
    // maitrise.json). On n'accepte donc que la forme attendue, jamais du texte libre
    // qui pourrait porter des consignes : clé "{chapitre}_{mot}" courte, sans
    // caractère de contrôle, valeur parmi les 4 niveaux.
    if (count($data) > 3000) {
        http_response_code(400);
        echo json_encode(['error' => 'too many keys']);
        exit;
    }
    $levels = ['none' => 1, 'green' => 1, 'orange' => 1, 'red' => 1];
    foreach ($data as $k => $v) {
        if (!is_string($v) || !isset($levels[$v]) || !preg_match('/^\d{1,2}_[^\x00-\x1F\x7F]{1,80}$/u', (string)$k)) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid entry']);
            exit;
        }
    }
    @mkdir($dataDir, 0755, true);
    $ok = @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
    echo json_encode(['ok' => $ok !== false]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'method not allowed']);
