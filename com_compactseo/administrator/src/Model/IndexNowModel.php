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
 * IndexNow: tells Bing, Yandex, Seznam, Naver and others straight away which pages are new,
 * changed or gone. One message to api.indexnow.org is shared with all of them.
 * Google does not take part; it reads sitemap.xml.
 *
 * See https://www.indexnow.org/documentation
 */
class IndexNowModel extends BaseDatabaseModel
{
    /** Shared endpoint: passes every submission on to all IndexNow search engines. */
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** At most this many URLs per request (the protocol allows 10,000). */
    private const MAX_URLS = 10000;

    public function isEnabled(): bool
    {
        return (int) ComponentHelper::getParams('com_compactseo')->get('indexnow', 1) === 1;
    }

    /**
     * The site's key; made once (32 hexadecimal characters) and kept in the options.
     */
    public function getKey(): string
    {
        // Read from the database: a cached copy of the options could still hold an old key.
        $key = (string) SeoHelper::freshParam('indexnow_key', '');

        if (!preg_match('#^[A-Za-z0-9-]{8,128}$#', $key)) {
            // A key file that is already there (from RSSEO, another extension or made by hand)
            // is used as it is: the search engines already know that key for this site.
            // After "Make a new key" another extension's key file is never taken over again.
            $existing = (int) SeoHelper::freshParam('indexnow_noadopt', 0) === 1 ? '' : $this->existingKey();
            $key      = $existing !== '' ? $existing : bin2hex(random_bytes(16));
            SeoHelper::storeParams(['indexnow_key' => $key, 'indexnow_adopted' => $existing !== '' ? 1 : 0]);
        }

        return $key;
    }

    /**
     * An IndexNow key file in the site root: <key>.txt that contains exactly its own name.
     */
    public function existingKey(string $except = ''): string
    {
        foreach (scandir(JPATH_ROOT) ?: [] as $name) {
            if (!preg_match('#^([A-Za-z0-9-]{8,128})\.txt$#', $name, $m) || !is_file(JPATH_ROOT . '/' . $name)
                || filesize(JPATH_ROOT . '/' . $name) > 200) {
                continue;
            }

            if ($m[1] !== $except && trim((string) file_get_contents(JPATH_ROOT . '/' . $name)) === $m[1]) {
                return $m[1];
            }
        }

        return '';
    }

    public function keyFileName(): string
    {
        return $this->getKey() . '.txt';
    }

    public function keyUrl(): string
    {
        return SeoHelper::siteRoot() . $this->keyFileName();
    }

    /**
     * The key file in the site root, which proves to the search engines that the site is ours.
     */
    public function ensureKeyFile(): bool
    {
        $file = JPATH_ROOT . '/' . $this->keyFileName();

        if (is_file($file) && trim((string) file_get_contents($file)) === $this->getKey()) {
            return true;
        }

        return @file_put_contents($file, $this->getKey()) !== false;
    }

    /**
     * Send URLs. Returns ['code' => HTTP status, 'count' => n, 'ok' => bool, 'message' => text].
     * The result is kept, so the Sitemap tab can show it.
     */
    public function submit(array $urls, string $reason = 'auto'): array
    {
        Factory::getApplication()->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo')
            || Factory::getApplication()->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR);

        $root  = SeoHelper::siteRoot();
        $host  = (string) parse_url($root, PHP_URL_HOST);
        $urls  = array_values(array_unique(array_filter($urls, fn ($u) => \is_string($u) && parse_url($u, PHP_URL_HOST) === $host)));
        $urls  = \array_slice($urls, 0, self::MAX_URLS);

        // Nothing to send, or a local test site: search engines cannot reach it, so automatic
        // reports would only be refused. The button still tries, and shows why it fails.
        if (!$urls || ($reason === 'auto' && $this->isLocal())) {
            return ['code' => 0, 'count' => 0, 'ok' => true, 'message' => ''];
        }

        if ($this->ensureKeyFile()) {
            $this->allowKeyFile();
        } else {
            return $this->remember(['code' => 0, 'count' => \count($urls), 'ok' => false,
                'message' => Text::sprintf('COM_COMPACTSEO_INDEXNOW_NO_KEYFILE', $this->keyFileName())], $urls, $reason);
        }

        $body = json_encode([
            'host'        => $host,
            'key'         => $this->getKey(),
            'keyLocation' => $this->keyUrl(),
            'urlList'     => $urls,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = HttpFactory::getHttp()->post(self::ENDPOINT, $body, ['Content-Type' => 'application/json; charset=utf-8'], 10);
            $code     = (int) $response->code;
        } catch (\Throwable $e) {
            return $this->remember(['code' => 0, 'count' => \count($urls), 'ok' => false,
                'message' => Text::sprintf('COM_COMPACTSEO_INDEXNOW_NO_CONNECTION', $e->getMessage())], $urls, $reason);
        }

        $known   = [200 => 'OK', 202 => 'ACCEPTED', 400 => 'BAD_REQUEST', 403 => 'FORBIDDEN', 422 => 'UNPROCESSABLE', 429 => 'TOO_MANY'];
        $ok      = $code === 200 || $code === 202;
        $message = Text::_('COM_COMPACTSEO_INDEXNOW_CODE_' . ($known[$code] ?? 'OTHER'));

        // Key refused: see for ourselves whether the key file can be read from outside.
        if ($code === 403) {
            $check = $this->checkKeyFile();

            if ($check !== '') {
                $message .= ' ' . $check;
            }
        }

        return $this->remember(['code' => $code, 'count' => \count($urls), 'ok' => $ok, 'message' => $message], $urls, $reason);
    }

