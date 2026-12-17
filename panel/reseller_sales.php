<?php
// Reseller sales management is intentionally Telegram-only.
// Keep old bookmarks safe while removing the web management screen.
require_once __DIR__ . '/inc/config.php';
require_auth();
header('Location: index.php', true, 302);
exit;
