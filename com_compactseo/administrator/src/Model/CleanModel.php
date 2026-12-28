<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

\defined('_JEXEC') or die;

/**
 * "Clean up" for an article text: removes what AI chats and Word paste along with the text.
 *
 * Removed: <meta> tags, AI source markers, Markdown (turned into <strong> and headings), pasted data-… attributes,
 * Word code, invisible characters, HTML comments and empty <span> wrappers. Left alone: the text itself,
 * inline styles (the article could look different) and everything the editor (JCE) makes itself.
 * The previous text is kept in the session, so the clean-up can be undone.
 */
class CleanModel extends BaseDatabaseModel
{
    /** data-… attributes that make something work (JCE MediaBox, Bootstrap, lightboxes) stay. */
    private const KEEP_DATA = '#^data-(?:bs-|mce-|mediabox|lightbox|fancybox|toggle|target|parent|dismiss|slide|ride|uk-|caption|src|srcset)#i';

    /**
     * What a clean-up would change, without saving anything.
     *
     * @return  array  ['removed' => code => count, 'changed' => bool]
     */
    public function preview(int $id): array
    {
        $html = $this->articleText($id);
        [$clean, $removed] = $this->clean($html);

        return ['removed' => $removed, 'changed' => $clean !== $html];
    }

    /**
     * Clean the article and save it the normal way (validation, version history, permissions).
     */
    public function apply(int $id): array
    {
        $html = $this->articleText($id);
        [$clean, $removed] = $this->clean($html);

        if ($clean === $html) {
            return ['removed' => [], 'changed' => false] + $this->state($html);
        }

        $this->saveText($id, $clean);
        Factory::getApplication()->getSession()->set('compactseo.clean.' . $id, $html);

        return ['removed' => $removed, 'changed' => true] + $this->state($this->articleText($id));
    }

    /**
     * Put back the text from before the last clean-up in this session.
     */
    public function undo(int $id): array
    {
        $session = Factory::getApplication()->getSession();
        $old     = $session->get('compactseo.clean.' . $id);

        if (!\is_string($old) || $old === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_CLEAN_NO_UNDO'));
        }

        $this->saveText($id, $old);
        $session->set('compactseo.clean.' . $id, null);

        return $this->state($this->articleText($id));
    }

    /**
     * The findings for the overview after a change: clean HTML and <meta> tags in the text.
     */
    private function state(string $html): array
    {
        return ['issues' => OverviewModel::htmlIssues($html), 'metaInText' => OverviewModel::metaTags($html)];
    }

    /**
     * @return  array  [clean html, removed: code => count]
     */
    public function clean(string $html): array
    {
        $removed = [];
        $count   = static function (string $code, int $n) use (&$removed): void {
            if ($n > 0) {
                $removed[$code] = ($removed[$code] ?? 0) + $n;
            }
        };

        $out = $html;

        // Comments (Word's conditional comments included); page break and read-more markers stay.
        $out = preg_replace_callback('#<!--.*?-->#s', static function ($m) use ($count) {
            if (preg_match('#^<!--\s*(?:pagebreak|readmore)#i', $m[0])) {
                return $m[0];
            }

            $count('comment', 1);

            return '';
        }, $out);

        // <meta> tags pasted into the text (a second description and the like); schema.org itemprop stays.
        $out = preg_replace_callback('#<meta\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>#i', static function ($m) use ($count) {
            if (preg_match('#\sitemprop\s*=#i', $m[0])) {
                return $m[0];
            }

            $count('meta', 1);

            return '';
        }, $out);

        // Invisible characters.
        $out = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $out, -1, $n);
        $count('invisible', (int) $n);

        // AI source markers: ChatGPT ":contentReference[oaicite:0]{index=0}", "【4†source】", Gemini "[cite: 2]".
        $out = preg_replace('/\s?:contentReference\[oaicite:\d+\](?:\{index=\d+\})?|\s?\x{3010}\d+[^\x{3011}<]*\x{3011}|\s?\[cite(?:_start|_end)?(?::[^\]<]*)?\]/u', '', $out, -1, $n);
        $count('ai', (int) $n);

