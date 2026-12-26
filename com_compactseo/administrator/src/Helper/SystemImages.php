<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Helper;

use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Tells which files in the image folder belong to Joomla, an extension or a template instead of to
 * the content of the site. The rules come from Compact Media Cleaner (Scanner), adjusted to one
 * question: does this image need SEO texts?
 *
 * "owner"  = surely a file of an extension: never rename it, also when an article uses it.
 * "system" = does not count and is hidden. Never set for an image that an article uses.
 */
final class SystemImages
{
    /** Files Joomla itself puts in the image folder (sample images). */
    private const JOOMLA_FILES = [
        'joomla_black.png', 'powered_by.png',
        'banners/banner.jpg', 'banners/osmbanner1.png', 'banners/osmbanner2.png', 'banners/shop-ad.jpg', 'banners/shop-ad-books.jpg', 'banners/white.png',
        'headers/blue-flower.jpg', 'headers/maple.jpg', 'headers/raindrops.jpg', 'headers/walden-pond.jpg', 'headers/windows.jpg',
    ];

    /** Names shown for well-known extension folders. */
    private const FOLDER_LABELS = [
        'comprofiler' => 'Community Builder', 'kunena' => 'Kunena', 'easysocial' => 'EasySocial',
        'sampledata' => 'Joomla', 'smilies' => 'Smileys', 'jdownloads' => 'jDownloads',
    ];

    /** Folder names that, at any depth, nearly always hold the parts of an extension or template. */
    private const ASSET_WORDS = ['assets', 'asset', 'vendor', 'vendors', 'webfonts', 'themes'];

    /** Folder names for copies that are made automatically. */
    private const DERIVED_WORDS = [
        'thumb', 'thumbs', 'thumbnail', 'thumbnails', 'tmb', 'cache', 'cached', 'generated', 'resized', 'resize', 'sized',
        'preview', 'previews', 'crop', 'crops', 'small', 'medium', 'large', 'mini',
    ];

    /** Where the originals of such copies often are. */
    private const ORIGINAL_WORDS = ['originals', 'original', 'orig', 'source', 'src', 'full', 'fullsize', 'uploads'];

    /** What an extension puts behind its own name: eventgallery_generated, icagenda-files. */
    private const TECH_WORDS = ['backup', 'backups', 'images', 'image', 'img', 'files', 'data', 'tmp', 'temp', 'icons', 'assets', 'media', 'upload', 'uploads'];

    /**
     * Extensions can have an ordinary word as their name (com_gallery, com_events). A folder with such
     * a name is just as likely made by the site owner, so the name alone is no proof.
     */
    private const ORDINARY_WORDS = [
        'gallery', 'galleries', 'galerie', 'album', 'albums', 'slider', 'sliders', 'slideshow', 'carousel', 'banner', 'banners',
        'event', 'events', 'agenda', 'calendar', 'news', 'blog', 'article', 'articles', 'menu', 'photo', 'photos', 'foto', 'fotos',
        'video', 'videos', 'download', 'downloads', 'documents', 'shop', 'store', 'products', 'contact', 'contacts', 'form', 'forms',
        'team', 'sponsors', 'partners', 'testimonials', 'portfolio', 'projects', 'maps', 'map', 'header', 'headers', 'footer',
        'logo', 'logos', 'icons', 'content', 'pages', 'home', 'users', 'members', 'search', 'tags', 'images', 'media', 'files', 'custom',
    ];

    /** A folder counts as installed in one go when at least this part of its files has the same date. */
    private const SAME_DATE = 0.6;

    private string $folder;
    private bool $detect;
    private array $labels = [];

    /** @var array  Plain name => title, of installed extensions that are not part of Joomla itself. */
    private array $installed = [];

    /** @var array  Plain names of Joomla's own extensions. */
    private array $core = [];

    /** @var array  Lower case path inside the image folder => title; a folder ends in "/". */
    private array $manifest = [];

    /** @var array  Folder => title, of removed extensions (remembered by Compact Media Cleaner). */
    private array $removed = [];

