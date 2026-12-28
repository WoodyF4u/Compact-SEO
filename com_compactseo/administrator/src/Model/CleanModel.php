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
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * "Clean HTML" for an article text: finds what AI chats and Word paste along with the text, shows each
 * finding on its own (in the "Show in article" window) and can remove one finding or all of them.
 *
 * Every finding knows its exact place in the text (byte offsets) and how to repair it, so one finding
 * can be cleaned without touching anything else. Colours: yellow = "Clean up all" removes it,
 * red = only on request (it changes how the article looks), blue = tip (empty lines).
 * The previous text is kept in the session, so a clean-up can be undone.
 */
class CleanModel extends BaseDatabaseModel
{
    /** data-… attributes that make something work (JCE MediaBox, Bootstrap, lightboxes) stay. */
    private const KEEP_DATA = '#^data-(?:bs-|mce-|mediabox|lightbox|fancybox|toggle|target|parent|dismiss|slide|ride|uk-|caption|src|srcset)\b#i';

    /** Inline styles that were pasted along; what JCE writes with its own buttons does not match. */
    private const PASTED_STYLE = '#font-family\s*:[^;]*(?:&quot;|"|\'|inherit|initial|system-ui|-apple-system|segoe|google sans)|rgba?\(|hsla?\(|var\(--|--tw-|mso-|line-height|white-space|letter-spacing|word-spacing|-webkit-|box-sizing|font-variant|text-indent|orphans|widows|background-color\s*:\s*(?:transparent|initial|inherit)#i';

    private const OLD_TAGS = ['font', 'center', 'big', 'strike', 'tt', 'marquee', 'blink'];

    /**
     * What "Clean up all" would change, without saving anything.
     */
    public function preview(int $id): array
    {
        $html = $this->articleText($id);
        [$clean, $removed] = $this->clean($html);

        return ['removed' => $removed, 'changed' => $clean !== $html];
    }

    /**
     * "Clean up all": every yellow finding, saved the normal way (validation, version history, permissions).
     */
    public function apply(int $id, bool $first = true): array
    {
        $html = $this->articleText($id);
        [$clean, $removed] = $this->clean($html);

        if ($clean === $html) {
            return ['removed' => [], 'changed' => false] + $this->state($html);
        }

        $this->saveText($id, $clean);

        if ($first) {
            Factory::getApplication()->getSession()->set('compactseo.clean.' . $id, $html);
        }

        $new = $this->articleText($id);

        return ['removed' => $removed, 'changed' => true] + $this->view($new) + $this->state($new);
    }

    /**
     * The article with every finding marked, plus the list of findings, for the "Show in article" window.
     */
    public function show(int $id): array
    {
        $html = $this->articleText($id);

        return $this->view($html) + $this->state($html);
    }

    /**
     * Clean one finding (by its number in the list the window got) and return the new view.
     *
     * @param   string  $hash   md5 of the text the window showed; refused if the article changed since.
     * @param   bool    $first  First change in this window: keep the text from before for "Undo".
     */
    public function fixOne(int $id, int $finding, string $hash, bool $first): array
    {
        $html = $this->articleText($id);

        if (!hash_equals(md5($html), $hash)) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_CLEAN_CHANGED'));
        }

        $all = $this->findings($html);

