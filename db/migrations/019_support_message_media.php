<?php
declare(strict_types=1);

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('support_message')) return;
    $schema->addColumn('support_message', 'source_payload', null, 'LONGTEXT NULL');
    $schema->addColumn('support_message', 'reply_payload', null, 'LONGTEXT NULL');
    $schema->addColumn('support_message', 'media_group_id', null, 'VARCHAR(128) NULL');
};
