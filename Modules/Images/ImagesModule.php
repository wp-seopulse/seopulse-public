<?php

/**
 * Images module — Image SEO.
 *
 * Alt text and title on images, the upload automation (alt, title, caption, description, clean file names),
 * the diagnostic of the media library and the attachment page redirect. Until 2.1.1 all of this was part of
 * Meta SEO; it keeps working on the same sites: the module follows Meta SEO and is on by default.
 *
 * The admin screen (Admin\Images\ImagesPage), the media library columns (Admin\Images\MediaLibraryAlt) and the
 * REST routes (Api\Images\*) are loaded only while this module is enabled.
 *
 * @package SEOPulse\Modules\Images
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Images;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Contracts\ModuleInterface;
use SEOPulse\Modules\MetaSeo\ImageSeoRenderer;
use SEOPulse\Services\ImageAltFiller;

/**
 * ImagesModule class
 */
#[
    AsModule(
        key: 'images',
        label: 'Images SEO',
        description:
            'Alt text and titles for images, automatic texts and clean file names on upload, image diagnostic and '
            . 'attachment page redirects.',
        icon: 'dashicons-format-image',
        pro: false,
        default: true,
        requires: ['meta_seo'],
        namespace: 'SEOPulse\\Modules\\Images\\',
    ),
]
class ImagesModule implements ModuleInterface
{
    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'images';
    }

    /**
     * {@inheritDoc}
     */
    public function hooks(): void
    {
        // Texts and file name on upload
        (new ImageAltFiller())->register_hooks();

        // Alt / title formats on the front end and automatic rename
        (new ImageSeoRenderer())->hooks();

        // Attachment pages
        (new AttachmentRedirect())->hooks();
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
    }
}
