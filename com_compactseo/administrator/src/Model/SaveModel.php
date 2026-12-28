<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Model;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SaveGuard;
use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Saves one field at a time through Joomla's own models (com_content / com_menus),
 * so ACL, validation, content plugins, versioning and the action log all still apply.
 */
class SaveModel extends BaseDatabaseModel
{
    /**
     * Save a field of a menu item.
     *
     * @param   int     $id     Menu item id
     * @param   string  $field  page_title | meta_description | alias | h1
     * @param   string  $value  New value
     * @param   array   $extra  For h1: ['show' => '' | '0' | '1' | 'hidden'], hidden = invisible H1
     */
    public function saveMenuItem(int $id, string $field, string $value, array $extra = []): array
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_menus', JPATH_ADMINISTRATOR);

        /** @var \Joomla\Component\Menus\Administrator\Model\ItemModel $model */
        $model = $app->bootComponent('com_menus')->getMVCFactory()
            ->createModel('Item', 'Administrator', ['ignore_request' => true]);

        // A menu item of the website. Without this Joomla cannot find the settings of the page type
        // (such as "Show Title") and drops their stored values when saving.
        $model->setState('item.client_id', 0);

        $item = $model->getItem($id);

        if (!$item || (int) $item->id !== $id || (int) $item->client_id !== 0) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
        }

        $menuTypeId = $this->getMenuTypeId((string) $item->menutype);

        if (!$app->getIdentity()->authorise('core.edit', 'com_menus.menu.' . $menuTypeId)) {
            throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'));
        }

        $this->checkNotCheckedOut('#__menu', $id);

        $data = $this->itemToArray($item);

        // The item model wants the request part of the link as an array.
        $data['request'] = $item->request ?? [];

        switch ($field) {
            case 'page_title':
                $data['params']['page_title'] = trim($value);
                break;

            case 'meta_description':
                $data['params']['menu-meta_description'] = $this->cleanDescription($value);
                break;

            case 'alias':
                $data['alias'] = trim($value);
                break;

            case 'h1':
                $show   = (string) ($extra['show'] ?? '');
                $hidden = $show === 'hidden';
                $was    = $this->headingModel()->isHidden('menu', $id);

                $data['params']['show_page_heading'] = $hidden ? '0' : (\in_array($show, ['', '0', '1'], true) ? $show : '');
                $data['params']['page_heading']      = trim($value);

                // An invisible H1 replaces the visible article title; switched off, the title follows the general setting again.
                parse_str((string) parse_url((string) $item->link, PHP_URL_QUERY), $link);

                if (($link['option'] ?? '') === 'com_content' && ($link['view'] ?? '') === 'article' && $hidden !== $was) {
                    $data['params']['show_title'] = $hidden ? '0' : '';
                }

                $this->validateAndSave($model, $data, 'com_menus', '#__menu', $id, ['params.show_page_heading', 'params.page_heading', 'params.show_title']);

                return ['id' => $id, 'ignored' => $this->headingModel()->setHidden('menu', $id, $hidden)];

            default:
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        $this->validateAndSave($model, $data, 'com_menus', '#__menu', $id, ['page_title' => ['params.page_title'], 'meta_description' => ['params.menu-meta_description'], 'alias' => ['alias', 'path']][$field] ?? []);

        return ['id' => $id];
    }

    /**
     * Save a field of an article.
     *
     * @param   string  $field  page_title | meta_description | alias | title
     * @param   array   $extra  For title: ['show' => '' | '0' | '1' | 'hidden'], hidden = invisible H1
     */
    public function saveArticle(int $id, string $field, string $value, array $extra = []): array
    {
        [$model, $data] = $this->loadArticle($id);

        switch ($field) {
            case 'page_title':
                $data['attribs']['article_page_title'] = trim($value);
                break;

            case 'meta_description':
                $data['metadesc'] = $this->cleanDescription($value);
                break;

            case 'alias':
                $data['alias'] = trim($value);
                break;

            case 'title':
                if (trim($value) === '') {
                    throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_TITLE_EMPTY'));
                }

                $data['title'] = trim($value);

                if (!isset($extra['show'])) {
                    break;
                }

                $show   = (string) $extra['show'];
                $hidden = $show === 'hidden';

                $data['attribs']['show_title'] = $hidden ? '0' : (\in_array($show, ['', '0', '1'], true) ? $show : '');
                $this->validateAndSave($model, $data, 'com_content', '#__content', $id, ['title', 'attribs.show_title']);

                return ['id' => $id, 'ignored' => $this->headingModel()->setHidden('article', $id, $hidden)];

            default:
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        $this->validateAndSave($model, $data, 'com_content', '#__content', $id, ['page_title' => ['attribs.article_page_title'], 'meta_description' => ['metadesc'], 'alias' => ['alias'], 'title' => ['title']][$field] ?? []);

        return ['id' => $id];
    }

    /**
     * Save the alt text of an image used in an article.
     *
     * @param   string  $location    intro | full | inline
     * @param   int     $index       For inline: position of the <img> tag in the article text
     * @param   string  $src         The src the user saw, to make sure the text did not change meanwhile
     * @param   bool    $decorative  Mark as decorative (empty alt on purpose)
     */
    public function saveImageAlt(int $id, string $location, int $index, string $src, string $value, bool $decorative): array
    {
        [$model, $data] = $this->loadArticle($id);

        $value = trim(preg_replace('/\s+/u', ' ', $value));

        if ($decorative) {
            $value = '';
        }

        if ($location === 'intro' || $location === 'full') {
            $key = $location === 'intro' ? 'image_intro' : 'image_fulltext';

            if ((string) ($data['images'][$key] ?? '') !== $src) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_CHANGED'));
            }

            $data['images'][$key . '_alt']       = $value;
            $data['images'][$key . '_alt_empty'] = $decorative ? 1 : 0;
        } elseif ($location === 'inline') {
            $text = (string) $data['articletext'];
            $n    = -1;
            $done = false;

            $text = preg_replace_callback('#<img\b[^>]*>#i', function ($m) use (&$n, &$done, $index, $src, $value, $decorative) {
                $n++;

                if ($n !== $index) {
                    return $m[0];
                }

                $tag = $m[0];
                if (SeoHelper::getAttribute($tag, 'src') !== $src) {
                    return $tag;
                }

                $done    = true;
                $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if (preg_match('#\salt\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag)) {
                    $tag = preg_replace('#(\s)alt\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '$1alt="' . addcslashes($escaped, '\\$') . '"', $tag, 1);
                } elseif (preg_match('#\salt(?=[\s/>])#i', $tag)) {
                    $tag = preg_replace('#(\s)alt(?=[\s/>])#i', '$1alt="' . addcslashes($escaped, '\\$') . '"', $tag, 1);
                } else {
                    $tag = preg_replace('#^<img\b#i', '<img alt="' . addcslashes($escaped, '\\$') . '"', $tag, 1);
                }

                if ($decorative && !preg_match('#\srole\s*=#i', $tag)) {
                    $tag = preg_replace('#^<img\b#i', '<img role="presentation"', $tag, 1);
                } elseif (!$decorative) {
                    $tag = preg_replace('#\srole\s*=\s*("presentation"|\'presentation\'|presentation)#i', '', $tag, 1);
                }

                return $tag;
            }, $text);

            if (!$done) {
                throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_CHANGED'));
            }

            $data['articletext'] = $text;
        } else {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_UNKNOWN_FIELD'));
        }

        $this->validateAndSave($model, $data, 'com_content', '#__content', $id, ['introtext', 'fulltext', 'images']);

        return ['id' => $id];
    }

    /**
     * Save a new article text (Clean up in Compact SEO), the same way as the alt texts: through the
     * com_content model, so permissions, check-out, validation and version history apply.
     */
    public function saveArticleText(int $id, string $html): void
    {
        [$model, $data] = $this->loadArticle($id);

        $data['articletext'] = $html;

        $this->validateAndSave($model, $data, 'com_content', '#__content', $id, ['introtext', 'fulltext']);
    }

    /**
     * Load an article through the com_content model and check the edit permission.
     *
     * @return  array  [model, data]
     */
    private function headingModel(): HeadingModel
    {
        return Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Heading', 'Administrator', ['ignore_request' => true]);
    }

    private function loadArticle(int $id): array
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_content', JPATH_ADMINISTRATOR);

        /** @var \Joomla\Component\Content\Administrator\Model\ArticleModel $model */
        $model = $app->bootComponent('com_content')->getMVCFactory()
            ->createModel('Article', 'Administrator', ['ignore_request' => true]);

        $item = $model->getItem($id);

        if (!$item || (int) $item->id !== $id) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_NOT_FOUND'));
        }

        $user    = $app->getIdentity();
        $canEdit = $user->authorise('core.edit', 'com_content.article.' . $id)
            || ($user->authorise('core.edit.own', 'com_content.article.' . $id) && (int) $item->created_by === (int) $user->id);

        if (!$canEdit) {
            throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'));
        }

        $this->checkNotCheckedOut('#__content', $id);

        $data = $this->itemToArray($item);

        // Keep the existing tags: the model expects an array of tag ids.
        if (isset($item->tags) && \is_object($item->tags)) {
            $tagIds       = (string) ($item->tags->tags ?? '');
            $data['tags'] = $tagIds === '' ? [] : explode(',', $tagIds);
        }

        // An author account that no longer exists would fail validation of the user fields:
        // leave those fields out, so they keep their stored value.
        foreach (['created_by', 'modified_by'] as $key) {
            if (!empty($data[$key]) && !$this->userExists((int) $data[$key])) {
                unset($data[$key]);
            }
        }

        // Do not run a workflow transition. The text is saved through "articletext" only:
        // stale introtext/fulltext keys would overwrite it again in the table's bind().
        unset($data['transition'], $data['introtext'], $data['fulltext']);

        return [$model, $data];
    }

    /**
     * Run the same form validation as the normal edit screen, then save.
     */
    private function validateAndSave(AdminModel $model, array $data, string $component, string $table, int $id, array $allowed): void
    {
        // The model loads its form from JPATH_COMPONENT, which is Compact SEO here: add the real paths.
        Form::addFormPath(JPATH_ADMINISTRATOR . '/components/' . $component . '/forms');
        Form::addFormPath(JPATH_ADMINISTRATOR . '/components/' . $component . '/models/forms');
        Form::addFieldPath(JPATH_ADMINISTRATOR . '/components/' . $component . '/models/fields');

        $form = $model->getForm($data, false);

        if (!$form) {
            throw new \RuntimeException($model->getError() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }

        $data   = $this->prepareDates($form, $data);
        $hidden = $this->extractHiddenFields($form, $data);
        $valid  = $model->validate($form, $data);

        if ($valid === false) {
            $messages = [];

            foreach ($model->getErrors() as $error) {
                $messages[] = $error instanceof \Exception ? $error->getMessage() : (string) $error;
            }

            throw new \RuntimeException(implode(' ', $messages) ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }

        // Fields the form does not know must survive validation (e.g. the menu item request).
        foreach (['request', 'tags'] as $key) {
            if (isset($data[$key]) && !isset($valid[$key])) {
                $valid[$key] = $data[$key];
            }
        }

        // Put the stored values of the hidden fields back, so saving one field changes nothing else.
        foreach ($hidden as [$path, $value]) {
            $valid = $this->setPath($valid, $path, $value);
        }

        // Joomla always saves the whole item. Make sure that only the chosen field really changed.
        $guard  = new SaveGuard($this->getDatabase(), $table, $id);
        $saved  = $model->save($valid);
        $undone = $guard->restore($allowed);

        if (!$saved) {
            throw new \RuntimeException($model->getError() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }

        if ($undone) {
            throw new \RuntimeException(Text::sprintf('COM_COMPACTSEO_ERROR_OTHER_CHANGES', implode(', ', $undone)));
        }
    }

    /**
     * Take the values of fields that Joomla does not show out of the data, and return them.
     *
     * A field can hide itself, e.g. attribs.show_vote when the plugin "Content - Vote" is disabled.
     * The edit screen does not post such a field, and validation rejects the whole item when a value
     * for it is present ("Invalid field: attribs.show_vote"), also when it is only an old stored value.
     *
     * @return  array  List of [path, value], path being e.g. ['attribs', 'show_vote']
     */
    private function extractHiddenFields(Form $form, array &$data): array
    {
        $hidden = [];

        // The same fields that Form::validate() walks through: not the ones inside a subform.
        foreach ($form->getXml()->xpath('//field[not(ancestor::field/form/*)]') ?: [] as $element) {
            $name   = (string) $element['name'];
            $groups = array_map('strval', $element->xpath('ancestor::fields[@name]/@name') ?: []);

            // Find the array that holds the value.
            $target = &$data;

            foreach ($groups as $group) {
                if (!\is_array($target) || !isset($target[$group])) {
                    unset($target);
                    continue 2;
                }

                $target = &$target[$group];
            }

            if (\is_array($target) && \array_key_exists($name, $target)
                && $form->getField($name, implode('.', $groups)) === false) {
                $hidden[] = [[...$groups, $name], $target[$name]];
                unset($target[$name]);
            }

            unset($target);
        }

        return $hidden;
    }

    private function setPath(array $data, array $path, mixed $value): array
    {
        $target = &$data;

        foreach ($path as $key) {
            if (!\is_array($target)) {
                return $data;
            }

            $target = &$target[$key];

            // A missing group is created on the way.
            $target ??= [];
        }

        $target = $value;

        return $data;
    }

    /**
     * Give date fields the form the edit screen would post.
     *
     * getItem() returns dates as UTC in SQL format. The edit form shows them in the user's
     * time zone and in the date format of the admin language (e.g. d-m-Y H:i:s in Dutch), and
     * converts them back when saving. Passing the raw UTC value would fail validation
     * ("Invalid field: Created Date") or shift the time by the time zone offset.
     */
    private function prepareDates(Form $form, array $data): array
    {
        $app  = Factory::getApplication();
        $null = $this->getDatabase()->getNullDate();

        foreach ($form->getXml()->xpath('//field[@type="calendar"]') ?: [] as $element) {
            $name  = (string) $element['name'];
            $names = [];

            // The group is the chain of <fields name="..."> around the field, e.g. "attribs".
            foreach ($element->xpath('ancestor::fields[@name]') ?: [] as $fields) {
                $names[] = (string) $fields['name'];
            }

            $group = implode('.', $names);

            if ($group === '') {
                if (!\array_key_exists($name, $data)) {
                    continue;
                }
                $value = $data[$name];
            } else {
                if (\count($names) > 1 || !isset($data[$group]) || !\is_array($data[$group]) || !\array_key_exists($name, $data[$group])) {
                    continue;
                }
                $value = $data[$group][$name];
            }

            // Fields the user may not change (e.g. publishing dates without "Edit State") are
            // filtered out by Joomla: leave them out, Joomla keeps the stored value.
            if (strtolower((string) $form->getFieldAttribute($name, 'filter', '', $group)) === 'unset') {
                if ($group === '') {
                    unset($data[$name]);
                } else {
                    unset($data[$group][$name]);
                }
                continue;
            }

            if (\is_string($value) || $value === null) {
                $data = $this->setValue($data, $group, $name, $this->formDate($form, $group, $name, (string) $value, $app, $null));
            }
        }

        return $data;
    }

    private function formDate(Form $form, string $group, string $name, string $value, $app, ?string $null): string
    {
        // Empty and "zero" dates (old sites: 0000-00-00 00:00:00) are posted as empty.
        if ($value === '' || (int) $value <= 0 || $value === $null) {
            return '';
        }

        try {
            $date = Factory::getDate($value, 'UTC');
        } catch (\Throwable $e) {
            return '';
        }

        $filter = strtoupper((string) $form->getFieldAttribute($name, 'filter', '', $group));

        if ($filter === 'USER_UTC') {
            $date->setTimezone($app->getIdentity()->getTimezone());
        } elseif ($filter === 'SERVER_UTC') {
            $date->setTimezone(new \DateTimeZone($app->get('offset', 'UTC')));
        }

        $local    = $date->format('Y-m-d H:i:s', true, false);
        $format   = (string) $form->getFieldAttribute($name, 'filterformat', '', $group);
        $showtime = \in_array(strtolower((string) $form->getFieldAttribute($name, 'showtime', 'false', $group)), ['true', '1'], true);

        if ($format === '' && \in_array(strtolower((string) $form->getFieldAttribute($name, 'translateformat', 'false', $group)), ['true', '1'], true)) {
            $format = Text::_($showtime ? 'DATE_FORMAT_FILTER_DATETIME' : 'DATE_FORMAT_FILTER_DATE');
        }

        if ($format === '') {
            return $local;
        }

        $parsed = \DateTime::createFromFormat('Y-m-d H:i:s', $local);

        return $parsed ? $parsed->format($format) : $local;
    }

    private function setValue(array $data, string $group, string $name, string $value): array
    {
        if ($group === '') {
            $data[$name] = $value;
        } else {
            $data[$group][$name] = $value;
        }

        return $data;
    }

    /**
     * Convert an item from getItem() to the array the edit form would post.
     */
    private function itemToArray(object $item): array
    {
        $data = [];

        foreach (get_object_vars($item) as $key => $value) {
            if ($value instanceof Registry) {
                $value = $value->toArray();
            } elseif (\is_object($value)) {
                continue;
            }

            $data[$key] = $value;
        }

        foreach (['params', 'attribs', 'metadata', 'images', 'urls'] as $key) {
            if (isset($data[$key]) && \is_string($data[$key])) {
                $data[$key] = (new Registry($data[$key]))->toArray();
            }
        }

        return $data;
    }

    private function checkNotCheckedOut(string $table, int $id): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('checked_out'))
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = ' . $id);

        $checkedOut = (int) $db->setQuery($query)->loadResult();
        $userId     = (int) Factory::getApplication()->getIdentity()->id;

        if ($checkedOut && $checkedOut !== $userId) {
            throw new \RuntimeException(Text::_('COM_COMPACTSEO_ERROR_CHECKED_OUT'));
        }
    }

    private function userExists(int $userId): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__users'))
            ->where($db->quoteName('id') . ' = ' . $userId);

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    private function getMenuTypeId(string $menutype): int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__menu_types'))
            ->where($db->quoteName('menutype') . ' = ' . $db->quote($menutype));

        return (int) $db->setQuery($query)->loadResult();
    }

    private function cleanDescription(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($value)));
    }
}
