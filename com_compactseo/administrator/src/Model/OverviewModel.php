<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Collects the SEO data of menu items, articles and images.
 */
class OverviewModel extends BaseDatabaseModel
{
    /** Image extensions that are checked. */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'];

    /** Upper limit of files scanned in the image folder. */
    private const MAX_FILES = 5000;

    /** @var array|null  Cached article rows. */
    private ?array $articleRows = null;

    /**
     * Site menu items of type component (the ones that are real pages).
     */
    public function getMenuItems(): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['m.id', 'm.title', 'm.alias', 'm.path', 'm.link', 'm.type', 'm.published',
                'm.language', 'm.params', 'm.home', 'm.menutype', 'm.checked_out', 'm.level', 'm.access']))
            ->select($db->quoteName('t.title', 'menu_title'))
            ->select($db->quoteName('t.id', 'menutype_id'))
            ->from($db->quoteName('#__menu', 'm'))
            ->join('LEFT', $db->quoteName('#__menu_types', 't'), $db->quoteName('t.menutype') . ' = ' . $db->quoteName('m.menutype'))
            ->where($db->quoteName('m.client_id') . ' = 0')
            ->where($db->quoteName('m.id') . ' > 1')
            ->where($db->quoteName('m.type') . ' = ' . $db->quote('component'))
            ->whereIn($db->quoteName('m.published'), [0, 1])
            ->order($db->quoteName(['t.title', 'm.lft']));

        $rows = $db->setQuery($query)->loadObjectList();

        // Titles of linked articles and categories, to work out the H1.
        $articleIds  = [];
        $categoryIds = [];

        foreach ($rows as $row) {
            $q = $this->parseLink($row->link);

            if (($q['option'] ?? '') === 'com_content' && !empty($q['id'])) {
                if (($q['view'] ?? '') === 'article') {
                    $articleIds[] = (int) $q['id'];
                } elseif (($q['view'] ?? '') === 'category') {
                    $categoryIds[] = (int) $q['id'];
                }
            }
        }

        $articleTitles   = $this->loadTitles('#__content', $articleIds);
        $articleRowsById = [];

        foreach ($this->loadArticleRows() as $articleRow) {
            $articleRowsById[(int) $articleRow->id] = $articleRow;
        }

        $articleExcerpts = $this->loadExcerpts($articleIds);
        $categoryTitles = $this->loadTitles('#__categories', $categoryIds);

        $menuParams         = ComponentHelper::getParams('com_menus');
        $globalShowHeading  = (int) $menuParams->get('show_page_heading', 0);
        $contentParams      = ComponentHelper::getParams('com_content');
        $globalShowCatTitle = (int) $contentParams->get('show_category_title', 1);

        $items = [];

        foreach ($rows as $row) {
            $params = new Registry($row->params);
            $q      = $this->parseLink($row->link);
            $option = $q['option'] ?? '';
            $view   = $q['view'] ?? '';

            // What becomes the H1 when the page heading is not shown (mirrors Cassiopeia / core layouts).
            $fallbackH1     = null;
            $fallbackSource = 'none';

            if ($option === 'com_content' && $view === 'article') {
                $fallbackH1     = $articleTitles[(int) ($q['id'] ?? 0)] ?? '';
                $fallbackSource = 'article';
                $articleRow     = $articleRowsById[(int) ($q['id'] ?? 0)] ?? null;

                // "Show Title" off: the first H1 in the article text is the heading of the page.
                if ($articleRow && !$this->articleHeading($articleRow, $params)['showTitle']) {
                    $fallbackH1     = $this->articleHeading($articleRow, $params)['textH1'];
                    $fallbackSource = 'articletext';
                }
            } elseif ($option === 'com_content' && $view === 'category') {
                $showCat = $params->get('show_category_title', '');
                $showCat = $showCat === '' ? $globalShowCatTitle : (int) $showCat;

                if ($showCat) {
                    $fallbackH1     = $categoryTitles[(int) ($q['id'] ?? 0)] ?? '';
                    $fallbackSource = 'category';
                }
            } elseif ($option !== 'com_content') {
                $fallbackSource = 'unknown';
            }

            $items[] = [
                'id'             => (int) $row->id,
                'title'          => $row->title,
                'alias'          => $row->alias,
                'path'           => $row->path,
                'home'           => (int) $row->home,
                'published'      => (int) $row->published,
                'language'       => $row->language,
                'menu'           => $row->menu_title ?: $row->menutype,
                'component'      => $option,
                'view'           => $view,
                'targetId'       => (int) ($q['id'] ?? 0),
                'pageTitle'      => (string) $params->get('page_title', ''),
                'metaDesc'       => (string) $params->get('menu-meta_description', ''),
                'robots'         => (string) $params->get('robots', ''),
                'showHeading'    => (string) $params->get('show_page_heading', ''),
                'globalHeading'  => $globalShowHeading,
                'pageHeading'    => (string) $params->get('page_heading', ''),
                'fallbackH1'     => $fallbackH1,
                'fallbackSource' => $fallbackSource,
                'articleTitle'   => $option === 'com_content' && $view === 'article' ? ($articleTitles[(int) ($q['id'] ?? 0)] ?? '') : '',
                'checkedOut'     => (int) $row->checked_out,
                'editUrl'        => 'index.php?option=com_menus&task=item.edit&id=' . (int) $row->id,
                'viewUrl'        => $this->viewUrl($row->home ? null : 'index.php?Itemid=' . (int) $row->id),
                'excerpt'        => $option === 'com_content' && $view === 'article' ? ($articleExcerpts[(int) ($q['id'] ?? 0)] ?? '') : '',
                'textChanged'    => 0,
            ];
        }

        // Menu items that show one article: did its text change a lot since the title and description were written?
        $texts = [];

        foreach ($items as $item) {
            $article = $item['component'] === 'com_content' && $item['view'] === 'article' ? ($articleRowsById[$item['targetId']] ?? null) : null;

            if ($article) {
                $texts[$item['id']] = ['html' => $article->introtext . ' ' . $article->fulltext, 'title' => $item['pageTitle'], 'desc' => $item['metaDesc']];
            }
        }

        return $this->addTextChanges('menu', $items, $texts);
    }

    /**
     * Articles that are not trashed.
     */
    public function getArticles(): array
    {
        $rows = $this->loadArticleRows();

        // Articles with their own menu item: that menu item decides the browser title.
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'link', 'params', 'published']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->whereIn($db->quoteName('published'), [0, 1])
            ->where($db->quoteName('link') . ' LIKE ' . $db->quote('index.php?option=com_content&view=article&id=%'))
            // More than one menu item: a published one goes first (the last row is used).
            ->order($db->quoteName('published') . ', ' . $db->quoteName('id') . ' DESC');

        $menuByArticle     = [];
        $menuParamsArticle = [];

        foreach ($db->setQuery($query)->loadObjectList() as $menu) {
            $q = $this->parseLink($menu->link);
            $menuByArticle[(int) ($q['id'] ?? 0)]     = (int) $menu->id;

            // An unpublished menu item does not decide how the article looks.
            if ((int) $menu->published === 1) {
                $menuParamsArticle[(int) ($q['id'] ?? 0)] = new Registry($menu->params);
            }
        }

        $items = [];
        $texts = [];

        foreach ($rows as $row) {
            $attribs  = new Registry($row->attribs);
            $metadata = new Registry($row->metadata);
            $text     = $row->introtext . $row->fulltext;
            $heading  = $this->articleHeading($row, $menuParamsArticle[(int) $row->id] ?? null);

            $items[] = [
                'id'          => (int) $row->id,
                'title'       => $row->title,
                'alias'       => $row->alias,
                'state'       => (int) $row->state,
                'language'    => $row->language,
                'category'    => $row->category_title,
                'pageTitle'   => (string) $attribs->get('article_page_title', ''),
                'metaDesc'    => (string) $row->metadesc,
                'robots'      => (string) $metadata->get('robots', ''),
                'h1InText'    => $heading['h1InText'],
                'showTitle'   => $heading['showTitle'],
                'showTitleSet' => (string) $attribs->get('show_title', ''),
                'globalTitle' => (int) ComponentHelper::getParams('com_content')->get('show_title', 1),
                'textH1'      => $heading['textH1'],
                'metaInText'  => $this->metaInText($text),
                'menuItemId'  => $menuByArticle[(int) $row->id] ?? 0,
                'checkedOut'  => (int) $row->checked_out,
                'editUrl'     => 'index.php?option=com_content&task=article.edit&id=' . (int) $row->id,
                'viewUrl'     => $this->viewUrl(RouteHelper::getArticleRoute($row->id . ':' . $row->alias, $row->catid, $row->language)),
                'excerpt'     => $this->excerpt($text),
                'textChanged' => 0,
            ];
            $texts[(int) $row->id] = ['html' => $row->introtext . ' ' . $row->fulltext, 'title' => (string) $attribs->get('article_page_title', ''), 'desc' => (string) $row->metadesc];
        }

        return $this->addTextChanges('article', $items, $texts);
    }

    /**
     * Add the percentage of changed text to the items where it is above the limit.
     */
    private function addTextChanges(string $type, array $items, array $texts): array
    {
        /** @var TextModel $model */
        $model   = Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Text', 'Administrator', ['ignore_request' => true]);
        $changes = $model->getChanges($type, $texts);

        foreach ($items as &$item) {
            $item['textChanged'] = $changes[$item['id']] ?? 0;
        }
        unset($item);

        return $items;
    }

    /**
     * Images: files in the image folder plus every place an article uses an image.
     */
    public function getImages(): array
    {
        $params = ComponentHelper::getParams('com_compactseo');
        $folder = trim((string) $params->get('image_folder', 'images'), '/');
        $files  = [];

        // 1. Files on disk.
        $base = JPATH_ROOT . '/' . $folder;

        if ($folder !== '' && is_dir($base)) {
            // Hidden folders and files (name starts with a dot, such as .tmb with the thumbnails of
            // FF Explorer / elFinder) are never images of the site itself: skip them.
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                    static fn (\SplFileInfo $entry) => !str_starts_with($entry->getFilename(), '.')
                )
            );

            $count = 0;

            foreach ($iterator as $file) {
                if (!$file->isFile() || !\in_array(strtolower($file->getExtension()), self::IMAGE_EXTENSIONS, true)) {
                    continue;
                }

                if (++$count > self::MAX_FILES) {
                    break;
                }

                $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), \strlen($base) + 1));

                $files[$relative] = $this->describeFile($relative);
            }
        }

        // 2. Usage in articles.
        foreach ($this->loadArticleRows() as $row) {
            $images = new Registry($row->images);

            foreach (['intro' => 'image_intro', 'full' => 'image_fulltext'] as $location => $key) {
                $src = (string) $images->get($key, '');

                if ($src === '') {
                    continue;
                }

                $path = SeoHelper::normaliseImagePath($src);

                $files[$path] ??= $this->describeFile($path);
                $files[$path]['usages'][] = [
                    'articleId'  => (int) $row->id,
                    'article'    => $row->title,
                    'location'   => $location,
                    'index'      => 0,
                    'src'        => $src,
                    'alt'        => (string) $images->get($key . '_alt', ''),
                    'hasAlt'     => true,
                    'decorative' => (int) $images->get($key . '_alt_empty', 0) === 1,
                ];
            }

            // Inline <img> tags in the article text. Counted over intro + full text,
            // in the same order as the "articletext" field of the article form.
            preg_match_all('#<img\b[^>]*>#i', $row->introtext . $row->fulltext, $matches);

            foreach ($matches[0] as $index => $tag) {
                $src = SeoHelper::getAttribute($tag, 'src') ?? '';

                if ($src === '') {
                    continue;
                }

                $alt  = SeoHelper::getAttribute($tag, 'alt');
                $path = SeoHelper::normaliseImagePath($src);

                $files[$path] ??= $this->describeFile($path);
                $files[$path]['usages'][] = [
                    'articleId'  => (int) $row->id,
                    'article'    => $row->title,
                    'location'   => 'inline',
                    'index'      => $index,
                    'src'        => $src,
                    'alt'        => (string) $alt,
                    'hasAlt'     => $alt !== null,
                    'decorative' => $alt !== null && trim($alt) === '' && preg_match('#role\s*=\s*["\']?presentation#i', $tag),
                ];
            }
        }

        // 3. System images: files of extensions (e.g. Community Builder) and Joomla's own sample
        //    files that no article uses. They are marked, and hidden unless the user shows them.
        $systemFolders = $this->systemFolders($params);

        //    "owner": the file belongs to an extension or to Joomla, also when an article uses it.
        //    Its name must stay as it is; "system" is only set when no article uses it (then hidden).
        foreach ($files as $path => &$file) {
            $file['system'] = '';
            $file['owner']  = '';

            if (!$file['local'] || !str_starts_with($path, $folder . '/')) {
                continue;
            }

            $inside = substr($path, \strlen($folder) + 1);

            if (\in_array($inside, self::JOOMLA_FILES, true)) {
                $file['owner'] = 'Joomla';
            } else {
                foreach ($systemFolders as $sub => $label) {
                    if (str_starts_with(strtolower($inside), strtolower($sub) . '/')) {
                        $file['owner'] = $label;
                        break;
                    }
                }
            }

            if ($file['owner'] !== '' && empty($file['usages'])) {
                $file['system'] = $file['owner'];
            }
        }
        unset($file);

        ksort($files, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($files);
    }

    /** Files Joomla itself puts in the image folder (sample images). */
    private const JOOMLA_FILES = [
        'joomla_black.png', 'powered_by.png', 'banners/osmbanner1.png', 'banners/osmbanner2.png', 'banners/white.png',
        'headers/blue-flower.jpg', 'headers/maple.jpg', 'headers/raindrops.jpg', 'headers/walden-pond.jpg', 'headers/windows.jpg',
    ];

    /** Names shown for well-known extension folders. */
    private const FOLDER_LABELS = [
        'comprofiler' => 'Community Builder', 'kunena' => 'Kunena', 'easysocial' => 'EasySocial',
        'sampledata' => 'Joomla', 'smilies' => 'Smileys', 'jdownloads' => 'jDownloads',
    ];

    /**
     * Folders (inside the image folder) that hold system images, from the options: one per line.
     */
    private function systemFolders($params): array
    {
        $raw     = (string) $params->get('system_folders', implode("\n", array_keys(self::FOLDER_LABELS)));
        $folders = [];

        foreach (preg_split('#[\r\n,]+#', $raw) ?: [] as $line) {
            $line = trim(str_replace('\\', '/', $line), " /\t");

            if ($line === '' || str_contains($line, '..')) {
                continue;
            }

            $folders[$line] = self::FOLDER_LABELS[strtolower($line)] ?? $line;
        }

        // Folders named after an installed extension (as Compact Media Cleaner does):
        // e.g. images/icagenda for iCagenda. Joomla's own extensions are skipped, so
        // images/banners (your banners) is not taken for a system folder.
        foreach ($this->extensionFolders($params) as $sub => $label) {
            $folders[$sub] ??= $label;
        }

        return $folders;
    }

    /**
     * Top-level subfolders of the image folder whose name matches an installed, non-core extension.
     */
    private function extensionFolders($params): array
    {
        $folder = trim((string) $params->get('image_folder', 'images'), '/');
        $base   = JPATH_ROOT . '/' . $folder;

        if ($folder === '' || !is_dir($base) || !(int) $params->get('system_detect', 1)) {
            return [];
        }

        $subs = [];

        foreach (new \DirectoryIterator($base) as $dir) {
            if ($dir->isDir() && !$dir->isDot()) {
                $subs[$this->plainName($dir->getFilename())] = $dir->getFilename();
            }
        }

        if (!$subs) {
            return [];
        }

        $db   = $this->getDatabase();
        $rows = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['name', 'type', 'element', 'folder', 'client_id']))
                ->from($db->quoteName('#__extensions'))
                ->whereIn($db->quoteName('type'), ['component', 'module', 'plugin', 'library', 'package', 'file', 'template'], ParameterType::STRING)
        )->loadObjectList();

        $found = [];

        foreach ($rows as $row) {
            if (ExtensionHelper::checkIfCoreExtension($row->type, $row->element, (int) $row->client_id, (string) $row->folder)) {
                continue;
            }

            $element = preg_replace('#^(com_|mod_|plg_|pkg_|lib_|tpl_|files_)#', '', strtolower((string) $row->element));
            $names   = [$this->plainName($element), $this->plainName((string) $row->name)];

            foreach (array_filter($names, fn ($n) => \strlen($n) >= 3) as $name) {
                if (isset($subs[$name])) {
                    $label = str_contains((string) $row->name, '_') && strtoupper((string) $row->name) === (string) $row->name
                        ? $subs[$name] : (string) $row->name;
                    $found[$subs[$name]] ??= $label;
                }
            }
        }

        return $found;
    }

    /** Lower case letters and digits only: "iCagenda" and "com_icagenda" both give "icagenda". */
    private function plainName(string $name): string
    {
        return preg_replace('#[^a-z0-9]#', '', strtolower($name)) ?? '';
    }

    /**
     * File information used by the image checks.
     */
    private function describeFile(string $path): array
    {
        $local = SeoHelper::isLocal($path);
        $full  = JPATH_ROOT . '/' . $path;
        $info  = [
            'path'   => $path,
            'ignoreKey' => IgnoreModel::fileField($path),
            'name'   => basename($path),
            'url'    => $local ? Uri::root() . implode('/', array_map('rawurlencode', explode('/', $path))) : $path,
            'local'  => $local,
            'exists' => false,
            'size'   => null,
            'width'  => null,
            'height' => null,
            'usages' => [],
        ];

        if ($local && is_file($full)) {
            $info['exists'] = true;
            $info['size']   = filesize($full);

            if (strtolower(pathinfo($full, PATHINFO_EXTENSION)) !== 'svg') {
                $dim = @getimagesize($full);

                if ($dim) {
                    $info['width']  = $dim[0];
                    $info['height'] = $dim[1];
                }
            }
        }

        return $info;
    }

    /**
     * Is the article title shown (as the H1) and what is the first H1 in the text?
     * Like com_content: global setting, then the article; on the article's own menu item that menu item wins.
     *
     * @return  array{showTitle: bool, textH1: string, h1InText: int}
     */
    private function articleHeading(object $row, ?Registry $menuParams): array
    {
        $show    = (int) ComponentHelper::getParams('com_content')->get('show_title', 1);
        $attribs = new Registry($row->attribs);

        // On the page of its own menu item Joomla looks at the menu item and then the general
        // setting; the setting of the article itself does not count there.
        $value = $menuParams ? $menuParams->get('show_title', '') : $attribs->get('show_title', '');

        if ($value !== '' && $value !== null) {
            $show = (int) $value;
        }

        $text  = $row->introtext . $row->fulltext;
        $count = preg_match_all('#<h1[\s>]#i', $text);
        $first = '';

        if (preg_match('#<h1\b[^>]*>(.*?)</h1>#is', $text, $m)) {
            $first = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $first = trim(str_replace("\u{00A0}", ' ', $first));
        }

        return ['showTitle' => $show === 1, 'textH1' => $first, 'h1InText' => $count];
    }

    /**
     * <meta> tags of a web page that ended up in an article text (pasted along with a complete HTML
     * document). They belong in the head; a second description confuses search engines.
     * Microdata (<meta itemprop="...">) is allowed in the text and is not counted.
     *
     * @return  array{total: int, description: int}
     */
    private function metaInText(string $html): array
    {
        $found = ['total' => 0, 'description' => 0];

        // A ">" inside a quoted value does not end the tag.
        preg_match_all('#<meta\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>#i', $html, $matches);

        foreach ($matches[0] as $tag) {
            if (SeoHelper::getAttribute($tag, 'itemprop') !== null) {
                continue;
            }

            $found['total']++;

            if (strtolower(trim((string) SeoHelper::getAttribute($tag, 'name'))) === 'description') {
                $found['description']++;
            }
        }

        return $found;
    }

    private function loadArticleRows(): array
    {
        if ($this->articleRows !== null) {
            return $this->articleRows;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.state', 'a.language', 'a.metadesc', 'a.attribs',
                'a.metadata', 'a.images', 'a.introtext', 'a.fulltext', 'a.checked_out', 'a.catid']))
            ->select($db->quoteName('c.title', 'category_title'))
            ->from($db->quoteName('#__content', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->whereIn($db->quoteName('a.state'), [0, 1, 2])
            ->order($db->quoteName(['c.lft', 'a.ordering', 'a.id']));

        return $this->articleRows = $db->setQuery($query)->loadObjectList();
    }

    /**
     * Front-end URL of a page; null gives the home page.
     */
    private function viewUrl(?string $link): string
    {
        try {
            return $link === null ? SeoHelper::siteRoot() : SeoHelper::siteUrl($link);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Plain text from the start of an article, used for the meta description proposal.
     */
    public function excerpt(string $html): string
    {
        $html = preg_replace('#<(script|style|figure|figcaption|table)\b.*?</\1>#is', ' ', $html);
        $html = preg_replace('#\{[a-z][^}]*\}#i', ' ', $html);
        $html = preg_replace('#<(br|/p|/h[1-6]|/li|/div)\b[^>]*>#i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, 600);
    }

    private function loadExcerpts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if (!$ids) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'introtext', 'fulltext']))
            ->from($db->quoteName('#__content'))
            ->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);

        $result = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $result[(int) $row->id] = $this->excerpt($row->introtext . ' ' . $row->fulltext);
        }

        return $result;
    }

    private function loadTitles(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if (!$ids) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title']))
            ->from($db->quoteName($table))
            ->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);

        return $db->setQuery($query)->loadAssocList('id', 'title');
    }

    public function parseLink(string $link): array
    {
        $query = [];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return $query;
    }
}
