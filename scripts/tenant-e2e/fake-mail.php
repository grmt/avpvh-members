<?php
/**
 * Test only (scripts/tenant-e2e): keeps every mail in the option
 * e2e_mails instead of sending it, so run.sh can follow links in them.
 */
add_filter('pre_wp_mail', static function ($short_circuit, array $atts) {
    $mails = get_option('e2e_mails', []);
    $mails[] = ['to' => (array) $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message']];
    update_option('e2e_mails', $mails, false);
    return true;
}, 10, 2);
