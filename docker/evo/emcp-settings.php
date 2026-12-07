<?php
// Demo settings for eMCP, applied by entrypoint.sh after its config is published: write tools for
// tokens with the mcp:write scope, destructive tools for tokens with mcp:destructive.
$file = '/var/www/html/core/custom/config/cms/settings/eMCP.php';
$settings = is_file($file) ? require $file : [];
if (!isset($settings['security'])) {
    fwrite(STDERR, "eMCP settings were not published\n");
    exit(1);
}
$settings['security']['enable_write_tools'] = true;
$settings['security']['enable_destructive_tools'] = true;
file_put_contents($file, '<?php return ' . var_export($settings, true) . ";\n");
