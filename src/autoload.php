<?php

declare(strict_types=1);

// Autoloader for use without Composer (units started by lode run).
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Seha\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 5)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
