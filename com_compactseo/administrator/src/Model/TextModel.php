<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Notices when the text of an article changed a lot since its page title and meta description
 * were last written or confirmed, so they may no longer fit.
 *
 * Per item (type "article", or "menu" for a menu item that shows one article) the words of the text
 * are kept, with a hash of the title and description that belong to them.
 */
class TextModel extends BaseDatabaseModel
{
    private const TABLE = '#__compactseo_texts';

    /** Fewer changed words than this never give a notice: in a short text 30% is only a few words. */
    private const MIN_WORDS = 10;

    /** Longer texts are compared up to this number of words. */
    private const MAX_WORDS = 50000;

    /**
     * Compare the current texts with the stored ones. Items seen for the first time, and items whose
     * title or description was changed (here or in Joomla's own edit screen), get the current text as
     * their new starting point.
     *
     * @param   string  $type   article | menu
     * @param   array   $items  id => ['html' => text, 'title' => page title, 'desc' => meta description]
     *
     * @return  array  id => percentage changed, only for items above the limit from the options
     */
    public function getChanges(string $type, array $items): array
    {
        $params = ComponentHelper::getParams('com_compactseo');

        if (!(int) $params->get('text_check', 1) || !$items) {
            return [];
        }

        $limit  = min(95, max(5, (int) $params->get('text_change', 30)));
        $result = [];

        try {
            $db     = $this->getDatabase();
            $stored = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName(['item_id', 'text_hash', 'seo_hash']))
                    ->from($db->quoteName(self::TABLE))
                    ->where($db->quoteName('type') . ' = ' . $db->quote($type))
            )->loadObjectList('item_id');

            foreach ($items as $id => $item) {
                $words = self::words($item['html']);
                $seo   = self::seoHash($item['title'], $item['desc']);
                $row   = $stored[$id] ?? null;

                if (!$row || $row->seo_hash !== $seo) {
                    $this->store($type, (int) $id, $words, $seo);
                    continue;
                }

                // Nothing changed: no need to fetch the stored words. Without a title and description there is nothing to judge.
                if ($row->text_hash === md5($words) || trim($item['title'] . $item['desc']) === '') {
                    continue;
                }

                $percentage = self::difference($this->storedWords($type, (int) $id), $words);

                if ($percentage >= $limit) {
                    $result[(int) $id] = $percentage;
                }
            }

            $this->clean($type, array_diff(array_map('intval', array_keys($stored)), array_map('intval', array_keys($items))));
        } catch (\Throwable $e) {
            // Table missing (e.g. install script did not run): this check is skipped, the rest goes on.
            return [];
        }

        return $result;
    }

    /**
     * Title and description still fit (or were just saved): the current text is the new starting point.
     */
    public function accept(string $type, int $id): void
    {
        $db = $this->getDatabase();

        if ($type === 'menu') {
            $menu = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName(['link', 'params']))
                    ->from($db->quoteName('#__menu'))
                    ->where($db->quoteName('id') . ' = ' . $id)
                    ->where($db->quoteName('client_id') . ' = 0')
            )->loadObject();

            $query = [];
            parse_str((string) parse_url((string) ($menu->link ?? ''), PHP_URL_QUERY), $query);

            if (($query['option'] ?? '') !== 'com_content' || ($query['view'] ?? '') !== 'article' || empty($query['id'])) {
                // Not a single article: no text to follow.
                return;
            }

            $articleId = (int) $query['id'];
            $params    = new Registry($menu->params);
            $title     = (string) $params->get('page_title', '');
            $desc      = (string) $params->get('menu-meta_description', '');
        } elseif ($type === 'article') {
            $articleId = $id;
        } else {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        $article = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['introtext', 'fulltext', 'attribs', 'metadesc']))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = ' . $articleId)
        )->loadObject();

        if (!$article) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
        }

        if ($type === 'article') {
            $title = (string) (new Registry($article->attribs))->get('article_page_title', '');
            $desc  = (string) $article->metadesc;
        }

        $this->store($type, $id, self::words($article->introtext . ' ' . $article->fulltext), self::seoHash($title, $desc));
    }

    /**
     * The words of a text in lower case: no HTML, no plugin tags such as {gallery}, no punctuation.
     */
    public static function words(string $html): string
    {
        $text = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html) ?? $html;
        $text = preg_replace('#\{/?[a-z][^{}]*\}#i', ' ', $text) ?? $text;
        // Space between tags, but not inside a word that is partly bold.
        $text = preg_replace('#<(/?(p|div|h[1-6]|li|ul|ol|td|th|tr|table|section|article|figure|figcaption|blockquote)|br|hr|img)\b[^>]*>#i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $list = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', \array_slice($list, 0, self::MAX_WORDS));
    }

    /**
     * How much of the text is different, 0 to 100. Moved paragraphs do not count as a change.
     */
    public static function difference(string $old, string $new): int
    {
        $before = $old === '' ? [] : explode(' ', $old);
        $after  = $new === '' ? [] : explode(' ', $new);
        $counts = array_count_values($before);
        $common = 0;

        foreach ($after as $word) {
            if (!empty($counts[$word])) {
                $counts[$word]--;
                $common++;
            }
        }

        $longest = max(\count($before), \count($after));
        $changed = $longest - $common;

        return $changed < self::MIN_WORDS ? 0 : (int) round(100 * $changed / $longest);
    }

    private static function seoHash(string $title, string $desc): string
    {
        return md5(trim($title) . "\n" . trim($desc));
    }

    private function storedWords(string $type, int $id): string
    {
        $db = $this->getDatabase();

        return (string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('words'))
                ->from($db->quoteName(self::TABLE))
                ->where($db->quoteName('type') . ' = ' . $db->quote($type))
                ->where($db->quoteName('item_id') . ' = ' . $id)
        )->loadResult();
    }

    private function store(string $type, int $id, string $words, string $seo): void
    {
        $this->clean($type, [$id]);

        $row = (object) [
            'type'      => $type,
            'item_id'   => $id,
            'text_hash' => md5($words),
            'seo_hash'  => $seo,
            'words'     => $words,
            'created'   => Factory::getDate()->toSql(),
        ];

        try {
            $this->getDatabase()->insertObject(self::TABLE, $row);
        } catch (\Throwable $e) {
            // The dashboard check and this screen can run at the same time: the row is there already.
        }
    }

    private function clean(string $type, array $ids): void
    {
        $db = $this->getDatabase();

        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $db->setQuery(
                $db->getQuery(true)
                    ->delete($db->quoteName(self::TABLE))
                    ->where($db->quoteName('type') . ' = ' . $db->quote($type))
                    ->whereIn($db->quoteName('item_id'), $chunk, ParameterType::INTEGER)
            )->execute();
        }
    }
}
