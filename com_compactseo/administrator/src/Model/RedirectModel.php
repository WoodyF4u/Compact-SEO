<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\Router\RouterServiceInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\SiteRouter;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\ParameterType;

\defined('_JEXEC') or die;

/**
 * Permanent redirects (301) in Joomla's own Redirects when a page gets another address.
 *
 * The addresses are noted before an item is saved and compared after saving. A menu item or category
 * is part of the address of the pages below it, so those are followed too.
 */
class RedirectModel extends BaseDatabaseModel
{
    private const TABLES = ['article' => '#__content', 'menu' => '#__menu', 'category' => '#__categories'];

    /** Fields that make the address, per type. */
    private const FIELDS = [
        'article'  => ['alias', 'catid', 'language'],
        'menu'     => ['alias', 'parent_id', 'language'],
        'category' => ['alias', 'parent_id', 'language'],
    ];

    /** @var array  Addresses before saving: 'article:12' => 'path/of/the/page'. Shared by the plugin and the save screen. */
    private static array $before = [];

    /** @var int  Joomla's router remembers every link it built; a new fragment per round makes it build the address again. */
    private static int $round = 0;

    /**
     * Note the current addresses when this save is going to change them. Call before the item is stored.
     *
     * @param   string  $type  article | menu | category
     * @param   object  $item  The item as it is going to be stored
     *
     * @return  bool  True when public pages get another address
     */
    public function capture(string $type, object $item): bool
    {
        if (!isset(self::TABLES[$type]) || empty($item->id) || !self::isEnabled()) {
            return false;
        }

        $db     = $this->getDatabase();
        $id     = (int) $item->id;
        $extra  = ['menu' => ['client_id'], 'category' => ['extension'], 'article' => []][$type];
        $stored = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName([...self::FIELDS[$type], ...$extra]))
                ->from($db->quoteName(self::TABLES[$type]))
                ->where($db->quoteName('id') . ' = ' . $id)
        )->loadAssoc();

        if (!$stored || (int) ($stored['client_id'] ?? 0) !== 0 || ($stored['extension'] ?? 'com_content') !== 'com_content') {
            return false;
        }

        $changed = false;

        foreach (self::FIELDS[$type] as $field) {
            $changed = $changed || (isset($item->$field) && (string) $item->$field !== (string) $stored[$field]);
        }

        if (!$changed) {
            return false;
        }

        $found = $this->addresses($type, $id);

        // Saved more than once in one request: the first address is the one visitors know.
        self::$before += $found;

        return (bool) $found;
    }

    /**
     * Compare the noted addresses with the ones after saving, and store a redirect for each that changed.
     *
     * @return  array  ['from' => [...old paths], 'active' => bool Joomla's redirect plugin is on, 'enabled' => bool option is on]
     */
    public function apply(): array
    {
        $before       = self::$before;
        self::$before = [];
        $result       = ['from' => [], 'active' => PluginHelper::isEnabled('system', 'redirect'), 'enabled' => self::isEnabled()];

        if (!$before) {
            return $result;
        }

        // Saved in a screen of Joomla itself: the texts of this component are not loaded there.
        Factory::getApplication()->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');

        $this->refreshRouter();

        $after   = $this->addressesOf(array_keys($before));
        $inUse   = array_flip($after);
        $changes = [];

        foreach ($before as $key => $old) {
            $new = $after[$key] ?? null;

            // Unpublished or removed while saving: there is no page to go to.
            if ($new !== null && $new !== $old && !isset($inUse[$old])) {
                $changes[$old] = $new;
            }
        }

        foreach ($changes as $old => $new) {
            $this->store((string) $old, $new);
            $result['from'][] = (string) $old;
        }

        return $result;
    }

    /**
     * Whether a noted address is really another one now. An article with its own menu item, for example,
     * keeps the address of that menu item. Call after the item is stored.
     */
    public function hasMoved(): bool
    {
        $this->refreshRouter();

        foreach ($this->addressesOf(array_keys(self::$before)) as $key => $address) {
            if ($address !== self::$before[$key]) {
                return true;
            }
        }

        return false;
    }

    public static function isEnabled(): bool
    {
        return (bool) (int) ComponentHelper::getParams('com_compactseo')->get('redirect_auto', 1)
            && (bool) Factory::getApplication()->get('sef', 1);
    }

    /**
     * Addresses that contain this item.
     */
    private function addresses(string $type, int $id): array
    {
        $this->refreshRouter();

        $db = $this->getDatabase();

        if ($type === 'article') {
            return $this->addressesOf(['article:' . $id]);
        }

        // The item and everything below it.
        $table = $db->quoteName(self::TABLES[$type]);
        $query = $db->getQuery(true)
            ->select($db->quoteName('n.id'))
            ->from($table . ' AS ' . $db->quoteName('n'))
            ->join('INNER', $table . ' AS ' . $db->quoteName('p') . ' ON ' . $db->quoteName('n.lft') . ' BETWEEN ' . $db->quoteName('p.lft') . ' AND ' . $db->quoteName('p.rgt'))
            ->where($db->quoteName('p.id') . ' = ' . $id);
        $ids   = array_map('intval', $db->setQuery($query)->loadColumn());
        $keys  = array_map(static fn ($i) => $type . ':' . $i, $ids);

        if ($type === 'category') {
            $articles = $db->setQuery(
                $db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__content'))->whereIn($db->quoteName('catid'), $ids)
            )->loadColumn();

            return $this->addressesOf([...$keys, ...array_map(static fn ($i) => 'article:' . $i, $articles)]);
        }

        $found = $this->addressesOf($keys);
        $path  = (string) $db->setQuery(
            $db->getQuery(true)->select($db->quoteName('path'))->from($db->quoteName('#__menu'))->where($db->quoteName('id') . ' = ' . $id)
        )->loadResult();

        // Articles and categories without a menu item of their own, shown below one of these menu items.
        $content = (int) $db->setQuery(
            $db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__menu'))
                ->whereIn($db->quoteName('id'), $ids)
                ->where($db->quoteName('link') . ' LIKE ' . $db->quote('%option=com_content%'))
        )->loadResult();

        if ($content && $path !== '') {
            $keys = [];

            foreach (['article' => '#__content', 'category' => '#__categories'] as $sort => $name) {
                $query = $db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName($name));

                if ($sort === 'category') {
                    $query->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'));
                }

                foreach ($db->setQuery($query)->loadColumn() as $i) {
                    $keys[] = $sort . ':' . $i;
                }
            }

            $needle = '/' . rawurldecode($path) . '/';
            $found += array_filter($this->addressesOf($keys), static fn ($address) => str_contains('/' . $address, $needle));
        }

        return $found;
    }

    /**
     * Public address of each item, as a path without the root of the site. Items visitors cannot open are left out.
     *
     * @param   string[]  $keys  'article:12', 'menu:101', 'category:8'
     */
    private function addressesOf(array $keys): array
    {
        $ids = ['article' => [], 'menu' => [], 'category' => []];

        foreach ($keys as $key) {
            [$type, $id]  = explode(':', $key);
            $ids[$type][] = (int) $id;
        }

        $db     = $this->getDatabase();
        $levels = array_map('intval', \Joomla\CMS\Access\Access::getAuthorisedViewLevels(0));
        $result = [];

        foreach (array_filter($ids) as $type => $list) {
            $columns = ['article' => ['id', 'alias', 'catid', 'language'], 'menu' => ['id', 'home', 'type'], 'category' => ['id', 'language']][$type];

            foreach (array_chunk($list, 500) as $chunk) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName($columns))
                    ->from($db->quoteName(self::TABLES[$type]))
                    ->where($db->quoteName($type === 'article' ? 'state' : 'published') . ' = 1')
                    ->whereIn($db->quoteName('access'), $levels)
                    ->whereIn($db->quoteName('id'), $chunk, ParameterType::INTEGER);

                foreach ($db->setQuery($query)->loadObjectList() as $row) {
                    // The home page and items without a page of their own (heading, separator, link).
                    if ($type === 'menu' && ((int) $row->home || $row->type !== 'component')) {
                        continue;
                    }

                    $link = match ($type) {
                        'article'  => RouteHelper::getArticleRoute($row->id . ':' . $row->alias, (int) $row->catid, $row->language ?: '*'),
                        'category' => RouteHelper::getCategoryRoute((int) $row->id, $row->language ?: '*'),
                        default    => 'index.php?Itemid=' . (int) $row->id,
                    };
                    $path = $this->path(SeoHelper::siteUrl($link . '#cs' . self::$round));

                    if ($path !== '' && !str_contains($path, '?')) {
                        $result[$type . ':' . $row->id] = $path;
                    }
                }
            }
        }

        return $result;
    }

    private function path(string $url): string
    {
        $root = SeoHelper::siteRoot();
        $url  = strstr($url, '#', true) ?: $url;

        return rawurldecode(ltrim(str_starts_with($url, $root) ? substr($url, \strlen($root)) : $url, '/'));
    }

    /**
     * Joomla reads the menu once per request: read it again, so addresses follow what is stored now.
     */
    private function refreshRouter(): void
    {
        self::$round++;

        $container = Factory::getContainer();
        $site      = $container->get(SiteApplication::class);
        $menu      = $site->getMenu('site');

        $container->get(CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_menus'])->clean();
        $menu->load();

        $content = $site->bootComponent('com_content');

        if ($content instanceof RouterServiceInterface) {
            $container->get(SiteRouter::class)->setComponentRouter('com_content', $content->createRouter($site, $menu));
        }
    }

    /**
     * Store one redirect. Redirects that already exist follow the page, so there are never two steps or a circle.
     */
    private function store(string $old, string $new): void
    {
        $db      = $this->getDatabase();
        $now     = Factory::getDate()->toSql();
        $comment = Text::_('COM_COMPACTSEO_REDIRECT_AUTO_COMMENT');
        $target  = rtrim(Uri::root(true), '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $new)));

        // The new address is a page now: a redirect away from it would only wait to make a circle.
        foreach ($this->find('old_url', $new) as $row) {
            if ((int) $row->published !== 1) {
                continue;
            }

            if ($row->comment === $comment) {
                $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__redirect_links'))->where($db->quoteName('id') . ' = ' . (int) $row->id))->execute();
            } else {
                $update = (object) ['id' => $row->id, 'published' => 0, 'modified_date' => $now];
                $db->updateObject('#__redirect_links', $update, 'id');
            }
        }

        // Older redirects to the old address go straight to the new one.
        foreach ($this->find('new_url', $old) as $row) {
            $update = (object) ['id' => $row->id, 'new_url' => $target, 'modified_date' => $now];
            $db->updateObject('#__redirect_links', $update, 'id');
        }

        $rows = $this->find('old_url', $old);
        $link = (object) [
            'new_url'       => $target,
            'comment'       => $comment,
            'published'     => 1,
            'modified_date' => $now,
            'header'        => 301,
        ];

        // Joomla may have noted the old address already, as a page that was not found.
        if ($rows) {
            foreach ($rows as $row) {
                $update = clone $link;
                $update->id = $row->id;
                $db->updateObject('#__redirect_links', $update, 'id');
            }

            return;
        }

        $link->old_url      = $old;
        $link->referer      = '';
        $link->hits         = 0;
        $link->created_date = $now;
        $db->insertObject('#__redirect_links', $link);
    }

    /**
     * Rows in Joomla's Redirects with this address, however it was written.
     */
    private function find(string $column, string $path): array
    {
        $db    = $this->getDatabase();
        $base  = rtrim(Uri::root(true), '/');
        $forms = [];

        foreach (array_unique([$path, implode('/', array_map('rawurlencode', explode('/', $path)))]) as $form) {
            array_push($forms, $form, '/' . $form, $base . '/' . $form, SeoHelper::siteRoot() . $form);
        }

        $forms = array_values(array_unique([...$forms, ...array_map('mb_strtolower', $forms)]));

        return $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['id', 'published', 'comment']))
                ->from($db->quoteName('#__redirect_links'))
                ->whereIn($db->quoteName($column), $forms, ParameterType::STRING)
        )->loadObjectList() ?: [];
    }
}
