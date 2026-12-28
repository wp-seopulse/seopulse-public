<?php
/**
 * General tab - Core SEO fields
 *
 * Priority order: Focus Keyword → Title → Description → Robots → Canonical → Keywords
 *
 * @var array $meta
 * @var array $defaults
 * @var string $focus_keyword
  * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<!-- Focus Keyword (highest priority) -->
<div class="seopulse-meta-input-group seopulse-meta-input-group--focus">
    <label for="seopulse_focus_keyword">
        <span class="dashicons dashicons-star-filled seopulse-focus-icon"></span>
        <?php esc_html_e('Focus Keyword', 'seopulse'); ?>
    </label>
    <input type="text" name="seopulse_focus_keyword" id="seopulse_focus_keyword"
        value="<?php echo esc_attr($focus_keyword); ?>"
        class="widefat"
        placeholder="<?php esc_attr_e('e.g. best running shoes', 'seopulse'); ?>">
    <p class="description">
        <?php esc_html_e('The main keyword you want this page to rank for. Used by the content analysis engine.', 'seopulse'); ?>
    </p>
</div>

<?php
// SEO-04: primary category, only when the post has several to choose from.
$seopulse_categories = is_object_in_taxonomy(get_post_type($post), 'category') ? get_the_category($post->ID) : [];
if (is_array($seopulse_categories) && count($seopulse_categories) > 1) :
    $seopulse_primary = \SEOPulse\Modules\MetaSeo\PrimaryCategory::resolve(array_values($seopulse_categories), $post->ID);
    $seopulse_chosen  = (int) get_post_meta($post->ID, \SEOPulse\Modules\MetaSeo\PrimaryCategory::META, true);
    ?>
<div class="seopulse-meta-input-group">
    <label for="seopulse_primary_category"><?php esc_html_e('Primary category', 'seopulse'); ?></label>
    <select name="seopulse_primary_category" id="seopulse_primary_category" class="widefat">
        <option value="0">
            <?php
            /* translators: %s: category name */
            echo esc_html(sprintf(__('Automatic (%s)', 'seopulse'), $seopulse_primary ? $seopulse_primary->name : ''));
            ?>
        </option>
        <?php foreach ($seopulse_categories as $seopulse_category) : ?>
            <option value="<?php echo esc_attr((string) $seopulse_category->term_id); ?>" <?php selected($seopulse_chosen, (int) $seopulse_category->term_id); ?>>
                <?php echo esc_html($seopulse_category->name); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <p class="description">
        <?php esc_html_e('The category used in the breadcrumb, in the address when it contains the category, and for the {category} variable. Save the post after changing its categories to see them here.', 'seopulse'); ?>
    </p>
</div>
<?php endif; ?>

<div class="seopulse-meta-input-group">
    <label
        for="seopulse_meta_title"><?php esc_html_e('Meta Title', 'seopulse'); ?></label>
    <input type="text" name="seopulse_meta_seo[title]" id="seopulse_meta_title"
        value="<?php echo esc_attr($meta['title'] ?? ''); ?>"
        class="widefat" maxlength="60" data-seopulse-vars
        placeholder="<?php echo esc_attr($defaults['title']); ?>">
    <p class="description">
        <?php esc_html_e('Recommended: 50-60 characters.', 'seopulse'); ?>
        <span class="seopulse-char-count" data-field="seopulse_meta_title">0/60</span>
    </p>
</div>

<div class="seopulse-meta-input-group">
    <label
        for="seopulse_meta_description"><?php esc_html_e('Meta Description', 'seopulse'); ?></label>
    <textarea name="seopulse_meta_seo[description]" id="seopulse_meta_description" class="widefat" rows="3"
        maxlength="160" data-seopulse-vars
        placeholder="<?php echo esc_attr($defaults['description']); ?>"><?php echo esc_textarea($meta['description'] ?? ''); ?></textarea>
    <p class="description">
        <?php esc_html_e('Recommended: 150-160 characters.', 'seopulse'); ?>
        <span class="seopulse-char-count" data-field="seopulse_meta_description">0/160</span>
    </p>
</div>

