<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/cronbot/jobs.php';

$backupJob = null;
foreach (mirza_cron_jobs() as $job) {
    if (($job['job'] ?? '') === 'backupbot') {
        $backupJob = $job;
        break;
    }
}
if (!is_array($backupJob) || ($backupJob['schedule'] ?? '') !== '0 0 * * *') {
    throw new RuntimeException('YAZID SQL backup must run every night at 00:00.');
}

$source = file_get_contents(dirname(__DIR__) . '/cronbot/secure_backup_lib.php');
$start = strpos($source, 'function yazid_secure_backup_send(');
if ($start === false) throw new RuntimeException('SQL backup sender is missing.');
$sender = substr($source, $start);
foreach (['PharData', 'openssl enc', '-aes-256-cbc', 'RECOVERY-MANIFEST.json', '.tar.gz', '.enc'] as $forbidden) {
    if (str_contains($sender, $forbidden)) {
        throw new RuntimeException('Legacy encrypted archive behavior remains in SQL backup sender: ' . $forbidden);
    }
}
if (!str_contains($sender, 'new CURLFile($sqlPath)')) {
    throw new RuntimeException('Backup sender does not deliver the raw SQL file.');
}


$backupScript = file_get_contents(dirname(__DIR__) . '/cronbot/backupbot.php');
if (!str_contains($backupScript, 'yazid_secure_backup_send_factory_sql_exports()')) {
    throw new RuntimeException('Midnight job does not invoke per-customer Factory SQL backups.');
}
if (!str_contains($source, 'yazid_factory_backup_export_sql')
    || !str_contains($source, "WHERE status IN ('active','paused')")
    || !str_contains($source, "runtimeType !== 'standalone'")
    || !str_contains($source, 'hash_equals((string)(\$export[\'sha256\'] ?? \'\'), hash(\'sha256\', \$sql))')) {
    throw new RuntimeException('Per-customer SQL export, active/paused coverage, or integrity validation is missing.');
}

echo "YAZID_MIDNIGHT_PLAIN_SQL_BACKUP_OK\n";
