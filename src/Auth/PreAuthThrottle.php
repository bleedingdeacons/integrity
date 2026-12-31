<?php

declare(strict_types=1);

namespace Integrity\Auth;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pre-authentication throttle.
 *
 * {@see RateLimiter} is keyed on an API key id, so it can only act on a
 * request that has already authenticated. That left the expensive half of
 * authentication — ApiKeyManager::validateKey(), which runs a deliberately
 * fixed eight Argon2id verifies at memory_cost 65536 — reachable by anyone,
 * unthrottled, with no credential at all.
 *
 * This throttle covers the gap: it counts *failed* authentication attempts
 * per client IP in a fixed window and refuses further ones once the budget
 * is spent, before validateKey() is called. A caller holding a working key
 * never accumulates a count and pays only one transient read.
 *
 * Deliberately transient-backed rather than a fourth table. The plugin has
 * no version-gated migration mechanism — its schema is created once in the
 * activation hook — so a new table would not appear on already-activated
 * installs, which is exactly where this needs to work. Transients are also
 * the cheaper store: with a persistent object cache configured the whole
 * check stays in memory and never touches the database.
 *
 * The counter keys on AuditLogger::getClientIp(), which only honours
 * proxy headers from configured trusted proxies, so the bucket cannot be
 * scattered by forging X-Forwarded-For.
 */
class PreAuthThrottle
{
    /**
     * Length of the counting window, in seconds.
     *
     * Shorter than RateLimiter's hour: this budget exists to make a flood
     * expensive, not to meter legitimate use, and a caller locked out by a
     * misconfigured key should recover without waiting an hour.
     */
    private const WINDOW_SECONDS = 900;

    /**
     * Failed attempts permitted per IP per window.
     *
     * Generous against an integration that deploys a stale key and retries,
     * tight enough that the Argon2id work an unauthenticated caller can
     * command is bounded at MAX_FAILURES per window rather than unbounded.
     */
    private const MAX_FAILURES = 20;

    private const TRANSIENT_PREFIX = 'integrity_preauth_';

    /**
     * Whether this client has already spent its failure budget.
     *
     * Read-only: a request that goes on to authenticate successfully costs
     * nothing but this lookup.
     *
     * @param string $clientIp The client IP, from AuditLogger::getClientIp()
     * @return bool Whether the request should be refused before validation
     */
    public function isBlocked(string $clientIp): bool
    {
        return $this->count($clientIp) >= self::MAX_FAILURES;
    }

    /**
     * Record a failed authentication attempt against this client.
     *
     * Called only on the failure paths, so the budget measures exactly what
     * it is meant to bound.
     *
     * @param string $clientIp The client IP, from AuditLogger::getClientIp()
     */
    public function penalise(string $clientIp): void
    {
        $key = $this->transientKey($clientIp);

        // The key embeds the window index, so it is only ever written
        // within the window it counts and expires on its own afterwards.
        // Every failure is counted, however many arrive together; attempts
        // already past isBlocked() when the budget runs out still finish.
        $this->hit($key, self::WINDOW_SECONDS + 60);
    }

    /**
     * Add one to a counter and return the new count, in a single step.
     *
     * Reading a transient and writing it back loses counts: requests that
     * arrive together all read the same number. Here the object cache, or
     * without one the database, does the adding. It is still an ordinary
     * transient: get_transient() reads it, and WordPress clears it away.
     *
     * Returns 0, which refuses nobody, when the count could not be stored.
     */
    private function hit(string $bucket, int $ttl): int
    {
        if (wp_using_ext_object_cache()) {
            wp_cache_add($bucket, 0, 'transient', $ttl);
            return (int) wp_cache_incr($bucket, 1, 'transient');
        }

        global $wpdb;

        $option = '_transient_' . $bucket;
        $rows = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
            ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)",
            $option
        ));

        // What this request read before is out of date.
        wp_cache_delete($option, 'options');
        $missing = wp_cache_get('notoptions', 'options');
        if (is_array($missing) && isset($missing[$option])) {
            unset($missing[$option]);
            wp_cache_set('notoptions', $missing, 'options');
        }

        // One row: this call created the counter. Two: it added to it.
        if ($rows === 1) {
            add_option('_transient_timeout_' . $bucket, (string) (time() + $ttl), '', false);
            return 1;
        }

        return $rows === false ? 0 : (int) $wpdb->insert_id;
    }

    /**
     * Seconds until the current window closes, for a Retry-After header.
     */
    public function retryAfter(): int
    {
        return self::WINDOW_SECONDS - (time() % self::WINDOW_SECONDS);
    }

    /**
     * Failures recorded for this client in the current window.
     */
    private function count(string $clientIp): int
    {
        $value = get_transient($this->transientKey($clientIp));

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Transient key for a client's current window.
     *
     * The IP is hashed rather than interpolated: it keeps the key within the
     * option-name length limit for IPv6, avoids putting a raw address in
     * wp_options where the audit log is the intended record of it, and
     * guarantees the name is well-formed whatever the address looks like.
     */
    private function transientKey(string $clientIp): string
    {
        $window = (int) floor(time() / self::WINDOW_SECONDS);

        return self::TRANSIENT_PREFIX . md5($clientIp) . '_' . $window;
    }
}
