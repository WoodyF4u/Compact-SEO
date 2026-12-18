<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Site\Controller;

use CompactSeo\Component\CompactSeo\Administrator\Controller\SeoController as AdminSeoController;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * The same JSON tasks as in the back end. Access: logged in with "Use on the site".
 * Each task keeps its own extra checks (edit rights per item, core.admin for files).
 */
class SeoController extends AdminSeoController
{
    public function execute($task)
    {
        $this->app->getLanguage()->load('joomla', JPATH_ADMINISTRATOR);
        $this->app->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');

        return parent::execute($task);
    }

    protected function allowed(): bool
    {
        $user = $this->app->getIdentity();

        return !$user->guest && $user->authorise('compactseo.frontend', 'com_compactseo');
    }

    /**
     * The lists again; edit buttons point to the administrator.
     */
    public function lists(): void
    {
        $this->respond(function () {
            $model = $this->factory->createModel('Overview', 'Administrator', ['ignore_request' => true]);
            $admin = Uri::root() . 'administrator/';
            $fix   = function (array $list) use ($admin) {
                foreach ($list as &$entry) {
                    $entry['editUrl'] = $admin . $entry['editUrl'];
                }

                return $list;
            };

            return ['menu' => $fix($model->getMenuItems()), 'articles' => $fix($model->getArticles()), 'images' => $model->getImages()];
        }, '');
    }

    /**
     * Models of the back end: the site has none of its own.
     */
    public function getModel($name = '', $prefix = '', $config = [])
    {
        return parent::getModel($name, 'Administrator', $config);
    }
}
