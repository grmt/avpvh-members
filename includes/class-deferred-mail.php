<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/** Respond before looking up the submitted address or contacting the mail server. */
final class AVPVH_Deferred_Mail {
    public static function redirect(string $url, string $hook, string $job, callable $deliver): never {
        if (function_exists('fastcgi_finish_request')) {
            wp_safe_redirect($url);
            if (fastcgi_finish_request()) {
                $deliver($job);
                exit;
            }
        } else {
            // Queue only an opaque ID. The expiring job payload stays in a transient.
            self::schedule($hook, $job);
            wp_safe_redirect($url);
            exit;
        }
        self::schedule($hook, $job);
        exit;
    }

    private static function schedule(string $hook, string $job): void {
        if (!wp_schedule_single_event(time(), $hook, [$job])) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure, no address or token
            error_log('AVPVH: could not schedule confirmation mail for ' . $hook);
        }
    }
}