    public function __construct(private DatabaseInterface $db, Registry $params, string $folder)
    {
        $this->folder = trim($folder, '/');
        $this->detect = (int) $params->get('system_detect', 1) === 1;

        $raw = (string) $params->get('system_folders', implode("\n", array_keys(self::FOLDER_LABELS)));

        foreach (preg_split('#[\r\n,]+#', $raw) ?: [] as $line) {
            $line = trim(str_replace('\\', '/', $line), " /\t");

            if ($line !== '' && !str_contains($line, '..')) {
                $this->labels[strtolower($line)] = self::FOLDER_LABELS[strtolower($line)] ?? $line;
            }
        }

        if ($this->detect) {
            $this->loadExtensions();
            $this->loadManifests();
            $this->loadRemoved();
        }
    }

    /**
     * Name of the extension the file belongs to, or '' (path inside the image folder).
     */
    public function owner(string $inside): string
    {
        $lower = strtolower($inside);

        if (\in_array($lower, self::JOOMLA_FILES, true)) {
            return 'Joomla';
        }

        foreach ($this->labels as $sub => $label) {
            if (str_starts_with($lower, $sub . '/')) {
                return $label;
            }
        }

        if (!$this->detect) {
            return '';
        }

        // Named in the package of an installed extension.
        if (isset($this->manifest[$lower])) {
            return $this->manifest[$lower];
        }

        $segments = explode('/', $lower);
        array_pop($segments);
        $path = '';

        foreach ($segments as $segment) {
            $path .= $segment . '/';

            if (isset($this->manifest[$path])) {
                return $this->manifest[$path];
            }
        }

        if (!$segments) {
            return '';
        }

        $title = $this->matchExtension($segments[0]) ?? $this->removed[$segments[0]] ?? '';

        if ($title !== '') {
            return $title;
        }

        // The technical name of an extension, at any depth: images/thumbnails/mod_minifrontpage.
        foreach ($segments as $segment) {
            if ($segment === 'yootheme') {
                return 'YOOtheme';
            }

            if (preg_match('#^(com|mod|plg|tpl|pkg|lib)_[a-z0-9_-]{2,}$#', $segment)) {
                return $this->installed[self::plain(substr($segment, 4))] ?? $segment;
            }
        }

        return '';
    }

    /**
     * Set "owner" and "system" on all files.
     *
     * @param   array  $files  path => ['local' => bool, 'exists' => bool, 'usages' => array, 'mtime' => int, ...]
     */
    public function mark(array &$files): void
    {
        $inside = [];

        foreach ($files as $path => &$file) {
            $file['owner'] = $file['system'] = '';

            if (!$file['local'] || !str_starts_with($path, $this->folder . '/')) {
                continue;
            }

            $relative      = substr($path, \strlen($this->folder) + 1);
            $file['owner'] = $this->owner($relative);

            if ($file['owner'] !== '') {
                $file['system'] = empty($file['usages']) ? $file['owner'] : '';
            } else {
                $inside[$path] = strtolower($relative);
            }
        }
        unset($file);

        if (!$this->detect) {
            return;
        }

        $this->markCopies($files, $inside);
        $this->markAssets($files, $inside);
    }

