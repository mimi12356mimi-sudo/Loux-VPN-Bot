<?php

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('product')) {
        return;
    }
    if (!$schema->hasColumn('product', 'limit_ip')) {
        $schema->addColumn('product', 'limit_ip', '0', 'INT NOT NULL DEFAULT 0');
    }
    if (!$schema->hasColumn('product', 'limit_hwid')) {
        $schema->addColumn('product', 'limit_hwid', '0', 'INT NOT NULL DEFAULT 0');
    }
    $pdo->exec("UPDATE product SET limit_ip = 0 WHERE limit_ip IS NULL OR limit_ip < 0");
    $pdo->exec("UPDATE product SET limit_hwid = 0 WHERE limit_hwid IS NULL OR limit_hwid < 0");
};
