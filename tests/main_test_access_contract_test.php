<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$policy = file_get_contents($root . '/panel/reseller_test_access.php');
$main = file_get_contents($root . '/index.php');
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$config = file_get_contents($root . '/db/tables/config.php');
$userSchema = file_get_contents($root . '/db/tables/user.php');

if (!str_contains($userSchema, 'test_limit_override')) throw new RuntimeException('Per-user lifetime test quota override column is missing.');
foreach (['test_access_mode', 'test_limit_per_user', 'test_access_activated_at', 'test_access_cohort_cutoff_at'] as $key) {
    if (!str_contains($config, "'" . $key . "'")) throw new RuntimeException('Main test access setting missing: ' . $key);
}
if (!str_contains($main, "require_once __DIR__ . '/panel/reseller_test_access.php';")
    || !str_contains($main, 'yazid_reseller_test_access($pdo, $userlimit, $setting, $APIKEY')) {
    throw new RuntimeException('Main bot does not enforce the shared test access policy.');
}
if (str_contains($main, '$limit_usertest = $userlimit[\'limit_usertest\'] - 1')) {
    throw new RuntimeException('Main bot still consumes legacy remaining counters instead of lifetime history.');
}
if (!str_contains($admin, 'yazid_main_test_access_admin_handle')
    || !str_contains($keyboard, 'setTestAccountLimitAll')
    || !str_contains(file_get_contents($root . '/panel/test_access_admin.php'), "\$textbotlang['keyboard']['setTestAccountLimitAll']")) {
    throw new RuntimeException('Main bot Telegram admin test access controls are missing.');
}
foreach (['all', 'new', 'no_history', 'has_history', 'disabled'] as $mode) {
    if (!str_contains($policy, "'" . $mode . "'")) throw new RuntimeException('Test access mode missing: ' . $mode);
}
echo "YAZID_MAIN_TEST_ACCESS_CONTRACT_OK\n";
