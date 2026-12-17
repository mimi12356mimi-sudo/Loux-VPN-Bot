<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();
setcookie('XSRF-TOKEN', csrf_token(), [
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Strict',
]);

$keyboard = json_decode(file_get_contents("php://input"), true);
$method = $_SERVER['REQUEST_METHOD'];
if ($method == "POST" && !csrf_check_value($_SERVER['HTTP_X_XSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false]);
    exit;
}
if ($method == "POST" && is_array($keyboard)) {
    $validKeyboard = count($keyboard) > 0;
    foreach ($keyboard as $row) {
        if (!is_array($row) || count($row) === 0) {
            $validKeyboard = false;
            break;
        }
        foreach ($row as $button) {
            if (!is_array($button) || !isset($button['text']) || !is_string($button['text']) || trim($button['text']) === '') {
                $validKeyboard = false;
                break 2;
            }
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    if (!$validKeyboard) {
        http_response_code(422);
        echo json_encode(['ok' => false]);
        exit;
    }
    $keyboardmain = ['keyboard' => array_values($keyboard)];
    $encodedKeyboard = json_encode($keyboardmain, JSON_UNESCAPED_UNICODE);
    if (!is_string($encodedKeyboard)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'encode_failed']);
        exit;
    }

    config_set('setting', 'keyboardmain', $encodedKeyboard);

    // Verify the exact layout was committed to this bot's config database.
    $storedKeyboard = json_decode((string) config_get('setting', 'keyboardmain', ''), true);
    if (!is_array($storedKeyboard)
        || !isset($storedKeyboard['keyboard'])
        || $storedKeyboard['keyboard'] !== $keyboardmain['keyboard']) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'save_verification_failed']);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'saved' => true,
        'button_count' => array_sum(array_map('count', $keyboardmain['keyboard'])),
    ], JSON_UNESCAPED_UNICODE);
    exit;
} else {
    $keyboardmain = '{"keyboard":[[{"text":"text_sell"},{"text":"text_usertest"}],[{"text":"accountwallet"},{"text":"text_Purchased_services"}],[{"text":"text_help"},{"text":"text_support"}],[{"text":"text_requestagent"},{"text":"text_agentpanel"}]]}';
    $action = filter_input(INPUT_GET, 'action');
    if ($action === "reaset") {
        csrf_check_get();
        config_set('setting', "keyboardmain", $keyboardmain);
        header('Location: keyboard.php');
        exit;
    }
}
?>

<!doctype html>
<html lang="FA">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= $textbotlang['panel']['keyboardManageTitle'] ?></title>

    <script type="module" crossorigin src="js/sort_keyboard.js?v=<?= filemtime(__DIR__ . '/js/sort_keyboard.js') ?>"></script>
    <link rel="stylesheet" crossorigin href="css/sort_keyboard.css?v=<?= filemtime(__DIR__ . '/css/sort_keyboard.css') ?>">
    <style>
        @import url(https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap);
        * { font-family: 'Vazirmatn' !important; }
        button { font-family: yekan; }
        .keyboard-editor-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding: 10px;
            position: relative;
            z-index: 20;
            background: #e2e8f0;
        }
        .btnback, .btndefult {
            display: inline-block;
            position: static;
            padding: 7px;
            border-radius: 6px;
            font-family: yekan;
            font-size: 13px;
            font-weight: bold;
        }
.btnback { background:#3d3d3d; color:#fff; }
        .btndefult { background:#fff; color:#111827; }
        @media (max-width: 640px) { .keyboard-editor-toolbar { gap: 7px; padding: 8px; } }
        #root { width: 100%; }
        #root > div {
            width: 100%;
            min-height: calc(100svh - 70px);
            justify-content: flex-start;
            align-items: center;
            gap: 18px;
            padding: 18px;
        }
        #root .grid.w-85.grid-cols-6 {
            width: min(100%, 900px);
            grid-template-columns: repeat(6, minmax(0, 1fr));
            align-content: start;
        }
        #root .grid.w-85.grid-cols-6 > .col-span-6 { min-width: 0; }
        #root .grid.w-85.grid-cols-6 button { min-width: 0; overflow-wrap: anywhere; }
        @media (max-width: 640px) {
            #root > div { padding: 12px; gap: 12px; }
            #root .grid.w-85.grid-cols-6 { width: 100%; }
        }
    </style>
</head>

<body>
    <div class="keyboard-editor-toolbar">
      <a class="btnback" href="index.php"><?= $textbotlang['panel']['keyboardSortHint'] ?></a>
      <a class="btndefult" href="keyboard.php?action=reaset&_csrf=<?= urlencode(csrf_token()) ?>"><?= $textbotlang['panel']['keyboardSaveBtn'] ?></a>
    </div>
    <div id="root"></div>
</body>

</html>