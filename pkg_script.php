<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;

/**
 * Enables both plugins on a fresh install.
 */
return new class () implements InstallerScriptInterface {
    /** Was the dashboard notification plugin already installed before this install/update? */
    private bool $hadQuickicon = true;

    /** Was the editor button already installed before this install/update? */
    private bool $hadButton = true;

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type !== 'uninstall' && version_compare(JVERSION, '5.0.0', '<')) {
            Factory::getApplication()->enqueueMessage('Compact SEO needs Joomla 5 or 6.', 'error');

            return false;
        }

        if ($type !== 'uninstall') {
            $this->hadQuickicon = $this->pluginExists('quickicon');
            $this->hadButton    = $this->pluginExists('editors-xtd');
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('compactseo'))
            ->whereIn($db->quoteName('folder'), ['system', 'task'], \Joomla\Database\ParameterType::STRING);

        // Only on the first install, so a plugin the user switched off stays off after an update.
        if ($type === 'install') {
            $db->setQuery($query)->execute();
        }

        // The dashboard notification (0.1.12) is new: switch it on the first time it arrives, also with an update.
        if (!$this->hadQuickicon) {
            $this->enablePlugin('quickicon');
        }

        // The same for the button "Invisible H1" below the article text (0.1.19).
        if (!$this->hadButton) {
            $this->enablePlugin('editors-xtd');
        }

        return true;
    }

    private function pluginExists(string $folder): bool
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote($folder))
            ->where($db->quoteName('element') . ' = ' . $db->quote('compactseo'));

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    private function enablePlugin(string $folder): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote($folder))
            ->where($db->quoteName('element') . ' = ' . $db->quote('compactseo'));
        $db->setQuery($query)->execute();
    }
};
