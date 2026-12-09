<?php

/**
 * Google Indexing API submitter.
 *
 * Authenticates via a service account JSON key file uploaded by the admin.
 * Uses the Google Indexing API v3 to notify Google about URL changes.
 *
 * @package SEOPulse\Services\Indexing
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Services\Indexing;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaBlockDetector;
use SEOPulse\Services\DataEncryption;
use SEOPulse\Services\IndexingLogger;

class GoogleIndexingSubmitter implements IndexingServiceInterface
{
    /** Google Indexing API endpoint. */
    private const ENDPOINT = 'https://indexing.googleapis.com/v3/urlNotifications:publish';

    /** Token endpoint for service account. */
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** Required OAuth scope. */
    private const SCOPE = 'https://www.googleapis.com/auth/indexing';

    /** Option sub-key for the stored credentials. */
    private const CRED_OPTION = 'google_indexing_credentials';

    /** Transient containing the encrypted OAuth access token. */
    private const TOKEN_TRANSIENT = 'seopulse_google_idx_token';

    /** Short migration window for a legacy plaintext access-token transient. */
    private const LEGACY_TOKEN_TTL = 300;

    /** Cached plaintext credentials for this request only. */
    private ?array $credentials_cache = null;

    private bool $credentials_loaded = false;

    /** @var array<string, true> */
    private static array $reported_credential_errors = [];

    public function getId(): string
    {
        return 'google_indexing';
    }

    public function getLabel(): string
    {
        return 'Google Indexing API';
    }

    public function isConfigured(): bool
    {
        $settings = $this->getSettings();

        return !empty($settings['google_indexing_enabled']) && $this->hasValidCredentials();
    }

    /**
     * Whether usable credentials are stored.
     *
     * This also performs the one-time migration of a recognised legacy plaintext
     * or AES-256-CTR private key to authenticated encryption.
     */
    public function hasValidCredentials(): bool
    {
        return $this->getCredentials() !== null;
    }

    /**
     * Submit a URL notification to Google.
     *
     * Direct calls resolve the URL to a local post and verify its supported
     * structured-data type before contacting Google.
     *
     * @param string $url Canonical URL.
     * @param string $action 'updated' or 'deleted'.
     * @return array{success: bool, message: string, skipped?: bool}
     */
    public function submit(string $url, string $action = 'updated'): array
    {
        return $this->submitWithContext($url, $action);
    }

    /**
     * Submit with trusted eligibility context captured before a post is deleted.
     *
     * @param string $url Canonical URL.
     * @param string $action 'updated' or 'deleted'.
     * @param array<string, mixed> $context Trusted internal post context.
     * @return array{success: bool, message: string, skipped?: bool}
     */
    public function submitWithContext(string $url, string $action = 'updated', array $context = []): array
    {
        if (!$this->isEligibleUrl($url, $action, $context)) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => __(
                    'Skipped: Google requires JobPosting or eligible livestream schema; deletion URLs must be removed or noindex.',
                    'seopulse',
                ),
            ];
        }

        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Google Indexing API is not configured.',
            ];
        }

        $token = $this->getAccessToken();

        if ($token === null) {
            return [
                'success' => false,
                'message' => 'Failed to obtain Google access token.',
            ];
        }

        $type = $action === 'deleted' ? 'URL_DELETED' : 'URL_UPDATED';

        $response = wp_remote_post(
            self::ENDPOINT,
            [
                'timeout' => 15,
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode(
                    [
                        'url'  => $url,
                        'type' => $type,
                    ],
                ),
            ],
        );

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => IndexingLogger::sanitizeMessage($response->get_error_message()),
            ];
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 200) {
            return [
                'success' => true,
                'message' => 'Google accepted URL notification.',
            ];
        }

        $error = $body['error']['message'] ?? "HTTP {$code}";

        return [
            'success' => false,
            'message' => IndexingLogger::sanitizeMessage((string) $error),
        ];
    }

    /**
     * Whether a publicly viewable post contains a supported Google schema node.
     */
    public static function isPostEligible(\WP_Post $post): bool
    {
        if ($post->post_status !== 'publish' || !is_post_publicly_viewable($post)) {
            return false;
        }

        return self::hasSupportedSchema($post);
    }

    /**
     * Whether a post contains a supported schema node, regardless of its current status.
     *
     * Used by status-transition and deletion hooks to remember prior eligibility.
     */
    public static function hasSupportedSchema(\WP_Post $post): bool
    {
        $nodes = SchemaBlockDetector::nodes((string) $post->post_content);
        $eligible = false;

        foreach ($nodes as $node) {
            $types = self::normalizeSchemaTypes($node['@type'] ?? []);

            if (in_array('JobPosting', $types, true)) {
                $eligible = true;
                break;
            }

            if (in_array('VideoObject', $types, true)
                && self::containsBroadcastEvent($node['publication'] ?? null)
            ) {
                $eligible = true;
                break;
            }
        }

        return (bool) apply_filters('seopulse_google_indexing_post_eligible', $eligible, $post, $nodes);
    }

    /** Resolve a manual URL to a local post and inspect its supported schema. */
    public static function isUrlEligible(string $url): bool
    {
        $post_id = url_to_postid($url);
        $post = $post_id > 0 ? get_post($post_id) : null;

        return $post instanceof \WP_Post && self::isPostEligible($post);
    }

    /** Determine eligibility using trusted context or a local URL lookup. */
    private function isEligibleUrl(string $url, string $action, array $context): bool
    {
        $eligible = array_key_exists('google_indexing_eligible', $context)
            ? (bool) $context['google_indexing_eligible']
            : self::isUrlEligible($url);

        $eligible = (bool) apply_filters('seopulse_google_indexing_url_eligible', $eligible, $url, $action, $context);
        if (!$eligible || $action !== 'deleted') {
            return $eligible;
        }

        $post_id = !empty($context['post_id']) ? (int) $context['post_id'] : url_to_postid($url);
        $post = $post_id > 0 ? get_post($post_id) : null;
        $removal_ready = !($post instanceof \WP_Post)
            || !is_post_publicly_viewable($post)
            || self::postHasNoindex($post);

        // Google requires a 404/410 or noindex page before a removal request.
        // Integrations may confirm a noindex state for a still-public post.
        return (bool) apply_filters(
            'seopulse_google_indexing_removal_ready',
            $removal_ready,
            $url,
            $context,
            $post,
        );
    }

    /** Check the post-level SEOPulse robots directive for noindex. */
    private static function postHasNoindex(\WP_Post $post): bool
    {
        $meta = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        $robots = is_array($meta) ? (string) ($meta['robots'] ?? '') : '';

        return preg_match('/(?:^|[,\s])noindex(?:$|[,\s])/i', $robots) === 1;
    }

    /** Normalize compact and absolute Schema.org type identifiers. */
    private static function normalizeSchemaTypes($types): array
    {
        return array_map(
            static function ($type): string {
                $type = trim((string) $type);

                return preg_replace('~^.*[/#]~', '', $type) ?? $type;
            },
            (array) $types,
        );
    }

    /** Recursively detect BroadcastEvent inside the VideoObject publication node. */
    private static function containsBroadcastEvent($value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        $types = self::normalizeSchemaTypes($value['@type'] ?? []);
        if (in_array('BroadcastEvent', $types, true)) {
            return true;
        }

        foreach ($value as $child) {
            if (is_array($child) && self::containsBroadcastEvent($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Test the connection by obtaining an access token.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Google Indexing API credentials are not configured.',
            ];
        }

        $token = $this->getAccessToken();

        if ($token === null) {
            return [
                'success' => false,
                'message' => 'Failed to obtain access token. Check your service account JSON.',
            ];
        }

        return [
            'success' => true,
            'message' => 'Successfully authenticated with Google.',
        ];
    }

    /**
     * Store validated credentials using authenticated encryption.
     *
     * @param array $credentials Parsed service account JSON.
     * @return bool Whether the encrypted credentials were persisted.
     */
    public function saveCredentials(array $credentials): bool
    {
        if (!self::validateCredentials($credentials)) {
            return false;
        }

        $private_key = (string) $credentials['private_key'];
        $encryption  = new DataEncryption();

        try {
            $encrypted_key = $encryption->encrypt($private_key);
        } catch (\Throwable $exception) {
            $this->logCredentialError('encryption_unavailable');

            return false;
        }

        if (!$encryption->isAuthenticated($encrypted_key)) {
            $this->logCredentialError('authenticated_encryption_failed');

            return false;
        }

        $settings = $this->getSettings();
        $settings[ self::CRED_OPTION ] = [
            'client_email' => sanitize_email($credentials['client_email']),
            'private_key'  => $encrypted_key,
            'project_id'   => sanitize_text_field($credentials['project_id'] ?? ''),
        ];

        // This settings blob holds Google's private key — never autoload it.
        $updated = update_option(Options::INDEXING, $settings, false);

        if (!$updated) {
            $persisted = $this->getSettings();
            if (($persisted[ self::CRED_OPTION ]['private_key'] ?? '') !== $encrypted_key) {
                $this->logCredentialError('credential_persistence_failed');

                return false;
            }
        }

        $this->credentials_cache = [
            'client_email' => sanitize_email($credentials['client_email']),
            'private_key'  => $private_key,
            'project_id'   => sanitize_text_field($credentials['project_id'] ?? ''),
        ];
        $this->credentials_loaded = true;
        delete_transient(self::TOKEN_TRANSIENT);

        return true;
    }

    /**
     * Validate a service account JSON structure.
     *
     * Beyond just checking the two required fields are present, this now
     * also checks the document looks like an actual Google service-account
     * key (type, email domain, PEM markers) so a malformed/unrelated JSON
     * fails fast with a clear error instead of being accepted and only
     * failing later at JWT-signing time.
     *
     * @param array $json Parsed JSON data.
     *
     * @return bool
     */
    public static function validateCredentials(array $json): bool
    {
        if (empty($json['client_email']) || !is_string($json['client_email'])) {
            return false;
        }

        if (empty($json['private_key']) || !is_string($json['private_key'])) {
            return false;
        }

        if (($json['type'] ?? '') !== 'service_account') {
            return false;
        }

        if (!str_ends_with($json['client_email'], '.iam.gserviceaccount.com')) {
            return false;
        }

        if (!self::isPrivateKeyPem($json['private_key'])) {
            return false;
        }

        return true;
    }

    /**
     * Obtain an OAuth2 access token using the service account JWT flow.
     *
     * Tokens are cached in an authenticated-encrypted transient for 55 minutes.
     *
     * @return string|null Bearer token or null on failure.
     */
    private function getAccessToken(): ?string
    {
        $cached = get_transient(self::TOKEN_TRANSIENT);
        $encryption = new DataEncryption();

        if (is_string($cached) && $cached !== '') {
            if ($encryption->isAuthenticated($cached)) {
                $token = $encryption->decrypt($cached);
                if ($token !== '') {
                    return $token;
                }

                delete_transient(self::TOKEN_TRANSIENT);
            } else {
                // Older releases stored this short-lived bearer token in plaintext.
                try {
                    $encrypted_cached = $encryption->encrypt($cached);
                } catch (\Throwable $exception) {
                    $encrypted_cached = '';
                }

                if ($encryption->isAuthenticated($encrypted_cached)
                    && set_transient(self::TOKEN_TRANSIENT, $encrypted_cached, self::LEGACY_TOKEN_TTL)
                ) {
                    return $cached;
                }

                // Do not continue using or retaining a plaintext cached token
                // when the server cannot migrate it to authenticated encryption.
                delete_transient(self::TOKEN_TRANSIENT);
            }
        }

        $credentials = $this->getCredentials();
        if ($credentials === null) {
            return null;
        }

        $jwt = $this->createJwt($credentials['client_email'], $credentials['private_key']);

        if ($jwt === null) {
            return null;
        }

        $response = wp_remote_post(
            self::TOKEN_URL,
            [
                'timeout' => 10,
                'body'    => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion'  => $jwt,
                ],
            ],
        );

        if (is_wp_error($response)) {
            $this->logTokenError('HTTP transport error (' . sanitize_key($response->get_error_code()) . ').');

            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (empty($body['access_token'])) {
            $error_code = sanitize_key((string) ($body['error'] ?? 'unknown'));
            $this->logTokenError('Google token endpoint returned no access token (error: ' . $error_code . ').');

            return null;
        }

        $token   = $body['access_token'];
        $expires = (int) ($body['expires_in'] ?? 3600);

        // Cache for slightly less than the token lifetime.
        try {
            $encrypted_token = $encryption->encrypt($token);
            if ($encryption->isAuthenticated($encrypted_token)) {
                set_transient(self::TOKEN_TRANSIENT, $encrypted_token, max($expires - 300, 60));
            }
        } catch (\Throwable $exception) {
            // Use the token for this request only; never cache it in plaintext.
        }

        return $token;
    }

    /**
     * Read, decrypt and if necessary migrate the stored Google private key.
     *
     * Plaintext PEM and the former AES-256-CTR format are accepted only as
     * migration inputs. They are never used until an authenticated encrypted
     * replacement has been successfully persisted.
     *
     * @return array{client_email: string, private_key: string, project_id: string}|null
     */
    private function getCredentials(): ?array
    {
        if ($this->credentials_loaded) {
            return $this->credentials_cache;
        }

        $this->credentials_loaded = true;
        $settings = $this->getSettings();
        $stored   = $settings[ self::CRED_OPTION ] ?? [];

        if (!is_array($stored)) {
            $this->logCredentialError('credentials_structure_invalid');

            return null;
        }

        $email       = sanitize_email((string) ($stored['client_email'] ?? ''));
        $stored_key  = (string) ($stored['private_key'] ?? '');
        $project_id  = sanitize_text_field((string) ($stored['project_id'] ?? ''));

        if ($email === '' || $stored_key === '') {
            return null;
        }

        $encryption = new DataEncryption();
        $private_key = '';
        $needs_migration = false;

        if ($encryption->isAuthenticated($stored_key)) {
            $private_key = $encryption->decrypt($stored_key);
        } elseif (self::isPrivateKeyPem($stored_key)) {
            // Historical SEOPulse versions stored this PEM value in plaintext.
            $private_key = $stored_key;
            $needs_migration = true;
        } else {
            // Also support a legacy AES-256-CTR value, but only if it decrypts
            // to a recognisable private-key PEM document.
            $private_key = $encryption->decrypt($stored_key);

            // Very old fallback builds stored Base64-encoded plaintext when
            // OpenSSL was unavailable. Accept it only if it is a valid RSA PEM.
            if (!self::isPrivateKeyPem($private_key)) {
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
                $legacy_plaintext = base64_decode($stored_key, true);
                if ($legacy_plaintext !== false && self::isPrivateKeyPem($legacy_plaintext)) {
                    $private_key = $legacy_plaintext;
                }
            }

            $needs_migration = true;
        }

        if (!self::isPrivateKeyPem($private_key)) {
            $this->logCredentialError('private_key_decryption_failed');

            return null;
        }

        if (
            $needs_migration
            && !$this->persistEncryptedPrivateKey($email, $project_id, $stored_key, $private_key, $encryption)
        ) {
            return null;
        }

        $this->credentials_cache = [
            'client_email' => $email,
            'private_key'  => $private_key,
            'project_id'   => $project_id,
        ];

        return $this->credentials_cache;
    }

    /**
     * Persist a migrated key without overwriting unrelated indexing settings.
     */
    private function persistEncryptedPrivateKey(
        string $email,
        string $project_id,
        string $expected_stored_key,
        string $private_key,
        DataEncryption $encryption,
    ): bool {
        try {
            $encrypted_key = $encryption->encrypt($private_key);
        } catch (\Throwable $exception) {
            $this->logCredentialError('legacy_key_migration_encryption_unavailable');

            return false;
        }

        if (!$encryption->isAuthenticated($encrypted_key)) {
            $this->logCredentialError('legacy_key_migration_encryption_failed');

            return false;
        }

        $settings = $this->getSettings();
        $stored = is_array($settings[ self::CRED_OPTION ] ?? null)
            ? $settings[ self::CRED_OPTION ]
            : [];

        // Avoid overwriting a credential that was replaced concurrently while
        // this request was preparing the migration.
        if (($stored['private_key'] ?? '') !== $expected_stored_key) {
            $this->logCredentialError('credentials_changed_during_migration');

            return false;
        }

        $stored['client_email'] = $email;
        $stored['private_key']  = $encrypted_key;
        $stored['project_id']   = $project_id;
        $settings[ self::CRED_OPTION ] = $stored;

        $updated = update_option(Options::INDEXING, $settings, false);
        if (!$updated) {
            $persisted = $this->getSettings();
            if (($persisted[ self::CRED_OPTION ]['private_key'] ?? '') !== $encrypted_key) {
                $this->logCredentialError('legacy_key_migration_persistence_failed');

                return false;
            }
        }

        return true;
    }

    /** Validate the PEM envelope without exposing its contents in diagnostics. */
    private static function isPrivateKeyPem(string $value): bool
    {
        $value = trim($value);

        if (!str_starts_with($value, '-----BEGIN ')
            || !str_contains($value, 'PRIVATE KEY-----')
            || !str_contains($value, '-----END PRIVATE KEY-----')
            || !function_exists('openssl_pkey_get_private')
        ) {
            return false;
        }

        // The Indexing API JWT flow requires an RSA private key. Checking that
        // OpenSSL can parse it prevents malformed legacy data being migrated.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $key = @openssl_pkey_get_private($value);
        if ($key === false) {
            return false;
        }

        $details = openssl_pkey_get_details($key);

        return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA;
    }

    /** Log credential storage/decryption failures without logging the secret. */
    private function logCredentialError(string $code): void
    {
        if (isset(self::$reported_credential_errors[$code])) {
            return;
        }

        self::$reported_credential_errors[$code] = true;

        if (function_exists('\SEOPulse\seopulse_get_service')) {
            try {
                $logger = \SEOPulse\seopulse_get_service('Logger');
                if (is_object($logger) && method_exists($logger, 'warning')) {
                    $logger->warning(
                        __('Google Indexing credentials could not be securely loaded or stored.', 'seopulse'),
                        ['code' => $code],
                    );
                }
            } catch (\Throwable $exception) {
                // A logging failure must not interrupt indexing.
            }
        }

        do_action('seopulse_google_indexing_credentials_error', $code);
    }

    /**
     * Log a token-retrieval failure when WP_DEBUG is enabled, since these
     * failures were previously swallowed entirely, making it very hard to
     * diagnose bad credentials vs. transient network issues.
     *
     * @param string $reason
     *
     * @return void
     */
    private function logTokenError(string $reason): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional, gated behind WP_DEBUG; not leftover debug code (see method docblock).
            error_log('[SEOPulse] Google Indexing token request failed: ' . IndexingLogger::sanitizeMessage($reason));
        }
    }

    /**
     * Create a signed JWT for the service account.
     *
     * @param string $email Service account email.
     * @param string $privateKey PEM-encoded private key.
     *
     * @return string|null Encoded JWT or null on failure.
     */
    private function createJwt(string $email, string $privateKey): ?string
    {
        $now = time();

        $header = $this->base64UrlEncode(
            wp_json_encode(
                [
                    'alg' => 'RS256',
                    'typ' => 'JWT',
                ],
            ),
        );

        $payload = $this->base64UrlEncode(
            wp_json_encode(
                [
                    'iss'   => $email,
                    'scope' => self::SCOPE,
                    'aud'   => self::TOKEN_URL,
                    'iat'   => $now,
                    'exp'   => $now + 3600,
                ],
            ),
        );

        $unsigned = $header . '.' . $payload;

        $key = openssl_pkey_get_private($privateKey);

        if ($key === false) {
            $this->logTokenError('openssl_pkey_get_private() failed — private key may be malformed.');

            return null;
        }

        $signature = '';

        if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            $this->logTokenError('openssl_sign() failed.');

            return null;
        }

        return $unsigned . '.' . $this->base64UrlEncode($signature);
    }

    /**
     * Base64-URL encode (no padding).
     *
     * @param string $data Raw data.
     *
     * @return string
     */
    private function base64UrlEncode(string $data): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Get the full indexing settings array.
     *
     * @return array<string, mixed>
     */
    private function getSettings(): array
    {
        return (array) get_option(Options::INDEXING, []);
    }
}
