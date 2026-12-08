<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/reseller_test_access.php';

$source = file_get_contents(dirname(__DIR__) . '/panel/reseller_test_access.php');
foreach (['all', 'new', 'no_history', 'has_history', 'disabled'] as $mode) {
    if (!str_contains($source, "'{$mode}'")) {
        throw new RuntimeException('Missing reseller test access mode: ' . $mode);
    }
}
foreach (["bottype = ?", "name_product = 'سرویس تست'", "'Unsuccessful'", 'test_access_activated_at', 'test_access_cohort_cutoff_at'] as $required) {
    if (!str_contains($source, $required)) {
        throw new RuntimeException('Reseller test access must preserve tenant-scoped lifetime history: ' . $required);
    }
}
if (!function_exists('yazid_reseller_test_access') || !function_exists('yazid_reseller_test_usage')) {
    throw new RuntimeException('Reseller test access helpers are missing.');
}
echo "YAZID_RESELLER_TEST_ACCESS_OK\n";
