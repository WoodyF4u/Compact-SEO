<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Builds XML sitemaps (a sitemap index plus one sitemap per type) in the site root.
 */
class SitemapModel extends BaseDatabaseModel
{
    /** Google's limit per sitemap file. */
    private const MAX_URLS = 50000;

    public const INDEX_FILE = 'sitemap.xml';

    /** Ignore-table field that means "leave this item out of the sitemap". */
    public const EXCLUDE_FIELD = 'sitemap';

    /**
     * All URLs that belong in the sitemap, grouped by type.
     *
     * @return  array  ['pages' => [['loc' => ..., 'lastmod' => ..., 'title' => ...]], 'articles' => [...]]
     */
    public function getUrls(): array
    {
        $params  = ComponentHelper::getParams('com_compactseo');
        $levels  = array_map('intval', Access::getAuthorisedViewLevels(0));
        $exclude = array_filter(array_map('trim', explode(',', (string) $params->get('sitemap_exclude_options', 'com_users,com_finder,com_search,com_config,com_mailto,com_wrapper'))));
        $seen    = [];
        $images  = (int) $params->get('sitemap_images', 1);

        // Items the user switched off with "In sitemap" (stored as ignore key type|id|sitemap).
        $off = ['menu' => [], 'article' => []];

        foreach ($this->getMVCFactory()->createModel('Ignore', 'Administrator', ['ignore_request' => true])->getKeys() as $key) {
            [$type, $id, $field] = explode('|', $key, 3) + [2 => ''];

            if ($field === self::EXCLUDE_FIELD && isset($off[$type])) {
                $off[$type][(int) $id] = true;
            }
        }

        $pages = [];

        foreach ($this->loadMenuItems($levels) as $row) {
            $q = [];
            parse_str((string) parse_url($row->link, PHP_URL_QUERY), $q);

            if (\in_array($q['option'] ?? '', $exclude, true) || isset($off['menu'][(int) $row->id])) {
                continue;
            }

            if (str_contains((string) (new Registry($row->params))->get('robots', ''), 'noindex')) {
                continue;
            }

            $loc = $row->home ? $this->homeUrl($row->language) : $this->siteUrl('index.php?Itemid=' . (int) $row->id);

            if (isset($seen[$loc])) {
                continue;
            }

            $seen[$loc] = ['pages', \count($pages)];
            $pages[]    = ['loc' => $loc, 'lastmod' => null, 'title' => $row->title, 'images' => []];
        }

        $articles = [];

        if ((int) $params->get('sitemap_articles', 1)) {
            foreach ($this->loadArticles($levels) as $row) {
                if (str_contains((string) (new Registry($row->metadata))->get('robots', ''), 'noindex')) {
                    continue;
                }

                $loc  = $this->siteUrl(RouteHelper::getArticleRoute($row->id . ':' . $row->alias, $row->catid, $row->language));
                $imgs = $images ? $this->articleImages($row) : [];

                // Already listed as a menu item (single article): add the images to that page.
                if (isset($seen[$loc])) {
                    [$group, $i] = $seen[$loc];

                    if ($group === 'pages') {
                        $pages[$i]['images'] = array_values(array_unique(array_merge($pages[$i]['images'], $imgs)));
                    }

                    continue;
                }

                if (isset($off['article'][(int) $row->id])) {
                    continue;
                }

                $seen[$loc] = ['articles', \count($articles)];
                $modified   = $row->modified ?: $row->created;
                $articles[] = [
                    'loc'     => $loc,
                    'lastmod' => $modified ? Factory::getDate($modified)->format('Y-m-d') : null,
                    'title'   => $row->title,
                    'images'  => $imgs,
                ];
            }
        }

        return ['pages' => $pages, 'articles' => $articles];
    }

