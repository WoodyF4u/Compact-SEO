<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * One-time import of titles and meta descriptions that were entered in RSSEO.
 *
 * RSSEO keeps them in its own table #__rsseo_pages, keyed by URL, and puts them
 * into the page while it is rendered; Joomla's own fields stay empty. Only rows
 * edited by hand in RSSEO (modified = 1) are offered: crawled rows only hold
 * what Joomla already showed.
 */
class RsseoModel extends BaseDatabaseModel
{
    /** Supported sources and the table that shows they are (or were) installed. */
    public const SOURCES = [
        'rsseo'   => ['name' => 'RSSEO', 'table' => '#__rsseo_pages'],
        'route66' => ['name' => 'Route 66', 'table' => '#__route66_metadata'],
    ];

    public function isAvailable(string $source = ''): bool
    {
        return $source === '' ? (bool) $this->getSources() : \in_array($source, $this->getSources(), true);
    }

    /** Sources whose table exists on this site. */
    public function getSources(): array
    {
        $db     = $this->getDatabase();
        $tables = $db->getTableList();

        return array_keys(array_filter(self::SOURCES, fn ($s) => \in_array($db->replacePrefix($s['table']), $tables, true)));
    }

    /**
     * Pages with RSSEO values that differ from the Joomla fields.
     *
     * @param   array  $menu      Menu items as given by OverviewModel::getMenuItems()
     * @param   array  $articles  Articles as given by OverviewModel::getArticles()
     *
     * @return  array  ['matched' => [...], 'unmatched' => [...]]
     */
    public function getCandidates(array $menu, array $articles, string $source = 'rsseo'): array
    {
        if (!$this->isAvailable($source)) {
            return ['matched' => [], 'unmatched' => []];
        }

        $rows = $source === 'route66' ? $this->route66Rows() : $this->rsseoRows();

        // Path on the site => target. Menu items first: they win over the article they show.
        $byPath  = [];
        $byMenu  = [];
        $byArticle = [];
        // component.view.id (Route 66 resource ids) => menu item showing exactly that.
        $byResource = [];

        foreach ($menu as $item) {
            $target = ['type' => 'menu', 'id' => $item['id'], 'label' => $item['title'], 'url' => $item['viewUrl'],
                'page_title' => $item['pageTitle'], 'meta_description' => $item['metaDesc'], 'fallback' => $item['title']];
            $byMenu[$item['id']] = $target;

            if ($item['component'] && $item['view'] && $item['targetId']) {
                $byResource[$item['component'] . '.' . $item['view'] . '.' . $item['targetId']] ??= $target;
            }
            $byPath[$this->normalise($item['home'] ? '' : $item['viewUrl'])] ??= $target;
        }

        foreach ($articles as $item) {
            $target = ['type' => 'article', 'id' => $item['id'], 'label' => $item['title'], 'url' => $item['viewUrl'],
                'page_title' => $item['pageTitle'], 'meta_description' => $item['metaDesc'], 'fallback' => $item['title']];
            $byArticle[$item['id']] = $target;
            $byPath[$this->normalise($item['viewUrl'])] ??= $target;
        }

        $matched   = [];
        $unmatched = [];

        // One proposal per field: when RSSEO has several addresses for the same page, the first one counts.
        $seen = [];

        foreach ($rows as $row) {
            $title = trim(html_entity_decode((string) $row->title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $desc  = trim(html_entity_decode((string) $row->description, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($title === '' && $desc === '') {
                continue;
            }

            $url    = html_entity_decode((string) $row->url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $sef    = trim(html_entity_decode((string) $row->sef, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $target = null;

            // Route 66 keys most values by resource: com_content.article.5, com_content.category.2, ...
            $resource = (string) ($row->resource ?? '');

            if (preg_match('/^com_content\.article\.(\d+)$/', $resource, $m)) {
                $target = $byArticle[(int) $m[1]] ?? null;
            } elseif ($resource !== '') {
                $target = $byResource[$resource] ?? null;
            }

            if (!$target && $url !== '') {
                $target = $byPath[$this->normalise($url)] ?? null;
            }

            // An empty sef column means "not known", not the home page.
            if (!$target && $sef !== '') {
                $target = $byPath[$this->normalise($sef)] ?? null;
            }

            // Non-SEF addresses such as index.php?option=com_content&view=article&id=5&Itemid=12.
            if (!$target && str_contains($url, '?')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

                if (!empty($q['Itemid']) && isset($byMenu[(int) $q['Itemid']]) && \count(array_diff(array_keys($q), ['Itemid', 'lang'])) === 0) {
                    $target = $byMenu[(int) $q['Itemid']];
                } elseif (($q['option'] ?? '') === 'com_content' && ($q['view'] ?? '') === 'article' && isset($byArticle[(int) ($q['id'] ?? 0)])) {
                    $target = $byArticle[(int) $q['id']];
                }
            }

            if (!$target) {
                $unmatched[] = ['url' => $url ?: ($resource ?: '/'), 'title' => $title, 'description' => $desc];
                continue;
            }

            $fields = [];
            $key    = $target['type'] . '|' . $target['id'];

            // The title Joomla shows now is the page title, or the item title when that is empty.
            if ($title !== '' && !isset($seen[$key . '|page_title']) && !self::same($title, $target['page_title'] ?: $target['fallback'])) {
                $seen[$key . '|page_title'] = true;
                $fields[] = ['field' => 'page_title', 'current' => $target['page_title'], 'rsseo' => $title];
            }

            if ($desc !== '' && !isset($seen[$key . '|meta_description']) && !self::same($desc, $target['meta_description'])) {
                $seen[$key . '|meta_description'] = true;
                $fields[] = ['field' => 'meta_description', 'current' => $target['meta_description'], 'rsseo' => $desc];
            }

            if ($fields) {
                $matched[] = ['type' => $target['type'], 'id' => $target['id'], 'label' => $target['label'],
                    'url' => $target['url'], 'fields' => $fields];
            }
        }

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    /**
     * Same text for a reader: differences in spaces, line breaks or HTML entities (&amp;, &nbsp;) do not count.
     */
    public static function same(string $a, string $b): bool
    {
        $clean = fn (string $v) => trim(preg_replace('#\s+#u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

        return $clean($a) === $clean($b);
    }

    /** RSSEO: only rows edited by hand (modified = 1); crawled rows hold what Joomla already showed. */
    private function rsseoRows(): array
    {
        $db = $this->getDatabase();

        return $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['id', 'url', 'sef', 'title', 'description']))
                ->from($db->quoteName('#__rsseo_pages'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('modified') . ' = 1')
                ->order($db->quoteName('id'))
        )->loadObjectList();
    }

    /**
     * Route 66 (also the free version) keeps custom titles and descriptions in #__route66_metadata,
     * keyed by resource (com_content.article.5) when edited in the article/category form, or by
     * crawled page (page_id => #__route66_pages.link) when edited in its crawler. It sets them while
     * the page is rendered; Joomla's own fields stay as they were.
     */
    private function route66Rows(): array
    {
        $db     = $this->getDatabase();
        $hasPages = \in_array($db->replacePrefix('#__route66_pages'), $db->getTableList(), true);
        $query  = $db->getQuery(true)
            ->select([$db->quoteName('m.id'), $db->quoteName('m.title'), $db->quoteName('m.description'), $db->quoteName('m.resource_id', 'mres')])
            ->from($db->quoteName('#__route66_metadata', 'm'))
            ->order($db->quoteName('m.id'));

        if ($hasPages) {
            $query->select([$db->quoteName('p.link'), $db->quoteName('p.component'), $db->quoteName('p.view'), $db->quoteName('p.key')])
                ->join('LEFT', $db->quoteName('#__route66_pages', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('m.page_id'));
        }

        $rows = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $resource = (string) $row->mres;

            if ($resource === '' && $hasPages && $row->component && $row->view && $row->key) {
                $resource = $row->component . '.' . $row->view . '.' . $row->key;
            }

            $rows[] = (object) [
                'id'          => (int) $row->id,
                'url'         => $hasPages ? (string) $row->link : '',
                'sef'         => '',
                'resource'    => $resource,
                'title'       => (string) $row->title,
                'description' => (string) $row->description,
            ];
        }

        return $rows;
    }

    /**
     * RSSEO redirects and whether each can go to Joomla's own redirects (com_redirect).
     *
     * RSSEO stores "from" relative to the site root (e.g. oude-pagina.html) and "to" relative or absolute.
     * Joomla's redirect plugin also matches root-relative old URLs, so "from" is kept as it is;
     * "to" is stored root-relative (/path) or absolute, so it works from any old address.
     *
     * @return  array  ['rows' => [...], 'plugin' => bool, 'mode' => bool]
     */
    public function getRedirects(): array
    {
        $db = $this->getDatabase();

        if (!\in_array($db->replacePrefix('#__rsseo_redirects'), $db->getTableList(), true)) {
            return ['rows' => [], 'plugin' => true, 'mode' => true];
        }

        $rows = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['id', 'from', 'to', 'type', 'published']))
                ->from($db->quoteName('#__rsseo_redirects'))
                ->order($db->quoteName('id'))
        )->loadObjectList();

        $existing = $this->existingRedirects();
        $out      = [];

        foreach ($rows as $row) {
            $from = $this->cleanFrom((string) $row->from);
            $to   = trim(str_replace('&amp;', '&', (string) $row->to));

            $status = 'new';

            if (str_contains($from, '{*') || str_contains($from, '{?')) {
                $status = 'pattern';
            } elseif ($from === '' || $to === '') {
                $status = 'empty';
            } elseif (isset($existing[$this->redirectKey($from)])) {
                $status = 'exists';
            }

            $out[] = [
                'id'        => (int) $row->id,
                'from'      => $from,
                'to'        => $to,
                'type'      => (int) $row->type === 302 ? 302 : 301,
                'published' => (int) $row->published === 1,
                'status'    => $status,
            ];
        }

        return [
            'rows'   => $out,
            'plugin' => $this->redirectPluginEnabled(),
            // Without "Advanced mode" Joomla always sends 301.
            'mode'   => (bool) ComponentHelper::getParams('com_redirect')->get('mode', 0),
        ];
    }

    /**
     * Copy the chosen RSSEO redirects into #__redirect_links. Existing old URLs are never added twice.
     *
     * @param   int[]  $ids  RSSEO redirect ids
     *
     * @return  array  ['added' => [...from], 'skipped' => [...from]]
     */
    public function importRedirects(array $ids): array
    {
        $ids  = array_values(array_filter(array_map('intval', $ids)));
        $all  = $this->getRedirects()['rows'];
        $db   = $this->getDatabase();
        $now  = Factory::getDate()->toSql();
        $done = ['added' => [], 'skipped' => []];
        $seen = $this->existingRedirects();

        foreach ($all as $row) {
            if (!\in_array($row['id'], $ids, true)) {
                continue;
            }

            $key = $this->redirectKey($row['from']);

            if ($row['status'] !== 'new' || isset($seen[$key])) {
                $done['skipped'][] = $row['from'];
                continue;
            }

            $link = (object) [
                'old_url'       => $row['from'],
                'new_url'       => $this->targetUrl($row['to']),
                'referer'       => '',
                'comment'       => Text::_('COM_COMPACTSEO_REDIRECT_COMMENT'),
                'hits'          => 0,
                'published'     => $row['published'] ? 1 : 0,
                'created_date'  => $now,
                'modified_date' => $now,
                'header'        => $row['type'],
            ];
            $db->insertObject('#__redirect_links', $link);
            $seen[$key]       = true;
            $done['added'][]  = $row['from'];
        }

        return $done;
    }

    private function redirectPluginEnabled(): bool
    {
        $db = $this->getDatabase();

        return (bool) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('enabled'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('redirect'))
        )->loadResult();
    }

    /** Old URLs already in Joomla's redirects, as comparison keys. */
    private function existingRedirects(): array
    {
        $db   = $this->getDatabase();
        $urls = $db->setQuery($db->getQuery(true)->select($db->quoteName('old_url'))->from($db->quoteName('#__redirect_links')))->loadColumn();
        $keys = [];

        foreach ($urls as $url) {
            $keys[$this->redirectKey((string) $url)] = true;
        }

        return $keys;
    }

    private function cleanFrom(string $from): string
    {
        $from = trim(str_replace('&amp;', '&', $from));
        $root = SeoHelper::siteRoot();

        if (str_starts_with($from, $root)) {
            $from = substr($from, \strlen($root));
        }

        return ltrim($from, '/');
    }

    /** Old URLs compared without domain, base path, slashes at the ends and case. */
    private function redirectKey(string $url): string
    {
        $url  = rawurldecode(str_replace('&amp;', '&', trim($url)));
        $url  = preg_replace('#^https?://[^/]+#i', '', $url) ?? $url;
        $base = rtrim(Uri::root(true), '/');

        if ($base !== '' && str_starts_with($url, $base . '/')) {
            $url = substr($url, \strlen($base));
        }

        return mb_strtolower(trim($url, '/'));
    }

    /** Relative targets become root-relative (/path), so they work from any old address. */
    private function targetUrl(string $to): string
    {
        if (preg_match('#^(https?:)?//#i', $to) || str_starts_with($to, '/')) {
            return $to;
        }

        return rtrim(Uri::root(true), '/') . '/' . $to;
    }

    /**
     * Compare URLs by their path: no domain, no index.php/, no .html, no slashes at the ends.
     */
    private function normalise(string $url): string
    {
        $url  = str_replace('&amp;', '&', $url);
        $root = SeoHelper::siteRoot();

        if (str_starts_with($url, $root)) {
            $url = substr($url, \strlen($root));
        } else {
            $url = preg_replace('#^https?://[^/]+/#i', '', $url);
        }

        $url = rawurldecode($url);
        $url = preg_replace('#^index\.php/?#', '', $url);
        $url = preg_replace('#\.html$#', '', $url);

        return mb_strtolower(trim($url, '/'));
    }
}
