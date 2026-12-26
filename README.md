# Compact SEO for Joomla 6

Compact SEO shows the SEO basics of a Joomla site on one screen, and lets you fix them there. You do not need to open each item separately.

- **Menu items and articles:** page title, meta description, alias and H1 sit one under another for each item. Each field has a character counter, a status, an AI suggestion (Google Gemini, optional) and a save button. The H1 is also checked on the published page itself, because some templates print the article title as H2, and `<meta>` tags pasted into an article text are reported. A page that should start with its text can get an invisible H1 for screen readers and search engines, with a button below the article text.
- **Images:** checks the alt text, file name, file size and dimensions. Renaming a file also updates every reference to it and adds a 301 redirect in `.htaccess`, including Akeeba Admin Tools.
- **XML sitemap:** `sitemap.xml` in the root of the site, updated automatically after you save and through a scheduled task.
- **IndexNow:** optionally tells Bing and other IndexNow search engines straight away which pages were added, changed or removed (key file in the root, sent after saving).
- **SEO import:** takes over titles, descriptions and redirects from RSSEO and Route 66.
- **On the website:** can also be used through a menu item, for user groups that have the "Use on the website" permission.

The user interface is in Dutch and English.

## Installing

1. Download `pkg_compactseo-<version>.zip` from [Releases](../../releases).
2. In Joomla, go to **System › Install › Extensions** and upload the zip.
3. Open **Components › Compact SEO**.

The package contains the component, the plugin *System - Compact SEO* and the plugin *Task - Compact SEO*.

Requirements: Joomla 5 or 6 and PHP 8.1 or later.

## Making a release

You do not have to build the zip yourself.

1. On GitHub, go to **Releases › Draft a new release**.
2. Under **Choose a tag**, type a new tag, for example `v0.2.0`, and choose *Create new tag on publish*.
3. Enter a title and, if you like, a description of the changes. Then click **Publish release**.
4. GitHub Actions builds `pkg_compactseo-0.2.0.zip` and attaches it to the release. This takes about half a minute. You can follow it under the **Actions** tab.

The version number comes from the tag (`v0.2.0` and `0.2.0` both work). It is written into every manifest automatically, together with the date. You do not need to change version numbers in the source by hand.

To make a test build without a release, go to **Actions › Build release package › Run workflow** and enter a version. The zip then appears as a download on that run.

### Building locally

```bash
./build.sh 0.2.0      # gives dist/pkg_compactseo-0.2.0.zip
```

The script needs `bash` and `zip`.

## Layout

```
com_compactseo/           component (administrator, site, media, help pages, language files)
plg_system_compactseo/    rebuilds the sitemap after saving, reports changes to IndexNow, tidies image redirects
plg_task_compactseo/      scheduled task "Compact SEO: update sitemap"
plg_quickicon_compactseo/ "SEO up to date / not up to date" in the dashboard's Notifications
pkg_compactseo.xml        package manifest
pkg_script.php            package installation script
build.sh                  builds the installation package
.github/workflows/        release workflow
```

## Licence

GNU General Public License version 2 or later. See [LICENSE](LICENSE).

© 2026 Wouter (Woody F4u)
