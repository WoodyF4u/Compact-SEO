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
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

\defined('_JEXEC') or die;

/**
 * Has the site been added to Google Search Console and Bing Webmaster Tools?
 *
 * Neither offers a way to ask that without signing in to the owner's account, so Compact SEO
 * looks for the traces that adding a site leaves behind (a verification code in the options,
 * a verification file in the root, a DNS record for Google) and also accepts the user's own
 * confirmation; a site imported into Bing from Search Console leaves no trace at all.
 */
class SearchEngineModel extends BaseDatabaseModel
{
    public const ENGINES = ['google', 'bing'];

    /** Where to add the site. */
    private const URLS = [
        'google' => 'https://search.google.com/search-console',
        'bing'   => 'https://www.bing.com/webmasters',
    ];

    /** Name of the verification meta tag for each engine. */
    public const META = [
        'google' => 'google-site-verification',
        'bing'   => 'msvalidate.01',
    ];

    /**
     * The verification code from the options, cleaned: a whole pasted meta tag is accepted too.
     */
    public static function code(string $engine): string
    {
        $value = trim((string) ComponentHelper::getParams('com_compactseo')->get($engine . '_verify', ''));

        if (preg_match('#content\s*=\s*["\']([^"\']+)["\']#i', $value, $m)) {
            $value = $m[1];
        }

        $value = preg_replace('#[^A-Za-z0-9_\-]#', '', $value);

        return \strlen($value) >= 8 ? $value : '';
    }

    /** Look at the home page again after this many seconds (one request a day at most). */
    private const SCAN_AGE = 86400;

    /**
     * @param   bool  $scan  Read the home page now (Options screen), instead of at most once a day.
     */
    public function getStatus(bool $scan = false): array
    {
        $params  = ComponentHelper::getParams('com_compactseo');
        $host    = (string) parse_url(SeoHelper::siteRoot(), PHP_URL_HOST);
        $local   = SeoHelper::isLocalHost($host);
        $engines = [];
        $homeTags = $local && !$scan ? $this->cachedScan(false) : $this->cachedScan($scan);

        foreach (self::ENGINES as $engine) {
            $found = [];

            if (self::code($engine) !== '') {
                $found[] = ['type' => 'meta', 'detail' => self::META[$engine]];
            }

            foreach ($homeTags[$engine] ?? [] as $code) {
                // Our own tag (from the options) is already listed above.
                if ($code !== self::code($engine)) {
                    $found[] = ['type' => 'page', 'detail' => self::META[$engine]];
                    break;
                }
            }

            foreach ($this->rootFiles($engine) as $file) {
                $found[] = ['type' => 'file', 'detail' => $file];
            }

            if ($engine === 'google' && !$local && !$found && !$params->get('se_google_done')) {
                $record = $this->dnsRecord($host);

                if ($record !== '') {
                    $found[] = ['type' => 'dns', 'detail' => $record];
                }
            }

            $done = (string) $params->get('se_' . $engine . '_done', '');

            $engines[$engine] = [
                'done'  => $done,
                'found' => $found,
                'ok'    => $done !== '' || $found !== [],
                'url'   => self::URLS[$engine],
            ];
        }

        return [
            'engines' => $engines,
            'notice'  => (int) $params->get('engines_notice', 1) === 1,
            'local'   => $local,
        ];
    }

    /**
     * Verification meta tags that are already on the home page: put there by the template,
     * RSSEO or another extension. Kept for a day, so the overview does not fetch the page each time.
     *
     * @return  array  ['google' => [codes], 'bing' => [codes]]
     */
    private function cachedScan(bool $force): array
    {
        $cache = json_decode((string) ComponentHelper::getParams('com_compactseo')->get('se_scan', ''), true);

        if (!$force && \is_array($cache) && (time() - (int) ($cache['time'] ?? 0)) < self::SCAN_AGE) {
            return $cache['tags'] ?? [];
        }

        $tags = ['google' => [], 'bing' => []];

        try {
            $response = HttpFactory::getHttp([], ['curl', 'stream'])->get(SeoHelper::siteRoot(), ['User-Agent' => 'Compact SEO'], 5);
            $html     = (int) $response->code === 200 ? (string) $response->body : '';
        } catch (\Throwable $e) {
            $html = '';
        }

        if (preg_match_all('#<meta\b[^>]*>#i', $html, $metas)) {
            foreach ($metas[0] as $meta) {
                if (!preg_match('#\bname\s*=\s*["\']([^"\']+)["\']#i', $meta, $n) || !preg_match('#\bcontent\s*=\s*["\']([^"\']*)["\']#i', $meta, $c)) {
                    continue;
                }

                $engine = array_search(strtolower($n[1]), self::META, true);

                if ($engine !== false && trim($c[1]) !== '') {
                    $tags[$engine][] = trim($c[1]);
                }
            }
        }

        SeoHelper::storeParams(['se_scan' => json_encode(['time' => time(), 'tags' => $tags])]);

        return $tags;
    }

    /**
     * Record (or undo) the user's confirmation that the site has been added.
     */
    public function confirm(string $engine, bool $done): void
    {
        if (!\in_array($engine, self::ENGINES, true)) {
            throw new \InvalidArgumentException('Unknown search engine');
        }

        SeoHelper::storeParams(['se_' . $engine . '_done' => $done ? Factory::getDate()->toISO8601() : '']);
    }

    /**
     * The code in BingSiteAuth.xml (<user>…</user>): the same code as Bing's msvalidate.01 meta tag.
     */
    public function bingFileCode(): string
    {
        foreach ($this->rootFiles('bing') as $name) {
            $xml = (string) @file_get_contents(JPATH_ROOT . '/' . $name, false, null, 0, 4096);

            if (preg_match('#<user>\s*([A-Za-z0-9]+)\s*</user>#i', $xml, $m)) {
                return $m[1];
            }
        }

        return '';
    }

    /**
     * Verification files that Google (google…html) or Bing (BingSiteAuth.xml) asked to upload.
     */
    private function rootFiles(string $engine): array
    {
        $files = [];

        foreach (scandir(JPATH_ROOT) ?: [] as $name) {
            if (!is_file(JPATH_ROOT . '/' . $name)) {
                continue;
            }

            if ($engine === 'google' && preg_match('#^google[a-z0-9]{6,}\.html$#i', $name)) {
                $files[] = $name;
            }

            if ($engine === 'bing' && strcasecmp($name, 'BingSiteAuth.xml') === 0) {
                $files[] = $name;
            }
        }

        return $files;
    }

    /**
     * A "google-site-verification=" TXT record on the domain (a Search Console domain property).
     */
    private function dnsRecord(string $host): string
    {
        if (!\function_exists('dns_get_record') || $host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return '';
        }

        $names = array_unique([$host, preg_replace('#^www\.#i', '', $host)]);

        foreach ($names as $name) {
            $records = @dns_get_record($name, DNS_TXT) ?: [];

            foreach ($records as $record) {
                $txt = (string) ($record['txt'] ?? implode('', $record['entries'] ?? []));

                if (stripos($txt, 'google-site-verification=') === 0) {
                    return $name;
                }
            }
        }

        return '';
    }
}
