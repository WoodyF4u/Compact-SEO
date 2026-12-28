<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Controller;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;

\defined('_JEXEC') or die;

/**
 * AJAX endpoints: save one field, build the sitemap, update robots.txt.
 * All return JSON.
 */
class SeoController extends BaseController
{
    /**
     * Save one field of a menu item, article or image usage.
     */
    public function save(): void
    {
        $this->respond(function () {
            $input = $this->input->post;
            $type  = $input->getCmd('type');
            $id    = $input->getInt('id');
            $field = $input->getCmd('field');
            $value = $input->get('value', '', 'raw');
            $value = \is_string($value) ? $value : '';

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SaveModel $model */
            $model = $this->getModel('Save', 'Administrator', ['ignore_request' => true]);

            $result = match ($type) {
                'menu'    => $model->saveMenuItem($id, $field, $value, ['show' => $input->getString('show', '')]),
                'article' => $model->saveArticle($id, $field, $value, $input->exists('show') ? ['show' => $input->getString('show', '')] : []),
                'image'   => $model->saveImageAlt(
                    $id,
                    $input->getCmd('location'),
                    $input->getInt('index'),
                    (string) $input->get('src', '', 'raw'),
                    $value,
                    (bool) $input->getInt('decorative', 0)
                ),
                default => throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD')),
            };

            // Another address: say which redirects were made.
            if ($field === 'alias') {
                try {
                    $result['redirects'] = $this->getModel('Redirect', 'Administrator', ['ignore_request' => true])->apply();
                } catch (\Throwable $e) {
                    // The alias itself was saved; the screen then gives the tip to make the redirect by hand.
                }
            }

            // A new title or description belongs to the text as it is now.
            if (\in_array($type, ['menu', 'article'], true) && \in_array($field, ['page_title', 'meta_description'], true)) {
                try {
                    $this->getModel('Text', 'Administrator', ['ignore_request' => true])->accept($type, $id);
                } catch (\Throwable $e) {
                    // The field itself was saved; the next check picks the text up.
                }
            }

            return $result;
        }, Text::_('COM_COMPACTSEO_SAVED'));
    }

    /**
     * "Still correct": the title and description also fit the changed text.
     */
    public function textok(): void
    {
        $this->respond(function () {
            $this->getModel('Text', 'Administrator', ['ignore_request' => true])
                ->accept($this->input->post->getCmd('type'), $this->input->post->getInt('id'));

            return [];
        }, Text::_('COM_COMPACTSEO_SAVED'));
    }

