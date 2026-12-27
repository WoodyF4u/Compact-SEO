<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\View\Overview;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;

\defined('_JEXEC') or die;

/**
 * The overview with the tabs menu items, articles, images and sitemap.
 */
class HtmlView extends BaseHtmlView
{
    /** @var string  Installed version, shown top right. */
    public string $version = '';

    /** @var array  Options that differ from the recommended values. */
    public array $deviations = [];

    /** @var bool  May the user change the options? */
    public bool $canOptions = false;

    /** @var bool  May the user write the sitemap and robots.txt? */
    public bool $canAdmin = false;

    /** @var bool  Is there an RSSEO table to import from? */
    public bool $hasRsseo = false;

    /** @var array  Other SEO extensions still enabled (RSSEO, Route 66, 4SEO). */
    public array $otherSeo = [];

    /** @var string  Prefix for links to the administrator: empty in the back end, the full URL on the site. */
    protected string $adminBase = '';

    /** @var string  Address the script posts its JSON requests to. */
    protected string $ajaxUrl = '';

    public function display($tpl = null): void
    {
        /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\OverviewModel $model */
        $model = $this->getModel();
        $app   = Factory::getApplication();
        $user  = $app->getIdentity();

        /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $sitemap */
        $sitemap = $app->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Sitemap', 'Administrator', ['ignore_request' => true]);

        // Loaded invisibly by the dashboard notification: only the lists and the checks, nothing else.
        $statsOnly = !$this->adminBase && $app->getInput()->getInt('statsonly', 0) === 1;

        $this->version  = SeoHelper::getVersion();
        $this->canAdmin   = $user->authorise('core.admin', 'com_compactseo');
        $this->otherSeo   = SeoHelper::otherSeoExtensions();
        $this->canOptions = !$this->adminBase && $user->authorise('core.options', 'com_compactseo');
        $this->deviations = SeoHelper::getDeviations();

        try {
            $urls = $statsOnly ? ['pages' => [], 'articles' => []] : $sitemap->getUrls();
        } catch (\Throwable $e) {
            $urls = ['pages' => [], 'articles' => [], 'error' => $e->getMessage()];
        }

        // Background tidy-up: image redirects to files that no longer exist leave .htaccess.
        if ($this->canAdmin && !$statsOnly) {
            try {
                $app->bootComponent('com_compactseo')->getMVCFactory()
                    ->createModel('Rename', 'Administrator', ['ignore_request' => true])->cleanRedirects();
            } catch (\Throwable $e) {
                // Never stop the overview for this.
            }
        }

        $menu     = $model->getMenuItems();
        $articles = $model->getArticles();

        // On the site, the edit buttons open the administrator.
        if ($this->adminBase) {
            foreach ([&$menu, &$articles] as &$list) {
                foreach ($list as &$entry) {
                    $entry['editUrl'] = $this->adminBase . $entry['editUrl'];
                }
                unset($entry);
            }
            unset($list);
        }

        /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\RsseoModel $rsseoModel */
        $rsseoModel = $app->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Rsseo', 'Administrator', ['ignore_request' => true]);
        $rsseo = null;

        try {
            $this->hasRsseo = !$statsOnly && $rsseoModel->isAvailable();

            // One import tab; each source that is (or was) installed can be chosen there.
            if ($this->hasRsseo) {
                $rsseo = ['sources' => [],
                    'pluginUrl'    => $this->adminBase . 'index.php?option=com_plugins&view=plugins&filter[folder]=system&filter[search]=redirect',
                    'redirectsUrl' => $this->adminBase . 'index.php?option=com_redirect&view=links'];

                foreach ($rsseoModel->getSources() as $source) {
                    $data         = $rsseoModel->getCandidates($menu, $articles, $source);
                    $data['name'] = $rsseoModel::SOURCES[$source]['name'];

                    if ($source === 'rsseo') {
                        $data['redirects'] = $rsseoModel->getRedirects();
                    }

                    $rsseo['sources'][$source] = $data;
                }
            }
        } catch (\Throwable $e) {
            $this->hasRsseo = false;
        }

        $document = $this->getDocument();
        $document->addScriptOptions('com_compactseo', [
            'rules'    => SeoHelper::getRules(),
            // Other value = the template changed: the H1 on the pages is read again.
            'templateSign' => SeoHelper::templateSign(),
            'menu'     => $menu,
            'articles' => $articles,
            'rsseo'    => $rsseo,
            'images'   => $model->getImages(),
            'ignored'  => $app->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Ignore', 'Administrator', ['ignore_request' => true])->getKeys(),
            'sitemap'  => ['urls' => $urls, 'status' => $statsOnly ? [] : $sitemap->getStatus(), 'canAdmin' => $this->canAdmin,
                'indexnow' => $statsOnly ? [] : $app->bootComponent('com_compactseo')->getMVCFactory()
                    ->createModel('IndexNow', 'Administrator', ['ignore_request' => true])->getStatus(),
                'engines' => $statsOnly ? [] : $app->bootComponent('com_compactseo')->getMVCFactory()
                    ->createModel('SearchEngine', 'Administrator', ['ignore_request' => true])->getStatus(),
                'optionsUrl' => $this->canOptions ? Route::_('index.php?option=com_config&view=component&component=com_compactseo', false) : '',
                'articlesOn' => (bool) \Joomla\CMS\Component\ComponentHelper::getParams('com_compactseo')->get('sitemap_articles', 1)],
            'ai'       => \CompactSeo\Component\CompactSeo\Administrator\Model\AiModel::isConfigured()
                ? \CompactSeo\Component\CompactSeo\Administrator\Model\AiModel::models() : false,
            'url'      => $this->ajaxUrl ?: Route::_('index.php?option=com_compactseo&format=json', false),
            'adminBase' => $this->adminBase,
            'help'     => $this->helpBase(),
            // For the "Proposal" of a page title: Joomla may already add the site name itself.
            'statsOn'       => !$this->adminBase,
            'statsOnly'     => $statsOnly,
            'siteName'      => (string) \Joomla\CMS\Factory::getApplication()->get('sitename', ''),
            'siteNameTitle' => (int) \Joomla\CMS\Factory::getApplication()->get('sitename_pagetitles', 0),
            // The "not yet added to Google/Bing" notice: only in the back end, for those who can act on it.
            'enginesNotice' => !$this->adminBase && $this->canAdmin,
            'token'    => Session::getFormToken(),
        ]);

        foreach ($this->getJsStrings() as $key) {
            Text::script($key);
        }

        $wa = $document->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_compactseo');
        $wa->useStyle('com_compactseo.admin')->useScript('com_compactseo.admin');

        $this->addToolbar();

        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_COMPACTSEO'), 'search');

        if (Factory::getApplication()->getIdentity()->authorise('core.options', 'com_compactseo')) {
            $this->getDocument()->getToolbar()->preferences('com_compactseo');
        }

        // Help page shipped with the component (administrator/components/com_compactseo/help/).
        $this->getDocument()->getToolbar()->help('overview', true);
    }

    /**
     * Language strings used by the script.
     */
    /**
     * Folder of the help pages in the user's language (English when there is none).
     */
    private function helpBase(): string
    {
        $tag  = Factory::getApplication()->getLanguage()->getTag();
        $dir  = JPATH_ADMINISTRATOR . '/components/com_compactseo/help/';
        $tag  = is_file($dir . $tag . '/overview.html') ? $tag : 'en-GB';

        return rtrim(\Joomla\CMS\Uri\Uri::root(true), '/') . '/administrator/components/com_compactseo/help/' . $tag . '/';
    }

    private function getJsStrings(): array
    {
        $file = JPATH_ADMINISTRATOR . '/components/com_compactseo/language/en-GB/com_compactseo.ini';
        $keys = [];

        foreach (file($file) ?: [] as $line) {
            if (preg_match('/^(COM_COMPACTSEO_JS_[A-Z0-9_]+)\s*=/', $line, $m)) {
                $keys[] = $m[1];
            }
        }

        return array_merge($keys, ['JPUBLISHED', 'JUNPUBLISHED', 'JARCHIVED', 'JACTION_EDIT']);
    }
}
