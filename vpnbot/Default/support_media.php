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