    /**
     * All pages and articles that are in the sitemap; for the button "Report all pages now".
     */
    public function submitAll(): array
    {
        /** @var SitemapModel $sitemap */
        $sitemap = Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Sitemap', 'Administrator', ['ignore_request' => true]);
        $urls = $sitemap->getUrls();

        return $this->submit(array_column(array_merge($urls['pages'] ?? [], $urls['articles'] ?? []), 'loc'), 'all');
    }

    /**
     * For the Sitemap tab.
     */
    public function getStatus(): array
    {
        $params  = ComponentHelper::getParams('com_compactseo');
        $enabled = $this->isEnabled();
        $last    = json_decode((string) $params->get('indexnow_last', ''), true) ?: null;

        if ($enabled && $this->ensureKeyFile()) {
            $this->allowKeyFile();
        }

        return [
            'enabled'  => $enabled,
            'key'      => $enabled ? $this->getKey() : '',
            'keyUrl'   => $enabled ? $this->keyUrl() : '',
            'keyFile'  => $enabled && is_file(JPATH_ROOT . '/' . $this->keyFileName()),
            'last'     => $last,
            'adopted'  => $enabled && (int) $params->get('indexnow_adopted', 0) === 1,
            'others'   => $this->otherIndexNow(),
            'local'    => $this->isLocal(),
        ];
    }

    /**
     * Start again with a new key, for when the search engines keep refusing the old one.
     * The old key file is removed (only when it holds exactly the old key) and Admin Tools is updated.
     */
    public function newKey(): array
    {
        $oldKey  = (string) SeoHelper::freshParam('indexnow_key', '');
        $oldFile = preg_match('#^[A-Za-z0-9-]{8,128}$#', $oldKey) ? $oldKey . '.txt' : '';

        $key = bin2hex(random_bytes(16));
        SeoHelper::storeParams(['indexnow_key' => $key, 'indexnow_adopted' => 0, 'indexnow_noadopt' => 1, 'indexnow_last' => '']);

        if (!$this->ensureKeyFile()) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_INDEXNOW_NO_KEYFILE', $this->keyFileName()));
        }

        // Remove every old IndexNow key file in the root (a file <key>.txt that holds exactly
        // its own name), so no old key can be found or taken over again.
        $removed = false;
        $old     = [];

        while (($found = $this->existingKey($key)) !== '') {
            $old[] = $found . '.txt';

            if (!@unlink(JPATH_ROOT . '/' . $found . '.txt')) {
                break;
            }

            $removed = true;
        }

        $oldFile = $old ? implode(', ', $old) : $oldFile;

        try {
            Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Rename', 'Administrator', ['ignore_request' => true])
                ->allowFiles([$this->keyFileName()], $old ?: ($oldFile !== '' ? [$oldFile] : []));
        } catch (\Throwable $e) {
            // Never stop for this.
        }

        return ['old' => $oldFile, 'removed' => $removed, 'new' => $this->keyFileName(), 'key' => $key];
    }

    /**
     * Other extensions that still report to IndexNow themselves (with their own key):
     * RSSEO (option "enable_indexnow" in its component options). Returns their names.
     */
    public function otherIndexNow(): array
    {
        $names = [];

        if (ComponentHelper::isEnabled('com_rsseo')) {
            try {
                $db  = $this->getDatabase();
                $row = $db->setQuery(
                    $db->getQuery(true)
                        ->select($db->quoteName('params'))
                        ->from($db->quoteName('#__extensions'))
                        ->where($db->quoteName('element') . ' = ' . $db->quote('com_rsseo'))
                        ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                )->loadResult();
                $config = json_decode((string) $row, true) ?: [];

                if ((string) ($config['enable_indexnow'] ?? '0') === '1') {
                    $names[] = 'RSSEO';
                }
            } catch (\Throwable $e) {
                // Not readable: say nothing.
            }
        }

        return $names;
    }

    /**
     * Read the key file through the website, as a search engine does. Returns an explanation
     * when that fails or gives something else than the key, otherwise an empty string.
     */
    public function checkKeyFile(): string
    {
        try {
            $response = HttpFactory::getHttp()->get($this->keyUrl(), ['User-Agent' => 'Mozilla/5.0 (compatible; Compact SEO key check)'], 5);
            $code     = (int) $response->code;
            $body     = trim((string) $response->body);
        } catch (\Throwable $e) {
            return Text::sprintf('COM_COMPACTSEO_INDEXNOW_CHECK_FAILED', $e->getMessage());
        }

        if ($code !== 200) {
            return Text::sprintf('COM_COMPACTSEO_INDEXNOW_CHECK_HTTP', $this->keyFileName(), $code);
        }

        if ($body !== $this->getKey()) {
            return Text::sprintf('COM_COMPACTSEO_INDEXNOW_CHECK_CONTENT', $this->keyFileName());
        }

        return Text::_('COM_COMPACTSEO_INDEXNOW_CHECK_OK');
    }

    /**
     * Admin Tools' front-end protection blocks most files in the root: allow the key file.
     */
    private function allowKeyFile(): void
    {
        try {
            Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Rename', 'Administrator', ['ignore_request' => true])->allowFiles([$this->keyFileName()]);
        } catch (\Throwable $e) {
            // Never stop for this.
        }
    }

    /**
     * The site runs on a local address (localhost, 127.0.0.1, *.local, *.test, a private IP).
     */
    public function isLocal(): bool
    {
        return SeoHelper::isLocalHost((string) parse_url(SeoHelper::siteRoot(), PHP_URL_HOST));
    }

    private function remember(array $result, array $urls, string $reason): array
    {
        $result['time']   = Factory::getDate()->toISO8601();
        $result['reason'] = $reason;
        $result['urls']   = \array_slice($urls, 0, 5);
        SeoHelper::storeParams(['indexnow_last' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

        return $result;
    }

}
