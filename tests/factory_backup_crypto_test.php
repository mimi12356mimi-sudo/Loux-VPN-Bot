<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/factory_backup_lib.php';

$key = 'factory-backup-ci-secret';
$payload = random_bytes(4096) . "YAZID BACKUP\n";
$encrypted = yazid_factory_backup_encrypt($payload, $key);
if (!str_starts_with($encrypted, 'YAZIDBKP1')) {
    throw new RuntimeException('Backup envelope magic is missing');
}
if (yazid_factory_backup_decrypt($encrypted, $key) !== $payload) {
    throw new RuntimeException('AES-256-GCM backup round trip failed');
}
try {
    yazid_factory_backup_decrypt($encrypted, 'different-secret');
    throw new RuntimeException('Backup decryption accepted a wrong key');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Backup decryption accepted a wrong key') throw $error;
}
$tampered = $encrypted;
$tampered[25] = chr(ord($tampered[25]) ^ 1);
try {
    yazid_factory_backup_decrypt($tampered, $key);
    throw new RuntimeException('Backup decryption accepted a modified authentication tag');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Backup decryption accepted a modified authentication tag') throw $error;
}
try {
    yazid_factory_backup_decrypt('not-a-backup', $key);
    throw new RuntimeException('Backup decryption accepted a malformed envelope');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Backup decryption accepted a malformed envelope') throw $error;
}

echo "YAZID_FACTORY_BACKUP_CRYPTO_OK\n";