        // Markdown: **bold** becomes <strong>, a paragraph starting with "## " becomes a heading (never an H1).
        $out = preg_replace('#\*\*([^*<>\n]{1,300}?)\*\*#u', '<strong>$1</strong>', $out, -1, $n);
        $count('ai', (int) $n);
        $out = preg_replace_callback('#<p\b[^>]*>\s*(\#{1,6})\s+(.*?)</p>#su', static function ($m) use ($count) {
            $count('ai', 1);
            $level = max(2, \strlen($m[1]));

            return '<h' . $level . '>' . trim($m[2]) . '</h' . $level . '>';
        }, $out);

        // Word: Office tags (<o:p>, <w:…>) and MsoNormal classes; mso- declarations inside style.
        $out = preg_replace('#</?[a-z]+:[a-z]+\b[^>]*>#i', '', $out, -1, $n);
        $count('word', (int) $n);
        $out = preg_replace_callback('#(<[a-z][a-z0-9]*\b)([^>]*)>#i', function ($m) use ($count) {
            $attrs = $m[2];

            // data-… attributes that were pasted along.
            $attrs = preg_replace_callback('#\s(data-[a-z0-9_.:-]+)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?#i', static function ($a) use ($count) {
                if (preg_match(self::KEEP_DATA, $a[1])) {
                    return $a[0];
                }

                $count('data', 1);

                return '';
            }, $attrs);

            // class="MsoNormal" and other Mso classes (other classes stay).
            $attrs = preg_replace_callback('#\sclass\s*=\s*("([^"]*)"|\'([^\']*)\')#i', static function ($a) use ($count) {
                $classes = preg_split('/\s+/', trim($a[2] !== '' ? $a[2] : ($a[3] ?? '')));
                $keep    = array_filter($classes, static fn ($c) => $c !== '' && stripos($c, 'Mso') !== 0);

                if (\count($keep) === \count(array_filter($classes))) {
                    return $a[0];
                }

                $count('word', 1);

                return $keep ? ' class="' . implode(' ', $keep) . '"' : '';
            }, $attrs);

            // mso-… declarations in a style attribute.
            $attrs = preg_replace_callback('#\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')#i', static function ($a) use ($count) {
                $style = $a[2] !== '' ? $a[2] : ($a[3] ?? '');
                $new   = preg_replace('#(?:^|;)\s*mso-[a-z-]+\s*:[^;]*#i', '', $style, -1, $n);

                if (!$n) {
                    return $a[0];
                }

                $count('word', 1);
                $new = trim($new, " ;");

                return $new === '' ? '' : ' style="' . $new . '"';
            }, $attrs);

            return $m[1] . $attrs . '>';
        }, $out);

        // Empty <span> wrappers (no attributes left): keep their content, drop the tag pair.
        $out = $this->unwrapEmptySpans($out, $count);

        return [$out, $removed];
    }

    /**
     * Remove <span> tags without attributes together with their own closing tag.
     */
    private function unwrapEmptySpans(string $html, callable $count): string
    {
        if (!preg_match('#<span\s*>#i', $html)) {
            return $html;
        }

        $parts = preg_split('#(<span\b[^>]*>|</span\s*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $stack = [];

        foreach ($parts as $i => $part) {
            if (preg_match('#^<span\b([^>]*)>$#i', $part, $m)) {
                $empty   = trim($m[1], " \t\r\n/") === '';
                $stack[] = [$i, $empty];
            } elseif (preg_match('#^</span\s*>$#i', $part)) {
                $open = array_pop($stack);

                if ($open && $open[1]) {
                    $parts[$open[0]] = '';
                    $parts[$i]       = '';
                    $count('span', 1);
                }
            }
        }

        return implode('', $parts);
    }

    private function saveModel(): SaveModel
    {
        return Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Save', 'Administrator', ['ignore_request' => true]);
    }

    private function saveText(int $id, string $html): void
    {
        $this->saveModel()->saveArticleText($id, $html);
    }

    /**
     * The article text as the editor shows it (intro text, read more, full text).
     */
    private function articleText(int $id): string
    {
        $db  = $this->getDatabase();
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['introtext', 'fulltext']))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = ' . $id)
        )->loadObject();

        if (!$row) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
        }

        return trim((string) $row->fulltext) !== ''
            ? $row->introtext . '<hr id="system-readmore">' . $row->fulltext
            : (string) $row->introtext;
    }
}