    /**
     * Ignore a check, or stop ignoring it.
     */
    public function ignore(): void
    {
        $this->respond(function () {
            $input = $this->input->post;

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\IgnoreModel $model */
            $model = $this->getModel('Ignore', 'Administrator', ['ignore_request' => true]);
            $model->setIgnored(
                $input->getCmd('type'),
                $input->getInt('id'),
                (string) $input->get('field', '', 'string'),
                (bool) $input->getInt('ignore', 1)
            );

            $result = ['ignored' => $model->getKeys()];

            // "In sitemap" switched: bring sitemap.xml up to date straight away.
            if ($input->get('field', '', 'string') === \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel::EXCLUDE_FIELD) {
                /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $sitemap */
                $sitemap = $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true]);
                $result['sitemapUpdated'] = $sitemap->regenerate();
                $result['urls']           = $sitemap->getUrls();
                $result['status']         = $sitemap->getStatus();
            }

            return $result;
        }, Text::_('COM_COMPACTSEO_SAVED'));
    }

    /**
     * Store how many items are not complete, for the notification on the dashboard.
     */
    public function stats(): void
    {
        $this->respond(function () {
            $stats = ['time' => time()];

            foreach (['menu', 'articles', 'images'] as $tab) {
                $stats[$tab] = max(0, $this->input->post->getInt($tab, 0));
            }

            \CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper::storeParams(['seo_stats' => json_encode($stats)]);

            return $stats;
        }, '');
    }

    /**
     * Clean up an article text: preview (what would be removed), apply, or undo the last clean-up.
     */
    public function clean(): void
    {
        $this->respond(function () {
            $id   = $this->input->post->getInt('id', 0);
            $mode = $this->input->post->getCmd('mode', 'preview');

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\CleanModel $model */
            $model = $this->getModel('Clean', 'Administrator', ['ignore_request' => true]);

            if ($mode === 'apply') {
                return $model->apply($id, $this->input->post->getBool('first', true));
            }

            if ($mode === 'fix') {
                return $model->fixOne($id, $this->input->post->getInt('finding', -1), $this->input->post->getAlnum('hash', ''), $this->input->post->getBool('first', false));
            }

            if ($mode === 'ignore') {
                return $model->ignoreOne($id, $this->input->post->getInt('finding', -1), $this->input->post->getAlnum('hash', ''), $this->input->post->getBool('on', true));
            }

            if ($mode === 'show') {
                return $model->show($id);
            }

            if ($mode === 'undo') {
                return $model->undo($id);
            }

            return $model->preview($id);
        }, '');
    }

    /**
     * "In sitemap" on or off for several menu items at once (all items of one menu).
     * The sitemap is rebuilt once at the end.
     */
    public function ignoremany(): void
    {
        $this->respond(function () {
            $input = $this->input->post;
            $type  = $input->getCmd('type');
            $field = (string) $input->get('field', '', 'string');
            $on    = (bool) $input->getInt('ignore', 1);
            $ids   = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $input->get('ids', '', 'string'))))));

            if (!$ids || \count($ids) > 5000) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
            }

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\IgnoreModel $model */
            $model = $this->getModel('Ignore', 'Administrator', ['ignore_request' => true]);

            foreach ($ids as $id) {
                $model->setIgnored($type, $id, $field, $on);
            }

            $result = ['ignored' => $model->getKeys(), 'count' => \count($ids)];

            if ($field === \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel::EXCLUDE_FIELD) {
                /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $sitemap */
                $sitemap = $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true]);
                $result['sitemapUpdated'] = $sitemap->regenerate();
                $result['urls']           = $sitemap->getUrls();
                $result['status']         = $sitemap->getStatus();
            }

            return $result;
        }, Text::_('COM_COMPACTSEO_SAVED'));
    }

    /**
     * Write sitemap.xml and the child sitemaps to the site root.
     */
    public function sitemap(): void
    {
        $this->respond(function () {
            $this->requireAdmin();

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $model */
            $model = $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true]);

            return ['files' => $model->generate(), 'status' => $model->getStatus()];
        }, Text::_('COM_COMPACTSEO_SITEMAP_WRITTEN'));
    }

    /**
     * Add the Sitemap line to robots.txt.
     */
    public function robots(): void
    {
        $this->respond(function () {
            $this->requireAdmin();

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $model */
            $model = $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true]);
            $model->addToRobots();

            return ['status' => $model->getStatus()];
        }, Text::_('COM_COMPACTSEO_ROBOTS_WRITTEN'));
    }

    /**
     * Rename an image file and update all references to it.
     */
    public function rename(): void
    {
        $this->respond(function () {
            $this->requireAdmin();

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\RenameModel $model */
            $model  = $this->getModel('Rename', 'Administrator', ['ignore_request' => true]);
            $result = $model->rename((string) $this->input->post->get('path', '', 'raw'), $this->input->post->getString('name', ''), $this->input->post->getInt('force', 0) === 1);

            // Nothing renamed yet: the user is asked to confirm first.
            if (!empty($result['confirm'])) {
                return $result;
            }

            // The sitemap lists image addresses: bring it up to date.
            try {
                $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true])->regenerate();
            } catch (\Throwable $e) {
                // The rename itself succeeded; the sitemap is refreshed on the next save.
            }

            return $result;
        }, Text::_('COM_COMPACTSEO_RENAME_DONE'));
    }

    /**
     * Delete an old ror.xml from the site root (after the user confirmed it).
     */
    public function removeror(): void
    {
        $this->respond(function () {
            $this->requireAdmin();

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SitemapModel $model */
            $model = $this->getModel('Sitemap', 'Administrator', ['ignore_request' => true]);
            $model->deleteRor();

            return ['status' => $model->getStatus()];
        }, Text::_('COM_COMPACTSEO_ROR_DELETED'));
    }

    /**
     * IndexNow: report all sitemap pages now. Needs core.admin, like writing the sitemap.
     */
    public function indexnow(): void
    {
        $this->respond(function () {
            if (!$this->app->getIdentity()->authorise('core.admin', 'com_compactseo')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\IndexNowModel $model */
            $model = $this->getModel('IndexNow', 'Administrator', ['ignore_request' => true]);

            if (!$model->isEnabled()) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_INDEXNOW_OFF'));
            }

            $result = $model->submitAll();

            return ['indexnow' => $model->getStatus(), 'result' => $result];
        }, Text::_('COM_COMPACTSEO_INDEXNOW_SENT'));
    }

    /**
     * IndexNow: replace the key (and its file) with a new one.
     */
    public function indexnowkey(): void
    {
        $this->respond(function () {
            if (!$this->app->getIdentity()->authorise('core.admin', 'com_compactseo')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\IndexNowModel $model */
            $model  = $this->getModel('IndexNow', 'Administrator', ['ignore_request' => true]);
            $result = $model->newKey();

            return ['indexnow' => $model->getStatus(), 'result' => $result,
                'text' => Text::sprintf($result['removed'] ? 'COM_COMPACTSEO_INDEXNOW_NEWKEY_REMOVED' : 'COM_COMPACTSEO_INDEXNOW_NEWKEY', $result['new'], $result['old'])];
        }, 'COM_COMPACTSEO_ENGINE_SAVED');
    }

    /**
     * The user confirms (or undoes) that the site has been added to Google Search Console or Bing Webmaster Tools.
     */
    public function engine(): void
    {
        $this->respond(function () {
            if (!$this->app->getIdentity()->authorise('core.admin', 'com_compactseo')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SearchEngineModel $model */
            $model = $this->getModel('SearchEngine', 'Administrator', ['ignore_request' => true]);
            $model->confirm($this->input->getCmd('engine'), (bool) $this->input->getInt('done'));

            return ['engines' => $model->getStatus()];
        }, 'COM_COMPACTSEO_ENGINE_SAVED');
    }

    /**
     * The menu items, articles and images again, for when the user comes back from an edit screen.
     */
    public function lists(): void
    {
        $this->respond(function () {
            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\OverviewModel $model */
            $model = $this->getModel('Overview', 'Administrator', ['ignore_request' => true]);

            return ['menu' => $model->getMenuItems(), 'articles' => $model->getArticles(), 'images' => $model->getImages(),
                'template' => SeoHelper::templateSign()];
        }, '');
    }

    /**
     * Ask Google Gemini for a page title or meta description. Nothing is saved here.
     */
    public function suggest(): void
    {
        $this->respond(function () {
            $input = $this->input->post;

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\AiModel $model */
            $model = $this->getModel('Ai', 'Administrator', ['ignore_request' => true]);

            $aiModel = (string) $input->get('model', '', 'string');

            if ($input->getCmd('type') === 'image') {
                return $model->suggestImage((string) $input->get('path', '', 'raw'), $input->getInt('id'), $input->getCmd('field'), $aiModel);
            }

            // The button "Invisible H1" below the article text: what is in the editor now, saved or not.
            if ($input->getCmd('type') === 'editor') {
                return $model->suggestHiddenHeading(
                    (string) $input->get('title', '', 'raw'),
                    (string) $input->get('text', '', 'raw'),
                    (string) $input->get('language', '', 'string'),
                    $aiModel
                );
            }

            return $model->suggest($input->getCmd('type'), $input->getInt('id'), $input->getCmd('field'), $aiModel);
        }, Text::_('COM_COMPACTSEO_AI_DONE'));
    }

    /**
     * Copy chosen RSSEO redirects into Joomla's own redirects (com_redirect).
     */
    public function rsseoredirects(): void
    {
        $this->respond(function () {
            if (!$this->app->getIdentity()->authorise('core.create', 'com_redirect')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\RsseoModel $model */
            $model  = $this->getModel('Rsseo', 'Administrator', ['ignore_request' => true]);
            $result = $model->importRedirects((array) $this->input->post->get('ids', [], 'array'));

            return $result + ['redirects' => $model->getRedirects()];
        }, Text::_('COM_COMPACTSEO_REDIRECTS_DONE'));
    }

    private function requireAdmin(): void
    {
        if (!$this->app->getIdentity()->authorise('core.admin', 'com_compactseo')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
        }
    }

    /**
     * May the current user use Compact SEO here? The site part checks its own permission.
     */
    protected function allowed(): bool
    {
        return $this->app->getIdentity()->authorise('core.manage', 'com_compactseo');
    }

    /**
     * Run a callback after the token and access checks and send the result as JSON.
     */
    protected function respond(callable $callback, string $message): void
    {
        $this->app->mimeType = 'application/json';
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8');

        try {
            if (!Session::checkToken('post')) {
                throw new \RuntimeException(Text::_('JINVALID_TOKEN_NOTICE'));
            }

            if (!$this->allowed()) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            echo new JsonResponse($callback(), $message);
        } catch (\Throwable $e) {
            $this->app->setHeader('status', 200, true);
            echo new JsonResponse(null, trim(html_entity_decode(strip_tags($e->getMessage()), ENT_QUOTES | ENT_HTML5, 'UTF-8')), true);
        }

        $this->app->sendHeaders();
        $this->app->close();
    }
}
