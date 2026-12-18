<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Site\View\Overview;

use CompactSeo\Component\CompactSeo\Administrator\View\Overview\HtmlView as AdminHtmlView;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * The overview on the site: the same tool, without the back-end toolbar.
 */
class HtmlView extends AdminHtmlView
{
    public function display($tpl = null): void
    {
        $app             = Factory::getApplication();
        $this->adminBase = Uri::root() . 'administrator/';
        $this->ajaxUrl   = Uri::base(true) . '/index.php?option=com_compactseo&format=json&Itemid=' . $app->getInput()->getInt('Itemid');

        // A working page for editors: keep it out of search engines.
        $this->getDocument()->setMetaData('robots', 'noindex, nofollow');

        $menu = $app->getMenu()->getActive();
        $this->getDocument()->setTitle($menu ? $menu->getParams()->get('page_title', $menu->title) ?: $menu->title : 'Compact SEO');

        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
    }
}
