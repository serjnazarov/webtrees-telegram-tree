<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree;

// webtrees 1.x / 2.0 defined WT_MODULES_DIR. This module requires 2.2+.
if (defined('WT_MODULES_DIR')) {
    return;
}

require_once __DIR__ . '/autoload.php';

return new TelegramTree();
