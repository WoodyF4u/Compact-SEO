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
 * Stores the default options after install/update, so the Options screen
 * (including its Help button) works before anyone saves the options.
 */
return new class () implements InstallerScriptInterface {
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
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__compactseo_ignore'))->execute();
        $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__compactseo_texts'))->execute();

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $this->createTables();

        $config = JPATH_ADMINISTRATOR . '/components/com_compactseo/config.xml';

        if (!is_file($config)) {
            return true;
        }

        $defaults = [];
        $xml      = simplexml_load_file($config);

        foreach ($xml->xpath('//field[@name][@default]') as $field) {
            $defaults[(string) $field['name']] = (string) $field['default'];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['extension_id', 'params']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_compactseo'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            return true;
        }

        $params = json_decode((string) $row->params, true) ?: [];

        // Gemini 3.5 Flash was the first default but is often overloaded on the free tier.
        // Move sites that still have that old default to 3.1 Flash-Lite, once; a later choice stays.
        if (empty($params['gemini_model_v2'])) {
            if (($params['gemini_model'] ?? '') === 'gemini-3.5-flash') {
                $params['gemini_model'] = 'gemini-3.1-flash-lite';
            }

            $params['gemini_model_v2'] = 1;
        }

        // 0.1.11: one weight limit became three (by image size) and the width limit went from 2000 to 2560 px
        // for page-wide photos. A changed old limit moves to the middle class; the old default width moves up.
        if (empty($params['image_limits_v2'])) {
            if (isset($params['image_max_kb']) && (int) $params['image_max_kb'] > 0 && (int) $params['image_max_kb'] !== 200) {
                $params['image_kb_medium'] = (int) $params['image_max_kb'];
            }

            if (!isset($params['image_max_width']) || (int) $params['image_max_width'] === 2000) {
                $params['image_max_width'] = 2560;
            }

            unset($params['image_max_kb']);
            $params['image_limits_v2'] = 1;
        }

        // Keep what the user set, add what is missing; the help URL is always ours.
        $params            = array_merge($defaults, $params);
        $params['helpURL'] = $defaults['helpURL'] ?? '';

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id);
        $db->setQuery($query)->execute();

        return true;
    }

    /**
     * Tables for checks the user chose to ignore, and for the words of article texts (to notice
     * big changes). Created here (also on update), so existing sites get them too.
     */
    private function createTables(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        if ($db->getServerType() === 'postgresql') {
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__compactseo_ignore') . ' (
                "id" serial NOT NULL,
                "type" varchar(20) NOT NULL,
                "item_id" integer NOT NULL DEFAULT 0,
                "field" varchar(255) NOT NULL,
                "created" timestamp without time zone NOT NULL,
                "created_by" integer NOT NULL DEFAULT 0,
                PRIMARY KEY ("id"),
                CONSTRAINT "#__compactseo_ignore_idx_key" UNIQUE ("type", "item_id", "field")
            )';
        } else {
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__compactseo_ignore') . ' (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `type` varchar(20) NOT NULL,
                `item_id` int NOT NULL DEFAULT 0,
                `field` varchar(190) NOT NULL,
                `created` datetime NOT NULL,
                `created_by` int NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `idx_key` (`type`, `item_id`, `field`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }

        $db->setQuery($sql)->execute();

        if ($db->getServerType() === 'postgresql') {
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__compactseo_texts') . ' (
                "type" varchar(20) NOT NULL,
                "item_id" integer NOT NULL,
                "text_hash" char(32) NOT NULL,
                "seo_hash" char(32) NOT NULL,
                "words" text NOT NULL,
                "created" timestamp without time zone NOT NULL,
                PRIMARY KEY ("type", "item_id")
            )';
        } else {
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__compactseo_texts') . ' (
                `type` varchar(20) NOT NULL,
                `item_id` int NOT NULL,
                `text_hash` char(32) NOT NULL,
                `seo_hash` char(32) NOT NULL,
                `words` mediumtext NOT NULL,
                `created` datetime NOT NULL,
                PRIMARY KEY (`type`, `item_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }

        $db->setQuery($sql)->execute();
    }
};
