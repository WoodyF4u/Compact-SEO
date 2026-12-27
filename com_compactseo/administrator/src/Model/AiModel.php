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
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

\defined('_JEXEC') or die;

/**
 * Proposals for page titles and meta descriptions by Google Gemini.
 *
 * Uses the user's own API key from the Options (Google AI Studio has a free tier).
 * Only the item's title and text are sent; the key never reaches the browser.
 */
class AiModel extends BaseDatabaseModel
{
    public const DEFAULT_MODEL = 'gemini-3.1-flash-lite';

    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    /** Models with a free tier (checked 16-12-2026), tried in this order after the chosen one when it is busy. */
    public const FALLBACK_MODELS = ['gemini-3.1-flash-lite', 'gemini-2.5-flash', 'gemini-3.5-flash'];


    /** Characters of article text sent along: plenty for a summary, keeps requests small. */
    private const MAX_TEXT = 6000;

    public static function isConfigured(): bool
    {
        return trim((string) ComponentHelper::getParams('com_compactseo')->get('gemini_key', '')) !== '';
    }

    /**
     * @param   string  $type   menu or article
     * @param   int     $id     Item id
     * @param   string  $field  page_title or meta_description
     * @param   string  $model  The model for this attempt: the chosen one or a free fallback model.
     *
     * @return  array  ['status' => 'ok', 'text' => ...] or ['status' => 'busy'|'limit'|'nomodel', 'message' => ...]
     *                 The browser repeats busy attempts and moves to the next model, so the user sees it happen.
     */
    public function suggest(string $type, int $id, string $field, string $model = ''): array
    {
        $params = ComponentHelper::getParams('com_compactseo');
        $key    = trim((string) $params->get('gemini_key', ''));
        $model  = $model !== '' ? $model : self::chosenModel();

        if (!\in_array($model, self::models(), true)) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_AI_BAD_MODEL', $model));
        }

        if ($key === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_NO_KEY'));
        }

        if (!\in_array($field, ['page_title', 'meta_description', 'title', 'h1'], true)) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        [$title, $text, $language] = $this->source($type, $id);

        $rules = SeoHelper::getRules();

        // Joomla adds the site name itself: leave room for it, unless hardly anything would remain.
        $room = $rules['titleMax'] - SeoHelper::siteNameLength();

        if ($room >= $rules['titleMin'] + 10) {
            $rules['titleMax'] = $room;
        }

        $task  = $field === 'title' || $field === 'h1'
            ? sprintf(
                'Write the main heading (H1) of this web page, at most %d characters: short, clear and inviting, saying what the page is about in words a visitor would search for. It is the visible heading above the text, not the browser title. No full stop at the end.',
                $rules['h1Max']
            )
            : ($field === 'page_title'
            ? sprintf(
                'Write a page title (the HTML <title>) of %d to %d characters for this web page. Put the main subject first. Do not add the site name.',
                $rules['titleMin'],
                $rules['titleMax']
            )
            : sprintf(
                'Write a meta description of %d to %d characters for this web page: one or two complete, natural sentences that tell a searcher what the page offers and invite them to click.',
                $rules['descMin'],
                $rules['descMax']
            ));

