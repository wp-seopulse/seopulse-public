<?php

/**
 * Checks the page a visitor really gets: fetches the public address of a post, reads its head and compares
 * it with what SEOPulse builds for it.
 *
 * It catches what the editor cannot show: a theme that prints its own title, another SEO plugin, a cache
 * that serves an old page, a header that blocks indexing.
 *
 * @package SEOPulse\Modules\MetaSeo\RenderedCheck
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\RenderedCheck;

use SEOPulse\Modules\MetaSeo\Headless\HeadPayloadGenerator;
use WP_Error;
use WP_Post;

if (!defined('ABSPATH')) {
    exit();
}

final class RenderedCheckService
{
    /** Seconds before the same post can be checked again (the check is a request to the site itself). */
    private const COOLDOWN = 5;

    /** @var (\Closure(string): array<string,mixed>|WP_Error)|null */
    private ?\Closure $fetcher;

    /** @var (\Closure(WP_Post): array<string,string>)|null */
    private ?\Closure $expected;

    /**
     * @param (\Closure(string): array<string,mixed>|WP_Error)|null $fetcher Returns {status, location, x_robots, body}.
     * @param (\Closure(WP_Post): array<string,string>)|null $expected Returns the head SEOPulse builds.
     */
    public function __construct(?\Closure $fetcher = null, ?\Closure $expected = null)
    {
        $this->fetcher = $fetcher;
        $this->expected = $expected;
    }

    /**
     * @return array{url:string,checked_at:int,findings:list<array{id:string,level:string,message:string}>,summary:array{errors:int,warnings:int}}|WP_Error
     */
    public function check(WP_Post $post)
    {
        if ('publish' !== $post->post_status) {
            return new WP_Error(
                'seopulse_check_not_public',
                __('Publish the content first: the check reads the public page.', 'seopulse'),
                ['status' => 409],
            );
        }

        if (!empty($post->post_password)) {
            return new WP_Error(
                'seopulse_check_protected',
                __('A password protected page cannot be checked.', 'seopulse'),
                ['status' => 409],
            );
        }

        $url = (string) get_permalink($post);

        if ('' === $url || !$this->sameSite($url)) {
            return new WP_Error('seopulse_check_url', __('This content has no address on this site.', 'seopulse'), [
                'status' => 409,
            ]);
        }

        $lock = 'seopulse_rendered_check_' . $post->ID;
        if (false !== get_transient($lock)) {
            return new WP_Error('seopulse_check_wait', __('A check was just run. Wait a few seconds.', 'seopulse'), [
                'status' => 429,
            ]);
        }
        set_transient($lock, 1, self::COOLDOWN);

        $page = $this->fetcher ? ($this->fetcher)($url) : $this->fetch($url);

        if ($page instanceof WP_Error) {
            return $page;
        }

        $expected = $this->expected ? ($this->expected)($post) : $this->expectedHead($post);
        $parsed = HeadParser::parse((string) ($page['body'] ?? ''));
        $findings = RenderedFindings::evaluate(
            $parsed,
            [
                'status' => (int) ($page['status'] ?? 0),
                'location' => (string) ($page['location'] ?? ''),
                'x_robots' => (string) ($page['x_robots'] ?? ''),
            ],
            $expected,
        );

        $count = static fn(string $level): int => count(
            array_filter($findings, static fn(array $f): bool => $f['level'] === $level),
        );

        return [
            'url' => $url,
            'checked_at' => time(),
            'findings' => $findings,
            'summary' => ['errors' => $count(RenderedFindings::ERROR), 'warnings' => $count(RenderedFindings::WARNING)],
        ];
    }

    /**
     * @return array<string,mixed>|WP_Error
     */
    private function fetch(string $url)
    {
        $response = wp_remote_get($url, [
            'timeout' => 8,
            'redirection' => 0,
            // The certificate is checked, except in a local environment where self-signed certificates are the norm.
            'sslverify' => (bool) apply_filters('https_local_ssl_verify', 'local' !== wp_get_environment_type()),
            'user-agent' => 'SEOPulse-RenderCheck/' . (defined('SEOPULSE_VERSION') ? SEOPULSE_VERSION : '2'),
            'headers' => ['Accept' => 'text/html'],
        ]);

        if (is_wp_error($response)) {
            return new WP_Error(
                'seopulse_check_fetch',
                sprintf(
                    /* translators: %s: error message */
                    __('The page could not be fetched: %s', 'seopulse'),
                    $response->get_error_message(),
                ),
                ['status' => 502],
            );
        }

        return [
            'status' => (int) wp_remote_retrieve_response_code($response),
            'location' => (string) wp_remote_retrieve_header($response, 'location'),
            'x_robots' => implode(', ', (array) wp_remote_retrieve_header($response, 'x-robots-tag')),
            // The head and the first headings are all that is read: no need to keep a huge page.
            'body' => substr((string) wp_remote_retrieve_body($response), 0, 2_000_000),
        ];
    }

    /**
     * @return array{title:string,description:string,robots:string,canonical:string}
     */
    private function expectedHead(WP_Post $post): array
    {
        $payload = (new HeadPayloadGenerator())->for_post($post);
        $payload = is_array($payload) ? $payload : [];

        return [
            'title' => (string) ($payload['title'] ?? ''),
            'description' => (string) ($payload['description'] ?? ''),
            'robots' => (string) ($payload['robots'] ?? ''),
            'canonical' => (string) ($payload['canonical'] ?? ''),
        ];
    }

    private function sameSite(string $url): bool
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $home = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));

        return '' !== $host && $host === $home;
    }
}
