<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\EditorsXtd\CompactSeo\Extension;

use Joomla\CMS\Editor\Button\Button;
use Joomla\CMS\Event\Editor\EditorButtonsSetupEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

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

        foreach (['BUTTON', 'WHY', 'TEXT', 'HIDE_TITLE', 'HIDE_TITLE_NOTE', 'OTHER_H1', 'ADD', 'UPDATE', 'REMOVE', 'CANCEL', 'ADDED', 'REMOVED'] as $key) {
            Text::script('PLG_EDITORS-XTD_COMPACTSEO_' . $key);
        }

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
}
