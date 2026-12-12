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

    <script type="module" crossorigin src="js/sort_keyboard.js"></script>
    <link rel="stylesheet" crossorigin href="css/sort_keyboard.css">
    <style>
        @import url(https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap);

        * {
            font-family: 'Vazirmatn' !important;
        }

        button {
            font-family: yekan;
        }

        .btnback {
            position: fixed;
            top: 10px;
            left: 10px;
            padding: 7px;
            background-color: #3d3d3d;
            color: #fff;
            border-radius: 6px;
            font-family: yekan;
            font-size: 13px;
            font-weight: bold;
        }

        .btndefult {
            position: fixed;
            top: 10px;
            left: 150px;
            padding: 7px;
            background-color: #fff;
            border: 2px solid #3d3d3d;
            color: #3d3d3d;
            border-radius: 6px;
            font-family: yekan;
            font-size: 13px;
            font-weight: bold;
        }
    /* Keep the keyboard editor aligned and usable on narrow mobile screens. */
        #root { width: 100%; min-height: 100svh; }
        #root > div { width: 100%; min-height: 100svh; justify-content: flex-start; padding-top: 4.5rem; }
        #root .grid.w-85.grid-cols-6 { width: min(100%, 560px); grid-auto-flow: row; align-items: stretch; }
        @media (max-width: 640px) {
            #root > div { padding: 4.5rem 12px 24px; gap: 1rem; }
            #root .grid.w-85.grid-cols-6 { width: 100%; gap: .5rem; }
            #root button { min-width: 0; overflow-wrap: anywhere; }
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
    <a class="btnback" href="index.php" style="background-color:<?= htmlspecialchars($editorColors['back'], ENT_QUOTES, 'UTF-8') ?>;color:<?= $backText ?>;"><?= $textbotlang['panel']['keyboardSortHint'] ?></a>
    <a class="btndefult" href="keyboard.php?action=reaset&_csrf=<?= urlencode(csrf_token()) ?>" style="background-color:<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>;border-color:<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>;color:<?= $resetText ?>;"><?= $textbotlang['panel']['keyboardSaveBtn'] ?></a>
    <form method="GET" action="keyboard.php" class="editor-color-settings" style="position:fixed;top:58px;left:10px;z-index:20;display:flex;gap:8px;align-items:center;background:#fff;padding:6px 9px;border-radius:8px;box-shadow:0 2px 8px #0002;font:12px sans-serif">
      <input type="hidden" name="action" value="save_editor_colors">
      <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <label style="display:flex;gap:5px;align-items:center">بازگشت <input type="color" name="back_color" value="<?= htmlspecialchars($editorColors['back'], ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:flex;gap:5px;align-items:center">پیش‌فرض <input type="color" name="reset_color" value="<?= htmlspecialchars($editorColors['reset'], ENT_QUOTES, 'UTF-8') ?>"></label>
      <button type="submit" style="border:0;border-radius:6px;padding:6px 9px;background:#298acf;color:#fff">ذخیره رنگ</button>
    </form>
    <div id="root"></div>
</body>

</html>