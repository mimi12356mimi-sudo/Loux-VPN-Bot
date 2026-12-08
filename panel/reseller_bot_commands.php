<?php
declare(strict_types=1);

/**
 * Public BotFather command menu for YAZID reseller customer bots.
 * Keep this list aligned with the customer-facing buttons in
 * vpnbot/Default/keyboard.php. Admin-only controls must never appear here.
 */
function yazid_reseller_bot_commands(): array
{
    return [
        ['command' => 'start', 'description' => 'شروع و نمایش منوی اصلی'],
        ['command' => 'buy', 'description' => 'خرید اشتراک'],
        ['command' => 'free', 'description' => 'دریافت سرویس تست'],
        ['command' => 'services', 'description' => 'مشاهده سرویس‌های من'],
        ['command' => 'wallet', 'description' => 'حساب کاربری و کیف پول'],
        ['command' => 'support', 'description' => 'ارتباط با پشتیبانی'],
        ['command' => 'store', 'description' => 'ورود به فروشگاه دستی'],
        ['command' => 'orders', 'description' => 'مشاهده سفارش‌های فروشگاه'],
    ];
}