    /**
     * Copies made automatically: in a folder such as thumbs, or with a size in the name, next to their original.
     */
    private function markCopies(array &$files, array $inside): void
    {
        // Originals can be anywhere, also in the folder of an extension.
        $known = [];

        foreach ($files as $path => $file) {
            if ($file['exists']) {
                $known[strtolower($path)] = true;
            }
        }

        $base = strtolower($this->folder) . '/';

        foreach ($inside as $path => $relative) {
            if (!empty($files[$path]['usages'])) {
                continue;
            }

            $name = basename($relative);
            $dir  = trim(\dirname($relative), './');

            if (\in_array('thumbs', explode('/', $dir), true)) {
                $files[$path]['system'] = Text::_('COM_COMPACTSEO_SYSTEM_COPY');
                continue;
            }

            $candidates = [];

            foreach ($this->originalNames($name, false) as $original) {
                $candidates[] = ($dir === '' ? '' : $dir . '/') . $original;
            }

            foreach ($this->originalFolders($dir) as $parent) {
                foreach (array_merge([$name], $this->originalNames($name, true)) as $original) {
                    $candidates[] = ($parent === '' ? '' : $parent . '/') . $original;
                }
            }

            foreach ($candidates as $candidate) {
                if ($candidate !== $relative && isset($known[$base . $candidate])) {
                    $files[$path]['system'] = Text::_('COM_COMPACTSEO_SYSTEM_COPY');
                    break;
                }
            }
        }
    }

    /**
     * Folders such as assets or themes. Files of an extension are all placed at the same moment; a file
     * with another date was probably added by hand and stays visible.
     */
    private function markAssets(array &$files, array $inside): void
    {
        $groups = [];

        foreach ($inside as $path => $relative) {
            $segments = explode('/', $relative);
            array_pop($segments);

            foreach ($segments as $i => $segment) {
                if (\in_array($segment, self::ASSET_WORDS, true)) {
                    $groups[implode('/', \array_slice($segments, 0, $i + 1))][] = $path;
                    break;
                }
            }
        }

        foreach ($groups as $paths) {
            $dates = [];

            foreach ($paths as $path) {
                // Used in an article: then this is a folder of the site itself.
                if (!empty($files[$path]['usages'])) {
                    continue 2;
                }

                $dates[$path] = date('Y-m-d', (int) ($files[$path]['mtime'] ?? 0));
            }

            $counts = array_count_values($dates);
            arsort($counts);
            $day = array_key_first($counts);

            if (\count($paths) < 3 || $counts[$day] < self::SAME_DATE * \count($paths)) {
                continue;
            }

            foreach ($dates as $path => $date) {
                if ($date === $day && $files[$path]['system'] === '') {
                    $files[$path]['system'] = Text::_('COM_COMPACTSEO_SYSTEM_ASSET');
                }
            }
        }
    }

    /**
     * Names the original can have: without one size in front and/or behind.
     * Words such as "small" only count inside a folder for copies ($words).
     */
    private function originalNames(string $name, bool $words): array
    {
        $dot = strrpos($name, '.');

        if (!$dot) {
            return [];
        }

        $stem   = substr($name, 0, $dot);
        $ext    = substr($name, $dot + 1);
        $list   = 'thumb|thumbs|thumbnail|tn|th|small|medium|large|mini|preview|resized|sm|md|lg|xs|xl';
        $before = $words
            ? ['~^[a-z]{1,16}[_\-]\d{1,5}(?:x\d{1,5})?[_\-]~', '~^\d{1,5}(?:x\d{1,5})?[_\-]~', '~^(?:[a-z0-9]+_)?(?:' . $list . ')[_\-](?:[a-z][_\-])?~']
            : ['~^\d{2,5}x\d{2,5}[_\-]~', '~^nocrop_\d{2,5}_~'];
        $after  = ['~[_\-]\d{2,5}x\d{2,5}$~', '~[_\-]\d{2,5}w$~', '~@[1-4]x$~'];

        if ($words) {
            $after[] = '~[_\-](?:' . $list . ')$~';
        }

        $stems = [$stem => true];

        foreach ($before as $pattern) {
            if (preg_match($pattern, $stem, $m) && \strlen($stem) > \strlen($m[0])) {
                $stems[substr($stem, \strlen($m[0]))] = true;
            }
        }

        foreach (array_keys($stems) as $candidate) {
            foreach ($after as $pattern) {
                if (preg_match($pattern, (string) $candidate, $m, PREG_OFFSET_CAPTURE) && $m[0][1] > 0) {
                    $stems[substr((string) $candidate, 0, $m[0][1])] = true;
                }
            }
        }

        $names = [];

        foreach (array_keys($stems) as $candidate) {
            $names[] = $candidate . '.' . $ext;

            // "photo.jpg.webp" in a folder for copies.
            if ($words && str_contains((string) $candidate, '.')) {
                $names[] = (string) $candidate;
            }
        }

        return array_values(array_diff($names, [$name]));
    }

