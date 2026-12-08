<?php
$root = dirname(__DIR__);
$function = file_get_contents($root . '/function.php');
$admin = file_get_contents($root . '/admin.php');
$api = file_get_contents($root . '/api/panels.php');
$checks = [
    'function.php' => [$function, 'function containsUnsafeHtmlMarkup', '<tg-emoji'],
    'admin.php' => [$admin, 'containsUnsafeHtmlMarkup($text)', 'add_name_panel', 'GetNameNew', '$inputPanelName = trim(htmlspecialchars_decode((string) $text, ENT_QUOTES));', '$plainName = trim(stripCustomEmojiTags($storedName));', '$inputPanelName === $storedName || $inputPanelName === $plainName', 'savedata("save", "Location", $text);'],
    'api/panels.php' => [$api, 'htmlspecialchars_decode((string) $data[\'name\'], ENT_QUOTES)', 'containsUnsafeHtmlMarkup($data[\'name\'])'],
];
foreach ($checks as $path => $check) {
    $content = $check[0];
    if (!is_string($content)) {
        fwrite(STDERR, "Missing file: {$path}\n");
        exit(1);
    }
    foreach (array_slice($check, 1) as $needle) {
        if (strpos($content, $needle) === false) {
            fwrite(STDERR, "Contract failed: {$path} missing {$needle}\n");
            exit(1);
        }
    }
}
echo "Panel custom emoji name contract checks passed.\n";
