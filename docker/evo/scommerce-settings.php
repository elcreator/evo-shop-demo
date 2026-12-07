<?php
// Demo settings for sCommerce, applied by entrypoint.sh after `vendor:publish --force` resets
// them: EUR only, and the Virtual type selectable in Commerce > Settings > Available types
// (the gift cards use it).
$file = '/var/www/html/core/custom/config/seiger/settings/sCommerce.php';
$settings = require $file;
$settings['basic']['main_currency'] = 'EUR';
$settings['basic']['available_currencies'] = ['EUR'];
$settings['product']['available_modes'] = array_values(array_unique(array_merge(
    array_map('intval', $settings['product']['available_modes'] ?? []), [0, 6])));
file_put_contents($file, '<?php return ' . var_export($settings, true) . ";\n");
