<?php

/**
 * Consent Banner — Frontend HTML renderer
 *
 * Renders the GDPR-compliant cookie consent banner and preferences modal
 * in the WordPress frontend footer.
 *
 * @package SEOPulse\Modules\Analytics
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ConsentBanner class
 *
 * Outputs the HTML structure for the consent banner and modal.
 * The actual interactivity is handled by seopulse-consent.js.
 */
class ConsentBanner
{
    /**
     * Render the consent banner HTML
     *
     * The banner is hidden by default and shown via JS when no consent
     * cookie exists. This prevents FOUC.
     *
     * @return void
     */
    public function render(): void
    {
        // Don't render in admin, REST, AJAX, or login pages
        if (is_admin() || wp_doing_ajax() || defined('REST_REQUEST')) {
            return;
        }

        $this->renderBanner();
        $this->renderModal();
        $this->renderReopenButton();
    }

    /**
     * Render the main consent banner
     *
     * @return void
     */
    private function renderBanner(): void
    {
        $settings = (new ConsentManager())->getSettings();

        if (!empty($settings['backdrop_enabled'])) {
            ?>
<!-- SEOPulse Cookie Consent Backdrop -->
<div id="seopulse-consent-backdrop" class="seopulse-consent-backdrop" style="display:none;" aria-hidden="true"></div>
            <?php
        }
        ?>
<!-- SEOPulse Cookie Consent Banner -->
<div id="seopulse-consent-banner" class="seopulse-consent-banner" role="dialog" aria-modal="false"
    aria-label="<?php esc_attr_e('Cookie consent', 'seopulse'); ?>"
    aria-describedby="seopulse-consent-description" tabindex="-1" data-nosnippet style="display:none;">

    <div class="seopulse-consent-banner__inner">
        <div class="seopulse-consent-banner__content">
            <h2 class="seopulse-consent-banner__title" id="seopulse-consent-title"></h2>
            <p class="seopulse-consent-banner__description" id="seopulse-consent-description"></p>
            <p class="seopulse-consent-banner__notice"><?php echo esc_html(self::firstLevelNotice($settings)); ?></p>
            <a href="#" class="seopulse-consent-banner__privacy-link" id="seopulse-consent-privacy-link" target="_blank"
                rel="noopener noreferrer"></a>
        </div>

        <div class="seopulse-consent-banner__actions">
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--accept"
                id="seopulse-consent-accept-all">
            </button>
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--reject"
                id="seopulse-consent-reject-all">
            </button>
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--customize"
                id="seopulse-consent-customize">
            </button>
        </div>
    </div>
</div>
        <?php
    }

    /**
     * What the visitor must know before choosing, whatever the custom banner text says:
     * who receives the data and how to change their mind.
     *
     * @param array<string, mixed> $settings
     */
    public static function firstLevelNotice(array $settings): string
    {
        $parts = [];
        $companies = ConsentServices::companies($settings);

        if ($companies !== []) {
            /* translators: %s: comma-separated list of company names */
            $parts[] = sprintf(__('Recipients: %s. Details under "Customize".', 'seopulse'), implode(', ', $companies));
        }

        if (!empty($settings['enabled']) && !empty($settings['block_embeds'])) {
            $parts[] = __('Accepting marketing also displays content from other sites, such as videos and maps.', 'seopulse');
        }

        $parts[] = __('You can change or withdraw your choice at any time with the cookie button.', 'seopulse');

        return implode(' ', $parts);
    }