    /**
     * Write sitemap.xml (index) and the child sitemaps to the site root.
     *
     * @return  array  Written file names with their number of URLs
     */
    public function generate(): array
    {
        $urls    = $this->getUrls();
        $root    = SeoHelper::siteRoot();
        $written = [];
        $index   = [];
        $today   = Factory::getDate()->format('Y-m-d');

        // Remove child sitemaps of an earlier run so no stale files remain.
        foreach (array_merge(glob(JPATH_ROOT . '/sitemap-pages*.xml') ?: [], glob(JPATH_ROOT . '/sitemap-articles*.xml') ?: []) as $old) {
            @unlink($old);
        }

        // One sitemap.xml with all URLs, unless splitting is chosen or the site is too large for one file.
        $all = array_merge(...array_values($urls));

        if (!(int) ComponentHelper::getParams('com_compactseo')->get('sitemap_split', 0) && \count($all) <= self::MAX_URLS) {
            $this->writeFile(self::INDEX_FILE, $this->urlset($all));
            SeoHelper::storeParams(['sitemap_generated' => 1]);

            return [['file' => self::INDEX_FILE, 'count' => \count($all)]];
        }

        foreach ($urls as $type => $list) {
            if (!$list) {
                continue;
            }

            foreach (array_chunk($list, self::MAX_URLS) as $i => $chunk) {
                $name = 'sitemap-' . $type . ($i ? '-' . ($i + 1) : '') . '.xml';

                $this->writeFile($name, $this->urlset($chunk));

                $lastmods = array_filter(array_column($chunk, 'lastmod'));
                $index[]  = ['loc' => $root . $name, 'lastmod' => $lastmods ? max($lastmods) : $today];
                $written[] = ['file' => $name, 'count' => \count($chunk)];
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($index as $entry) {
            $xml .= "  <sitemap>\n    <loc>" . $this->xml($entry['loc']) . "</loc>\n"
                . '    <lastmod>' . $entry['lastmod'] . "</lastmod>\n  </sitemap>\n";
        }

        $xml .= "</sitemapindex>\n";

        $this->writeFile(self::INDEX_FILE, $xml);

        SeoHelper::storeParams(['sitemap_generated' => 1]);

        array_unshift($written, ['file' => self::INDEX_FILE, 'count' => \count($index)]);

        return $written;
    }

    /**
     * Regenerate the sitemap when automatic updating is on and Compact SEO made the sitemap before.
     * Used by the system plugin (after saving content) and the scheduled task.
     *
     * @param   bool  $force  Also when automatic updating is off (scheduled task)
     *
     * @return  bool  True when the sitemap was written
     */
    public function regenerate(bool $force = false): bool
    {
        $params = ComponentHelper::getParams('com_compactseo');

        if (!$force && (!(int) $params->get('sitemap_auto', 1) || !(int) $params->get('sitemap_generated', 0))) {
            return false;
        }

        $this->generate();

        return true;
    }

    /**
     * Status of sitemap.xml and robots.txt in the site root.
     */
    public function getStatus(): array
    {
        $index   = JPATH_ROOT . '/' . self::INDEX_FILE;
        $robots  = JPATH_ROOT . '/robots.txt';
        $content = is_file($robots) ? (string) file_get_contents($robots) : '';

        return [
            'sitemapUrl'    => SeoHelper::siteRoot() . self::INDEX_FILE,
            'sitemapExists' => is_file($index),
            'sitemapDate'   => is_file($index) ? Factory::getDate(filemtime($index))->format('Y-m-d H:i') : null,
            'robotsExists'  => is_file($robots),
            'robotsDist'    => is_file(JPATH_ROOT . '/robots.txt.dist'),
            'robotsHasLine' => (bool) preg_match('#^\s*Sitemap:\s*\S*' . preg_quote(self::INDEX_FILE, '#') . '\s*$#mi', $content),
            'rootWritable'  => is_writable(JPATH_ROOT),
            'siteRobots'    => (string) Factory::getApplication()->get('robots', ''),
            'auto'          => (int) ComponentHelper::getParams('com_compactseo')->get('sitemap_auto', 1) === 1,
            'generatedByUs' => (int) ComponentHelper::getParams('com_compactseo')->get('sitemap_generated', 0) === 1,
            'taskPlugin'    => PluginHelper::isEnabled('task', 'compactseo'),
            'systemPlugin'  => PluginHelper::isEnabled('system', 'compactseo'),
            'tasks'         => $this->countTasks(),
            'rorFile'       => $this->findRor(),
            'rorDate'       => ($ror = $this->findRor()) ? Factory::getDate(filemtime(JPATH_ROOT . '/' . $ror))->format('Y-m-d') : null,
            'rorInRobots'   => (bool) preg_match('#^.*ror\.xml.*$#mi', $content),
        ];
    }

    /**
     * Name of an old ror.xml (any letter case) in the site root, or null.
     * ROR is an outdated format that no search engine uses any more.
     */
    public function findRor(): ?string
    {
        foreach (scandir(JPATH_ROOT) ?: [] as $name) {
            if (strtolower($name) === 'ror.xml' && is_file(JPATH_ROOT . '/' . $name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Delete the old ror.xml and any robots.txt line that points to it.
     */
    public function deleteRor(): void
    {
        $name = $this->findRor();

        if ($name !== null && !@unlink(JPATH_ROOT . '/' . $name)) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_ERROR_DELETE', $name));
        }

        $robots = JPATH_ROOT . '/robots.txt';

        if (is_file($robots)) {
            $content = (string) file_get_contents($robots);
            $clean   = preg_replace('#^[^\r\n]*ror\.xml[^\r\n]*(\r?\n|$)#mi', '', $content);

            if ($clean !== $content) {
                $this->writeFile('robots.txt', $clean);
            }
        }
    }

    /**
     * Add "Sitemap: https://example.com/sitemap.xml" to robots.txt.
     * Creates robots.txt from Joomla's robots.txt.dist when it does not exist yet.
     */
    public function addToRobots(): void
    {
        $robots = JPATH_ROOT . '/robots.txt';
        $line   = 'Sitemap: ' . SeoHelper::siteRoot() . self::INDEX_FILE;

        if (is_file($robots)) {
            $content = (string) file_get_contents($robots);
        } elseif (is_file(JPATH_ROOT . '/robots.txt.dist')) {
            $content = (string) file_get_contents(JPATH_ROOT . '/robots.txt.dist');
        } else {
            $content = "User-agent: *\n";
        }

        if ($this->getStatus()['robotsHasLine']) {
            return;
        }

        $content = rtrim($content, "\r\n") . "\n\n" . $line . "\n";

        $this->writeFile('robots.txt', $content);
    }

    private function countTasks(): int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__scheduler_tasks'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('compactseo.sitemap'))
            ->where($db->quoteName('state') . ' = 1');

        try {
            return (int) $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function urlset(array $urls): string
    {
        $hasImages = (bool) array_filter(array_column($urls, 'images'));
        $xml       = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
            . ($hasImages ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '') . '>' . "\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>' . $this->xml($url['loc']) . '</loc>'
                . ($url['lastmod'] ? '<lastmod>' . $url['lastmod'] . '</lastmod>' : '');

            // Google only uses image:loc; title, caption and licence were dropped in 2022.
            foreach (\array_slice($url['images'] ?? [], 0, 1000) as $image) {
                $xml .= '<image:image><image:loc>' . $this->xml($image) . '</image:loc></image:image>';
            }

            $xml .= "</url>\n";
        }

        return $xml . "</urlset>\n";
    }

    private function writeFile(string $name, string $content): void
    {
        $path = JPATH_ROOT . '/' . $name;

        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_ERROR_WRITE', $name));
        }
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Address of one menu item, as the sitemap writes it (the home page gives the site root).
     */
    public function pageUrl(int $id): ?string
    {
        $db  = $this->getDatabase();
        $row = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'home', 'language']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('id') . ' = ' . $id))->loadObject();

        if (!$row) {
            return null;
        }

        return (int) $row->home ? $this->homeUrl((string) $row->language) : $this->siteUrl('index.php?Itemid=' . (int) $row->id);
    }

    /**
     * Address of one article, as the sitemap writes it.
     */
    public function articleUrl(int $id, string $alias, int $catid, string $language): string
    {
        return $this->siteUrl(RouteHelper::getArticleRoute($id . ':' . $alias, $catid, $language ?: '*'));
    }

    /**
     * Page addresses in the sitemap files on disk (the state before a rebuild).
     */
    public function fileUrls(): array
    {
        $urls = [];

        foreach (glob(JPATH_ROOT . '/sitemap*.xml') ?: [] as $file) {
            if (preg_match_all('#<url>\s*<loc>([^<]+)</loc>#', (string) file_get_contents($file), $m)) {
                foreach ($m[1] as $loc) {
                    $urls[html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8')] = true;
                }
            }
        }

        return array_keys($urls);
    }

    private function siteUrl(string $link): string
    {
        return SeoHelper::siteUrl($link);
    }

    private function homeUrl(string $language): string
    {
        if ($language !== '*' && Multilanguage::isEnabled()) {
            return $this->siteUrl('index.php?lang=' . $language);
        }

        return SeoHelper::siteRoot();
    }

    /**
     * Full URLs of the local images an article shows: intro, full text and inline images.
     */
    private function articleImages(object $row): array
    {
        $images = new Registry($row->images);
        $srcs   = [(string) $images->get('image_intro', ''), (string) $images->get('image_fulltext', '')];

        if (preg_match_all('#<img\s[^>]*>#i', $row->introtext . ' ' . $row->fulltext, $m)) {
            foreach ($m[0] as $tag) {
                $srcs[] = (string) SeoHelper::getAttribute($tag, 'src');
            }
        }

        $root = SeoHelper::siteRoot();
        $out  = [];

        foreach ($srcs as $src) {
            $path = SeoHelper::normaliseImagePath($src);

            if (SeoHelper::isLocal($path) && is_file(JPATH_ROOT . '/' . $path)) {
                $out[] = $root . implode('/', array_map('rawurlencode', explode('/', $path)));
            }
        }

        return array_values(array_unique($out));
    }

    private function loadMenuItems(array $levels): array
    {
        $db    = $this->getDatabase();
        $now   = Factory::getDate()->toSql();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'link', 'params', 'home', 'language']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->whereIn($db->quoteName('access'), $levels)
            ->where('(' . $db->quoteName('publish_up') . ' IS NULL OR ' . $db->quoteName('publish_up') . ' <= :now1)')
            ->where('(' . $db->quoteName('publish_down') . ' IS NULL OR ' . $db->quoteName('publish_down') . ' > :now2)')
            ->bind(':now1', $now)
            ->bind(':now2', $now)
            ->order($db->quoteName(['menutype', 'lft']));

        // Menu items whose menu is published and whose parents are all published.
        $rows = $db->setQuery($query)->loadObjectList();

        return array_values(array_filter($rows, fn ($row) => $this->parentsPublished((int) $row->id)));
    }

    private function parentsPublished(int $id): bool
    {
        static $cache = null;

        if ($cache === null) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'parent_id', 'published']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0');

            $cache = $db->setQuery($query)->loadObjectList('id');
        }

        $parent = (int) ($cache[$id]->parent_id ?? 1);

        while ($parent > 1 && isset($cache[$parent])) {
            if ((int) $cache[$parent]->published !== 1) {
                return false;
            }

            $parent = (int) $cache[$parent]->parent_id;
        }

        return true;
    }

    private function loadArticles(array $levels): array
    {
        $db    = $this->getDatabase();
        $now   = Factory::getDate()->toSql();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.catid', 'a.language', 'a.metadata', 'a.modified', 'a.created', 'a.images', 'a.introtext', 'a.fulltext']))
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->where($db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('c.published') . ' = 1')
            ->whereIn($db->quoteName('a.access'), $levels, ParameterType::INTEGER)
            ->whereIn($db->quoteName('c.access'), $levels, ParameterType::INTEGER)
            ->where('(' . $db->quoteName('a.publish_up') . ' IS NULL OR ' . $db->quoteName('a.publish_up') . ' <= :now1)')
            ->where('(' . $db->quoteName('a.publish_down') . ' IS NULL OR ' . $db->quoteName('a.publish_down') . ' > :now2)')
            ->bind(':now1', $now)
            ->bind(':now2', $now)
            ->order($db->quoteName(['c.lft', 'a.ordering']));

        return $db->setQuery($query)->loadObjectList();
    }
}
