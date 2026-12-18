<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Site\Controller;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Compact SEO on the site, through a menu item. Only for logged-in users with the
 * permission "Use on the site" (Options › Permissions).
 */
class DisplayController extends BaseController
{
    protected $default_view = 'overview';

    public function display($cachable = false, $urlparams = [])
    {
        $user = $this->app->getIdentity();
        $this->app->getLanguage()->load('joomla', JPATH_ADMINISTRATOR);
        $this->app->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');

        if ($user->guest) {
            $this->app->enqueueMessage(Text::_('COM_COMPACTSEO_SITE_LOGIN'), 'notice');
            $this->app->redirect(Route::_('index.php?option=com_users&view=login&return=' . base64_encode((string) Uri::getInstance()), false));

            return $this;
        }

        if (!$user->authorise('compactseo.frontend', 'com_compactseo')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }


        $document = $this->app->getDocument();
        $view     = $this->getView('overview', $document->getType(), 'Site', ['base_path' => $this->basePath]);
        $view->setModel($this->factory->createModel('Overview', 'Administrator', ['ignore_request' => true]), true);
        if (method_exists($view, 'setDocument')) {
            $view->setDocument($document);
        } else {
            $view->document = $document;
        }

        $view->display();

        return $this;
    }
}
