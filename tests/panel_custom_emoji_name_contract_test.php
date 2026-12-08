<?php
$root = dirname(__DIR__);
$function = file_get_contents($root . '/function.php');
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$api = file_get_contents($root . '/api/panels.php');
$checks = [
    'function.php' => [$function, 'function containsUnsafeHtmlMarkup', '<tg-emoji'],
    'admin.php' => [$admin, "admin_product_panel_select_", "SELECT id, name_panel FROM marzban_panel WHERE id = :id LIMIT 1", "Continue with the exact row selected by callback ID, never by display name.", "admin_product_category_select_", "SELECT id, remark FROM category WHERE id = :id LIMIT 1", "SELECT id, remark FROM category ORDER BY display_order, id"],
    'keyboard.php' => [$keyboard, '$json_list_marzban_panel = json_encode($list_marzban_panel);'],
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
if (strpos($admin, 'stripCustomEmojiTags($storedName)') !== false || strpos($admin, '$inputPanelName === $storedName') !== false) {
    fwrite(STDERR, "Product panel selection must not depend on display-name matching.\n");
    exit(1);
}
echo "Panel custom emoji, ID-based panel selection, and ID-based product category selection contract checks passed.\n";