    /**
     * Folders the original can be in, when this folder is one for copies; otherwise an empty list.
     */
    private function originalFolders(string $dir): array
    {
        if ($dir === '') {
            return [];
        }

        $segments = explode('/', $dir);
        $words    = implode('|', self::DERIVED_WORDS);
        $result   = [];

        foreach ($segments as $i => $segment) {
            $before = \array_slice($segments, 0, $i);
            $after  = \array_slice($segments, $i + 1);

            if (preg_match('~^[._]?(?:' . $words . ')$~', $segment)) {
                // album/thumbs/x.jpg -> album/x.jpg, or album/originals/x.jpg
                $result[] = array_merge($before, $after);

                foreach (self::ORIGINAL_WORDS as $word) {
                    $result[] = array_merge($before, [$word], $after);
                }
            } elseif (preg_match('~^(.+?)[_.\-](?:' . $words . ')$~', $segment, $m) || preg_match('~^(?:' . $words . ')[_.\-](.+)$~', $segment, $m)) {
                // photos_generated/x.jpg -> photos/x.jpg; webp-cache/blog/x.jpg -> blog/x.jpg
                $result[] = array_merge($before, [$m[1]], $after);
                $result[] = array_merge($before, $after);
            }
        }

        return array_values(array_unique(array_map(static fn ($parts) => implode('/', $parts), $result)));
    }

    /**
     * Title of the installed extension a folder is named after: exactly ("icagenda", "jch-optimize"),
     * or the name with something technical behind it ("jch_optimize_backup_images").
     */
    private function matchExtension(string $segment): ?string
    {
        $key = self::plain($segment);

        if (isset($this->installed[$key])) {
            return \in_array($key, self::ORDINARY_WORDS, true) ? null : $this->installed[$key];
        }

        $tokens = preg_split('/[-_]+/', $segment, -1, PREG_SPLIT_NO_EMPTY);

        for ($n = 1; $n < \count($tokens); $n++) {
            $key = self::plain(implode('', \array_slice($tokens, 0, $n)));

            if (!isset($this->installed[$key]) || \in_array($key, self::ORDINARY_WORDS, true)) {
                continue;
            }

            // "keuken-foto" is not a folder of an extension called Keuken: the rest has to be technical.
            if (!array_diff(\array_slice($tokens, $n), self::DERIVED_WORDS, self::TECH_WORDS)) {
                return $this->installed[$key];
            }
        }

        return null;
    }

    private function loadExtensions(): void
    {
        try {
            $rows = $this->db->setQuery(
                $this->db->getQuery(true)
                    ->select($this->db->quoteName(['name', 'type', 'element', 'folder', 'client_id']))
                    ->from($this->db->quoteName('#__extensions'))
                    ->whereIn($this->db->quoteName('type'), ['component', 'module', 'plugin', 'library', 'package', 'file', 'template'], ParameterType::STRING)
            )->loadObjectList();
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $element = preg_replace('#^(com_|mod_|plg_|pkg_|lib_|tpl_|files_|file_)#', '', strtolower((string) $row->element));

            // Joomla's own extensions are left out, so images/banners (your banners) stays visible.
            if (ExtensionHelper::checkIfCoreExtension($row->type, $row->element, (int) $row->client_id, (string) $row->folder)) {
                $this->core[self::plain($element)] = true;
                continue;
            }

            $name  = (string) $row->name;
            $title = $this->title($row, $element);

            foreach ([$element, $name] as $candidate) {
                $key = self::plain($candidate);

                if (\strlen($key) >= 3) {
                    $this->installed[$key] ??= $title;
                }
            }
        }

        foreach (array_keys($this->core) as $key) {
            unset($this->installed[$key]);
        }
    }

