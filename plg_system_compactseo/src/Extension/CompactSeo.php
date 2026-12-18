<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\System\CompactSeo\Extension;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * Keeps the Compact SEO sitemap up to date: rebuilds it after content that
 * appears in the sitemap is saved, (un)published or deleted.
 */
final class CompactSeo extends CMSPlugin implements SubscriberInterface
{
    /** Contexts that change what is in the sitemap. */
    private const CONTEXTS = [
        'com_content.article',
        'com_content.form',
        'com_menus.item',
        'com_categories.category',
        'com_content.category',
    ];

    /** Only rebuild once per request, at the end. */
    private bool $pending = false;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentAfterSave'     => 'onContentChange',
            'onContentAfterDelete'   => 'onContentChange',
            'onContentChangeState'   => 'onContentChange',
            'onCategoryChangeState'  => 'onContentChange',
        ];
    }

    public function onContentChange(EventInterface $event): void
    {
        $context = method_exists($event, 'getContext') ? $event->getContext() : (string) ($event->getArgument('context') ?? $event->getArgument('0') ?? '');

        // onCategoryChangeState passes the extension (com_content) instead of a context.
        if ($event->getName() === 'onCategoryChangeState') {
            $context = 'com_content.category';
        }

        // A file or folder deleted in the Media Manager: tidy Compact SEO's image redirects in .htaccess.
        if ($event->getName() === 'onContentAfterDelete' && str_starts_with((string) $context, 'com_media.')) {
            if (!$this->cleaning && ComponentHelper::isEnabled('com_compactseo')) {
                $this->cleaning = true;
                register_shutdown_function([$this, 'cleanRedirects']);
            }

            return;
        }

        if (!\in_array($context, self::CONTEXTS, true) || !ComponentHelper::isEnabled('com_compactseo')) {
            return;
        }

        if ($this->pending) {
            return;
        }

        $this->pending = true;

        // Rebuild when PHP finishes, so a batch (e.g. publishing 20 articles) gives one rebuild,
        // also when the request ends with exit() as JSON/AJAX responses do.
        register_shutdown_function([$this, 'rebuild']);
    }

    /** @var bool  Redirect clean-up already planned for this request. */
    private bool $cleaning = false;

    /**
     * @internal  Called at shutdown.
     */
    public function cleanRedirects(): void
    {
        try {
            $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Rename', 'Administrator', ['ignore_request' => true])->cleanRedirects();
        } catch (\Throwable $e) {
            Log::add('Compact SEO redirects: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }
    }

    /**
     * @internal  Called at shutdown.
     */
    public function rebuild(): void
    {
        try {
            $model = $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Sitemap', 'Administrator', ['ignore_request' => true]);
            $model->regenerate();
        } catch (\Throwable $e) {
            // Never break saving content because of the sitemap.
            Log::add('Compact SEO sitemap: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }
    }
}