        return $this->askAbout($title, $text, $language, $task, $key, $model);
    }

    /**
     * An H1 that visitors do not see, for the button below the article text. The title and text come
     * from the editor, so this also works for an article that was not saved yet.
     *
     * @param   string  $title     Article title as it is in the form
     * @param   string  $html      Article text as it is in the editor
     * @param   string  $language  Language of the article, * or empty for all
     * @param   string  $model     The model for this attempt
     */
    public function suggestHiddenHeading(string $title, string $html, string $language, string $model = ''): array
    {
        $key   = trim((string) ComponentHelper::getParams('com_compactseo')->get('gemini_key', ''));
        $model = $model !== '' ? $model : self::chosenModel();

        if (!\in_array($model, self::models(), true)) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_AI_BAD_MODEL', $model));
        }

        if ($key === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_NO_KEY'));
        }

        $task = sprintf(
            'Write the main heading (H1) of this web page, at most %d characters. Visitors do not see it: screen readers read it out and search engines use it. Say plainly what the page is about, in words a visitor would search for. No slogan, no full stop at the end.',
            SeoHelper::getRules()['h1Max']
        );
        $language = preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language) ? $language : '';

        return $this->askAbout(mb_substr(trim(strip_tags($title)), 0, 255), $this->plain($html), $this->lang($language), $task, $key, $model);
    }

    /**
     * Give the model a task about a page, with the title and text of that page.
     */
    private function askAbout(string $title, string $text, string $language, string $task, string $key, string $model): array
    {
        if (trim($title . $text) === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_NO_TEXT'));
        }

        $system = 'You write SEO texts for a website. ' . $task
            . ' Write in the same language as the page text' . ($language ? ' (language code ' . $language . ')' : '') . '.'
            . ' Only use facts from the page. No quotation marks, no emoji, no hashtags, no markdown.'
            . ' Answer with the text only, nothing else.';

        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents'          => [[
                'role'  => 'user',
                'parts' => [['text' => "Page title: " . $title . "\n\nPage text:\n" . $text]],
            ]],
            'generationConfig'  => [
                'temperature'     => 0.4,
                // Room for the model's own reasoning as well as the short answer.
                'maxOutputTokens' => 2048,
            ],
        ];

        return $this->ask($body, $key, $model);
    }

    /**
     * Send the request and turn the answer into ['status' => 'ok', 'text' => ..., 'model' => ...].
     */
    private function ask(array $body, string $key, string $model): array
    {
        $json = $this->request($body, $key, $model);

        if (isset($json['status'])) {
            return $json;
        }

        $answer = '';

        foreach ($json['candidates'][0]['content']['parts'] ?? [] as $part) {
            // Skip the model's reasoning ("thought" parts), keep the answer.
            if (empty($part['thought']) && isset($part['text'])) {
                $answer .= $part['text'];
            }
        }

        $answer = trim(preg_replace('/\s+/u', ' ', strip_tags($answer)) ?? '');
        $answer = trim($answer, " \t\"'“”„‘’*#");

        if ($answer === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_EMPTY'));
        }

        return ['status' => 'ok', 'text' => $answer, 'model' => $model];
    }

    /**
     * Alt text or file name for an image, written by Gemini from the image itself
     * and the article it is in. Large images are made smaller first; SVG is sent as its source code.
     *
     * @param   string  $path       Image path relative to the site root, e.g. images/foo.jpg
     * @param   int     $articleId  Article the image is used in (0 if none)
     * @param   string  $field      alt or filename
     * @param   string  $model      The model for this attempt
     */
    public function suggestImage(string $path, int $articleId, string $field, string $model = ''): array
    {
        $key   = trim((string) ComponentHelper::getParams('com_compactseo')->get('gemini_key', ''));
        $model = $model !== '' ? $model : self::chosenModel();

        if (!\in_array($model, self::models(), true)) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_AI_BAD_MODEL', $model));
        }

        if ($key === '') {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_NO_KEY'));
        }

        if (!\in_array($field, ['alt', 'filename'], true)) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        // An image on another website: Compact SEO does not download it (the server would then
        // fetch an address from the page content). The alt text is based on the name and the text.
        if (preg_match('#^(https?:)?//#i', $path)) {
            if ($field !== 'alt') {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_IMAGE_MISSING'));
            }

            $fileName  = rawurldecode(basename((string) parse_url($path, PHP_URL_PATH)));
            $imagePart = ['text' => 'The image itself is on another website and was not sent along, so you cannot see it.'
                . ' Base the alt text on the file name, the article title and the text around the image.'
                . ' If that does not make clear what is visible, keep the alt text general and do not invent details.'];
            [$title, $context, $language] = $this->imageContext($articleId, $fileName);
        } else {
            $fileName = '';
        }

        // Only files inside the image folder.
        $folder = trim((string) ComponentHelper::getParams('com_compactseo')->get('image_folder', 'images'), '/');
        $root   = realpath(JPATH_ROOT . '/' . $folder);
        $file   = realpath(JPATH_ROOT . '/' . ltrim($path, '/'));

        if ($fileName === '') {
            if (!$root || !$file || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_IMAGE_MISSING'));
            }

            $fileName = basename($path);
            [$title, $context, $language] = $this->imageContext($articleId, $fileName);
            $imagePart = $this->imagePart($file);
        }

        $rules     = SeoHelper::getRules();

        $task = $field === 'alt'
            ? sprintf(
                'Write an alt text for this image of at most %d characters: one short, factual sentence that describes what is visible, as useful for someone who cannot see it.'
                . ' Use the article only to name things correctly. Do not start with "image of", "photo of" or similar.',
                (int) $rules['altMax']
            )
            : 'Propose a file name for this image: 2 to 6 meaningful words that describe what is visible, lower case,'
                . ' separated by hyphens, without extension, without dates or numbers that carry no meaning.';

        $system = 'You help make a website accessible and findable. ' . $task
            . ' Write in the language of the article' . ($language ? ' (language code ' . $language . ')' : '') . '.'
            . ' No quotation marks, no emoji, no markdown. Answer with the text only, nothing else.';

        $text = 'Article title: ' . ($title ?: '-') . "\n\nText around the image:\n" . ($context ?: '-')
            . "\n\nCurrent file name: " . $fileName;

        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents'          => [['role' => 'user', 'parts' => [$imagePart, ['text' => $text]]]],
            'generationConfig'  => ['temperature' => 0.3, 'maxOutputTokens' => 2048],
        ];

        $result = $this->ask($body, $key, $model);

        if (($result['status'] ?? '') === 'ok' && $field === 'filename') {
            $result['text'] = $this->slug($result['text']);

            if ($result['text'] === '') {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_EMPTY'));
            }
        }

        return $result;
    }

    /**
     * The image as a request part. Raster images larger than 1024 px or 1.5 MB are made smaller
     * (JPEG, or PNG when transparent); SVG goes along as source code, which Gemini reads as text.
     */
    private function imagePart(string $file): array
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if ($ext === 'svg') {
            $svg = (string) file_get_contents($file, false, null, 0, 60000);
            $svg = preg_replace('#<script\b.*?</script>#is', '', $svg) ?? $svg;

            return ['text' => "The image is an SVG drawing. Its source code:\n" . $svg];
        }

        $data = (string) file_get_contents($file);
        $info = @getimagesizefromstring($data);

        if (!$info) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_IMAGE_TYPE'));
        }

        $mime   = (string) $info['mime'];
        $direct = \in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);
        $small  = max($info[0], $info[1]) <= 1024 && \strlen($data) <= 1500000;

        if ($direct && $small) {
            return ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($data)]];
        }

        $img = \function_exists('imagecreatefromstring') ? @imagecreatefromstring($data) : false;

        if (!$img) {
            // GD cannot read it: send it as it is when Gemini can.
            if ($direct && \strlen($data) <= 15000000) {
                return ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($data)]];
            }

            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_IMAGE_TYPE'));
        }

        $w     = imagesx($img);
        $h     = imagesy($img);
        $scale = min(1, 1024 / max($w, $h));

        if ($scale < 1) {
            $nw  = max(1, (int) round($w * $scale));
            $nh  = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $img = $dst;
        }

        ob_start();

        if (\in_array($mime, ['image/png', 'image/gif', 'image/webp'], true)) {
            imagesavealpha($img, true);
            imagepng($img, null, 6);
            $outMime = 'image/png';
        } else {
            imagejpeg($img, null, 85);
            $outMime = 'image/jpeg';
        }

        $out = (string) ob_get_clean();

        return ['inlineData' => ['mimeType' => $outMime, 'data' => base64_encode($out)]];
    }

    /**
     * Article title, the text around the image (or the start of the article) and the language.
     */
    private function imageContext(int $articleId, string $fileName): array
    {
        if ($articleId <= 0) {
            return ['', '', $this->lang('')];
        }

        $db  = $this->getDatabase();
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['title', 'introtext', 'fulltext', 'language']))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = ' . $articleId)
        )->loadObject();

        if (!$row) {
            return ['', '', $this->lang('')];
        }

        $html = $row->introtext . ' ' . $row->fulltext;
        $pos  = stripos($html, $fileName);

        if ($pos !== false) {
            // Plain text before and after the image in the article.
            $before = $this->plain(substr($html, 0, $pos));
            $after  = $this->plain(substr($html, $pos));
            $text   = trim(mb_substr($before, -500) . ' [IMAGE] ' . mb_substr($after, 0, 500));
        } else {
            $text = mb_substr($this->plain($html), 0, 1000);
        }

        return [$row->title, $text, $this->lang((string) $row->language)];
    }

    private function slug(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/\.[a-z0-9]{2,4}$/', '', $text) ?? $text;
        $ascii = \function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : false;
        $text  = $ascii !== false ? strtolower($ascii) : $text;
        $text  = trim(preg_replace('/[^a-z0-9]+/', '-', $text) ?? '', '-');

        // At most 60 characters, cut at a hyphen.
        if (\strlen($text) > 60) {
            $text = substr($text, 0, 60);
            $text = str_contains($text, '-') ? substr($text, 0, strrpos($text, '-')) : $text;
        }

        return $text;
    }


    public static function chosenModel(): string
    {
        $model = trim((string) ComponentHelper::getParams('com_compactseo')->get('gemini_model', self::DEFAULT_MODEL));

        return preg_match('/^[a-z0-9.\-]+$/i', $model) ? $model : self::DEFAULT_MODEL;
    }

    /**
     * The chosen model first, then the other free models.
     */
    public static function models(): array
    {
        return array_values(array_unique(array_merge([self::chosenModel()], self::FALLBACK_MODELS)));
    }

    /**
     * One attempt with one model. Busy (5xx), out of free quota (429) and unknown model (404)
     * come back as a status, so the browser can try again or move on to the next model.
     * Errors about the key or the request stop at once.
     */
    private function request(array $body, string $key, string $model): array
    {
        try {
            $response = HttpFactory::getHttp()->post(
                sprintf(self::ENDPOINT, rawurlencode($model)),
                json_encode($body),
                ['Content-Type' => 'application/json', 'x-goog-api-key' => $key],
                25
            );
        } catch (\Throwable $e) {
            return ['status' => 'busy', 'message' => Text::sprintf('COM_COMPACTSEO_AI_CONNECT', $e->getMessage())];
        }

        $code    = (int) $response->code;
        $json    = json_decode((string) $response->body, true);
        $message = (string) ($json['error']['message'] ?? '');

        if ($code === 200 && \is_array($json)) {
            unset($json['status']);

            return $json;
        }

        if (\in_array($code, [500, 502, 503, 504], true)) {
            return ['status' => 'busy', 'message' => Text::_('COM_COMPACTSEO_AI_BUSY')];
        }

        if ($code === 429) {
            return ['status' => 'limit', 'message' => Text::_('COM_COMPACTSEO_AI_LIMIT')];
        }

        if ($code === 404) {
            return ['status' => 'nomodel', 'message' => Text::sprintf('COM_COMPACTSEO_AI_BAD_MODEL', $model)];
        }

        if (\in_array($code, [400, 401, 403], true) && str_contains(strtolower($message), 'api key')) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_AI_BAD_KEY'));
        }

        throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_AI_ERROR', $message ?: $code));
    }

    /**
     * Title, plain text and language of the page an item shows.
     */
    private function source(string $type, int $id): array
    {
        $db = $this->getDatabase();

        if ($type === 'menu') {
            $menu = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName(['title', 'link', 'language']))
                    ->from($db->quoteName('#__menu'))
                    ->where($db->quoteName('id') . ' = ' . $id)
            )->loadObject();

            if (!$menu) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
            }

            parse_str((string) parse_url((string) $menu->link, PHP_URL_QUERY), $q);

            // A single article: use its text. A category: its description and article titles.
            if (($q['option'] ?? '') === 'com_content' && ($q['view'] ?? '') === 'article' && !empty($q['id'])) {
                [, $text, $language] = $this->source('article', (int) $q['id']);

                return [$menu->title, $text, $language ?: $this->lang($menu->language)];
            }

            $text = '';

            if (($q['option'] ?? '') === 'com_content' && \in_array($q['view'] ?? '', ['category', 'featured'], true)) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('title'))
                    ->from($db->quoteName('#__content'))
                    ->where($db->quoteName('state') . ' = 1')
                    ->order($db->quoteName('publish_up') . ' DESC')
                    ->setLimit(15);

                if (($q['view'] ?? '') === 'category' && !empty($q['id'])) {
                    $text .= $this->plain((string) $db->setQuery(
                        $db->getQuery(true)->select($db->quoteName('description'))->from($db->quoteName('#__categories'))
                            ->where($db->quoteName('id') . ' = ' . (int) $q['id'])
                    )->loadResult()) . "\n";
                    $query->where($db->quoteName('catid') . ' = ' . (int) $q['id']);
                } else {
                    $query->where($db->quoteName('featured') . ' = 1');
                }

                $titles = $db->setQuery($query)->loadColumn();

                if ($titles) {
                    $text .= "Articles on this page: " . implode('; ', $titles);
                }
            }

            return [$menu->title, trim($text), $this->lang($menu->language)];
        }

        $row = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['title', 'introtext', 'fulltext', 'language']))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = ' . $id)
        )->loadObject();

        if (!$row) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
        }

        return [$row->title, $this->plain($row->introtext . ' ' . $row->fulltext), $this->lang($row->language)];
    }

    private function plain(string $html): string
    {
        // Leave out plugin codes such as {loadmodule ...} and scripts.
        $html = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#\{[a-z_]+[^}]*\}#i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '<br', '</li>', '</h'], ["\n</p>", "\n<br", "\n</li>", "\n</h"], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n\s*\n+/u", "\n", $text) ?? $text) ?? $text);

        return mb_substr($text, 0, self::MAX_TEXT);
    }

    private function lang(string $language): string
    {
        if ($language !== '' && $language !== '*') {
            return $language;
        }

        return (string) ComponentHelper::getParams('com_languages')->get('site', Factory::getApplication()->get('language', ''));
    }
}
