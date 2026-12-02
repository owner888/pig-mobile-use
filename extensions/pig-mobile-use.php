<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\ExtensionApi;
use PigMobileUse\Extension;

spl_autoload_register(static function (string $class): void {
    $prefix = 'PigMobileUse\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

return static function (ExtensionApi $pig): void {
    Extension::register($pig);
};
