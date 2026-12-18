<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

\defined('_JEXEC') or die;

/**
 * Checks the user chose to ignore (e.g. "no H1" on the home page).
 * A key is "type|item_id|field", for example "menu|101|h1".
 */
class IgnoreModel extends BaseDatabaseModel
{
    public const TYPES = ['menu', 'article', 'image', 'file'];

    private const TABLE = '#__compactseo_ignore';

    /**
     * All ignored keys.
     *
     * @return  string[]
     */
    public function getKeys(): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['type', 'item_id', 'field']))
            ->from($db->quoteName(self::TABLE));

        try {
            $rows = $db->setQuery($query)->loadObjectList();
        } catch (\Throwable $e) {
            // Table missing (e.g. install script did not run): nothing is ignored.
            return [];
        }

        return array_map(static fn ($r) => $r->type . '|' . (int) $r->item_id . '|' . $r->field, $rows);
    }

    /**
     * Ignore a check, or stop ignoring it.
     */
    public function setIgnored(string $type, int $itemId, string $field, bool $ignore): void
    {
        if (!\in_array($type, self::TYPES, true) || $field === '' || \strlen($field) > 190) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->delete($db->quoteName(self::TABLE))
            ->where($db->quoteName('type') . ' = :type')
            ->where($db->quoteName('item_id') . ' = :id')
            ->where($db->quoteName('field') . ' = :field')
            ->bind(':type', $type)
            ->bind(':id', $itemId)
            ->bind(':field', $field);
        $db->setQuery($query)->execute();

        if (!$ignore) {
            return;
        }

        $row = (object) [
            'type'       => $type,
            'item_id'    => $itemId,
            'field'      => $field,
            'created'    => Factory::getDate()->toSql(),
            'created_by' => (int) Factory::getApplication()->getIdentity()->id,
        ];

        $db->insertObject(self::TABLE, $row);
    }

    /**
     * Key used for a file-level image check (paths can be longer than the column).
     */
    public static function fileField(string $path): string
    {
        return \strlen($path) <= 180 ? $path : 'md5:' . md5($path);
    }
}
