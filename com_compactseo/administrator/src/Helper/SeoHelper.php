<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Helper;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * Shared helpers: rules, version, image paths.
 */
abstract class SeoHelper
{
    /**
     * Recommended values, checked against Google's documentation on the date below.
     * A new version of the extension can bring new values; Options then shows them as a suggestion.
     */
    public const RECOMMENDED = [
        'title_min'       => 15,
        'title_max'       => 60,
        'desc_min'        => 120,
        'desc_max'        => 155,
        'alias_max'       => 40,
        'h1_max'          => 70,
        'alt_max'         => 125,
        'image_kb_small'  => 100,
        'image_kb_medium' => 200,
        'image_kb_large'  => 500,
        'image_max_width' => 2560,
    ];

    public const RECOMMENDED_CHECKED = '2026-12-21';

    /** Size classes of images by their longest side (px): up to SMALL, up to MEDIUM, larger. */
    public const IMAGE_SMALL_PX  = 800;
    public const IMAGE_MEDIUM_PX = 1600;

    /**
     * Options whose value differs from the recommended value.
     */
    public static function getDeviations(): array
    {
        $params = ComponentHelper::getParams('com_compactseo');
        $result = [];

        foreach (self::RECOMMENDED as $key => $value) {
            $current = $params->get($key, null);

            if ($current !== null && $current !== '' && (int) $current !== $value) {
                $result[$key] = ['current' => (int) $current, 'recommended' => $value];
            }
        }

        return $result;
    }

    /**
     * The rules used by the checks, from the component options.
     */
    public static function getRules(): array
    {
        $params = ComponentHelper::getParams('com_compactseo');

        $stopwords = array_values(array_filter(array_map(
            static fn ($w) => mb_strtolower(trim($w)),
            explode(',', (string) $params->get('stopwords', 'de,het,een,en,van,voor,met,op,in,aan,bij,of,te,the,a,an,and,of,for,to,in,on'))
        )));

        return [
            'titleMin'      => (int) $params->get('title_min', 15),
            'titleMax'      => (int) $params->get('title_max', 60),
            'descMin'       => (int) $params->get('desc_min', 120),
            'descMax'       => (int) $params->get('desc_max', 155),
            'aliasMax'      => (int) $params->get('alias_max', 40),
            'h1Max'         => (int) $params->get('h1_max', 70),
            'altMax'        => (int) $params->get('alt_max', 125),
            'imageKbSmall'  => (int) $params->get('image_kb_small', 100),
            'imageKbMedium' => (int) $params->get('image_kb_medium', 200),
            'imageKbLarge'  => (int) $params->get('image_kb_large', 500),
            'imageSmallPx'  => self::IMAGE_SMALL_PX,
            'imageMediumPx' => self::IMAGE_MEDIUM_PX,
            'imageMaxWidth' => (int) $params->get('image_max_width', 2560),
            'formatTipKb'   => (int) $params->get('format_tip_kb', 500),
            'stopwords'     => array_values(array_unique($stopwords)),
        ];
    }

    /**
     * Characters Joomla adds to every page title for the site name ("Site - Title"), 0 when that is off.
     */
    public static function siteNameLength(): int
    {
        $app  = Factory::getApplication();
        $site = trim((string) $app->get('sitename', ''));

        return (int) $app->get('sitename_pagetitles', 0) && $site !== '' ? mb_strlen($site) + 3 : 0;
    }

    /**
     * Installed version from the extension's manifest cache.
     */
    public static function getVersion(): string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('manifest_cache'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_compactseo'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

        $cache = json_decode((string) $db->setQuery($query)->loadResult(), true);

        return (string) ($cache['version'] ?? '');
    }

    /**
     * Absolute root URL of the website, with a trailing slash.
     *
     * In a web request this is Uri::root(); it is remembered in the component
     * parameters, so command-line runs (scheduler via cron) can use it too.
     */
    public static function siteRoot(): string
    {
        $app    = Factory::getApplication();
        $params = ComponentHelper::getParams('com_compactseo');

        if ($app instanceof ConsoleApplication || !isset($_SERVER['HTTP_HOST'])) {
            $stored = (string) $params->get('site_url', '');

            return $stored !== '' ? rtrim($stored, '/') . '/' : rtrim(Uri::root(), '/') . '/';
        }

        $root = rtrim(Uri::root(), '/') . '/';

        if ($params->get('site_url', '') !== $root) {
            self::storeParams(['site_url' => $root]);
        }

        return $root;
    }

