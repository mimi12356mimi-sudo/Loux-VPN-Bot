<?php
declare(strict_types=1);

function yazid_main_test_access_admin_handle(int $adminId, string $text, string $callbackData, int $messageId, array $update, array $user, string $keyboardAdmin): bool
{
    global $textbotlang;
    $stepName = (string) ($user['step'] ?? '');
    $settings = config_all('setting');
    $modes = [
        'all' => 'همه کاربران (قدیمی و جدید)',
        'new' => 'فقط کاربران ثبت‌نام‌شده بعد از فعال‌سازی',
        'no_history' => 'کاربران بدون سابقه تست قبل از فعال‌سازی',
        'has_history' => 'کاربران دارای سابقه تست قبل از فعال‌سازی',
        'disabled' => 'سرویس تست غیرفعال',
    ];
    $mode = (string) ($settings['test_access_mode'] ?? 'all');
    if (!isset($modes[$mode])) $mode = 'all';
    $limit = max(0, (int) ($settings['test_limit_per_user'] ?? $settings['limit_usertest_all'] ?? 1));
    $menu = static function () use ($modes, $mode, $limit): array {
        $rows = [];
        foreach ($modes as $key => $label) {
            $rows[] = [['text' => (($mode === $key) ? '✅ ' : '') . $label, 'callback_data' => 'main_test_mode_' . $key]];
        }
        $rows[] = [['text' => '🔢 سقف تست هر کاربر: ' . $limit, 'callback_data' => 'main_test_limit']];
        return ['inline_keyboard' => $rows];
    };
    $show = static function () use ($adminId, $messageId, $callbackData, $update, $modes, $mode, $limit, $menu): void {
        $body = "🧪 <b>محدودیت سرویس تست</b>\n\nحالت فعلی: " . $modes[$mode]
            . "\nسقف تست هر کاربر: <b>{$limit}</b> بار\n\nسوابق موفق تست همین ربات محاسبه می‌شود؛ تغییر حالت یا سقف، تست‌های قبلی را پاک نمی‌کند.";
        if ($callbackData !== '' && !empty($update['callback_query']['id'])) {
            telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]);
            Editmessagetext($adminId, $messageId, $body, json_encode($menu(), JSON_UNESCAPED_UNICODE), 'HTML');
        } else {
            sendmessage($adminId, $body, json_encode($menu(), JSON_UNESCAPED_UNICODE), 'HTML');
        }
    };

    if ($text === ($textbotlang['keyboard']['setTestAccountLimitAll'] ?? '') || $text === '🧪 محدودیت سرویس تست' || $callbackData === 'main_test_access') {
        step('home', $adminId);
        $show();
        return true;
    }
    if (preg_match('/^main_test_mode_(all|new|no_history|has_history|disabled)$/', $callbackData, $match)) {
        $newMode = $match[1];
        config_set('setting', 'test_access_mode', $newMode);
        if ($newMode === 'new') config_set('setting', 'test_access_activated_at', (string) time());
        if (in_array($newMode, ['no_history', 'has_history'], true)
            && (int) config_get('setting', 'test_access_cohort_cutoff_at', 0) <= 0) {
            config_set('setting', 'test_access_cohort_cutoff_at', (string) time());
        }
        telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'] ?? '', 'text' => 'حالت دسترسی ذخیره شد.']);
        $currentLimitValue = config_get('setting', 'test_limit_per_user');
        if ($currentLimitValue === null || $currentLimitValue === '') $currentLimitValue = config_get('setting', 'limit_usertest_all', 1);
        $currentLimit = max(0, (int) $currentLimitValue);
        $rows = [];
        foreach ($modes as $key => $label) {
            $rows[] = [['text' => (($newMode === $key) ? '✅ ' : '') . $label, 'callback_data' => 'main_test_mode_' . $key]];
        }
        $rows[] = [['text' => '🔢 سقف تست هر کاربر: ' . $currentLimit, 'callback_data' => 'main_test_limit']];
        $body = "🧪 <b>محدودیت سرویس تست</b>\\n\\nحالت فعلی: " . $modes[$newMode]
            . "\\nسقف تست هر کاربر: <b>{$currentLimit}</b> بار\\n\\nسوابق موفق تست همین ربات محاسبه می‌شود؛ تست‌های قبلی پاک نمی‌شوند.";
        Editmessagetext($adminId, $messageId, $body, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE), 'HTML');
        return true;
    }
    if ($callbackData === 'main_test_limit') {
        step('main_test_limit_value', $adminId);
        sendmessage($adminId, '🔢 تعداد کل دفعات مجاز تست برای هر کاربر را به عدد بفرست (۰ تا ۱۰۰۰۰). سوابق قبلی پاک نمی‌شود.', $keyboardAdmin, 'HTML');
        return true;
    }
    if ($stepName === 'main_test_limit_value') {
        $value = trim($text);
        if (!ctype_digit($value) || (int) $value > 10000) {
            sendmessage($adminId, '❌ فقط عددی بین ۰ تا ۱۰۰۰۰ بفرست.', $keyboardAdmin, 'HTML');
            return true;
        }
        config_set('setting', 'test_limit_per_user', (string) (int) $value);
        step('home', $adminId);
        update('user', 'Processing_value', '0', 'id', $adminId);
        sendmessage($adminId, '✅ سقف تست هر کاربر ذخیره شد؛ تعداد تست‌های موفق قبلی همچنان محاسبه می‌شود.', $keyboardAdmin, 'HTML');
        return true;
    }
    return false;
}
