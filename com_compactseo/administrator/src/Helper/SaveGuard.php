<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Helper;

use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * Compact SEO changes one field, but Joomla saves a menu item or article as a whole. This class
 * remembers how the item was stored and compares it after saving. Whatever changed besides the
 * chosen field is put back.
 */
final class SaveGuard
{
    /** Joomla keeps these itself with every save. */
    private const OWN = ['modified', 'modified_by', 'version', 'checked_out', 'checked_out_time', 'asset_id', 'lft', 'rgt', 'hits'];

    private const LABELS = ['#__contentitem_tag_map' => 'tags', '#__fields_values' => 'fields', '#__content_frontpage' => 'featured'];

    private array $before;
    private array $related = [];

    public function __construct(private DatabaseInterface $db, private string $table, private int $id)
    {
        $this->before = $this->row();

        foreach ($this->relatedTables() as $name => $where) {
            $this->related[$name] = $this->rows($name, $where);
        }
    }

    /**
     * Put back what should not have changed.
     *
     * @param   string[]  $allowed  Columns ("alias") or settings in a JSON column ("params.page_title")
     *
     * @return  string[]  Names of what was put back; empty when only the chosen field changed
     */
    public function restore(array $allowed): array
    {
        $after = $this->row();

        if (!$this->before || !$after) {
            return [];
        }

        $names = [];
        $set   = [];
        $quiet = [];

        foreach ($this->before as $column => $old) {
            if (\in_array($column, self::OWN, true) || \in_array($column, $allowed, true)) {
                continue;
            }

            $new     = $after[$column] ?? null;
            $oldJson = $this->decode($old);
            $newJson = $this->decode($new);

            if ($oldJson === null || $newJson === null) {
                if ($this->plain($old) !== $this->plain($new)) {
                    $names[]      = $column;
                    $set[$column] = $old;
                }

                continue;
            }

            $lost    = [];
            $dropped = [];

            foreach (array_keys($oldJson + $newJson) as $key) {
                if (\in_array($column . '.' . $key, $allowed, true)) {
                    continue;
                }

                $inOld = \array_key_exists($key, $oldJson);
                $inNew = \array_key_exists($key, $newJson);

                // A setting Joomla's form does not know (left by another or a removed extension, such
                // as "metatitle"): Joomla drops it on every save. Put it back quietly; that is no
                // change by the user and no reason to refuse the save.
                if ($inOld && !$inNew) {
                    $dropped[$key] = $oldJson[$key];
                    continue;
                }

                // A new setting with its default value, added by Joomla or an extension: fine.
                if (!$inOld && $inNew) {
                    continue;
                }

                if ($this->plain($oldJson[$key]) !== $this->plain($newJson[$key])) {
                    $lost[] = (string) $key;
                }
            }

            if ($lost) {
                array_push($names, ...$lost);
                $set[$column] = $old;
            } elseif ($dropped) {
                $quiet[$column] = json_encode($newJson + $dropped);
            }
        }

        if ($quiet && !$set) {
            $row = (object) (['id' => $this->id] + $quiet);
            $this->db->updateObject($this->table, $row, 'id', true);
        }

        if ($set) {
            // The chosen field goes back as well, except an alias: the addresses below it were changed too.
            foreach ($allowed as $name) {
                $column = strtok($name, '.');

                if (!\in_array($column, ['alias', 'path'], true)) {
                    $set[$column] = $this->before[$column];
                }
            }

            $row = (object) (['id' => $this->id] + $set + $quiet);
            $this->db->updateObject($this->table, $row, 'id', true);
        }

        foreach ($this->relatedTables() as $name => $where) {
            $now = $this->rows($name, $where);

            foreach ($this->related[$name] as $key => $row) {
                if (!isset($now[$key])) {
                    $names[] = self::LABELS[$name];
                    $copy    = (object) $row;
                    $this->db->insertObject($name, $copy);
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function row(): array
    {
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName($this->table))
            ->where($this->db->quoteName('id') . ' = ' . $this->id);

        return $this->db->setQuery($query)->loadAssoc() ?: [];
    }

    /** Tags, custom fields and the place among the featured articles. */
    private function relatedTables(): array
    {
        if ($this->table !== '#__content') {
            return [];
        }

        $q = fn (string $name) => $this->db->quoteName($name);

        return [
            '#__contentitem_tag_map' => $q('type_alias') . ' = ' . $this->db->quote('com_content.article') . ' AND ' . $q('content_item_id') . ' = ' . $this->id,
            '#__fields_values'       => $q('item_id') . ' = ' . $this->db->quote((string) $this->id) . ' AND ' . $q('field_id') . ' IN (SELECT '
                . $q('id') . ' FROM ' . $q('#__fields') . ' WHERE ' . $q('context') . ' = ' . $this->db->quote('com_content.article') . ')',
            '#__content_frontpage'   => $q('content_id') . ' = ' . $this->id,
        ];
    }

    private function rows(string $table, string $where): array
    {
        $rows = [];

        foreach ($this->db->setQuery($this->db->getQuery(true)->select('*')->from($this->db->quoteName($table))->where($where))->loadAssocList() ?: [] as $row) {
            $key        = $row['tag_id'] ?? (isset($row['field_id']) ? $row['field_id'] . '|' . $row['value'] : $row['content_id'] ?? '');
            $rows[$key] = $row;
        }

        return $rows;
    }

    private function decode(mixed $value): ?array
    {
        $value = trim((string) $value);

        if ($value === '') {
            return [];
        }

        $data = \in_array($value[0], ['{', '['], true) ? json_decode($value, true) : null;

        return \is_array($data) ? $data : null;
    }

    /** Comparable form: "not set", empty and null are the same, and so are 1 and "1". */
    private function plain(mixed $value): string
    {
        if (\is_array($value)) {
            $value = array_filter(array_map($this->plain(...), $value), fn ($v) => $v !== '');

            if (!array_is_list($value)) {
                ksort($value);
            }

            return $value ? (string) json_encode($value) : '';
        }

        $value = \is_bool($value) ? (string) (int) $value : (string) $value;

        return str_starts_with($value, '0000-00-00') ? '' : trim(str_replace("\r\n", "\n", $value));
    }
}
