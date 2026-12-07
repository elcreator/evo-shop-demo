<?php
// The stand classes without the CMS: only their pure parts are unit tested here.
spl_autoload_register(static function (string $class): void {
    $prefix = 'EvoShopDemo\\';
    if (str_starts_with($class, $prefix) && !str_starts_with($class, $prefix . 'Tests\\')) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
