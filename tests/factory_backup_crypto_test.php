<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/factory_backup_lib.php';
require_once dirname(__DIR__) . '/panel/factory_bridge_contract.php';

$backupSource = file_get_contents(dirname(__DIR__) . '/panel/factory_backup_lib.php');
if (!is_string($backupSource)
    || substr_count($backupSource, 'yazid_factory_backup_sync_webhook_secret($pdo, $row)') !== 2
    || !str_contains($backupSource, "SET webhook_secret = ? WHERE bot_id = ? AND admin_id = ? AND status = 'paused'")) {
    throw new RuntimeException('Backup restore must synchronize the restored child webhook secret with the paused Factory registry');
}

$ownerRecoverySource = file_get_contents(dirname(__DIR__) . '/panel/factory_backup_lib.php');
if (!is_string($ownerRecoverySource)
    || !str_contains($ownerRecoverySource, 'function yazid_factory_backup_preserve_owner')
    || !str_contains($ownerRecoverySource, 'yazid_factory_issue_web_credentials($freshPdo, $adminId)')
    || !str_contains($ownerRecoverySource, 'بکاپ حساب مدیر مالک را ندارد')) {
    throw new RuntimeException('Backup import/restore/reset must preserve or safely recover the registry owner account');
}

$expiryBackupContract = yazid_bridge_validate_payload([
    'action' => 'backup_create_expiry',
    'bot_id' => '123456789',
    'customer_telegram_id' => '987654321',
]);
if ($expiryBackupContract !== null) {
    throw new RuntimeException('Automatic expiry backup payload was rejected: ' . $expiryBackupContract);
}

$downloadContract = yazid_bridge_validate_payload([
    'action' => 'backup_download',
    'bot_id' => '123456789',
    'customer_telegram_id' => '987654321',
    'backup_id' => str_repeat('a', 32),
]);
if ($downloadContract !== null) {
    throw new RuntimeException('Authenticated backup download payload was rejected: ' . $downloadContract);
}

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


$fixtureRoot = sys_get_temp_dir() . '/yazid-backup-fixture-' . bin2hex(random_bytes(6));
$fixtureRuntime = $fixtureRoot . '/runtime';
$fixtureCopy = $fixtureRoot . '/copy';
$fixtureArchive = $fixtureRoot . '/fixture.tar.gz';
$fixtureExtract = $fixtureRoot . '/extract';
if (!mkdir($fixtureRuntime, 0700, true)) throw new RuntimeException('Unable to create backup fixture');
mkdir($fixtureRuntime . '/lang', 0700);
file_put_contents($fixtureRuntime . '/config.php', "<?php // encrypted with archive\\n");
file_put_contents($fixtureRuntime . '/lang/fa.php', "<?php return ['ok' => true];\\n");
yazid_factory_backup_copy_runtime($fixtureRuntime, $fixtureCopy);
yazid_factory_backup_run(['/usr/bin/tar', '-czf', $fixtureArchive, '-C', $fixtureRoot, 'copy']);
if (!mkdir($fixtureExtract, 0700)) throw new RuntimeException('Unable to create archive extraction fixture');
yazid_factory_backup_run(['/usr/bin/tar', '--no-same-owner', '--no-same-permissions', '-xzf', $fixtureArchive, '-C', $fixtureExtract]);
if (file_get_contents($fixtureExtract . '/copy/config.php') !== file_get_contents($fixtureRuntime . '/config.php')
    || file_get_contents($fixtureExtract . '/copy/lang/fa.php') !== file_get_contents($fixtureRuntime . '/lang/fa.php')) {
    throw new RuntimeException('Runtime archive round trip failed');
}
if (function_exists('symlink')) {
    @symlink('/etc/passwd', $fixtureRuntime . '/unsafe-link');
    try {
        yazid_factory_backup_copy_runtime($fixtureRuntime, $fixtureRoot . '/should-fail');
        throw new RuntimeException('Runtime backup accepted a symbolic link');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Runtime backup accepted a symbolic link') throw $error;
    }
}
yazid_factory_backup_remove_tree($fixtureRoot);

echo "YAZID_FACTORY_BACKUP_CRYPTO_OK\n";