<?php
// Robots: one switch per directive. The other stored directives (noarchive, max-snippet...) are kept on save.
$seopulse_robots_switches = \SEOPulse\Modules\MetaSeo\RobotsDirectives::switches((string) ($meta['robots'] ?? ''));
$seopulse_robots_options  = \SEOPulse\Modules\MetaSeo\MetaSeoDefaults::get_robots_directive_options();
?>
<fieldset class="seopulse-meta-input-group seopulse-robots-switches">
    <legend><?php esc_html_e('Robots Directive', 'seopulse'); ?></legend>
    <input type="hidden" name="seopulse_robots_switches[present]" value="1">
    <?php foreach ($seopulse_robots_options as $seopulse_directive => $seopulse_option) : ?>
    <p>
        <label for="seopulse_robots_<?php echo esc_attr($seopulse_directive); ?>">
            <input type="checkbox"
                name="seopulse_robots_switches[<?php echo esc_attr($seopulse_directive); ?>]"
                id="seopulse_robots_<?php echo esc_attr($seopulse_directive); ?>"
                value="1" <?php checked(!empty($seopulse_robots_switches[ $seopulse_directive ])); ?>>
            <?php echo esc_html($seopulse_option['label']); ?>
        </label>
        <span class="description" style="display:block;margin-inline-start:24px;"><?php echo esc_html($seopulse_option['help']); ?></span>
    </p>
    <?php endforeach; ?>
    <p class="description">
        <?php esc_html_e('Leave everything off to follow the default of this content type (index, follow).', 'seopulse'); ?>
    </p>
</fieldset>

<div class="seopulse-meta-input-group">
    <label
        for="seopulse_meta_canonical"><?php esc_html_e('Canonical URL', 'seopulse'); ?></label>
    <input type="url" name="seopulse_meta_seo[canonical]" id="seopulse_meta_canonical"
        value="<?php echo esc_attr($meta['canonical'] ?? ''); ?>"
        class="widefat"
        placeholder="<?php echo esc_attr($defaults['canonical']); ?>">
    <p class="description">
        <?php esc_html_e('Leave empty to use the default permalink. Set this to avoid duplicate content issues.', 'seopulse'); ?>
    </p>
</div>

<div class="seopulse-meta-input-group">
    <label
        for="seopulse_meta_keywords"><?php esc_html_e('Meta Keywords', 'seopulse'); ?>
        <span
            class="seopulse-field-badge"><?php esc_html_e('optional', 'seopulse'); ?></span>
    </label>
    <input type="text" name="seopulse_meta_seo[keywords]" id="seopulse_meta_keywords"
        value="<?php echo esc_attr($meta['keywords'] ?? ''); ?>"
        class="widefat"
        placeholder="<?php echo esc_attr($defaults['keywords']); ?>">
    <p class="description">
        <?php esc_html_e('Comma-separated keywords. Most search engines ignore this tag, but it can help internal organization.', 'seopulse'); ?>
    </p>
</div>
<?php
// Redirection of this content (only when the Redirections module is on and the user may set it).
$seopulse_redirect_post    = isset($post) && $post instanceof \WP_Post ? $post : get_post();
$seopulse_post_redirect    = new \SEOPulse\Modules\Redirections\PostRedirect();
$seopulse_redirect_state   = ($seopulse_redirect_post instanceof \WP_Post && $seopulse_post_redirect->userMayEdit($seopulse_redirect_post))
    ? $seopulse_post_redirect->get($seopulse_redirect_post)
    : null;
if (is_array($seopulse_redirect_state) && $seopulse_redirect_state['available']) :
    ?>
