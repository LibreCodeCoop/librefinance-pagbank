<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Unit tests need only the core's pure banking classes (lib/Domain): point
// LIBREFINANCE_CORE_DIR at a LibreFinance checkout (default: ../librefinance).
require __DIR__ . '/../vendor/autoload.php';

$core = rtrim((string)(getenv('LIBREFINANCE_CORE_DIR') ?: __DIR__ . '/../../librefinance'), '/');
if (!is_dir($core . '/lib/Domain/Banking/Connector')) {
    fwrite(STDERR, "LibreFinance core with the bank connector kit not found at $core\n");
    exit(1);
}
spl_autoload_register(static function (string $class) use ($core): void {
    $prefix = 'OCA\\LibreFinance\\Domain\\';
    if (str_starts_with($class, $prefix)) {
        $file = $core . '/lib/Domain/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
