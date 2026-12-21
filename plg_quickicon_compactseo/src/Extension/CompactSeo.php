<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\Quickicon\CompactSeo\Extension;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Module\Quickicon\Administrator\Event\QuickIconsEvent;

\defined('_JEXEC') or die;

/**
 * "SEO" in the Notifications block of the administrator dashboard: up to date or not.
 *
 * Each time the dashboard loads, quickicon.js runs the checks of the Compact SEO screen in a hidden
 * frame (statsonly=1) and shows the result; the last stored result is the fallback.
 */
final class CompactSeo extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return ['onGetIcons' => 'onGetIcons'];
    }

    public function onGetIcons(QuickIconsEvent $event): void
    {
        $app  = $this->getApplication();
        $user = $app->getIdentity();

        if ($event->getContext() !== $this->params->get('context', 'update_quickicon')
            || !$user || !$user->authorise('core.manage', 'com_compactseo')
            || !ComponentHelper::isEnabled('com_compactseo')) {
            return;
        }

        $stats = $this->stats();
        $link  = 'index.php?option=com_compactseo&view=overview';
        $class = '';

        if ($stats === null) {
            $text = $app->getLanguage()->_('PLG_QUICKICON_COMPACTSEO_NOT_CHECKED');
        } else {
            $open = (int) ($stats['menu'] ?? 0) + (int) ($stats['articles'] ?? 0) + (int) ($stats['images'] ?? 0);
            if ($open === 0) {
                $class = 'success';
                $text  = $app->getLanguage()->_('PLG_QUICKICON_COMPACTSEO_UPTODATE');
            } else {
                $class = 'danger';
                $text  = sprintf($app->getLanguage()->_('PLG_QUICKICON_COMPACTSEO_OPEN'), '<span class="badge text-dark bg-light">' . $open . '</span>');
            }
        }

        // Check again each time the dashboard loads (in the background), like Joomla's own notifications.
        $document = $app->getDocument();
        $document->addScriptOptions('compactseo-quickicon', [
            'url'  => Uri::base() . 'index.php?option=com_compactseo&view=overview&tmpl=component&statsonly=1',
            // Shown again when the check gives no answer.
            'last' => ['text' => $text, 'class' => $class],
        ]);
        Text::script('PLG_QUICKICON_COMPACTSEO_UPTODATE');
        Text::script('PLG_QUICKICON_COMPACTSEO_OPEN');
        $wa = $document->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_compactseo');
        $wa->useScript('com_compactseo.quickicon');

        $result   = $event->getArgument('result', []);
        $result[] = [[
            'link'  => $link,
            'image' => 'icon-search',
            'icon'  => '',
            'text'  => $app->getLanguage()->_('PLG_QUICKICON_COMPACTSEO_CHECKING'),
            'id'    => 'plg_quickicon_compactseo',
            'group' => 'MOD_QUICKICON_MAINTENANCE',
        ]];
        $event->setArgument('result', $result);
    }

    /**
     * Last counts stored by the Compact SEO screen (straight from the database, past any cache).
     */
    private function stats(): ?array
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_compactseo'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $params = json_decode((string) $db->setQuery($query)->loadResult(), true) ?: [];
            $stats  = json_decode((string) ($params['seo_stats'] ?? ''), true);
        } catch (\Throwable $e) {
            return null;
        }

        return \is_array($stats) && isset($stats['time']) ? $stats : null;
    }
}
