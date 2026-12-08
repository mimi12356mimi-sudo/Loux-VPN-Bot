<?php
$root = dirname(__DIR__);
$helper = file_get_contents($root . '/vpnbot/Default/support_media.php');
$user = file_get_contents($root . '/vpnbot/Default/index.php');
$admin = file_get_contents($root . '/vpnbot/Default/admin.php');
$table = file_get_contents($root . '/db/tables/support_message.php');
$migration = file_get_contents($root . '/db/migrations/019_support_message_media.php');
$checks = [
    'media type coverage' => is_string($helper) && strpos($helper, "'video_note'") !== false && strpos($helper, "'animation'") !== false && strpos($helper, "'location'") !== false,
    'Telegram native copy' => is_string($helper) && strpos($helper, "telegram('copyMessage'") !== false && strpos($helper, "telegram('copyMessages'") !== false,
    'user to support media' => is_string($user) && strpos($user, 'source_payload') !== false && strpos($user, 'yazidSupportCopyMessage') !== false,
    'admin to user media and album' => is_string($admin) && strpos($admin, 'reply_payload') !== false && strpos($admin, 'yazidSupportCopyMessage') !== false && strpos($admin, 'yazidSupportCopyMessages') !== false && strpos($admin, '/done') !== false,
    'album grouping' => is_string($user) && strpos($user, 'media_group_id = ?') !== false && strpos($user, "'[آلبوم رسانه‌ای - '") !== false,
    'fresh schema columns' => is_string($table) && strpos($table, 'source_payload LONGTEXT NULL') !== false && strpos($table, 'reply_payload LONGTEXT NULL') !== false && strpos($table, 'media_group_id VARCHAR(128) NULL') !== false,
    'existing schema migration' => is_string($migration) && strpos($migration, "addColumn('support_message', 'media_group_id'") !== false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) { fwrite(STDERR, "Support media contract failed: {$name}\n"); exit(1); }
}
$GLOBALS['yazid_support_test_telegram_call'] = null;
function telegram($method, $datas = [], $botToken = null) {
    $GLOBALS['yazid_support_test_telegram_call'] = [$method, $datas, $botToken];
    return ['ok' => true, 'result' => ['message_id' => 999]];
}
require_once $root . '/vpnbot/Default/support_media.php';
if (yazidSupportMessageType(['photo' => [['file_id' => 'file']]]) !== 'photo'
    || yazidSupportMessageType(['voice' => ['file_id' => 'voice']]) !== 'voice'
    || yazidSupportMessageSummary(['video_note' => ['file_id' => 'note']]) !== '[ویدئوی گرد]') {
    throw new RuntimeException('Support media type detection or summary failed');
}
$copyResult = yazidSupportCopyMessage('100', '200', 42, ['message_thread_id' => 7]);
$copyCall = $GLOBALS['yazid_support_test_telegram_call'];
if (empty($copyResult['ok']) || ($copyCall[0] ?? '') !== 'copyMessage'
    || ($copyCall[1]['chat_id'] ?? '') !== '100' || ($copyCall[1]['from_chat_id'] ?? '') !== '200'
    || (int)($copyCall[1]['message_id'] ?? 0) !== 42 || (int)($copyCall[1]['message_thread_id'] ?? 0) !== 7) {
    throw new RuntimeException('Support media copy did not preserve Telegram arguments');
}
$albumResult = yazidSupportCopyMessages('100', '200', [42, 43, 43, 0]);
$albumCall = $GLOBALS['yazid_support_test_telegram_call'];
$albumIds = json_decode((string)($albumCall[1]['message_ids'] ?? ''), true);
if (empty($albumResult['ok']) || ($albumCall[0] ?? '') !== 'copyMessages' || $albumIds !== [42, 43]) {
    throw new RuntimeException('Support album copy did not deduplicate and preserve message IDs');
}
echo "Two-way Telegram support media contract checks passed.\n";
