<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();
setcookie('XSRF-TOKEN', csrf_token(), [
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Strict',
]);

$editorColorsRaw = config_get('setting', 'keyboard_editor_colors', '{}');
$editorColors = is_array($editorColorsRaw) ? $editorColorsRaw : json_decode((string) $editorColorsRaw, true);
if (!is_array($editorColors)) $editorColors = [];
$editorColors = array_merge(['back' => '#3d3d3d', 'reset' => '#ffffff'], array_intersect_key($editorColors, ['back' => true, 'reset' => true]));

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'save_editor_colors') {
    csrf_check_get();
    $newColors = [];
    foreach (['back', 'reset'] as $colorKey) {
        $value = strtoupper(trim((string) ($_GET[$colorKey . '_color'] ?? '')));
        if (!preg_match('/^#[0-9A-F]{6}$/', $value)) {
            http_response_code(422);
            exit('Invalid color');
        }
        $newColors[$colorKey] = $value;
    }
    config_set('setting', 'keyboard_editor_colors', json_encode($newColors, JSON_UNESCAPED_UNICODE));
    header('Location: keyboard.php?saved_colors=1');
    exit;
}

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
    $keyboardmain = ['keyboard' => $keyboard];
    config_set('setting', "keyboardmain", json_encode($keyboardmain));
    echo json_encode(['ok' => true]);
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
        .editor-color-settings {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding: 6px 9px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 8px #0002;
            font-size: 12px;
        }
        .editor-color-settings label { display: flex; gap: 5px; align-items: center; }
        .editor-color-settings button {
            border: 0;
            border-radius: 6px;
            padding: 6px 9px;
            background: #298acf;
            color: #fff;
        }
        #root { min-height: calc(100svh - 90px); }
        @media (max-width: 640px) {
            .keyboard-editor-toolbar { gap: 7px; padding: 8px; }
            .editor-color-settings { width: 100%; }
        }
    </style>
</head>

<body>
    <?php
      $hexLuminance = static function (string $hex): float {
          $rgb = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
          $rgb = array_map(static function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); }, $rgb);
          return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
      };
      $backText = $hexLuminance($editorColors['back']) > 0.55 ? '#111827' : '#ffffff';
      $resetText = $hexLuminance($editorColors['reset']) > 0.55 ? '#111827' : '#ffffff';
    ?>
    <div class="keyboard-editor-toolbar">
      <a class="btnback" href="index.php" style="background-color:<?= htmlspecialchars($editorColors['back'], ENT_QUOTES, 'UTF-8') ?>;color:<?= $backText ?>;"><?= $textbotlang['panel']['keyboardSortHint'] ?></a>
      <a class="btndefult" href="keyboard.php?action=reaset&_csrf=<?= urlencode(csrf_token()) ?>" style="background-color:<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>;border-color:<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>;color:<?= $resetText ?>;"><?= $textbotlang['panel']['keyboardSaveBtn'] ?></a>
      <form method="GET" action="keyboard.php" class="editor-color-settings">
        <input type="hidden" name="action" value="save_editor_colors">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <label>رنگ بازگشت <input type="color" name="back_color" value="<?= htmlspecialchars($editorColors['back'], ENT_QUOTES, 'UTF-8') ?>"></label>
        <label>رنگ پیش‌فرض <input type="color" name="reset_color" value="<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>"></label>
        <button type="submit">ذخیره رنگ‌ها</button>
      </form>
    </div>
    <div id="root"></div>
</body>

</html>