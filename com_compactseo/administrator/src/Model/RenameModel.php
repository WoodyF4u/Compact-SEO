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

\defined('_JEXEC') or die;

/**
 * Rename an image file and update every place on the site that points to it.
 */
class RenameModel extends BaseDatabaseModel
{
    /**
     * Where Joomla keeps image paths: table => [plain text columns, JSON columns].
     */
    private const COLUMNS = [
        '#__content'         => [['introtext', 'fulltext'], ['images', 'urls', 'attribs']],
        '#__categories'      => [['description'], ['params']],
        '#__modules'         => [['content'], ['params']],
        '#__menu'            => [[], ['params']],
        '#__fields_values'   => [['value'], []],
        '#__contact_details' => [['image', 'misc'], ['params']],
        '#__tags'            => [['description'], ['images']],
        '#__banners'         => [[], ['params']],
    ];

    /**
     * @param   string  $path  Current path relative to the site root, e.g. images/a/Foto 1.JPG
     * @param   string  $base  New name without extension, e.g. rode-fiets
     * @param   bool    $force Rename although the image is used in a place that is not updated
     *
     * @return  array  ['path' => new path, 'url' => new URL, 'rows' => number of updated records],
     *                 or ['confirm' => true, 'usedIn' => string[]] when nothing was renamed yet
     */
    public function rename(string $path, string $base, bool $force = false): array
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        $base = trim($base);
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $base) || \strlen($base) > 120) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_RENAME_INVALID'));
        }

        // Only files inside the image folder may be renamed.
        $folder = trim((string) ComponentHelper::getParams('com_compactseo')->get('image_folder', 'images'), '/');
        $root   = realpath(JPATH_ROOT . '/' . $folder);
        $old    = realpath(JPATH_ROOT . '/' . $path);

        if (!$root || !$old || !is_file($old) || !str_starts_with($old, $root . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_RENAME_NOT_FOUND'));
        }

        $dir     = \dirname($path);
        $newPath = ($dir === '.' ? '' : $dir . '/') . $base . ($ext !== '' ? '.' . $ext : '');

        if ($newPath === $path) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_RENAME_SAME'));
        }

        $new = \dirname($old) . DIRECTORY_SEPARATOR . basename($newPath);

        // On a case-insensitive disk "Foto.png" and "foto.png" are the same file: that is fine.
        if (file_exists($new) && strcasecmp($new, $old) !== 0) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_RENAME_EXISTS', basename($newPath)));
        }

        // Places this component does not update: tell the user first, and only go on after a confirmation.
        if (!$force && ($usedIn = $this->unhandledUsage($path))) {
            return ['confirm' => true, 'usedIn' => $usedIn];
        }

        // Via a temporary name, so a change in letter case also works on such disks.
        $tmp = $old . '.cs-rename';

        if (!@rename($old, $tmp) || !@rename($tmp, $new)) {
            @rename($tmp, $old);
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_RENAME_FAILED', basename($path)));
        }

        try {
            $rows = $this->updateReferences($path, $newPath);
        } catch (\Throwable $e) {
            @rename($new, $tmp);
            @rename($tmp, $old);
            throw $e;
        }

        // Visitors and search engines that still use the old address are sent on (301).
        $redirect = 'off';

        if ((int) ComponentHelper::getParams('com_compactseo')->get('rename_redirect', 1)) {
            try {
                $redirect = $this->addRedirect($path, $newPath) ? 'created' : 'no_htaccess';

                if ($redirect === 'created' && $this->adminToolsConfig() !== null) {
                    $redirect = 'created_admintools';
                }
            } catch (\Throwable $e) {
                $redirect = 'failed';
            }
        }

        return [
            'redirect' => $redirect,
            'path' => $newPath,
            'name' => basename($newPath),
            'url'  => SeoHelper::siteRoot() . implode('/', array_map('rawurlencode', explode('/', $newPath))),
            'rows' => $rows,
        ];
    }

    /**
     * Replace the old path by the new one in all known places. Returns the number of changed records.
     */
    public function updateReferences(string $oldPath, string $newPath): int
    {
        $pairs = $this->variants($oldPath, $newPath);
        $db    = $this->getDatabase();
        $total = 0;

        foreach (self::COLUMNS as $table => [$textCols, $jsonCols]) {
            $cols = array_merge($textCols, $jsonCols);

            try {
                $keys    = $table === '#__fields_values' ? ['field_id', 'item_id'] : ['id'];
                $query   = $db->getQuery(true)
                    ->select($db->quoteName(array_merge($keys, $cols)))
                    ->from($db->quoteName($table));
                $likes   = [];

                foreach ($cols as $col) {
                    foreach ($pairs as [$from]) {
                        // Paths in JSON may have escaped slashes; match on the file name only.
                        $likes[] = $db->quoteName($col) . ' LIKE ' . $db->quote('%' . $db->escape(basename($from), true) . '%', false);
                    }
                }

                $rows = $db->setQuery($query->where('(' . implode(' OR ', $likes) . ')'))->loadObjectList();
            } catch (\Throwable $e) {
                // Table not present on this site (e.g. component removed).
                continue;
            }

            foreach ($rows as $row) {
                $changes = [];

                foreach ($cols as $col) {
                    $value = (string) $row->$col;
                    $json  = json_decode($value);
                    $isJson = \is_object($json) || \is_array($json);

                    // JSON columns are always JSON; a text column may hold JSON too (e.g. a media field value).
                    if (\in_array($col, $jsonCols, true) && !$isJson) {
                        continue;
                    }

                    $changed = false;
                    $new     = $isJson
                        ? (string) json_encode($this->walk($json, $pairs, $changed), JSON_UNESCAPED_UNICODE)
                        : $this->replace($value, $pairs, $changed);

                    if ($changed) {
                        $changes[$col] = $new;
                    }
                }

                if (!$changes) {
                    continue;
                }

                $update = $db->getQuery(true)->update($db->quoteName($table));

                foreach ($changes as $col => $value) {
                    $update->set($db->quoteName($col) . ' = ' . $db->quote($value));
                }

                foreach ($keys as $key) {
                    $update->where($db->quoteName($key) . ' = ' . $db->quote((string) $row->$key));
                }

                // A custom field can have several values for one item: change only this one.
                if ($table === '#__fields_values') {
                    $update->where($db->quoteName('value') . ' = ' . $db->quote((string) $row->value));
                }

                $db->setQuery($update)->execute();
                $total++;
            }
        }

        // Ignored checks on the file follow the new name.
        $update = $db->getQuery(true)
            ->update($db->quoteName('#__compactseo_ignore'))
            ->set($db->quoteName('field') . ' = ' . $db->quote(IgnoreModel::fileField($newPath)))
            ->where($db->quoteName('type') . ' = ' . $db->quote('file'))
            ->where($db->quoteName('field') . ' = ' . $db->quote(IgnoreModel::fileField($oldPath)));

        try {
            $db->setQuery($update)->execute();
        } catch (\Throwable $e) {
            // Table missing: nothing to update.
        }

        return $total;
    }

    /**
     * Places that point to the image but are not updated by updateReferences():
     * gallery extensions (any table with "gallery" in its name, e.g. Balbooa Gallery),
     * template styles, and the settings files of templates (T4, Helix, Astroid ... keep JSON files).
     *
     * @return  string[]  Readable names, empty when nothing was found
     */
    public function unhandledUsage(string $path): array
    {
        $db     = $this->getDatabase();
        $prefix = $db->getPrefix();
        $needles = array_column($this->variants($path, $path), 0);
        $found  = [];

        try {
            $tables = $db->getTableList();
        } catch (\Throwable $e) {
            $tables = [];
        }

        foreach ($tables as $table) {
            if (!str_starts_with($table, $prefix)) {
                continue;
            }

            $name    = substr($table, \strlen($prefix));
            $isStyle = $name === 'template_styles';

            if (!$isStyle && stripos($name, 'gallery') === false) {
                continue;
            }

            $label = Text::_($isStyle ? 'COM_COMPACTSEO_RENAME_IN_TEMPLATE' : 'COM_COMPACTSEO_RENAME_IN_GALLERY');

            if (\in_array($label, $found, true)) {
                continue;
            }

            try {
                if ($this->tableContains($table, $needles)) {
                    $found[] = $label;
                }
            } catch (\Throwable $e) {
                // A table we cannot read must not block the rename.
                continue;
            }
        }

        $label = Text::_('COM_COMPACTSEO_RENAME_IN_TEMPLATE');

        if (!\in_array($label, $found, true) && $this->templateFilesContain($needles)) {
            $found[] = $label;
        }

        return $found;
    }

    private function tableContains(string $table, array $needles): bool
    {
        $db   = $this->getDatabase();
        $cols = array_keys(array_filter(
            $db->getTableColumns($table),
            static fn ($type) => (bool) preg_match('/char|text|json/i', (string) $type)
        ));

        if (!$cols) {
            return false;
        }

        // The file name narrows it down in the database; the whole path is compared below.
        $likes = [];

        foreach (array_unique(array_map('basename', $needles)) as $file) {
            foreach ($cols as $col) {
                $likes[] = $db->quoteName($col) . ' LIKE ' . $db->quote('%' . $db->escape($file, true) . '%', false);
            }
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName($cols))
            ->from($db->quoteName($table))
            ->where('(' . implode(' OR ', $likes) . ')');

        foreach ($db->setQuery($query)->loadRowList() as $row) {
            foreach ($row as $value) {
                if ($this->containsPath((string) $value, $needles)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Settings files of templates: *.json below templates/ and media/templates/site/.
     */
    private function templateFilesContain(array $needles): bool
    {
        foreach (['/templates', '/media/templates/site'] as $dir) {
            if (!is_dir(JPATH_ROOT . $dir)) {
                continue;
            }

            try {
                $files = new \RecursiveIteratorIterator(
                    new \RecursiveCallbackFilterIterator(
                        new \RecursiveDirectoryIterator(JPATH_ROOT . $dir, \FilesystemIterator::SKIP_DOTS),
                        static fn ($f) => $f->isDir() ? $f->getFilename() !== 'node_modules' : strtolower($f->getExtension()) === 'json'
                    ),
                    \RecursiveIteratorIterator::LEAVES_ONLY,
                    \RecursiveIteratorIterator::CATCH_GET_CHILD
                );

                foreach ($files as $file) {
                    if ($file->isFile() && $file->isReadable() && $file->getSize() < 2097152
                        && $this->containsPath((string) file_get_contents($file->getPathname()), $needles)) {
                        return true;
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return false;
    }

    /** Whole path only, also when its slashes are escaped as in JSON. */
    private function containsPath(string $text, array $needles): bool
    {
        // JSON may write the slashes as \/ and letters such as é as \u00e9.
        $plain   = str_replace('\\/', '/', $text);
        $changed = false;

        foreach ($needles as $needle) {
            $json = trim((string) json_encode($needle, JSON_UNESCAPED_SLASHES), '"');

            foreach (array_unique([$needle, $json]) as $form) {
                $this->replace($plain, [[$form, $form . '#']], $changed);

                if ($changed) {
                    return true;
                }
            }
        }

        return false;
    }

    public const HTACCESS_BEGIN = '# BEGIN Compact SEO - image redirects (301)';
    public const HTACCESS_END   = '# END Compact SEO - image redirects';

    /**
     * Add "Redirect 301 old new" to the Compact SEO block at the top of .htaccess.
     *
     * Image files are served by the web server itself, so a redirect in .htaccess
     * works even when Joomla never sees the request. Returns false when the site
     * has no .htaccess (e.g. nginx, or htaccess.txt not renamed).
     */
    public function addRedirect(string $oldPath, string $newPath): bool
    {
        $file = JPATH_ROOT . '/.htaccess';

        if (!is_file($file)) {
            return false;
        }

        $base  = '/' . trim((string) parse_url(SeoHelper::siteRoot(), PHP_URL_PATH), '/');
        $base  = rtrim($base, '/') . '/';
        $from  = $base . $oldPath;
        $to    = $base . $newPath;
        $rules = $this->readRedirects();

        // No chains: earlier redirects to the old name now go straight to the new one.
        foreach ($rules as $source => $target) {
            if ($target === $from) {
                $rules[$source] = $to;
            }
        }

        // Renamed back to an old name: that address exists again, so drop its redirect.
        unset($rules[$to]);
        $rules[$from] = $to;

        foreach ($rules as $source => $target) {
            if ($source === $target) {
                unset($rules[$source]);
            }
        }

        $this->writeRedirects($rules);

        return true;
    }

    /**
     * Tidy the redirect block: drop rules whose new file no longer exists (deleted, moved)
     * and rules whose old address holds a file again (the redirect would hide it).
     * Runs in the background; returns the number of rules removed.
     */
    public function cleanRedirects(): int
    {
        if (!is_file(JPATH_ROOT . '/.htaccess')) {
            return 0;
        }

        $rules = $this->readRedirects();

        if (!$rules) {
            return 0;
        }

        // May run from another screen (Media Manager, scheduler): the comment line needs our language.
        Factory::getApplication()->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');

        $base  = '/' . trim((string) parse_url(SeoHelper::siteRoot(), PHP_URL_PATH), '/');
        $base  = rtrim($base, '/') . '/';
        $local = function (string $url) use ($base): string {
            $path = str_starts_with($url, $base) ? substr($url, \strlen($base)) : ltrim($url, '/');

            return JPATH_ROOT . '/' . rawurldecode($path);
        };
        $keep  = array_filter($rules, fn ($target, $source) => is_file($local($target)) && !is_file($local($source)), ARRAY_FILTER_USE_BOTH);
        $gone  = \count($rules) - \count($keep);

        if ($gone > 0) {
            $this->writeRedirects($keep);
        }

        return $gone;
    }

    /**
     * Current redirects in our block: old path => new path.
     */
    public function readRedirects(): array
    {
        $file    = JPATH_ROOT . '/.htaccess';
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        $rules   = [];

        if (preg_match('#' . preg_quote(self::HTACCESS_BEGIN, '#') . '(.*?)' . preg_quote(self::HTACCESS_END, '#') . '#s', $content, $m)) {
            preg_match_all('#^\s*Redirect\s+301\s+"([^"]+)"\s+"([^"]+)"\s*$#m', $m[1], $lines, PREG_SET_ORDER);

            foreach ($lines as $line) {
                $rules[$line[1]] = $line[2];
            }
        }

        return $rules;
    }

    private function redirectBlock(array $rules): string
    {
        if (!$rules) {
            return '';
        }

        $block = self::HTACCESS_BEGIN . "\n"
            . '# ' . str_replace(["\r", "\n"], ' ', Text::_('COM_COMPACTSEO_HTACCESS_COMMENT')) . "\n"
            . "<IfModule mod_alias.c>\n";

        foreach ($rules as $source => $target) {
            $block .= 'Redirect 301 "' . str_replace('"', '', $source) . '" "' . str_replace('"', '', $target) . "\"\n";
        }

        return $block . "</IfModule>\n" . self::HTACCESS_END . "\n";
    }

    /**
     * Put our block in $text: in place of an existing one, otherwise at the top.
     */
    private function placeBlock(string $text, string $block, string $begin = self::HTACCESS_BEGIN, string $end = self::HTACCESS_END): string
    {
        $pattern = '#' . preg_quote($begin, '#') . '.*?' . preg_quote($end, '#') . '\R?#s';

        if (preg_match($pattern, $text)) {
            // Replace the first block, drop any further copies.
            $first = true;

            return (string) preg_replace_callback($pattern, function () use (&$first, $block) {
                $out   = $first ? $block : '';
                $first = false;

                return $out;
            }, $text);
        }

        return $block === '' ? $text : $block . ($text !== '' ? "\n" . ltrim($text) : '');
    }

    private function writeRedirects(array $rules): void
    {
        $file  = JPATH_ROOT . '/.htaccess';
        $block = $this->redirectBlock($rules);

        // Admin Tools' .htaccess Maker rewrites the whole file: keep its settings in step,
        // so the rules come back every time it creates a new .htaccess.
        $this->updateAdminTools($block);

        $content = $this->placeBlock((string) file_get_contents($file), $block);

        if (!is_writable($file)) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_ERROR_WRITE', '.htaccess'));
        }

        $perms = fileperms($file) & 0777;

        if (file_put_contents($file . '.cs-tmp', $content) === false || !@chmod($file . '.cs-tmp', $perms) || !rename($file . '.cs-tmp', $file)) {
            @unlink($file . '.cs-tmp');
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_ERROR_WRITE', '.htaccess'));
        }
    }

    public const ALLOW_BEGIN = '# BEGIN Compact SEO - allow files';
    public const ALLOW_END   = '# END Compact SEO - allow files';

    /**
     * Make sure files in the root that search engines must be able to read (the IndexNow key file)
     * are not blocked by Admin Tools' front-end protection: a short allow block at the top of
     * .htaccess, and the file in Admin Tools' "Allow direct access to these files", so the next
     * .htaccess that Admin Tools writes allows it too. Only when Admin Tools is in use.
     * Returns true when something was changed.
     */
    public function allowFiles(array $files, array $remove = []): bool
    {
        $file = JPATH_ROOT . '/.htaccess';
        $at   = $this->adminToolsConfig();

        if ($at === null || !is_file($file) || !is_writable($file)) {
            return false;
        }

        $files = array_values(array_unique(array_filter($files, fn ($f) => preg_match('#^[A-Za-z0-9._-]+$#', $f))));
        sort($files);
        $block = '';

        if ($files) {
            Factory::getApplication()->getLanguage()->load('com_compactseo', JPATH_ADMINISTRATOR . '/components/com_compactseo');
            $block = self::ALLOW_BEGIN . "\n"
                . '# ' . str_replace(["\r", "\n"], ' ', Text::_('COM_COMPACTSEO_HTACCESS_ALLOW_COMMENT')) . "\n"
                . "<IfModule mod_rewrite.c>\nRewriteEngine On\n";

            foreach ($files as $name) {
                $block .= 'RewriteRule ^' . preg_quote($name, '') . '$ - [L]' . "\n";
            }

            $block .= "</IfModule>\n" . self::ALLOW_END . "\n";
        }

        $changed = false;

        // Admin Tools: the exceptions list and the custom rules at the top.
        $config     = $at['config'];
        $exceptions = array_values(array_filter((array) ($config['exceptionfiles'] ?? []), fn ($f) => !\in_array($f, $remove, true)));

        foreach ($files as $name) {
            if (!\in_array($name, $exceptions, true)) {
                $exceptions[] = $name;
            }
        }

        $custhead = rtrim($this->placeBlock(str_replace("\r\n", "\n", (string) ($config['custhead'] ?? '')), $block, self::ALLOW_BEGIN, self::ALLOW_END), "\n");

        if ($exceptions !== (array) ($config['exceptionfiles'] ?? []) || $custhead !== rtrim((string) ($config['custhead'] ?? ''), "\n")) {
            $config['exceptionfiles']  = $exceptions;
            $config['custhead']        = $custhead;
            $at['cparams']['htconfig'] = base64_encode((string) json_encode($config));
            $db = $this->getDatabase();
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__admintools_storage'))
                    ->set($db->quoteName('value') . ' = ' . $db->quote((string) json_encode($at['cparams'])))
                    ->where($db->quoteName('key') . ' = ' . $db->quote('cparams'))
            )->execute();
            $changed = true;
        }

        $old     = (string) file_get_contents($file);
        $content = $this->placeBlock($old, $block, self::ALLOW_BEGIN, self::ALLOW_END);

        if ($content !== $old) {
            $perms = fileperms($file) & 0777;

            if (file_put_contents($file . '.cs-tmp', $content) === false || !@chmod($file . '.cs-tmp', $perms) || !rename($file . '.cs-tmp', $file)) {
                @unlink($file . '.cs-tmp');

                return $changed;
            }

            $changed = true;
        }

        return $changed;
    }

    /**
     * Is Akeeba Admin Tools' .htaccess Maker in use? Its settings are in #__admintools_storage
     * (key "cparams", JSON) under "htconfig" as base64-encoded JSON.
     */
    public function adminToolsConfig(): ?array
    {
        $db = $this->getDatabase();

        try {
            $json = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('value'))
                    ->from($db->quoteName('#__admintools_storage'))
                    ->where($db->quoteName('key') . ' = ' . $db->quote('cparams'))
            )->loadResult();
        } catch (\Throwable $e) {
            return null;
        }

        $cparams = json_decode((string) $json, true);

        if (!\is_array($cparams) || empty($cparams['htconfig'])) {
            return null;
        }

        $config = json_decode((string) base64_decode((string) $cparams['htconfig'], true), true);

        return \is_array($config) ? ['cparams' => $cparams, 'config' => $config] : null;
    }

    /**
     * Put our block in Admin Tools' "Custom .htaccess rules at the top of the file". Returns true when done.
     */
    public function updateAdminTools(string $block): bool
    {
        $at = $this->adminToolsConfig();

        if ($at === null) {
            return false;
        }

        $custhead = $this->placeBlock(str_replace("\r\n", "\n", (string) ($at['config']['custhead'] ?? '')), $block);
        $custhead = rtrim($custhead, "\n");

        if ($custhead === rtrim((string) ($at['config']['custhead'] ?? ''), "\n")) {
            return true;
        }

        $at['config']['custhead']  = $custhead;
        $at['cparams']['htconfig'] = base64_encode((string) json_encode($at['config']));

        $db = $this->getDatabase();
        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__admintools_storage'))
                ->set($db->quoteName('value') . ' = ' . $db->quote((string) json_encode($at['cparams'])))
                ->where($db->quoteName('key') . ' = ' . $db->quote('cparams'))
        )->execute();

        return true;
    }

    /**
     * Old => new pairs: as typed, URL-encoded, and the "local-images/..." form in Joomla's media field.
     */
    private function variants(string $old, string $new): array
    {
        $encode = static fn ($p) => implode('/', array_map('rawurlencode', explode('/', $p)));
        $pairs  = [[$old, $new], [$encode($old), $encode($new)], [str_replace(' ', '%20', $old), str_replace(' ', '%20', $new)]];

        if (str_starts_with($old, 'images/')) {
            $pairs[] = ['local-images/' . substr($old, 7), 'local-images/' . substr($new, 7)];
            $pairs[] = ['local-images/' . $encode(substr($old, 7)), 'local-images/' . $encode(substr($new, 7))];
        }

        $unique = [];

        foreach ($pairs as $pair) {
            $unique[$pair[0]] = $pair;
        }

        return array_values($unique);
    }

    private function replace(string $text, array $pairs, bool &$changed): string
    {
        foreach ($pairs as [$from, $to]) {
            // Whole path only: not part of a longer name or of another folder name.
            $result = preg_replace('#(?<![\w.\-])' . preg_quote($from, '#') . '(?![\w.\-])#u', addcslashes($to, '\\$'), $text);

            if ($result !== null && $result !== $text) {
                $text    = $result;
                $changed = true;
            }
        }

        return $text;
    }

    /**
     * Replace in every string of decoded JSON, keeping objects as objects.
     */
    private function walk(mixed $data, array $pairs, bool &$changed): mixed
    {
        if (\is_string($data)) {
            return $this->replace($data, $pairs, $changed);
        }

        if (\is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->walk($value, $pairs, $changed);
            }
        } elseif (\is_object($data)) {
            foreach (get_object_vars($data) as $key => $value) {
                $data->$key = $this->walk($value, $pairs, $changed);
            }
        }

        return $data;
    }
}