    /**
     * Absolute SEF URL on the website for an internal link like index.php?Itemid=12.
     */
    public static function siteUrl(string $link): string
    {
        $path = Route::link('site', $link, false, Route::TLS_IGNORE, false);
        $base = rtrim(Uri::root(true), '/');

        // Strip the base path (and /administrator when called from the backend).
        foreach ([$base . '/administrator/', $base . '/'] as $prefix) {
            if ($prefix !== '/' && str_starts_with($path, $prefix)) {
                $path = substr($path, \strlen($prefix));
                break;
            }
        }

        return self::siteRoot() . ltrim($path, '/');
    }

    /**
     * Merge values into the stored component parameters.
     */
    /**
     * True for a host search engines cannot reach: localhost, *.local/*.test/*.localhost, or a private IP.
     */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === '' || $host === 'localhost' || preg_match('#\.(local|localhost|test|lan|internal)$#', $host)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return false;
    }

    /**
     * Store values in the component options.
     */
    public static function storeParams(array $values): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['extension_id', 'params']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_compactseo'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            return;
        }

        $params = json_decode((string) $row->params, true) ?: [];
        $params = array_merge($params, $values);

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id);
        $db->setQuery($query)->execute();

        // Keep the cached parameters of this request in step.
        $cached = ComponentHelper::getParams('com_compactseo');

        foreach ($values as $key => $value) {
            $cached->set($key, $value);
        }

        // Joomla keeps component options in the "_system" cache when caching is on: without
        // cleaning it, the next request would still see the old values (e.g. an old IndexNow key).
        try {
            Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => '_system'])->clean('_system');
        } catch (\Throwable $e) {
            // No cache to clean.
        }
    }

    /**
     * One option read straight from the database, not from Joomla's (possibly cached) copy.
     */
    public static function freshParam(string $name, mixed $default = ''): mixed
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $json  = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_compactseo'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
        )->loadResult();
        $params = json_decode((string) $json, true) ?: [];

        return $params[$name] ?? $default;
    }

    /**
     * Normalise an image reference to a path relative to the site root,
     * or return the original URL when the image is external.
     *
     * Joomla stores media field values like
     * "images/foo.jpg#joomlaImage://local-images/foo.jpg?width=10&height=10".
     */
    public static function normaliseImagePath(string $src): string
    {
        $src = trim(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($src === '') {
            return '';
        }

        $hash = strpos($src, '#');

        if ($hash !== false) {
            $src = substr($src, 0, $hash);
        }

        // siteRoot() also works on the command line (scheduled task), where Uri::root() may be unusable.
        $root = rtrim(self::siteRoot(), '/');
        $base = rtrim((string) parse_url($root, PHP_URL_PATH), '/');

        if (stripos($src, $root . '/') === 0) {
            $src = substr($src, \strlen($root) + 1);
        } elseif (preg_match('#^(https?:)?//#i', $src) || str_starts_with($src, 'data:')) {
            return $src;
        } elseif ($base !== '' && str_starts_with($src, $base . '/')) {
            $src = substr($src, \strlen($base) + 1);
        }

        $query = strpos($src, '?');

        if ($query !== false) {
            $src = substr($src, 0, $query);
        }

        return ltrim(rawurldecode($src), '/');
    }

    /**
     * Is this a path inside the site (not an external URL)?
     */
    public static function isLocal(string $path): bool
    {
        return $path !== '' && !preg_match('#^(https?:)?//#i', $path) && !str_starts_with($path, 'data:');
    }

    /**
     * Read one attribute value from an HTML tag, null when it is absent.
     */
    public static function getAttribute(string $tag, string $name): ?string
    {
        if (preg_match('#\s' . preg_quote($name, '#') . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $m)) {
            $value = $m[2] ?? '';

            if (isset($m[3]) && $m[3] !== '') {
                $value = $m[3];
            } elseif (isset($m[4]) && $m[4] !== '') {
                $value = $m[4];
            }

            return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        if (preg_match('#\s' . preg_quote($name, '#') . '(?=[\s/>])#i', $tag)) {
            return '';
        }

        return null;
    }

    /**
     * Other SEO extensions that are still installed and enabled (component or its system plugin).
     * RSSEO and Route 66 can be imported on the SEO import tab; 4SEO cannot.
     *
     * @return  array  [['name' => 'RSSEO', 'import' => true], ...]
     */
    public static function otherSeoExtensions(): array
    {
        $known = [
            'rsseo'   => ['name' => 'RSSEO', 'component' => 'com_rsseo', 'plugin' => 'rsseo', 'import' => true],
            'route66' => ['name' => 'Route 66', 'component' => 'com_route66', 'plugin' => 'route66', 'import' => true],
            'forseo'  => ['name' => '4SEO', 'component' => 'com_forseo', 'plugin' => 'forseo', 'import' => false],
        ];

        try {
            $db   = Factory::getContainer()->get(DatabaseInterface::class);
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName(['type', 'element', 'folder']))
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('enabled') . ' = 1')
                    ->where($db->quoteName('element') . ' IN (' . implode(',', array_map([$db, 'quote'],
                        array_merge(array_column($known, 'component'), array_column($known, 'plugin')))) . ')')
            )->loadObjectList();
        } catch (\Throwable $e) {
            return [];
        }

        $found = [];

        foreach ($known as $key => $ext) {
            foreach ($rows as $row) {
                if (($row->type === 'component' && $row->element === $ext['component'])
                    || ($row->type === 'plugin' && $row->folder === 'system' && $row->element === $ext['plugin'])) {
                    $found[$key] = ['name' => $ext['name'], 'import' => $ext['import']];
                }
            }
        }

        return array_values($found);
    }

    /**
     * Short code for everything outside the menu items and articles that decides which heading ends up on
     * the page: the overrides and settings of the site templates, and the versions of Joomla, the templates
     * and the plugins. Another code than before means that the pages have to be read again. Nothing is stored.
     */
    public static function templateSign(): string
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $parts = [JVERSION];
            $names = [];

            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'template', 'home', 'parent', 'params']))
                ->from($db->quoteName('#__template_styles'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->order($db->quoteName('id'));

            foreach ($db->setQuery($query)->loadObjectList() as $style) {
                $parts[] = json_encode($style, JSON_INVALID_UTF8_SUBSTITUTE);
                array_push($names, $style->template, $style->parent);
            }

            // Which menu item uses which style.
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'template_style_id']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('template_style_id') . ' > 0')
                ->order($db->quoteName('id'));
            $parts[] = json_encode($db->setQuery($query)->loadRowList());

            $query = $db->getQuery(true)
                ->select($db->quoteName(['extension_id', 'enabled', 'manifest_cache']))
                ->from($db->quoteName('#__extensions'))
                ->where('((' . $db->quoteName('type') . ' = ' . $db->quote('template') . ' AND ' . $db->quoteName('client_id') . ' = 0)'
                    . ' OR (' . $db->quoteName('type') . ' = ' . $db->quote('plugin')
                    . ' AND ' . $db->quoteName('folder') . ' IN (' . $db->quote('system') . ', ' . $db->quote('content') . ')))')
                ->order($db->quoteName('extension_id'));

            foreach ($db->setQuery($query)->loadObjectList() as $extension) {
                $manifest = json_decode((string) $extension->manifest_cache, true);
                $parts[]  = $extension->extension_id . ':' . $extension->enabled . ':' . ($manifest['version'] ?? '');
            }

            foreach (array_unique(array_filter($names)) as $name) {
                $parts[] = self::folderSign(JPATH_SITE . '/templates/' . basename($name));
            }

            return substr(sha1(implode('|', $parts)), 0, 12);
        } catch (\Throwable $e) {
            // Without this code the other reasons to check a page still work.
            return '';
        }
    }

    /**
     * Name, time and size of the PHP files of a template and its overrides, and of the settings in "local" (T4).
     */
    private static function folderSign(string $folder): string
    {
        $files = glob($folder . '/*.php') ?: [];

        foreach (['html', 'local'] as $sub) {
            if (!is_dir($folder . '/' . $sub)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($folder . '/' . $sub, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            foreach ($iterator as $file) {
                if (\in_array(strtolower($file->getExtension()), ['php', 'json'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return implode(',', array_map(fn ($f) => substr($f, \strlen($folder)) . ':' . @filemtime($f) . ':' . @filesize($f), $files));
    }
}
