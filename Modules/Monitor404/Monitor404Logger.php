<?php

/**
 * 404 Monitor – Advanced Logger
 *
 * Handles high-performance 404 detection with:
 * - Bot detection & classification (SEO crawlers, search engines, suspicious)
 * - IP privacy modes (disabled / anonymised / full hashed)
 * - Rate limiting per IP to prevent DB flooding
 * - Aggregated upsert (one row per URL, incrementing hits)
 *
 * @package SEOPulse\Modules\Monitor404
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Monitor404;

use SEOPulse\Core\Cache\ObjectCache;

if (!defined('ABSPATH')) {
    exit;
}

class Monitor404Logger
{
    // ── Bot signatures ────────────────────────────────────────────────────────

    /** SEO / analytics crawlers that should be tracked (not silenced) */
    private const SEO_BOTS = [
        'googlebot'      => 'Googlebot',
        'bingbot'        => 'Bingbot',
        'slurp'          => 'Yahoo-Slurp',
        'duckduckbot'    => 'DuckDuckBot',
        'baiduspider'    => 'Baiduspider',
        'yandexbot'      => 'YandexBot',
        'applebot'       => 'Applebot',
        'ahrefsbot'      => 'Ahrefsbot',
        'semrushbot'     => 'SemrushBot',
        'mj12bot'        => 'MJ12bot',
        'dotbot'         => 'DotBot',
        'rogerbot'       => 'Rogerbot',
        'screaming frog' => 'ScreamingFrog',
        'seokicks'       => 'SEOKicks',
        'searchatlas'    => 'SearchAtlas',
        'petalbot'       => 'PetalBot',
    ];

    /** Generic / nuisance bots that can be silently ignored */
    private const GENERIC_BOTS = [
        'facebookexternalhit',
        'twitterbot',
        'linkedinbot',
        'embedly',
        'pinterest',
        'slackbot',
        'discordbot',
        'whatsapp',
        'tumblr',
        'bitlybot',
        'skypeuripreview',
        'flipboard',
        'outbrain',
        'quora link preview',
        'w3c_validator',
        'redditbot',
        'qwantify',
        'vkshare',
        'nuzzel',
        'bitrix',
        'ia_archiver',
        'wget',
        'libwww-perl',
        'python-requests',
        'python-urllib',
        'go-http-client',
        'curl/',
        'java/',
        'ruby',
        'php/',
    ];

    /** Request rate-limit cache key prefix */
    private const RATE_LIMIT_PREFIX = 'seopulse_404_rl_';

    /** Max log entries per IP per minute */
    private const RATE_LIMIT_MAX = 10;

    /** TTL for rate-limit transient (seconds) */
    private const RATE_LIMIT_TTL = 60;

    /** Max log entries per IP per minute for crawlers (their User-Agent is trivially spoofed). */
    private const RATE_LIMIT_MAX_BOT = 60;

    /** Default ceiling on stored URLs (PERF-03); 0 disables the cap. */
    public const DEFAULT_MAX_ENTRIES = 5000;

    /** How long the cached row count is trusted (seconds). */
    private const COUNT_TTL = 300;

    private string $table;

    private ?Monitor404Repository $repo = null;

    public function __construct()
    {
        global $wpdb;
        $this->table = $wpdb->prefix . 'seopulse_404_logs';

        // Register custom table on $wpdb so it is recognised as a safe identifier.
        $wpdb->seopulse_404_logs = $this->table;
    }

    // ── Public API ─────────────────────────────────────────────────────────────

    /**
     * Detects if the current request is a 404 and logs it.
     *
     * Hooked on `template_redirect` (priority 99) by Monitor404Module.
     */
    public function maybeLog(): void
    {
        if (!is_404()) {
            return;
        }

        $options = $this->getOptions();

        // Bail if tracking is globally disabled
        if (!($options['enable_tracking'] ?? true)) {
            return;
        }

        $url       = $this->getCurrentUrl();
        $userAgent = $this->getUserAgent();
        $botInfo   = $this->classifyBot($userAgent);

        // Should we log SEO bots?
        if ($botInfo['is_bot'] && !($options['track_bots'] ?? true)) {
            return;
        }

        // Ignore generic/nuisance bots always
        if ($botInfo['is_generic_bot']) {
            return;
        }

        // Static asset check – skip image/js/css 404s when configured
        if (($options['ignore_static'] ?? true) && $this->isStaticAsset($url)) {
            return;
        }

        // Per-IP rate limiting. SEO crawlers get a higher ceiling, not a free pass: a spoofed
        // "Googlebot" User-Agent used to bypass the limiter entirely.
        if (!$this->passRateLimit($botInfo['is_bot'])) {
            return;
        }

        // Differentiate behavior by user login state
        $loggedIn = is_user_logged_in();
        if ($loggedIn && !($options['track_logged_in'] ?? true)) {
            return;
        }

        $referrer = $this->getReferrer();
        $ip       = $this->getIpByMode($options['ip_mode'] ?? 'hashed');

        $insertedId = $this->upsert($url, $referrer, $userAgent, $ip, $botInfo, $loggedIn);

        // Auto-suggest redirect for new entries when enabled
        if ($insertedId > 0 && !empty($options['auto_suggest_enabled'])) {
            $this->maybeAutoSuggest($insertedId, $url);
        }
    }

    /**
     * Detects the bot information from a User-Agent string (public for tests).
     *
     * @param string $userAgent
     * @return array{is_bot: bool, is_generic_bot: bool, bot_name: string|null}
     */
    public function classifyBot(string $userAgent): array
    {
        $ua = strtolower($userAgent);

        foreach (self::SEO_BOTS as $signature => $name) {
            if (str_contains($ua, $signature)) {
                return [
                    'is_bot'         => true,
                    'is_generic_bot' => false,
                    'bot_name'       => $name,
                ];
            }
        }

        foreach (self::GENERIC_BOTS as $signature) {
            if (str_contains($ua, $signature)) {
                return [
                    'is_bot'         => true,
                    'is_generic_bot' => true,
                    'bot_name'       => null,
                ];
            }
        }

        return [
            'is_bot'         => false,
            'is_generic_bot' => false,
            'bot_name'       => null,
        ];
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    /**
     * Upserts a 404 log row (insert or increment).
     */
    private function upsert(
        string $url,
        string $referrer,
        string $userAgent,
        string $ip,
        array $botInfo,
        bool $loggedIn,
    ): int {
        $repo = $this->repository();
        $now  = current_time('mysql');

        $existing = $repo->findTrackedByUrl($url);

        // PERF-03: known URLs keep counting hits, but no new row once the cap is reached.
        if (!$existing && !$this->hasRoomForNewRow($repo)) {
            return 0;
        }

        if ($existing) {
            $repo->updateHit(
                (int) $existing->id,
                [
                    'hits'           => (int) $existing->hits + 1,
                    'last_hit'       => $now,
                    'referrer'       => $referrer,
                    'user_agent'     => substr($userAgent, 0, 512),
                    'ip_hash'        => $ip,
                    'is_bot'         => (int) $botInfo['is_bot'],
                    'bot_name'       => $botInfo['bot_name'],
                    'user_logged_in' => (int) $loggedIn,
                ],
                ['%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d'],
            );

            return 0;
        }

        $insertedId = $repo->insertHit(
            [
                'url'            => $url,
                'referrer'       => $referrer,
                'user_agent'     => substr($userAgent, 0, 512),
                'ip_hash'        => $ip,
                'hits'           => 1,
                'first_hit'      => $now,
                'last_hit'       => $now,
                'status'         => 'active',
                'is_bot'         => (int) $botInfo['is_bot'],
                'bot_name'       => $botInfo['bot_name'],
                'user_logged_in' => (int) $loggedIn,
            ],
            ['%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d'],
        );

        if ($insertedId > 0) {
            $this->bumpRowCount();
        }

        return $insertedId;
    }

    /**
     * Normalises the configured ceiling (0 = unlimited).
     *
     * @param mixed $configured Raw setting value.
     */
    public static function maxEntries(mixed $configured): int
    {
        /**
         * Filters the maximum number of URLs kept by the 404 monitor.
         *
         * @since 1.9.5
         * @param int $max Ceiling; 0 disables the cap.
         */
        return max(0, (int) apply_filters('seopulse_404_max_entries', (int) $configured));
    }

    /** Whether one more distinct URL may be stored. The count is cached to avoid a COUNT per 404. */
    private function hasRoomForNewRow(Monitor404Repository $repo): bool
    {
        $max = self::maxEntries($this->getOptions()['max_entries'] ?? self::DEFAULT_MAX_ENTRIES);

        if ($max === 0) {
            return true;
        }

        $count = ObjectCache::remember('row_count', '404', self::COUNT_TTL, static fn (): int => $repo->countAll());

        return (int) $count < $max;
    }

    private function bumpRowCount(): void
    {
        $count = ObjectCache::get('row_count', '404', $found);

        if ($found) {
            ObjectCache::set('row_count', (int) $count + 1, '404', self::COUNT_TTL);
        }
    }

    /**
     * Returns the shared repository (created on first use).
     */
    private function repository(): Monitor404Repository
    {
        return $this->repo ??= new Monitor404Repository();
    }

    /**
     * Checks if the current IP is within the configured rate limit.
     */
    private function passRateLimit(bool $isBot = false): bool
    {
        $ip  = $this->resolveClientIp() ?: 'unknown';
        $key = self::RATE_LIMIT_PREFIX . md5($ip);
        $max = $isBot ? self::RATE_LIMIT_MAX_BOT : self::RATE_LIMIT_MAX;

        $count = (int) get_transient($key);

        if ($count >= $max) {
            return false;
        }

        set_transient($key, $count + 1, self::RATE_LIMIT_TTL);

        return true;
    }

    /**
     * Auto-suggests a redirect for a newly inserted 404 entry.
     */
    private function maybeAutoSuggest(int $id, string $url): void
    {
        try {
            $engine = new Monitor404SuggestionEngine();
            $best   = $engine->suggest($url);

            if ($best) {
                $repo = $this->repository();
                $repo->storeSuggestion($id, $best['url'], $best['score']);
            }
        } catch (\Throwable $e) {
            // Silently fail — never block 404 logging for suggestion errors
        }
    }

    /**
     * Returns the current request path (no query string).
     */
    private function getCurrentUrl(): string
    {
        $uri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
            : '/';

        return '/' . ltrim(strtok($uri, '?'), '/');
    }

    /**
     * Returns the sanitised User-Agent string.
     */
    private function getUserAgent(): string
    {
        return isset($_SERVER['HTTP_USER_AGENT'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))
            : '';
    }

    /**
     * Returns a clean referrer URL.
     */
    private function getReferrer(): string
    {
        $raw = wp_get_referer();

        return $raw ?: '';
    }

    /**
     * Returns the IP address in the configured privacy mode.
     *
     * @param string $mode 'disabled' | 'anonymised' | 'hashed' | 'full'
     */
    private function getIpByMode(string $mode): string
    {
        if ($mode === 'disabled') {
            return '';
        }

        $raw = $this->resolveClientIp();

        if (empty($raw)) {
            return '';
        }

        switch ($mode) {
            case 'full':
                return $raw;

            case 'anonymised':
                // GDPR: zero the last octet (IPv4) or last 80 bits (IPv6)
                if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    return preg_replace('/\.\d+$/', '.0', $raw) ?: $raw;
                }
                if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    return preg_replace('/(:[0-9a-fA-F]{0,4}){5}$/', ':0:0:0:0:0', $raw) ?: $raw;
                }

                return $raw;

            case 'hashed':
            default:
                return hash('sha256', $raw . wp_salt('auth'));
        }
    }

    /**
     * Client IP, safe against header spoofing (SEC-04).
     *
     * Only REMOTE_ADDR is trusted by default. Forwarded headers are read only when REMOTE_ADDR is
     * a proxy declared through the `seopulse_trusted_proxies` filter (exact IPs); X-Forwarded-For is
     * then walked from the right, skipping trusted proxies, so a client-supplied left-most value
     * cannot override the real address. HTTP_CLIENT_IP is never used: any client can send it.
     */
    public function resolveClientIp(): string
    {
        $remote = $this->validIp(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));

        if ($remote === '') {
            return '';
        }

        /**
         * Declares the reverse proxies / load balancers in front of the site.
         *
         * @since 1.9.5
         * @param string[] $proxies Exact proxy IP addresses. Empty by default.
         */
        $trusted = array_map('strval', (array) apply_filters('seopulse_trusted_proxies', []));

        if ($trusted === [] || !in_array($remote, $trusted, true) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return $remote;
        }

        $chain = array_reverse(array_map('trim', explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'])))));

        foreach ($chain as $candidate) {
            $ip = $this->validIp($candidate);

            if ($ip !== '' && !in_array($ip, $trusted, true)) {
                return $ip;
            }
        }

        return $remote;
    }

    private function validIp(string $value): string
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }

    /**
     * Checks whether the URL looks like a static asset (image, JS, CSS, font).
     */
    private function isStaticAsset(string $url): bool
    {
        return (bool) preg_match('/\.(jpe?g|png|gif|webp|svg|ico|css|js|woff2?|ttf|eot|map|pdf)(\?.*)?$/i', $url);
    }

    /**
     * Returns the module settings array.
     *
     * @return array<string, mixed>
     */
    private function getOptions(): array
    {
        $opts = get_option('seopulse_404_settings', []);

        return is_array($opts) ? $opts : [];
    }
}
