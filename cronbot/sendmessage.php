<?php
chdir(__DIR__);
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/message_queue.php';
yazid_message_queue_process($pdo, 20);
$textbotlang = languagechange();
if (!is_file('info') || !is_file('users.json')) return;


$userid = json_decode(file_get_contents('users.json'));
if(is_file('info')){
$info = json_decode(file_get_contents('info'),true);
}
$count = 0;
if(count($userid) == 0){
    if(isset($info['id_admin'])){
    deletemessage($info['id_admin'], $info['id_message']);
    sendmessage($info['id_admin'], $textbotlang['Admin']['messageBulk']['done'], null, 'HTML');
    unlink('info');
    unlink('users.json');
    }
    return;
    
}
$count_remein = count($userid);
$textprocces = sprintf($textbotlang['Admin']['messageBulk']['progress'], $count_remein);
$cancelmessage = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['cancelOperation'], 'callback_data' => 'cancel_sendmessage'],
            ],
        ]
    ]);
Editmessagetext($info['id_admin'], $info['id_message'],$textprocces, $cancelmessage);
$keyboardbuy = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['sell'], 'callback_data' => 'buy'],
            ],
        ]
    ]);
$keyboardstart = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['start'], 'callback_data' => 'start'],
            ],
        ]
    ]);
$keyboardusertest = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['userTest'], 'callback_data' => 'usertestbtn'],
            ],
        ]
    ]);
$keyboardhelpbtn = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['help'], 'callback_data' => 'helpbtn'],
            ],
        ]
    ]);
$keyboardaffiliates = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['affiliates'], 'callback_data' => 'affiliatesbtn'],
            ],
        ]
    ]);
$keyboardaddbalance = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['addBalance'], 'callback_data' => 'Add_Balance'],
            ],
        ]
    ]);
for ($i = 0; $i < 20; $i++) {
    if (!isset($userid[0])) {
        break;
    }
    $iduser = $userid[0];
    unset($userid[0]);
    $userid = array_values($userid);
    $chatId = (string) ($iduser->id ?? '');
    if ($chatId === '') {
        continue;
    }

    $method = '';
    $payload = ['chat_id' => $chatId];
    if (($info['type'] ?? '') === 'unpinmessage') {
        $method = 'unpinAllChatMessages';
    } elseif (in_array(($info['type'] ?? ''), ['sendmessage', 'xdaynotmessage'], true)) {
        $method = 'sendMessage';
        $payload['text'] = (string) ($info['message'] ?? '');
        $payload['parse_mode'] = 'HTML';
        $buttonType = (string) ($info['btnmessage'] ?? 'none');
        $keyboardMap = [
            'buy' => $keyboardbuy,
            'start' => $keyboardstart,
            'usertestbtn' => $keyboardusertest,
            'helpbtn' => $keyboardhelpbtn,
            'affiliatesbtn' => $keyboardaffiliates,
            'addbalance' => $keyboardaddbalance,
        ];
        if (isset($keyboardMap[$buttonType])) {
            $payload['reply_markup'] = $keyboardMap[$buttonType];
        }
        if (($info['pingmessage'] ?? 'no') === 'yes') {
            $payload['_pin_after'] = true;
        }
    } elseif (($info['type'] ?? '') === 'forwardmessage') {
        $method = 'forwardMessage';
        $payload['from_chat_id'] = (string) $info['id_admin'];
        $payload['message_id'] = (int) $info['message'];
        if (($info['pingmessage'] ?? 'no') === 'yes') {
            $payload['_pin_after'] = true;
        }
    }

    if ($method === '') {
        $userid[] = $iduser;
        continue;
    }
    try {
        $batchKey = hash('sha256', implode('|', [
            'bulk-v1',
            (string) ($info['id_admin'] ?? ''),
            (string) ($info['id_message'] ?? ''),
            (string) ($info['type'] ?? ''),
        ]));
        $dedupe = hash('sha256', $batchKey . '|' . $chatId);
        yazid_message_queue_enqueue($pdo, $chatId, $method, $payload, $dedupe, $batchKey);
    } catch (Throwable $e) {
        error_log('[YAZID message queue] enqueue failed for ' . $chatId . ': ' . $e->getMessage());
        $userid[] = $iduser;
    }
}

file_put_contents('users.json', json_encode(array_values($userid), true));