<fieldset class="seopulse-meta-input-group seopulse-post-redirect">
    <legend><?php esc_html_e('Redirection', 'seopulse'); ?></legend>
    <input type="hidden" name="seopulse_post_redirect[present]" value="1">
    <p>
        <label for="seopulse_post_redirect_enabled">
            <input type="checkbox" name="seopulse_post_redirect[enabled]" id="seopulse_post_redirect_enabled" value="1"
                <?php checked($seopulse_redirect_state['enabled']); ?>>
            <?php esc_html_e('Redirect this content to another address', 'seopulse'); ?>
        </label>
    </p>
    <p>
        <label for="seopulse_post_redirect_target"><?php esc_html_e('Destination', 'seopulse'); ?></label>
        <input type="text" class="widefat" name="seopulse_post_redirect[target_url]" id="seopulse_post_redirect_target"
            value="<?php echo esc_attr($seopulse_redirect_state['target_url']); ?>"
            placeholder="https://example.com/new-page/">
    </p>
    <p>
        <label for="seopulse_post_redirect_type"><?php esc_html_e('Type', 'seopulse'); ?></label>
        <select name="seopulse_post_redirect[redirect_type]" id="seopulse_post_redirect_type">
            <option value="301" <?php selected($seopulse_redirect_state['redirect_type'], 301); ?>><?php esc_html_e('301 - Moved permanently', 'seopulse'); ?></option>
            <option value="302" <?php selected($seopulse_redirect_state['redirect_type'], 302); ?>><?php esc_html_e('302 - Found (temporary)', 'seopulse'); ?></option>
            <option value="307" <?php selected($seopulse_redirect_state['redirect_type'], 307); ?>><?php esc_html_e('307 - Temporary redirect', 'seopulse'); ?></option>
            <option value="308" <?php selected($seopulse_redirect_state['redirect_type'], 308); ?>><?php esc_html_e('308 - Permanent redirect', 'seopulse'); ?></option>
        </select>
    </p>
    <p class="description">
        <?php esc_html_e('Visitors and search engines who open this content are sent to the destination. The rule also appears in the Redirections screen.', 'seopulse'); ?>
    </p>
</fieldset>
<?php endif; ?>

<?php
// Sitemap settings of this content (only when the Sitemap module is on).
$seopulse_sitemap_post = isset($post) && $post instanceof \WP_Post ? $post : get_post();
if ($seopulse_sitemap_post instanceof \WP_Post && \SEOPulse\Core\Module\ModuleManager::instance()->isModuleEnabled('sitemap')) :
    $seopulse_sitemap = \SEOPulse\Modules\Sitemap\PostSitemapSettings::get((int) $seopulse_sitemap_post->ID);
    $seopulse_freqs   = [
        'always'  => __('Always', 'seopulse'),
        'hourly'  => __('Hourly', 'seopulse'),
        'daily'   => __('Daily', 'seopulse'),
        'weekly'  => __('Weekly', 'seopulse'),
        'monthly' => __('Monthly', 'seopulse'),
        'yearly'  => __('Yearly', 'seopulse'),
        'never'   => __('Never', 'seopulse'),
    ];
    ?>
<fieldset class="seopulse-meta-input-group seopulse-sitemap-fields">
    <legend><?php esc_html_e('Sitemap', 'seopulse'); ?></legend>
    <input type="hidden" name="seopulse_sitemap_box" value="1">
    <p>
        <label for="seopulse_exclude_sitemap">
            <input type="checkbox" name="seopulse_exclude_sitemap" id="seopulse_exclude_sitemap" value="1" <?php checked($seopulse_sitemap['exclude']); ?>>
            <?php esc_html_e('Exclude from sitemap', 'seopulse'); ?>
        </label>
    </p>
    <p>
        <label for="seopulse_sitemap_priority"><?php esc_html_e('Priority', 'seopulse'); ?></label>
        <select name="seopulse_sitemap_priority" id="seopulse_sitemap_priority">
            <option value=""><?php esc_html_e('Default', 'seopulse'); ?></option>
            <?php foreach (\SEOPulse\Modules\Sitemap\PostSitemapSettings::PRIORITIES as $seopulse_p) : ?>
                <option value="<?php echo esc_attr($seopulse_p); ?>" <?php selected($seopulse_sitemap['priority'], $seopulse_p); ?>><?php echo esc_html($seopulse_p); ?></option>
            <?php endforeach; ?>
        </select>
    </p>
    <p>
        <label for="seopulse_sitemap_changefreq"><?php esc_html_e('Change Frequency', 'seopulse'); ?></label>
        <select name="seopulse_sitemap_changefreq" id="seopulse_sitemap_changefreq">
            <option value=""><?php esc_html_e('Default', 'seopulse'); ?></option>
            <?php foreach ($seopulse_freqs as $seopulse_value => $seopulse_label) : ?>
                <option value="<?php echo esc_attr($seopulse_value); ?>" <?php selected($seopulse_sitemap['changefreq'], $seopulse_value); ?>><?php echo esc_html($seopulse_label); ?></option>
            <?php endforeach; ?>
        </select>
    </p>
    <?php if ($seopulse_sitemap['news_enabled']) : ?>
    <p class="description">
        <?php esc_html_e('This article will be included in the Google News sitemap if published recently.', 'seopulse'); ?>
    </p>
    <?php endif; ?>
</fieldset>
<?php endif; ?>
