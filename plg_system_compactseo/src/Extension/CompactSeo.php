<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\System\CompactSeo\Extension;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * Keeps the Compact SEO sitemap up to date: rebuilds it after content that
 * appears in the sitemap is saved, (un)published or deleted. On the site it adds the verification
 * codes and the invisible H1 of pages that have none of their own.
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
            'onContentBeforeSave'    => 'onContentBeforeSave',
            'onContentAfterSave'     => 'onContentChange',
            'onContentAfterDelete'   => 'onContentChange',
            'onContentChangeState'   => 'onContentChange',
            'onCategoryChangeState'  => 'onContentChange',
            'onBeforeCompileHead'    => 'onBeforeCompileHead',
            'onAfterDispatch'        => 'addHiddenHeading',
            'onAfterRender'          => 'checkHiddenHeading',
        ];
    }

    /** @var string  The invisible H1 placed on this page. */
    private string $hiddenHeading = '';

    /**
     * Invisible H1, when chosen for this page in Compact SEO: before the content, and only when
     * the content has no H1 of its own.
     */
    public function addHiddenHeading(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html' || !ComponentHelper::isEnabled('com_compactseo')) {
            return;
        }

        try {
            $document = $app->getDocument();
            $content  = (string) $document->getBuffer('component');

            if (preg_match('#<h1[\s>]#i', $content)) {
                return;
            }

            $text = $app->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Heading', 'Administrator', ['ignore_request' => true])->getText($app);

            if ($text === '') {
                return;
            }

            $this->hiddenHeading = '<h1 class="cs-h1-hidden">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</h1>';

            // Out of sight, but still read by screen readers (display:none would hide it from them too).
            $document->getWebAssetManager()->addInlineStyle(
                '.cs-h1-hidden{position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;'
                . 'border:0!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;clip-path:inset(50%)!important;white-space:nowrap!important}',
                ['name' => 'plg_system_compactseo.h1']
            );
            $document->setBuffer($this->hiddenHeading . $content, ['type' => 'component']);
        } catch (\Throwable $e) {
            // Never break a page because of a heading.
            $this->hiddenHeading = '';
            Log::add('Compact SEO H1: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }
    }

    /**
     * The template or a module turns out to print an H1 as well: leave ours out, so there is only one.
     */
    public function checkHiddenHeading(): void
    {
        if ($this->hiddenHeading === '') {
            return;
        }

        $app  = $this->getApplication();
        $body = (string) $app->getBody();

        if (preg_match_all('#<h1[\s>]#i', $body) > 1) {
            $app->setBody(str_replace($this->hiddenHeading, '', $body));
        }
    }

    /**
     * Verification codes for Google Search Console and Bing Webmaster Tools (from the options)
     * as meta tags on the website, so the site can be verified without uploading a file.
     */
    public function onBeforeCompileHead(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html' || !ComponentHelper::isEnabled('com_compactseo')) {
            return;
        }

        $class = 'CompactSeo\\Component\\CompactSeo\\Administrator\\Model\\SearchEngineModel';

        if (!class_exists($class)) {
            $app->bootComponent('com_compactseo');
        }

        if (!class_exists($class)) {
            return;
        }

        foreach ($class::META as $engine => $name) {
            $code = $class::code($engine);

            if ($code !== '') {
                $app->getDocument()->setMetaData($name, $code);
            }
        }
    }

    /** @var bool  Pages get another address in this request. */
    private bool $moving = false;

    /**
     * An alias, category or parent is going to change: note the addresses visitors know now, so they
     * can be redirected to the new ones.
     */
    public function onContentBeforeSave(EventInterface $event): void
    {
        $arg = fn (string $name, int $pos) => $event->hasArgument($name) ? $event->getArgument($name) : ($event->hasArgument((string) $pos) ? $event->getArgument((string) $pos) : null);

        $type = match ((string) $arg('context', 0)) {
            'com_content.article', 'com_content.form' => 'article',
            'com_menus.item' => 'menu',
            'com_categories.category' => 'category',
            default => '',
        };
        $item = $arg('subject', 1) ?? $arg('item', 1);

        if ($type === '' || !\is_object($item) || $arg('isNew', 2) || !ComponentHelper::isEnabled('com_compactseo')) {
            return;
        }

        try {
            if ($this->redirectModel()->capture($type, $item)) {
                $this->moving = true;
            }
        } catch (\Throwable $e) {
            // Never stop saving because of a redirect.
            Log::add('Compact SEO redirect: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }
    }

    private function redirectModel(): object
    {
        return $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Redirect', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * Tell the user in the edit screens of Joomla that the old address keeps working.
     */
    private function redirectMessage(string $context): void
    {
        $app = $this->getApplication();

        if (!$this->moving || !$app->isClient('administrator') || $app->getInput()->getCmd('format', 'html') !== 'html') {
            return;
        }

        $this->moving = false;

        try {
            // The path of a menu item is only stored after this event: there another alias always is another address.
            if ($context !== 'com_menus.item' && !$this->redirectModel()->hasMoved()) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        $this->loadLanguage('plg_system_compactseo');
        $active = PluginHelper::isEnabled('system', 'redirect');
        $app->enqueueMessage(Text::_($active ? 'PLG_SYSTEM_COMPACTSEO_REDIRECTED' : 'PLG_SYSTEM_COMPACTSEO_REDIRECTED_OFF'), $active ? 'info' : 'warning');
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

        if ($event->getName() === 'onContentAfterSave') {
            $this->redirectMessage((string) $context);
        }

        $this->collect($event, (string) $context);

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

    /** @var array  Addresses of the items changed in this request (for IndexNow). */
    private array $changed = [];

    /** @var array  Items whose address is looked up at the end: ['article' => [id...], 'menu' => [id...]]. */
    private array $later = ['article' => [], 'menu' => []];

    /**
     * Remember which article or menu item changed. Saved and deleted items carry their data in the
     * event; for (un)publishing only the ids are known, so their address is looked up at the end.
     */
    private function collect(EventInterface $event, string $context): void
    {
        $type = match ($context) {
            'com_content.article', 'com_content.form' => 'article',
            'com_menus.item' => 'menu',
            default => '',
        };

        if ($type === '') {
            return;
        }

        $arg = fn (string $name, int $pos) => $event->hasArgument($name) ? $event->getArgument($name) : ($event->hasArgument((string) $pos) ? $event->getArgument((string) $pos) : null);

        if ($event->getName() === 'onContentChangeState') {
            foreach ((array) $arg('pks', 1) as $id) {
                $this->later[$type][(int) $id] = true;
            }

            return;
        }

        $item = $arg('subject', 1) ?? $arg('item', 1);

        if (!\is_object($item) || empty($item->id)) {
            return;
        }

        try {
            $sitemap = $this->sitemapModel();
            $url     = $type === 'article'
                ? $sitemap->articleUrl((int) $item->id, (string) ($item->alias ?? ''), (int) ($item->catid ?? 0), (string) ($item->language ?? '*'))
                : $sitemap->pageUrl((int) $item->id);

            if ($url) {
                $this->changed[$url] = true;
            }
        } catch (\Throwable $e) {
            // A deleted item may no longer be routable: the sitemap comparison still catches it.
            if ($event->getName() !== 'onContentAfterDelete') {
                $this->later[$type][(int) $item->id] = true;
            }
        }
    }

    private function sitemapModel(): object
    {
        return $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Sitemap', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * @internal  Called at shutdown.
     */
    public function rebuild(): void
    {
        // First the redirects: this also makes the sitemap below use the new addresses.
        try {
            $this->redirectModel()->apply();
        } catch (\Throwable $e) {
            Log::add('Compact SEO redirect: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }

        $indexNow = null;
        $before   = [];

        try {
            $model    = $this->sitemapModel();
            $indexNow = $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('IndexNow', 'Administrator', ['ignore_request' => true]);
            $indexNow = $indexNow->isEnabled() ? $indexNow : null;

            // The sitemap on disk is the state before this change: needed to see what disappeared.
            if ($indexNow) {
                $before = $model->fileUrls();
            }

            $model->regenerate();
        } catch (\Throwable $e) {
            // Never break saving content because of the sitemap.
            Log::add('Compact SEO sitemap: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }

        if (!$indexNow) {
            return;
        }

        try {
            $this->reportChanges($model, $indexNow, $before);
        } catch (\Throwable $e) {
            Log::add('Compact SEO IndexNow: ' . $e->getMessage(), Log::WARNING, 'compactseo');
        }
    }

    /**
     * Tell IndexNow what changed: the saved items that are (or were) in the sitemap, new pages
     * in the sitemap and pages that left it (deleted, unpublished, no longer public).
     */
    private function reportChanges(object $sitemap, object $indexNow, array $before): void
    {
        foreach ($this->later['menu'] as $id => $x) {
            if ($url = $sitemap->pageUrl((int) $id)) {
                $this->changed[$url] = true;
            }
        }

        if ($this->later['article']) {
            $db   = $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Sitemap', 'Administrator', ['ignore_request' => true])->getDatabase();
            $rows = $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'alias', 'catid', 'language']))
                ->from($db->quoteName('#__content'))
                ->whereIn($db->quoteName('id'), array_map('intval', array_keys($this->later['article']))))->loadObjectList();

            foreach ($rows as $row) {
                $this->changed[$sitemap->articleUrl((int) $row->id, (string) $row->alias, (int) $row->catid, (string) $row->language)] = true;
            }
        }

        $urls  = $sitemap->getUrls();
        $now   = array_column(array_merge($urls['pages'] ?? [], $urls['articles'] ?? []), 'loc');
        $known = array_flip(array_merge($now, $before));
        $send  = array_filter(array_keys($this->changed), fn ($u) => isset($known[$u]));

        if ($before) {
            $send = array_merge($send, array_diff($now, $before), array_diff($before, $now));
        }

        if ($send) {
            $indexNow->submit(array_values(array_unique($send)), 'auto');
        }
    }
}
