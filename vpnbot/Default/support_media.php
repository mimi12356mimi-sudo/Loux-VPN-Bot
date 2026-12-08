<?php
/** Two-way Telegram support media helpers; Telegram copies media server-side. */
function yazidSupportMessageType(array $message): string {
 foreach (['text','photo','video','document','audio','voice','video_note','animation','sticker','contact','location','venue'] as $type) if (array_key_exists($type,$message)) return $type;
 return '';
}
function yazidSupportMessageSummary(array $message): string {
 $type=yazidSupportMessageType($message); $value=(string)($message['text']??$message['caption']??'');
 if ($value!=='') return mb_substr($value,0,3500,'UTF-8');
 $labels=['photo'=>'[تصویر]','video'=>'[ویدئو]','document'=>'[فایل]','audio'=>'[صوت]','voice'=>'[پیام صوتی]','video_note'=>'[ویدئوی گرد]','animation'=>'[گیف]','sticker'=>'[استیکر]','contact'=>'[مخاطب]','location'=>'[موقعیت مکانی]','venue'=>'[مکان]'];
 return $labels[$type]??'[پیام پشتیبانی]';
}
function yazidSupportEncodePayload(array $message): string {
 $json=json_encode($message,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); return $json===false?'{}':$json;
}
function yazidSupportCopyMessage($toChatId,$fromChatId,int $messageId,array $extra=[]): array {
 if (!function_exists('telegram')||$messageId<1||trim((string)$toChatId)===''||trim((string)$fromChatId)==='') return ['ok'=>false,'description'=>'Invalid support copy message arguments'];
 return telegram('copyMessage',array_merge(['chat_id'=>$toChatId,'from_chat_id'=>$fromChatId,'message_id'=>$messageId],$extra));
}


function yazidSupportEnsureSchema(PDO $pdo): bool
{
    static $done = false;
    if ($done) return true;
    $columns = [
        'source_payload' => 'LONGTEXT NULL',
        'reply_payload' => 'LONGTEXT NULL',
        'media_group_id' => 'VARCHAR(128) NULL',
    ];
    foreach ($columns as $name => $definition) {
        try {
            $check = $pdo->query("SHOW COLUMNS FROM `support_message` LIKE " . $pdo->quote($name));
            if ($check && $check->fetch(PDO::FETCH_ASSOC)) continue;
            $pdo->exec("ALTER TABLE `support_message` ADD COLUMN `{$name}` {$definition}");
        } catch (Throwable $e) {
            // A concurrent webhook may have added the same column. Recheck
            // before treating this as a real schema-upgrade failure.
            try {
                $check = $pdo->query("SHOW COLUMNS FROM `support_message` LIKE " . $pdo->quote($name));
                if (!$check || !$check->fetch(PDO::FETCH_ASSOC)) {
                    error_log('[YAZID support schema] ' . $e->getMessage());
                    return false;
                }
            } catch (Throwable $verifyError) {
                error_log('[YAZID support schema verify] ' . $verifyError->getMessage());
                return false;
            }
        }
    }
    $done = true;
    return true;
}

function yazidSupportCopyMessages($toChatId, $fromChatId, array $messageIds): array
{
    $messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds), static fn($id) => $id > 0)));
    if (!function_exists('telegram') || !$messageIds || trim((string)$toChatId) === '' || trim((string)$fromChatId) === '') {
        return ['ok' => false, 'description' => 'Invalid support album copy arguments'];
    }
    return telegram('copyMessages', [
        'chat_id' => $toChatId,
        'from_chat_id' => $fromChatId,
        'message_ids' => json_encode($messageIds),
    ]);
}
