<?php

/**
 * Site-ownership verification meta tags (Google, Bing, Yandex, Pinterest, Baidu, Facebook).
 *
 * @package SEOPulse\Modules\MetaSeo\Head
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Head;

use SEOPulse\Core\Constants\Options;

if (!defined('ABSPATH')) {
    exit;
}

final class VerificationTags
{
    /**
     * Setting key => meta tag name.
     *
     * @var array<string,string>
     */
    public const SERVICES = [
        'verify_google'    => 'google-site-verification',
        'verify_bing'      => 'msvalidate.01',
        'verify_yandex'    => 'yandex-verification',
        'verify_pinterest' => 'p:domain_verify',
        'verify_baidu'     => 'baidu-site-verification',
        'verify_facebook'  => 'facebook-domain-verification',
    ];

    /**
     * Cleans a value typed or pasted in settings.
     *
     * Accepts the bare code, or the whole <meta> tag as the service gives it, and keeps the code.
     */
    public static function normalize(string $value): string
    {
        $value = trim($value);

        if (1 === preg_match('/content\s*=\s*(["\'])(.*?)\1/is', $value, $match)) {
            $value = trim($match[2]);
        }

        // Verification codes are short tokens; anything else (markup, spaces, quotes) is dropped.
        $value = (string) preg_replace('/[^A-Za-z0-9_\-.:=+\/]/', '', $value);

        return substr($value, 0, 255);
    }

    /**
     * The tags to print, from the saved settings.
     *
     * @return list<array{name: string, content: string}>
     */
    public static function fromSettings(): array
    {
        $settings = get_option(Options::META_SEO_GLOBAL, []);

        if (!is_array($settings)) {
            return [];
        }

        $tags = [];

        foreach (self::SERVICES as $key => $name) {
            $code = self::normalize((string) ($settings[ $key ] ?? ''));

            if ('' !== $code) {
                $tags[] = ['name' => $name, 'content' => $code];
            }
        }

        return $tags;
    }
}