        if (!isset($all[$finding]) || !$all[$finding]['ranges']) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_CLEAN_CHANGED'));
        }

        $this->saveText($id, $this->applyRanges($html, $all[$finding]['ranges']));

        if ($first) {
            Factory::getApplication()->getSession()->set('compactseo.clean.' . $id, $html);
        }

        $new = $this->articleText($id);

        return $this->view($new) + $this->state($new);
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

        $new = $this->articleText($id);

        return $this->view($new) + $this->state($new);
    }

    /**
     * "Clean up all" on a text: every yellow finding.
     *
     * @return  array  [clean html, removed: type => count]
     */
    public function clean(string $html): array
    {
        $ranges  = [];
        $removed = [];

        foreach ($this->findings($html) as $f) {
            if ($f['auto'] === null) {
                continue;
            }

            array_push($ranges, ...$f['auto']);

            if ($f['list']) {
                $removed[$f['type']] = ($removed[$f['type']] ?? 0) + $f['count'];
            }
        }

        return [$ranges ? $this->applyRanges($html, $ranges) : $html, $removed];
    }

    /**
     * The marked text (shown in a sandboxed frame) and the findings for the list beside it.
     */
    public function view(string $html): array
    {
        $findings = $this->findings($html);
        $edits    = [];
        $list     = [];

        foreach ($findings as $n => $f) {
            foreach ($f['show'] as [$offset, $length, $kind, $label]) {
                $edits[] = [$offset, $length, $kind === 'tag'
                    ? preg_replace('#^<([a-z][a-z0-9]*)#i', '<$1 data-csm="' . $f['colour'] . '" data-csid="' . $n . '"', substr($html, $offset, $length), 1)
                    : ($kind === 'p' ? '<p>' : '') . '<span class="csm csm-' . $f['colour'] . '" data-csid="' . $n . '">' . htmlspecialchars($label) . '</span>' . ($kind === 'p' ? '</p>' : '')];
            }

            if ($f['list']) {
                $list[] = [
                    'id'     => $n,
                    'type'   => $f['type'],
                    'colour' => $f['colour'],
                    'label'  => $f['label'],
                    'info'   => $f['info'],
                    'detail' => $f['detail'],
                    'fix'    => $f['ranges'] ? $f['button'] : '',
                ];
            }
        }

        return [
            'html'     => $this->applyRanges($html, $edits),
            'findings' => $list,
            'hash'     => md5($html),
            'base'     => Uri::root(),
        ];
    }

    /**
     * All findings in a text, in reading order.
     *
     * Each finding: type, colour (y, r, b), label (short), info (what it is and what to do), detail (the
     * code itself or the text of a note), count, ranges (repair: [offset, length, replacement]), auto (the
     * repair "Clean up all" uses, null = not part of it), show (how to mark it), list (shown in the list).
     */
    public function findings(string $html): array
    {
        $t = static fn (string $key, ...$args) => $args ? Text::sprintf('COM_COMPACTSEO_MARK_' . $key, ...$args) : Text::_('COM_COMPACTSEO_MARK_' . $key);

        preg_match_all('#<!--.*?-->|<(style|title|script)\b[^>]*>.*?</\1\s*>|<[^>]*>|[^<]+|<#is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $tokens = array_map(static fn ($x) => [$x[0][0], $x[0][1]], $m);
        $count  = \count($tokens);
        $found  = [];
        $stack  = [];
        $skipText = [];

        $add = static function (array $f) use (&$found): int {
            $f += ['count' => 1, 'detail' => '', 'list' => true, 'button' => 'CLEAN_ONE'];
            if (!\array_key_exists('auto', $f)) {
                $f['auto'] = $f['colour'] === 'y' ? $f['ranges'] : null;
            }
            $found[] = $f;

            return \count($found) - 1;
        };
        $whole = static fn (array $tok, string $kind, string $label) => [[$tok[1], \strlen($tok[0]), $kind, $label]];
        $short = static fn (string $s, int $max = 300) => mb_strlen($s) > $max ? mb_substr($s, 0, $max) . ' …' : $s;

        for ($i = 0; $i < $count; $i++) {
            [$text, $offset] = $tokens[$i];

            // HTML comments: a run of them (with only white space between) is one finding.
            if (str_starts_with($text, '<!--')) {
                if (preg_match('#^<!--\s*(?:pagebreak|readmore)#i', $text)) {
                    continue;
                }

                $j     = $i;
                $notes = [];
                $n     = 0;

                for ($k = $i; $k < $count; $k++) {
                    $tk = $tokens[$k][0];

                    if (str_starts_with($tk, '<!--') && !preg_match('#^<!--\s*(?:pagebreak|readmore)#i', $tk)) {
                        $n++;
                        $j    = $k;
                        $note = trim(preg_replace('/\s+/u', ' ', substr($tk, 4, -3)));
                        if ($note !== '' && !\in_array($note, $notes, true)) {
                            $notes[] = $note;
                        }
                    } elseif (!($tk !== '' && $tk[0] !== '<' && trim($tk) === '')) {
                        break;
                    }
                }

                $end   = $tokens[$j][1] + \strlen($tokens[$j][0]);
                $range = [[$offset, $end - $offset, '']];
                $add([
                    'type' => 'comment', 'colour' => 'y', 'count' => $n,
                    'label'  => $n > 1 ? $t('COMMENTS', $n) : $t('COMMENT'),
                    'info'   => $t('COMMENT_TITLE'),
                    'detail' => $notes ? $short(implode(' | ', $notes)) : $t('COMMENT_EMPTY'),
                    'ranges' => $range, 'show' => [[$offset, $end - $offset, 'badge', $n > 1 ? $t('COMMENTS', $n) : $t('COMMENT')]],
                ]);
                $i = $j;
                continue;
            }

            if ($text[0] === '<' && preg_match('#^<(style|title|script)\b#i', $text, $b) && preg_match('#</' . $b[1] . '\s*>$#i', $text)) {
                if (strtolower($b[1]) !== 'script') {
                    $add(['type' => 'tags', 'colour' => 'r', 'label' => $t('TAG', strtolower($b[1])), 'info' => $t('TAG_TITLE'),
                        'detail' => $short($text), 'ranges' => [[$offset, \strlen($text), '']], 'show' => $whole($tokens[$i], 'badge', $t('TAG', strtolower($b[1])))]);
                }
                continue;
            }

            // Text: AI markers, Markdown bold, invisible characters.
            if ($text[0] !== '<') {
                $this->textFindings($text, $offset, $skipText[$i] ?? 0, $add, $t);
                continue;
            }

            if (!preg_match('#^<(/?)([a-z][a-z0-9]*(?::[a-z0-9]+)?)\b(.*?)(/?)>$#is', $text, $tag)) {
                continue;
            }

            $closing = $tag[1] === '/';
            $name    = strtolower($tag[2]);
            $attrs   = $tag[3];

            // Office tags such as <o:p></o:p>: an empty pair is one finding.
            if (str_contains($name, ':')) {
                $len = \strlen($text);
                if (!$closing && isset($tokens[$i + 1]) && preg_match('#^</' . preg_quote($tag[2], '#') . '\s*>$#i', $tokens[$i + 1][0])) {
                    $len = $tokens[$i + 1][1] + \strlen($tokens[$i + 1][0]) - $offset;
                    $i++;
                }
                $add(['type' => 'word', 'colour' => 'y', 'label' => $t('WORD_TAG'), 'info' => $t('WORD'), 'detail' => $short(substr($html, $offset, $len)),
                    'ranges' => [[$offset, $len, '']], 'show' => [[$offset, $len, 'badge', $t('WORD_TAG')]], 'list' => !$closing]);
                continue;
            }

            if ($closing) {
                if (\in_array($name, ['html', 'head', 'body'], true)) {
                    $add(['type' => 'tags', 'colour' => 'r', 'label' => '', 'info' => '', 'ranges' => [[$offset, \strlen($text), '']], 'show' => [], 'list' => false]);
                } elseif (!empty($stack[$name])) {
                    $open = array_pop($stack[$name]);
                    if ($open !== null) {
                        $found[$open]['ranges'][] = [$offset, \strlen($text), ''];
                        if ($found[$open]['auto'] !== null && $found[$open]['auto'][0][2] === '') {
                            $found[$open]['auto'][] = [$offset, \strlen($text), ''];
                        }
                    }
                }
                continue;
            }

            if ($name === 'meta') {
                if (!preg_match('#\sitemprop\s*=#i', $attrs)) {
                    $add(['type' => 'meta', 'colour' => 'y', 'label' => $t('META'), 'info' => $t('META_TITLE'), 'detail' => $short($text),
                        'ranges' => [[$offset, \strlen($text), '']], 'show' => $whole($tokens[$i], 'badge', $t('META'))]);
                }
                continue;
            }

            if (\in_array($name, ['html', 'head', 'body', 'link', 'base'], true)) {
                $add(['type' => 'tags', 'colour' => 'r', 'label' => $t('TAG', $name), 'info' => $t('TAG_TITLE'), 'detail' => $short($text),
                    'ranges' => [[$offset, \strlen($text), '']], 'show' => $whole($tokens[$i], 'badge', $t('TAG', $name))]);
                continue;
            }

            if ($name === 'p') {
                // Empty paragraph used as spacing: <p>&nbsp;</p>.
                $k = $i + 1;
                while ($k < $count && (preg_match('#^<br\s*/?>$#i', $tokens[$k][0]) || ($tokens[$k][0][0] !== '<' && preg_match('/^(?:\s|&nbsp;|&#160;|\x{00A0})*$/u', $tokens[$k][0])))) {
                    $k++;
                }
                if ($k < $count && preg_match('#^</p\s*>$#i', $tokens[$k][0])) {
                    $end = $tokens[$k][1] + \strlen($tokens[$k][0]);
                    $add(['type' => 'empty', 'colour' => 'b', 'label' => $t('EMPTY'), 'info' => $t('EMPTY_TITLE'), 'auto' => null,
                        'ranges' => [[$offset, $end - $offset, '']], 'show' => [[$offset, $end - $offset, 'p', $t('EMPTY')]]]);
                    $i = $k;
                    continue;
                }

                // Markdown heading: <p>## Heading</p> becomes <h2>Heading</h2> (never an H1).
                if (isset($tokens[$i + 1]) && $tokens[$i + 1][0][0] !== '<' && preg_match('/^(\s*)(#{1,6})[ \t]+/u', $tokens[$i + 1][0], $h)) {
                    for ($k = $i + 2; $k < $count && !preg_match('#^</?p\b#i', $tokens[$k][0]); $k++);
                    if ($k < $count && preg_match('#^</p\s*>$#i', $tokens[$k][0])) {
                        $level = max(2, \strlen($h[2]));
                        $hashAt = $tokens[$i + 1][1] + \strlen($h[1]);
                        $add(['type' => 'ai', 'colour' => 'y', 'label' => $h[2], 'info' => $t('AI_HEADING', $level), 'detail' => $short(trim(strip_tags($tokens[$i + 1][0]))),
                            'ranges' => [[$offset, \strlen($text), '<h' . $level . '>'], [$hashAt, \strlen($h[0]) - \strlen($h[1]), ''], [$tokens[$k][1], \strlen($tokens[$k][0]), '</h' . $level . '>']],
                            'show' => [[$hashAt, \strlen($h[2]), 'badge', $h[2]]]]);
                        $skipText[$i + 1] = \strlen($h[0]);
                        continue;
                    }
                }
            }

            // Attributes: pasted data-…, Word classes and styles, pasted inline styles, old layout attributes.
            $yellow = [];
            $red    = [];
            $auto   = $attrs;
            $full   = $attrs;

            $dropData = static function (string $a) use (&$yellow, $t): string {
                return preg_replace_callback('#\s(data-[a-z0-9_.:-]+)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?#i', static function ($d) use (&$yellow) {
                    if (preg_match(self::KEEP_DATA, $d[1])) {
                        return $d[0];
                    }
                    $yellow['data'][] = $d[1];

                    return '';
                }, $a);
            };
            $auto = $dropData($auto);
            $data = $yellow['data'] ?? [];
            $full = preg_replace_callback('#\s(data-[a-z0-9_.:-]+)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?#i', static fn ($d) => preg_match(self::KEEP_DATA, $d[1]) ? $d[0] : '', $full);

            $dropMso = static function (string $a) use (&$yellow): string {
                $a = preg_replace_callback('#\sclass\s*=\s*("([^"]*)"|\'([^\']*)\')#i', static function ($c) use (&$yellow) {
                    $classes = preg_split('/\s+/', trim($c[2] !== '' ? $c[2] : ($c[3] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
                    $keep    = array_filter($classes, static fn ($x) => stripos($x, 'Mso') !== 0);
                    if (\count($keep) === \count($classes)) {
                        return $c[0];
                    }
                    $yellow['word'] = true;

                    return $keep ? ' class="' . implode(' ', $keep) . '"' : '';
                }, $a);

                return preg_replace_callback('#\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')#i', static function ($s) use (&$yellow) {
                    $style = $s[2] !== '' ? $s[2] : ($s[3] ?? '');
                    $new   = preg_replace('#(?:^|;)\s*mso-[a-z-]+\s*:[^;]*#i', '', $style, -1, $n);
                    if (!$n) {
                        return $s[0];
                    }
                    $yellow['word'] = true;
                    $new = trim($new, ' ;');

                    return $new === '' ? '' : ' style="' . $new . '"';
                }, $a);
            };
            $auto = $dropMso($auto);
            $full = $dropMso($full);

            if (preg_match('#\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $attrs, $st) && preg_match(self::PASTED_STYLE, preg_replace('#mso-[a-z-]+\s*:[^;"\']*#i', '', $st[1]))) {
                $red['style'] = trim($st[1], '"\'');
                $full         = preg_replace('#\sstyle\s*=\s*("[^"]*"|\'[^\']*\')#i', '', $full);
            }

            if (preg_match_all('#\s(align|bgcolor|color|face)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', $attrs, $o)) {
                $red['attr'] = implode(', ', array_unique(array_map('strtolower', $o[1])));
                $full        = preg_replace('#\s(?:align|bgcolor|color|face)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $full);
            }

            $unwrap = false;
            if ($name === 'span' && preg_match('#^(?:\s+(?:data-[a-z0-9_.:-]+|dir|lang|xml:lang|role)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))*\s*$#i', $attrs)) {
                $unwrap = true;
                $yellow['span'] = true;
            }
            if (\in_array($name, self::OLD_TAGS, true)) {
                $unwrap = true;
                $red['font'] = $name;
            }

            $index = null;

            if ($yellow || $red) {
                $type   = $red ? array_key_first($red) : array_key_first($yellow);
                $info   = [];
                foreach ($red as $code => $what) {
                    $info[] = $t(strtoupper($code), $what);
                }
                if ($data && !$unwrap) {
                    $info[] = $t('DATA', implode(', ', array_unique($data)));
                }
                if (!empty($yellow['word'])) {
                    $info[] = $t('WORD');
                }
                if ($unwrap && !empty($yellow['span'])) {
                    $info[] = $t('SPAN');
                }

                $rebuilt = static fn (string $a) => '<' . $tag[2] . $a . $tag[4] . '>';
                $ranges  = [[$offset, \strlen($text), $unwrap ? '' : $rebuilt($full)]];
                $autoFix = null;

                if ($yellow) {
                    $autoFix = $unwrap && empty($red) ? [[$offset, \strlen($text), '']] : [[$offset, \strlen($text), $rebuilt($auto)]];
                    if ($autoFix[0][2] === $text) {
                        $autoFix = null;
                    }
                }

                $index = $add([
                    'type' => $type, 'colour' => $red ? 'r' : 'y',
                    'label'  => $t('EL_' . strtoupper($type), $name),
                    'info'   => implode(' ', $info),
                    'detail' => $short($text),
                    'ranges' => $ranges, 'auto' => $autoFix,
                    'button' => $red ? 'CLEAN_STYLE' : 'CLEAN_ONE',
                    'show'   => $whole($tokens[$i], 'tag', ''),
                ]);
            }

            // Remember open tags so an unwrap can also drop the matching closing tag.
            if (!preg_match('#^(?:area|base|br|col|embed|hr|img|input|link|meta|source|track|wbr)$#', $name) && $tag[4] !== '/') {
                $stack[$name][] = $unwrap ? $index : null;
            }
        }

        return $found;
    }

    /**
     * Findings inside a piece of text: AI source markers, Markdown bold (**…**), invisible characters.
     */
    private function textFindings(string $text, int $base, int $skip, callable $add, callable $t): void
    {
        preg_match_all('/\s?(?::contentReference\[oaicite:\d+\](?:\{index=\d+\})?|\x{3010}\d+[^\x{3011}]*\x{3011}|\[cite(?:_start|_end)?(?::[^\]]*)?\])|\*\*|[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]+/u', $text, $m, PREG_OFFSET_CAPTURE);

        $bold = [];

        foreach ($m[0] as [$hit, $at]) {
            if ($at < $skip) {
                continue;
            }

            $abs = $base + $at;

            if ($hit === '**') {
                $bold[] = $abs;
                continue;
            }

            if (preg_match('/^[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]+$/u', $hit)) {
                $add(['type' => 'invisible', 'colour' => 'y', 'count' => mb_strlen($hit), 'label' => '·', 'info' => $t('INVISIBLE'),
                    'detail' => $t('INVISIBLE_DETAIL', mb_strlen($hit)), 'ranges' => [[$abs, \strlen($hit), '']], 'show' => [[$abs, \strlen($hit), 'badge', '·']]]);
                continue;
            }

            $add(['type' => 'ai', 'colour' => 'y', 'label' => trim($hit), 'info' => $t('AI'), 'detail' => trim($hit),
                'ranges' => [[$abs, \strlen($hit), '']], 'show' => [[$abs, \strlen($hit), 'badge', trim($hit)]]]);
        }

        // ** pairs become <strong>…</strong>; a lone ** is removed.
        for ($i = 0; $i < \count($bold); $i += 2) {
            if (isset($bold[$i + 1])) {
                $inner = substr($text, $bold[$i] - $base + 2, $bold[$i + 1] - $bold[$i] - 2);
                $add(['type' => 'ai', 'colour' => 'y', 'label' => '**', 'info' => $t('AI_BOLD'), 'detail' => '**' . $inner . '**',
                    'ranges' => [[$bold[$i], 2, '<strong>'], [$bold[$i + 1], 2, '</strong>']],
                    'show' => [[$bold[$i], 2, 'badge', '**'], [$bold[$i + 1], 2, 'badge', '**']]]);
            } else {
                $add(['type' => 'ai', 'colour' => 'y', 'label' => '**', 'info' => $t('AI'), 'detail' => '**',
                    'ranges' => [[$bold[$i], 2, '']], 'show' => [[$bold[$i], 2, 'badge', '**']]]);
            }
        }
    }

    /**
     * Apply [offset, length, replacement] edits (they never overlap), from the back so offsets stay right.
     */
    private function applyRanges(string $html, array $ranges): string
    {
        usort($ranges, static fn ($a, $b) => $b[0] <=> $a[0]);

        foreach ($ranges as [$offset, $length, $with]) {
            $html = substr_replace($html, $with, $offset, $length);
        }

        return $html;
    }

    /**
     * The findings for the overview after a change: clean HTML and <meta> tags in the text.
     */
    private function state(string $html): array
    {
        return ['issues' => OverviewModel::htmlIssues($html), 'metaInText' => OverviewModel::metaTags($html)];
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
