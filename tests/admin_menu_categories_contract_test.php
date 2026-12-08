<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$keyboard = file_get_contents($root . '/keyboard.php');
$admin = file_get_contents($root . '/admin.php');
$lang = file_get_contents($root . '/lang/fa.php');

$categories = [
    'adminMenuReports',
    'adminMenuPanels',
    'adminMenuUsers',
    'adminMenuFinance',
    'adminMenuSettings',
    'adminMenuSupport',
    'adminMenuTools',
];
foreach ($categories as $key) {
    if (!str_contains($lang, "'{$key}' =>")
        || !str_contains($keyboard, "\$textbotlang['keyboard']['{$key}']")
        || !str_contains($admin, "\$textbotlang['keyboard']['{$key}']")) {
        fwrite(STDERR, "Admin category is missing a label, keyboard, or route: {$key}\n");
        exit(1);
    }
}

$requiredSubmenuActions = [
    'reports' => [
        "\$textbotlang['Admin']['Status']['btn']",
        "\$textbotlang['keyboard']['cronStatus']",
        "\$textbotlang['keyboard']['botReports']",
        "\$textbotlang['users']['aboutButton']",
    ],
    'panels' => [
        "\$textbotlang['Admin']['btnKeyboard']['managementPanel']",
        "\$textbotlang['Admin']['btnKeyboard']['addPanel']",
        "\$textbotlang['keyboard']['shopSettings']",
        "\$textbotlang['keyboard']['quickSetTimePrice']",
        "\$textbotlang['keyboard']['quickSetVolumePrice']",
    ],
    'users' => [
        "\$textbotlang['Admin']['btnKeyboard']['manageUser']",
        "\$textbotlang['keyboard']['adminSection']",
    ],
    'finance' => [
        "\$textbotlang['keyboard']['financial']",
        "\$textbotlang['keyboard']['pendingReceipts']",
    ],
    'settings' => [
        "\$textbotlang['keyboard']['generalSettings']",
    ],
    'support' => [
        "\$textbotlang['keyboard']['supportSection']",
        "\$textbotlang['keyboard']['educationSection']",
        "\$textbotlang['bottext']['open_button']",
    ],
    'tools' => [
        "\$textbotlang['keyboard']['activateWebPanel']",
        "\$textbotlang['keyboard']['optimizeBot']",
        "\$textbotlang['keyboard']['setBotCommands']",
        "\$textbotlang['keyboard']['reWebhookAgentBots']",
    ],
];
$menuVariables = [
    'reports' => '$adminMenuReportsKeyboard',
    'panels' => '$adminMenuPanelsKeyboard',
    'users' => '$adminMenuUsersKeyboard',
    'finance' => '$adminMenuFinanceKeyboard',
    'settings' => '$adminMenuSettingsKeyboard',
    'tools' => '$adminMenuToolsKeyboard',
    'support' => '$adminMenuSupportKeyboard',
];
$menuOrder = array_values($menuVariables);
foreach ($requiredSubmenuActions as $category => $actions) {
    $start = strpos($keyboard, $menuVariables[$category] . ' =');
    if ($start === false) {
        fwrite(STDERR, "Admin submenu definition missing: {$category}\n");
        exit(1);
    }
    $nextIndex = array_search($menuVariables[$category], $menuOrder, true) + 1;
    $end = isset($menuOrder[$nextIndex]) ? strpos($keyboard, $menuOrder[$nextIndex] . ' =', $start + 1) : strpos($keyboard, "\n}", $start + 1);
    $section = substr($keyboard, $start, $end === false ? null : $end - $start);
    foreach ($actions as $action) {
        if (!str_contains($section, $action)) {
            fwrite(STDERR, "Admin action was not placed in {$category}: {$action}\n");
            exit(1);
        }
    }
}

if (!str_contains($keyboard, "\$textbotlang['Admin']['backAdminBtn']"))
    exit(1);
if (!str_contains($admin, '$backmenu_register(["addchannelid"], $adminMenuReportsKeyboard);') || !str_contains($admin, 'if ($adminrulecheck[\'rule\'] == "administrator")'))
    exit(1);
if (!str_contains($admin, "sendmessage(\$from_id, \$textbotlang['Admin']['Channel']['setChannelReport'], \$adminMenuReportsKeyboard"))
    exit(1);

// Seller and support-role keyboards remain separately permission-scoped.
if (!str_contains($keyboard, "if (\$adminrulecheck['rule'] == \"Seller\")")
    || !str_contains($keyboard, "if (\$adminrulecheck['rule'] == \"support\")")) {
    fwrite(STDERR, "Limited-role admin keyboards changed unexpectedly.\n");
    exit(1);
}

echo "YAZID_ADMIN_MENU_CATEGORIES_OK\n";
