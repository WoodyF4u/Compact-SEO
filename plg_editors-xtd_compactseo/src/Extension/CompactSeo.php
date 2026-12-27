<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\EditorsXtd\CompactSeo\Extension;

use CompactSeo\Component\CompactSeo\Administrator\Model\AiModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Editor\Button\Button;
use Joomla\CMS\Event\Editor\EditorButtonsSetupEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Button below the text of an article: puts an H1 in the text that visitors do not see.
 */
final class CompactSeo extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onEditorButtonsSetup' => 'onEditorButtonsSetup'];
    }

    public function onEditorButtonsSetup(EditorButtonsSetupEvent $event): void
    {
        $app      = $this->getApplication();
        $disabled = $event->getDisabledButtons();

        // Only for the text of an article: the heading belongs to a page.
        if (
            \in_array('compactseo', $disabled, true)
            || $app->getInput()->getCmd('option') !== 'com_content'
            || !\in_array($app->getInput()->getCmd('view'), ['article', 'form'], true)
            || $event->getEditorId() !== 'jform_articletext'
        ) {
            return;
        }

        $this->loadLanguage('plg_editors-xtd_compactseo', JPATH_PLUGINS . '/editors-xtd/compactseo');

        foreach (['BUTTON', 'WHY', 'TEXT', 'HIDE_TITLE', 'HIDE_TITLE_NOTE', 'OTHER_H1', 'MENU_SHOWS', 'MENU_TITLE', 'MENU_HEADING', 'MENU_AND', 'MENU_OPEN', 'ADD', 'UPDATE', 'REMOVE', 'CANCEL', 'ADDED', 'REMOVED'] as $key) {
            Text::script('PLG_EDITORS-XTD_COMPACTSEO_' . $key);
        }

        $this->prepareMenu();
        $this->prepareAi();

        $wa = $app->getDocument()->getWebAssetManager();

        // The button layout loads the asset "editor-button.<button name>" by itself.
        if (!$wa->assetExists('script', 'editor-button.compactseo')) {
            $wa->registerScript(
                'editor-button.compactseo',
                'plg_editors-xtd_compactseo/button.js',
                ['version' => 'auto'],
                ['type' => 'module'],
                ['editors', 'messages']
            );
        }

        $event->getButtonsRegistry()->add(new Button('compactseo', [
            'action'  => 'compactseo-h1',
            'text'    => Text::_('PLG_EDITORS-XTD_COMPACTSEO_BUTTON'),
            'icon'    => 'eye-slash',
            'iconSVG' => '<svg viewBox="0 0 24 24" width="24" height="24"><path d="M3 5h2.5v5.5h5V5H13v14h-2.5v-6h-5v6H3zM18 8h2v11h-2.5v-8L15 12V9.8z"/></svg>',
            'name'    => 'editors-xtd_compactseo',
        ]));
    }

    /**
     * Menu items that show this article and still put a visible title above the text. On the page of its own
     * menu item that menu item decides, not the article: the dialog says so, with a link to the menu item.
     */
    private function prepareMenu(): void
    {
        $app = $this->getApplication();
        $id  = $app->getInput()->getInt('a_id', 0) ?: $app->getInput()->getInt('id', 0);

        if (!$id) {
            return;
        }

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'title', 'link', 'params']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('link') . ' LIKE ' . $db->quote('index.php?option=com_content&view=article%'))
                ->order($db->quoteName('id'));
            $rows = $db->setQuery($query)->loadObjectList();
        } catch (\Throwable $e) {
            // The button works without this notice.
            return;
        }

        $globalTitle   = ComponentHelper::getParams('com_content')->get('show_title', 1);
        $globalHeading = ComponentHelper::getParams('com_menus')->get('show_page_heading', 0);
        $mayEdit       = $app->isClient('administrator') && $app->getIdentity()->authorise('core.edit', 'com_menus');
        $items         = [];

        foreach ($rows as $row) {
            parse_str((string) parse_url($row->link, PHP_URL_QUERY), $link);

            if ((int) ($link['id'] ?? 0) !== $id) {
                continue;
            }

            $params  = new Registry($row->params);
            $title   = $params->get('show_title', '');
            $heading = $params->get('show_page_heading', '');
            // Not empty and not "0" counts as on, just like in the layouts of Joomla.
            $title   = (bool) ($title === '' || $title === null ? $globalTitle : $title);
            $heading = (bool) ($heading === '' || $heading === null ? $globalHeading : $heading);

            if ($title || $heading) {
                $items[] = [
                    'name'    => $row->title,
                    'title'   => $title,
                    'heading' => $heading,
                    'url'     => $mayEdit ? 'index.php?option=com_menus&task=item.edit&id=' . (int) $row->id : '',
                ];
            }
        }

        $app->getDocument()->addScriptOptions('plg_editors-xtd_compactseo.menu', $items);
    }

    /**
     * "AI suggestion" in the dialog: only with a key in the Options of Compact SEO, and for users who
     * may use Compact SEO. The key itself stays on the server.
     */
    private function prepareAi(): void
    {
        $app  = $this->getApplication();
        $user = $app->getIdentity();

        if (!$user || !$user->authorise($app->isClient('administrator') ? 'core.manage' : 'compactseo.frontend', 'com_compactseo')) {
            return;
        }

        try {
            if (!ComponentHelper::isEnabled('com_compactseo') || !class_exists(AiModel::class) || !AiModel::isConfigured()) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        // The same texts as on the screens of Compact SEO.
        $app->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');

        foreach (['', '_BUSY', '_ASKING', '_RETRY', '_OTHER_MODEL', '_FALLBACK', '_FREE_BUSY', '_RESET', '_RESET_DONE'] as $key) {
            Text::script('COM_COMPACTSEO_JS_AI' . $key);
        }

        Text::script('COM_COMPACTSEO_JS_SERVER_ERROR');
        Text::script('PLG_EDITORS-XTD_COMPACTSEO_AI_NOTE');
        Text::script('PLG_EDITORS-XTD_COMPACTSEO_AI_FILLED');

        $app->getDocument()->addScriptOptions('plg_editors-xtd_compactseo', [
            'ai'    => AiModel::models(),
            'url'   => Uri::base(true) . '/index.php?option=com_compactseo&format=json&task=seo.suggest',
            'token' => Session::getFormToken(),
        ]);
    }
}
