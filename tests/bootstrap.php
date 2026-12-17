<?php
/**
 * PHPUnit Bootstrap & Automated Markdown Report Writer
 * Laboratory Equipment Reservation System (LERS)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/LersTestCase.php';

register_shutdown_function(static function (): void {
    LersTestCase::writeMarkdownReport(__DIR__ . '/results/test-cases.md');
});
