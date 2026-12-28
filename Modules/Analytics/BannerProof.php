<?php

/**
 * Every version of the banner that visitors have seen
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * The consent log only holds a fingerprint; this keeps what it stands for: the texts displayed,
 * the services and the language. It is written when the page is built, so that it is what the
 * visitor of a cached page saw.
 */
final class BannerProof
{
    public const OPTION = 'seopulse_consent_banners';

    private const LIMIT = 200;

    /**
     * Stores this banner if it is new and returns its fingerprint (empty when it cannot be stored).
     *
     * @param array<string, mixed> $texts    Texts displayed by the banner and the preferences window.
     * @param array<string, mixed> $settings Analytics settings.
     */
    public static function register(array $texts, array $settings): string
    {
        $content = [
            'locale' => determine_locale(),
            'version' => ConsentServices::version($settings),
            'texts' => $texts,
            'services' => ConsentServices::all($settings),
            'other_services' => ConsentServices::extraLines($settings),
        ];

        $hash = substr(sha1((string) wp_json_encode($content)), 0, 12);
        $banners = self::all();

        if (isset($banners[$hash])) {
            return $hash;
        }

        if (count($banners) >= self::LIMIT) {
            $banners = self::referenced($banners);

            if (count($banners) >= self::LIMIT) {
                return '';
            }
        }

        $banners[$hash] = ['first_shown' => gmdate('Y-m-d H:i:s')] + $content;
        update_option(self::OPTION, $banners, false);

        return $hash;
    }

    /**
     * @return array<string, array<string, mixed>> Fingerprint => banner.
     */
    public static function all(): array
    {
        $banners = get_option(self::OPTION, []);

        return is_array($banners) ? $banners : [];
    }

    public static function exists(string $hash): bool
    {
        return preg_match('/^[a-f0-9]{12}$/', $hash) === 1 && isset(self::all()[$hash]);
    }

    /**
     * Forgets the banners that no proof refers to and that are older than the retention period.
     */
    public static function prune(int $days): void
    {
        $banners = self::all();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $used = self::referenced($banners);

        $kept = array_filter(
            $banners,
            static fn(array $banner, $hash): bool => isset($used[$hash]) || (string) ($banner['first_shown'] ?? '') >= $cutoff,
            ARRAY_FILTER_USE_BOTH,
        );

        if (count($kept) !== count($banners)) {
            update_option(self::OPTION, $kept, false);
        }
    }

    public static function deleteAll(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * @param array<string, array<string, mixed>> $banners
     * @return array<string, array<string, mixed>> Those that a stored proof refers to.
     */
    private static function referenced(array $banners): array
    {
        return array_intersect_key($banners, array_flip(ConsentLog::referencedHashes()));
    }
}