    /** Readable name; the stored name is often a language key such as PLG_SYSTEM_SOMETHING. */
    private function title(object $row, string $element): string
    {
        $name = (string) $row->name;

        if (!preg_match('#^[A-Z0-9]+_[A-Z0-9_]+$#', $name) && !preg_match('#^(com|mod|plg|tpl|pkg)_#i', $name)) {
            return $name;
        }

        $key = match ($row->type) {
            'plugin'   => 'plg_' . $row->folder . '_' . $element,
            'template' => 'tpl_' . $element,
            default    => strtolower((string) $row->element),
        };

        try {
            $language = Factory::getApplication()->getLanguage();
            $language->load($key . '.sys', JPATH_ADMINISTRATOR)
                || $language->load($key . '.sys', JPATH_SITE)
                || $language->load($key . '.sys', JPATH_ADMINISTRATOR . '/components/' . $key)
                || $language->load($key . '.sys', JPATH_PLUGINS . '/' . $row->folder . '/' . $element);
        } catch (\Throwable $e) {
            return $element;
        }

        $title = Text::_(strtoupper($name));

        // "System - Something" -> "Something"
        return $title === strtoupper($name) ? $element : (string) preg_replace('#^[^-]{2,30} - #', '', $title);
    }

    /**
     * Packages of the type "file" list the files they place, also those in the image folder.
     */
    private function loadManifests(): void
    {
        $base = strtolower($this->folder) . '/';

        foreach (glob(JPATH_ADMINISTRATOR . '/manifests/files/*.xml') ?: [] as $file) {
            if (basename($file) === 'joomla.xml') {
                continue;
            }

            $xml = @simplexml_load_file($file);

            if (!$xml) {
                continue;
            }

            $title = $this->installed[self::plain((string) $xml->name)] ?? $this->installed[self::plain(basename($file, '.xml'))] ?? (string) $xml->name;

            foreach ($xml->xpath('fileset/files') ?: [] as $set) {
                $target = trim(strtolower((string) $set['target']), '/ ');
                $target = $target === '' ? '' : $target . '/';

                foreach (['folder' => '/', 'file' => '', 'filename' => ''] as $tag => $end) {
                    foreach ($set->$tag as $node) {
                        $path = $target . trim(strtolower((string) $node), '/ ') . $end;

                        // Not the image folder itself: that would hide everything.
                        if (str_starts_with($path, $base) && $path !== $base) {
                            $this->manifest[substr($path, \strlen($base))] = $title;
                        }
                    }
                }
            }
        }
    }

    /**
     * Compact Media Cleaner remembers the image folders of extensions, also after they are removed.
     */
    private function loadRemoved(): void
    {
        try {
            if (!\in_array($this->db->getPrefix() . 'mediacleaner_known_images_extensions', $this->db->getTableList(), true)) {
                return;
            }

            $rows = $this->db->setQuery(
                $this->db->getQuery(true)
                    ->select($this->db->quoteName(['folder_name', 'extension_name']))
                    ->from($this->db->quoteName('#__mediacleaner_known_images_extensions'))
            )->loadObjectList();
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $key = self::plain($row->folder_name);

            // Still installed: the rules above decide. Part of Joomla, or an ordinary word: no proof.
            if (!isset($this->core[$key]) && !isset($this->installed[$key]) && !\in_array($key, self::ORDINARY_WORDS, true)) {
                $first = self::plain((string) (preg_split('/[-_]+/', $row->folder_name)[0] ?? ''));

                if (!isset($this->core[$first]) && !\in_array($first, self::ORDINARY_WORDS, true)) {
                    $this->removed[strtolower($row->folder_name)] = $row->extension_name;
                }
            }
        }
    }

    /** Lower case letters and digits only: "iCagenda", "com_icagenda" and "i-cagenda" are the same. */
    private static function plain(string $name): string
    {
        return preg_replace('#[^a-z0-9]#', '', strtolower($name)) ?? '';
    }
}