    /**
     * List of services, readable again at any time from the preferences window.
     */
    private function renderServices(): void
    {
        $settings = (new ConsentManager())->getSettings();
        $services = ConsentServices::all($settings);
        $extra = ConsentServices::extraLines($settings);
        $privacy = (string) ($settings['privacy_policy_url'] ?: get_privacy_policy_url());

        if ($services === [] && $extra === [] && $privacy === '') {
            return;
        }

        $labels = [
            'statistics' => __('Statistics', 'seopulse'),
            'marketing' => __('Marketing', 'seopulse'),
            'preferences' => __('Preferences', 'seopulse'),
        ];
        ?>
        <div class="seopulse-consent-services">
            <?php if ($services !== [] || $extra !== []) : ?>
            <details>
                <summary><?php esc_html_e('Services and recipients', 'seopulse'); ?></summary>
                <ul>
                    <?php foreach ($services as $service) : ?>
                    <li>
                        <strong><?php echo esc_html((string) ($service['name'] ?? '')); ?></strong>
                        — <?php echo esc_html((string) ($service['company'] ?? '')); ?>
                        (<?php echo esc_html(implode(', ', array_intersect_key($labels, array_flip((array) ($service['categories'] ?? []))))); ?>)<br>
                        <?php echo esc_html((string) ($service['purpose'] ?? '')); ?><br>
                        <?php esc_html_e('Cookies:', 'seopulse'); ?> <?php echo esc_html((string) ($service['cookies'] ?? '')); ?><br>
                        <?php echo esc_html((string) ($service['transfer'] ?? '')); ?>
                    </li>
                    <?php endforeach; ?>
                    <?php foreach ($extra as $line) : ?>
                    <li><?php echo esc_html($line); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <p><?php esc_html_e('This site cannot delete the cookies that other companies set on their own domains: you can remove them in your browser settings.', 'seopulse'); ?></p>
            <?php endif; ?>
            <?php if ($privacy !== '') : ?>
            <p><a href="<?php echo esc_url($privacy); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($settings['privacy_policy_text'] ?: __('Privacy policy', 'seopulse')); ?></a></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render the preferences modal
     *
     * @return void
     */
    private function renderModal(): void
    {
        ?>
<!-- SEOPulse Cookie Preferences Modal -->
<div id="seopulse-consent-overlay" class="seopulse-consent-overlay" style="display:none;" aria-hidden="true"></div>

<div id="seopulse-consent-modal" class="seopulse-consent-modal" role="dialog" aria-modal="true"
    aria-labelledby="seopulse-modal-title" style="display:none;" tabindex="-1">

    <div class="seopulse-consent-modal__inner">
        <!-- Modal Header -->
        <div class="seopulse-consent-modal__header">
            <h2 class="seopulse-consent-modal__title" id="seopulse-modal-title"></h2>
            <button type="button" class="seopulse-consent-modal__close" id="seopulse-modal-close"
                aria-label="<?php esc_attr_e('Close preferences', 'seopulse'); ?>">
                <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                    <path d="M15 5L5 15M5 5l10 10" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                </svg>
            </button>
        </div>

        <!-- Modal Body — Categories -->
        <div class="seopulse-consent-modal__body">
            <div id="seopulse-modal-categories">
                <!-- Categories are populated by JS for i18n flexibility -->
            </div>
            <?php $this->renderServices(); ?>
            <p id="seopulse-consent-reference" style="display:none;"></p>
        </div>

        <!-- Modal Footer -->
        <div class="seopulse-consent-modal__footer">
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--reject seopulse-consent-btn--sm"
                id="seopulse-modal-reject-all">
            </button>
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--accept seopulse-consent-btn--sm"
                id="seopulse-modal-accept-all">
            </button>
            <button type="button" class="seopulse-consent-btn seopulse-consent-btn--save" id="seopulse-modal-save">
            </button>
        </div>
    </div>
</div>
        <?php
    }

    /**
     * Render the floating "Manage cookies" button
     *
     * This button is visible after the user has made their choice,
     * allowing them to reopen the preferences panel at any time.
     *
     * @return void
     */
    private function renderReopenButton(): void
    {
        ?>
<!-- SEOPulse Cookie Reopen Button -->
<button type="button" id="seopulse-consent-reopen" class="seopulse-consent-reopen" style="display:none;"
    aria-label="<?php esc_attr_e('Manage cookie preferences', 'seopulse'); ?>"
    title="<?php esc_attr_e('Manage cookies', 'seopulse'); ?>">
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true">
        <circle cx="10" cy="10" r="9" stroke="currentColor" stroke-width="1.5" />
        <circle cx="7" cy="8" r="1.5" fill="currentColor" />
        <circle cx="13" cy="7" r="1" fill="currentColor" />
        <circle cx="11" cy="13" r="1.5" fill="currentColor" />
        <circle cx="6" cy="13" r="1" fill="currentColor" />
        <circle cx="14" cy="11" r="0.8" fill="currentColor" />
    </svg>
</button>
        <?php
    }
}
?>