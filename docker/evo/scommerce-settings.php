<?php
// Demo settings for sCommerce, applied by entrypoint.sh after `vendor:publish --force` resets
// them: EUR only, the Virtual type selectable in Commerce > Settings > Available types (the gift
// cards use it), order numbers HOME-1001, HOME-1002, ... (order id + 1000, with a prefix), and a
// higher storefront order limit for the stand's own walks. Also sSeo: no canonical redirects on
// package routes whose paths carry case-sensitive tokens.
$file = '/var/www/html/core/custom/config/seiger/settings/sCommerce.php';
$settings = require $file;
$settings['basic']['main_currency'] = 'EUR';
$settings['basic']['available_currencies'] = ['EUR'];
$settings['product']['available_modes'] = array_values(array_unique(array_merge(
    array_map('intval', $settings['product']['available_modes'] ?? []), [0, 6])));
$settings['orders']['reference']['start_default'] = 1001;
$settings['orders']['reference']['prefix_default'] = 'HOME-';
// The seed and bin/demo.sh verify place their orders from one container address (default 10 per 10 minutes).
$settings['orders']['rate_limit'] = 100;
file_put_contents($file, '<?php return ' . var_export($settings, true) . ";\n");

// sSeo lowercases every path with a capital letter (301), which breaks aVoucher's signed gift card
// links (/avoucher/codes/<token>) and makes aSocialAuth's sign-in link redirect first.
$file = '/var/www/html/core/custom/config/seiger/settings/sSeo.php';
if (is_file($file)) {
    $seo = require $file;
    $seo['redirect_skip_prefixes'] = array_values(array_unique(array_merge((array) ($seo['redirect_skip_prefixes'] ?? []), ['avoucher', 'asocialauth'])));
    file_put_contents($file, '<?php return ' . var_export($seo, true) . ";\n");
}
