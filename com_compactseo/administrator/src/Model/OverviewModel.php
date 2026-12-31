<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use CompactSeo\Component\CompactSeo\Administrator\Helper\SystemImages;
use Joomla\CMS\Component\ComponentHelper;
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
            $fallbackHidden = false;

            if ($option === 'com_content' && $view === 'article') {
                $fallbackH1     = $articleTitles[(int) ($q['id'] ?? 0)] ?? '';
                $fallbackSource = 'article';
                $articleRow     = $articleRowsById[(int) ($q['id'] ?? 0)] ?? null;

                // "Show Title" off: the first H1 in the article text is the heading of the page.
                if ($articleRow && !($heading = $this->articleHeading($articleRow, $params))['showTitle']) {
                    $fallbackH1     = $heading['textH1'];
                    $fallbackSource = 'articletext';
                    $fallbackHidden = $heading['textH1Hidden'];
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
                'fallbackHidden' => $fallbackHidden,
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
                'textH1Hidden' => $heading['textH1Hidden'],
                'metaInText'  => $this->metaInText($counted = $this->countedText((int) $row->id, $text)),
                'htmlIssues'  => self::htmlIssues($counted),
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
        $system = new SystemImages($this->getDatabase(), $params, $folder);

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
            $total = 0;

            foreach ($iterator as $file) {
                if (!$file->isFile() || !\in_array(strtolower($file->getExtension()), self::IMAGE_EXTENSIONS, true)) {
                    continue;
                }

                $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), \strlen($base) + 1));

                // Files of extensions do not use up the room for the images of the site itself.
                if (++$total > self::MAX_FILES * 4 || ($system->owner(substr($relative, \strlen($folder) + 1)) === '' && ++$count > self::MAX_FILES)) {
                    break;
                }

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

        // 3. Files of Joomla, extensions and templates, and copies that are made automatically: marked,
        //    and hidden unless the user shows them.
        $system->mark($files);

        foreach ($files as &$file) {
            unset($file['mtime']);
        }
        unset($file);

        ksort($files, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($files);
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
            'mtime'  => 0,
            'size'   => null,
            'width'  => null,
            'height' => null,
            'usages' => [],
        ];

        if ($local && is_file($full)) {
            $info['exists'] = true;
            $info['size']   = filesize($full);
            $info['mtime']  = (int) @filemtime($full);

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
     * @return  array{showTitle: bool, textH1: string, h1InText: int, textH1Hidden: bool}
     */
    private function articleHeading(object $row, ?Registry $menuParams): array
    {
        $show    = (int) ComponentHelper::getParams('com_content')->get('show_title', 1);
        $attribs = new Registry($row->attribs);

        // On the page of its own menu item Joomla looks at the menu item and then the general
        // setting; the setting of the article itself does not count there.
        $value = $menuParams ? $menuParams->get('show_title', '') : $attribs->get('show_title', '');

        if ($value !== '' && $value !== null) {
            // "Use Article Settings" (left over from another type of menu item) counts as on in Joomla.
            $show = $value === 'use_article' ? 1 : (int) $value;
        }

        $text  = $row->introtext . $row->fulltext;
        $count = preg_match_all('#<h1[\s>]#i', $text);
        $first = '';

        if (preg_match('#<h1\b[^>]*>(.*?)</h1>#is', $text, $m)) {
            $first = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $first = trim(str_replace("\u{00A0}", ' ', $first));
        }

        // The invisible H1 of the editor button: <h1 class="visually-hidden">, put there on purpose.
        $hidden = (bool) preg_match('#^<h1\b[^>]*\bclass\s*=\s*"[^"]*\bvisually-hidden\b#i', $m[0] ?? '');

        return ['showTitle' => $show === 1, 'textH1' => $first, 'h1InText' => $count, 'textH1Hidden' => $hidden];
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
        return self::metaTags($html);
    }

    /**
     * Same as metaInText, for other models (Clean up).
     */
    public static function metaTags(string $html): array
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

    /**
     * Code in the article text that does not belong there: what AI tools (Gemini, ChatGPT) and Word
     * paste along with the text. The text should hold only content and structure; the look comes
     * from the template's CSS (custom.css included). <meta> tags have their own check (metaInText).
     *
     * @return  array  code => number found; only codes that were found
     */
    /** @var array|null  Fingerprints of ignored "Clean HTML" findings, per article id. */
    private ?array $htmlIgnores = null;

    /**
     * The article text as Clean HTML counts it: findings the user ignored one by one are left out.
     */
    private function countedText(int $id, string $html): string
    {
        if ($this->htmlIgnores === null) {
            $this->htmlIgnores = [];
            $ignore = Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Ignore', 'Administrator', ['ignore_request' => true]);

            foreach ($ignore->getKeys() as $key) {
                if (preg_match('#^article\|(\d+)\|html:([0-9a-f]+)$#', $key, $m)) {
                    $this->htmlIgnores[(int) $m[1]][$m[2]] = true;
                }
            }
        }

        if (empty($this->htmlIgnores[$id])) {
            return $html;
        }

        return Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Clean', 'Administrator', ['ignore_request' => true])
            ->countingText($html, $this->htmlIgnores[$id]);
    }

    public static function htmlIssues(string $html): array
    {
        $found = [];
        $add   = static function (string $code, int $n) use (&$found): void {
            if ($n > 0) {
                $found[$code] = ($found[$code] ?? 0) + $n;
            }
        };

        // Inline styles that were pasted along (fonts, rgb() colours, CSS variables, line heights…). What the
        // editor (JCE) writes itself with its own buttons, such as text-align, float and margin on images,
        // underline, a colour or a font from its menus, is fine and not counted.
        preg_match_all('#<[a-z][^>]*\sstyle\s*=\s*("[^"]*"|\'[^\']*\')#i', $html, $styles);
        $add('style', \count(array_filter($styles[1], static fn ($style) => (bool) preg_match(
            '#font-family\s*:[^;]*(?:&quot;|"|\'|inherit|initial|system-ui|-apple-system|segoe|google sans)|rgba?\(|hsla?\(|var\(--|--tw-|mso-|line-height|white-space|letter-spacing|word-spacing|-webkit-|box-sizing|font-variant|text-indent|orphans|widows|background-color\s*:\s*(?:transparent|initial|inherit)#i',
            $style
        ))));

        // Layout attributes from old HTML: align, bgcolor, color, face.
        $add('attr', preg_match_all('#<[a-z][^>]*\s(align|bgcolor|color|face)\s*=#i', $html));

        // data-… attributes: left by ChatGPT (data-start, data-end), Gemini (data-path-to-node), Word Online
        // (data-contrast, data-ccp-props) and editors (data-mce-…). Attributes that make something work stay
        // allowed: JCE MediaBox and lightboxes, Bootstrap (data-bs-…), UIkit.
        $add('data', preg_match_all('#\sdata-(?!(?:bs-|mce-|mediabox|lightbox|fancybox|toggle|target|parent|dismiss|slide|ride|uk-|caption|src|srcset)\b)[a-z0-9_.:-]+\s*=(?=[^<]*>)#i', $html));

        // Word: MsoNormal classes, mso- styles, <o:p>, conditional comments, Office namespaces.
        $add('word', preg_match_all('#class\s*=\s*["\']?Mso|mso-[a-z-]+\s*:|<[a-z]+:[a-z]+\b|<!--\[if|xmlns:#i', $html));

        // Empty wrappers: a span without any attribute, or with only pasted ones (data-…, dir, lang).
        // A span with a style from the editor (colour, underline) or a class is fine.
        $add('span', preg_match_all('#<span(?:\s+(?:data-[a-z0-9_.:-]+|dir|lang|xml:lang|role)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))*\s*>#i', $html));

        // Elements from old HTML.
        $add('font', preg_match_all('#<(font|center|big|strike|tt|marquee|blink)\b#i', $html));

        // Page parts that do not belong inside an article.
        $add('tags', preg_match_all('#<(html|head|body|title|style|link|base)\b#i', $html));

        // HTML comments (not Joomla's own markers).
        $add('comment', preg_match_all('#<!--(?!\[if)(?!\s*(?:pagebreak|readmore))#i', $html));

        // Invisible characters: zero-width spaces and joiners, word joiner, BOM, soft hyphen.
        $add('invisible', preg_match_all('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', $html) ?: 0);

        // Leftovers of AI chats: source markers and Markdown that was never converted.
        $plain = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/h[1-6]|/li)\b[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $add('ai', preg_match_all('/(?::contentReference\[)?oaicite|:contentReference\[(?!oaicite)|\x{3010}\d+[^\x{3011}]*\x{3011}|\[cite(?:_start|_end)?(?::[^\]]*)?\]|\*\*[^*\n]{2,}\*\*|^\s{0,3}#{1,6}\s+\S|^\s*[-*]\s{1,3}\*\*/mu', $plain) ?: 0);

        // Empty paragraphs (<p>&nbsp;</p>) used as spacing: margins belong in CSS. Shown as a tip.
        $add('empty', preg_match_all('#<p\b[^>]*>(?:\s|&nbsp;|&\#160;|\x{00A0}|<br\s*/?>)*</p>#iu', $html) ?: 0);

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
