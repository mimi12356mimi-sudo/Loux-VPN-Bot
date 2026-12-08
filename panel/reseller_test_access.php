<?php
declare(strict_types=1);

/**
 * Lifetime test quota for one reseller tenant. Successful test invoices are
 * retained as history; failed creation attempts do not consume quota.
 */
function yazid_reseller_test_usage(PDO $pdo, string $userId, string $botToken, ?int $before = null, string $testProductName = 'سرویس تست', bool $allowNullBotToken = false): int
{
    $tenantFilter = $allowNullBotToken ? '(bottype = ? OR bottype IS NULL)' : 'bottype = ?';
    $sql = "SELECT COUNT(*) FROM invoice
            WHERE id_user = ? AND {$tenantFilter} AND (is_test = 1 OR name_product = ?)
              AND (Status IS NULL OR Status NOT IN ('Unsuccessful', 'failed', 'cancelled'))";
    $params = [$userId, $botToken, $testProductName];
    if ($before !== null && $before > 0) {
        $sql .= " AND CAST(time_sell AS UNSIGNED) < ?";
        $params[] = $before;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Access modes:
 * all        - all current and future users
 * new        - users registered after policy activation
 * no_history - users with no successful test before cohort cutoff
 * has_history- users with at least one successful test before cohort cutoff
 * disabled   - no one
 */
function yazid_reseller_test_access(PDO $pdo, array $user, array $settings, string $botToken, int $fallbackLimit = 1, string $testProductName = 'سرویس تست', bool $allowNullBotToken = false): array
{
    $mode = (string) ($settings['test_access_mode'] ?? 'all');
    if (!in_array($mode, ['all', 'new', 'no_history', 'has_history', 'disabled'], true)) {
        $mode = 'all';
    }
    $userOverride = $user['test_limit_override'] ?? null;
    $limit = max(0, (int) (($userOverride !== null && $userOverride !== '') ? $userOverride : ($settings['test_limit_per_user'] ?? $fallbackLimit)));
    $userId = (string) ($user['id'] ?? '');
    $used = $userId !== '' ? yazid_reseller_test_usage($pdo, $userId, $botToken, null, $testProductName, $allowNullBotToken) : 0;
    $eligible = true;
    $reason = '';

    if ($mode === 'disabled') {
        $eligible = false;
        $reason = 'disabled';
    } elseif ($mode === 'new') {
        $activatedAt = (int) ($settings['test_access_activated_at'] ?? 0);
        $registeredAt = (int) ($user['register'] ?? 0);
        $eligible = $activatedAt > 0 && $registeredAt >= $activatedAt;
        if (!$eligible) $reason = 'not_new';
    } elseif ($mode === 'no_history' || $mode === 'has_history') {
        $cutoff = (int) ($settings['test_access_cohort_cutoff_at'] ?? 0);
        $priorUsage = $cutoff > 0 && $userId !== ''
            ? yazid_reseller_test_usage($pdo, $userId, $botToken, $cutoff, $testProductName, $allowNullBotToken)
            : 0;
        $eligible = $mode === 'no_history' ? $priorUsage === 0 : $priorUsage > 0;
        if (!$eligible) $reason = $mode === 'no_history' ? 'has_prior_history' : 'no_prior_history';
    }

    if ($eligible && $used >= $limit) {
        $eligible = false;
        $reason = 'quota_exhausted';
    }

    return [
        'allowed' => $eligible,
        'mode' => $mode,
        'used' => $used,
        'limit' => $limit,
        'remaining' => max(0, $limit - $used),
        'reason' => $reason,
    ];
}
