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
    $keyboardmain = '{"keyboard":[[{"text":"text_sell"},{"text":"text_usertest"}],[{"text":"accountwallet"},{"text":"text_Purchased_services"}],[{"text":"text_help"},{"text":"text_support"}],[{"text":"text_requestagent"},{"text":"text_agentpanel"}],[{"text":"📂 پنل‌های من"}]]}';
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

    <section id="keyboard-position-tool" dir="rtl" style="max-width:900px;margin:18px auto;padding:16px;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 2px 8px #0000000d;font-family:Vazirmatn,sans-serif">
      <h3 style="margin:0 0 8px;font-size:16px;font-weight:700">تنظیم شماره ردیف و جایگاه دکمه‌ها</h3>
      <p style="margin:0 0 12px;color:#64748b;font-size:13px">دکمه را انتخاب کن، شماره ردیف و جایگاهش را تعیین کن و ذخیره بزن. ترتیب نهایی دقیقاً با همین شماره‌ها در منوی ربات اعمال می‌شود.</p>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end">
        <label style="display:grid;gap:5px;font-size:13px">دکمه
          <select id="kp-button" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:white"></select>
        </label>
        <label style="display:grid;gap:5px;font-size:13px">شماره ردیف
          <input id="kp-row" type="number" min="1" value="1" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px">
        </label>
        <label style="display:grid;gap:5px;font-size:13px">جایگاه داخل ردیف
          <input id="kp-position" type="number" min="1" max="3" value="1" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px">
        </label>
        <button id="kp-save" type="button" style="padding:10px 16px;border:0;border-radius:8px;background:#2563eb;color:white;font-weight:700">ذخیره جایگاه</button>
      </div>
      <div id="kp-status" role="status" style="margin-top:10px;font-size:13px;color:#475569"></div>
    </section>
    <script>
    (() => {
      const root = document.getElementById('keyboard-position-tool');
      if (!root) return;
      const api = new URL('../api/keyboard', window.location.href).toString();
      const buttonSelect = document.getElementById('kp-button');
      const rowInput = document.getElementById('kp-row');
      const positionInput = document.getElementById('kp-position');
      const status = document.getElementById('kp-status');
      const save = document.getElementById('kp-save');
      let payload = null;
      const say = (message, bad=false) => { status.textContent = message; status.style.color = bad ? '#dc2626' : '#475569'; };
      const labelFor = key => (payload && payload.text && payload.text[key]) || key;
      async function load() {
        const response = await fetch(api, {credentials:'same-origin', headers:{'Accept':'application/json'}});
        if (!response.ok) throw new Error('دریافت چیدمان منو ناموفق بود.');
        payload = await response.json();
        if (!Array.isArray(payload.userlist) || !Array.isArray(payload.keylist)) throw new Error('ساختار چیدمان منو معتبر نیست.');
        const available = new Map();
        payload.userlist.flat().forEach(button => { if (button && button.text) available.set(button.text, button); });
        payload.keylist.flat().forEach(button => { if (button && button.text && !available.has(button.text)) available.set(button.text, button); });
        buttonSelect.replaceChildren();
        [...available.entries()].forEach(([key]) => {
          const option = document.createElement('option');
          option.value = key;
          option.textContent = labelFor(key);
          buttonSelect.appendChild(option);
        });
        say('چیدمان فعلی بارگذاری شد. ردیف‌ها از بالا به پایین و جایگاه‌ها از راست به چپ شماره‌گذاری می‌شوند.');
      }
      save.addEventListener('click', async () => {
        try {
          if (!payload) throw new Error('چیدمان هنوز بارگذاری نشده است.');
          const key = buttonSelect.value;
          const rowNumber = Number(rowInput.value);
          const position = Number(positionInput.value);
          if (!key || !Number.isInteger(rowNumber) || rowNumber < 1 || !Number.isInteger(position) || position < 1 || position > 3) {
            throw new Error('شماره ردیف و جایگاه معتبر وارد کن؛ جایگاه هر ردیف حداکثر ۳ است.');
          }
          const rows = payload.userlist.map(row => row.map(button => ({...button})));
          let moving = null;
          for (let r=0; r<rows.length; r++) {
            const index = rows[r].findIndex(button => button.text === key);
            if (index !== -1) { moving = rows[r].splice(index, 1)[0]; break; }
          }
          if (!moving) moving = {text:key};
          const targetIndex = rowNumber - 1;
          if (targetIndex > rows.length) throw new Error('برای ایجاد ردیف جدید، شماره ردیف باید حداکثر یک واحد بعد از آخرین ردیف باشد.');
          if (!rows[targetIndex]) rows[targetIndex] = [];
          if (position > rows[targetIndex].length + 1) throw new Error('جایگاه باید پیوسته باشد؛ ابتدا جایگاه‌های قبل را پر کن.');
          if (rows[targetIndex].length >= 3) throw new Error('هر ردیف حداکثر می‌تواند ۳ دکمه داشته باشد.');
          rows[targetIndex].splice(position - 1, 0, moving);
          const finalRows = rows.filter(row => row.length > 0);
          const xsrf = document.cookie.split('; ').find(item => item.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=') || '';
          const response = await fetch(api, {
            method:'POST', credentials:'same-origin',
            headers:{'Content-Type':'application/json','Accept':'application/json','X-XSRF-TOKEN':decodeURIComponent(xsrf)},
            body:JSON.stringify(finalRows)
          });
          const result = await response.json().catch(() => ({}));
          if (!response.ok || result.ok !== true) throw new Error('ذخیره ترتیب ناموفق بود؛ تغییرات اعمال نشد.');
          say('جایگاه ذخیره شد؛ در حال بارگذاری چیدمان جدید...');
          window.location.reload();
        } catch (error) { say(error.message || 'خطا در ذخیره جایگاه.', true); }
      });
      load().catch(error => say(error.message || 'خطا در دریافت چیدمان.', true));
    })();
    </script>

</body>

</html>