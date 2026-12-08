<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/reseller_bot_commands.php';

$commands = yazid_reseller_bot_commands();
$names = array_column($commands, 'command');
$expected = ['start', 'buy', 'free', 'services', 'wallet', 'support', 'store', 'orders'];
if ($names !== $expected) {
    throw new RuntimeException('Reseller command menu must match the customer-facing bot actions.');
}
foreach ($commands as $command) {
    if (!isset($command['description']) || trim($command['description']) === '') {
        throw new RuntimeException('Every reseller command needs a customer-readable description.');
    }
}
foreach (['admin', 'panel', 'settings', 'manage', 'agent'] as $forbidden) {
    if (in_array($forbidden, $names, true)) {
        throw new RuntimeException('An admin-only command leaked into the reseller customer menu: ' . $forbidden);
    }
}
echo "YAZID_RESELLER_COMMAND_MENU_OK\n";
