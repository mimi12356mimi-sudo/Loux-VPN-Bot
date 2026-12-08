<?php
$root=dirname(__DIR__);
$helper=file_get_contents($root.'/vpnbot/Default/support_media.php');
$user=file_get_contents($root.'/vpnbot/Default/index.php');
$admin=file_get_contents($root.'/vpnbot/Default/admin.php');
$table=file_get_contents($root.'/db/tables/support_message.php');
$checks=[
'media type coverage'=>is_string($helper)&&strpos($helper,"'video_note'")!==false&&strpos($helper,"'animation'")!==false&&strpos($helper,"'location'")!==false,
'Telegram native copy'=>is_string($helper)&&strpos($helper,"telegram('copyMessage'")!==false,
'user to support media'=>is_string($user)&&strpos($user,'source_payload')!==false&&strpos($user,'yazidSupportCopyMessage')!==false,
'admin to user media'=>is_string($admin)&&strpos($admin,'reply_payload')!==false&&strpos($admin,'yazidSupportCopyMessage')!==false,
'album grouping'=>is_string($user)&&strpos($user,'media_group_id = ?')!==false&&strpos($user,'media_group')!==false,
'backward compatible columns'=>is_string($table)&&strpos($table,'source_payload LONGTEXT NULL')!==false&&strpos($table,'reply_payload LONGTEXT NULL')!==false&&strpos($table,'media_group_id VARCHAR(128) NULL')!==false,
'album grouping'=>is_string($user)&&strpos($user,'media_group_id = ?')!==false&&strpos($user,"'[آلبوم رسانه‌ای - '")!==false,
];
foreach($checks as $name=>$ok){if(!$ok){fwrite(STDERR,"Support media contract failed: {$name}\n");exit(1);}}
echo "Two-way Telegram support media contract checks passed.\n";
