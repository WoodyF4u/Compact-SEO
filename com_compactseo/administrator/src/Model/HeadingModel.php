<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

\defined('_JEXEC') or die;

/**
 * The invisible H1: a page that starts straight with its text still gets a main heading, for
 * screen readers and search engines. The choice is kept next to the ignored checks, as
 * "menu|101|h1hidden" or "article|12|h1hidden"; the system plugin puts the heading on the page.
 */
class HeadingModel extends BaseDatabaseModel
{
    public const FIELD = 'h1hidden';

    /**
     * Switch the invisible H1 on or off. Returns all keys, for the overview.
     *
     * @return  string[]
     */
    public function setHidden(string $type, int $id, bool $hidden): array
    {
        $ignore = $this->ignoreModel();
        $key    = $type . '|' . $id . '|' . self::FIELD;

        if (\in_array($key, $ignore->getKeys(), true) !== $hidden) {
            $ignore->setIgnored($type, $id, self::FIELD, $hidden);
        }

        return $ignore->getKeys();
    }

    public function isHidden(string $type, int $id): bool
    {
        $field = self::FIELD;
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__compactseo_ignore'))
            ->where($db->quoteName('type') . ' = :type')
            ->where($db->quoteName('item_id') . ' = :id')
            ->where($db->quoteName('field') . ' = :field')
            ->bind(':type', $type)
            ->bind(':id', $id, \Joomla\Database\ParameterType::INTEGER)
            ->bind(':field', $field);

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    /**
     * Text of the invisible H1 for the page that is being shown, or '' when it has none.
     */
    public function getText(SiteApplication $app): string
    {
        $input   = $app->getInput();
        $article = $input->getCmd('option') === 'com_content' && $input->getCmd('view') === 'article' ? $input->getInt('id') : 0;
        $menu    = $app->getMenu()->getActive();

        // Only on the page of the menu item itself, not on pages that merely borrow it.
        if ($menu && $this->isOwnPage($menu->query, $input)) {
            if (!$this->isHidden('menu', (int) $menu->id)) {
                return '';
            }

            $params = $menu->getParams();

            foreach ([$params->get('page_heading', ''), $article ? $this->articleTitle($article) : '', $params->get('page_title', ''), $menu->title] as $text) {
                if (trim((string) $text) !== '') {
                    return trim((string) $text);
                }
            }

            return '';
        }

        return $article && $this->isHidden('article', $article) ? trim($this->articleTitle($article)) : '';
    }

    private function isOwnPage(array $query, $input): bool
    {
        if (($query['option'] ?? '') === '' || $query['option'] !== $input->getCmd('option')) {
            return false;
        }

        foreach (['view', 'layout'] as $name) {
            if (isset($query[$name]) && $query[$name] !== $input->getCmd($name)) {
                return false;
            }
        }

        // "id" may be a list (tags); as a single value it can carry the alias ("12:title").
        $own = array_map('intval', (array) ($query['id'] ?? 0));
        $now = array_map('intval', (array) $input->get('id', 0, 'raw'));

        return $own === $now;
    }

    private function articleTitle(int $id): string
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, \Joomla\Database\ParameterType::INTEGER);

        return (string) $db->setQuery($query)->loadResult();
    }

    private function ignoreModel(): IgnoreModel
    {
        return Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Ignore', 'Administrator', ['ignore_request' => true]);
    }
}
