# Using Mothball Inactive Plugins

## What it does

Mothball Inactive Plugins moves inactive plugins out of `wp-content/plugins` into an archive folder in `wp-content`, as one zip file per plugin. The folder is named `mothball-archive-` and 12 random letters and digits, chosen when it is first needed, so the address of a zip cannot be guessed. It does just two things:

- **Archive** = compress and move. The plugin's folder (or single file) is compressed into a zip in the archive folder, the zip is checked, and only then is the plugin removed from `wp-content/plugins`.
- **Unarchive** = uncompress and move. The zip is uncompressed by WordPress's own plugin installer, the plugin moved back into `wp-content/plugins` (inactive), and only then is the zip removed.

**Everything happens on the server.** Both operations work on the web server's own files, inside `wp-content`. Nothing is downloaded to your browser or uploaded from it, archived zips never leave the server, and archiving and unarchiving make no network connections. The only network use is for updates (see [Updates](#updates)).

While archived, a plugin:

- is not loaded, scanned or listed by WordPress as installed, and has no PHP files on disk that a web request could run;
- is still shown on the Plugins screen, marked **Archived**;
- still gets updates.

An archived plugin is treated as installed and inactive; only where (and how) it is stored differs.

## The Plugins screen

- **Archived** view: just the archived plugins.
- **All** (and search results): installed and archived plugins together. Archived rows are marked **Archived** and have no auto-update toggle.
- Inactive plugins have an **Archive** action. Active plugins (on multisite: network-active on any network, or active on any site of any network), Must-Use plugins, drop-ins, Mothball Inactive Plugins itself and plugins that are symbolic links are not offered it.
- An inactive plugin whose folder also holds another plugin, or that another installed plugin requires, is marked **Non-archivable** instead (plain text, not a link). See [Plugins sharing a folder](#plugins-sharing-a-folder) and [Required plugins](#required-plugins).
- An archived plugin's only action is **Unarchive**: it is put back in the plugins folder, inactive, by WordPress's own plugin installer (as if its zip had been uploaded on **Plugins → Add New**). Activate or delete it from there as usual. A single-file plugin (such as `hello.php`) comes back in a folder of its own (`hello/hello.php`), as WordPress's installer always does with a single file; it works the same, but settings WordPress keeps by the plugin's file name, such as whether it auto-updates, don't carry over.
- Bulk actions **Archive** and **Unarchive**. In the Archived view, Unarchive is the only bulk action. WordPress's own bulk actions (Activate, Delete, ...) skip archived plugins.
- Archived rows show when the plugin was archived and how long ago ("Archived on 12 March 2026 (3 months ago)"). Updating an archived plugin keeps the date it was first archived; a zip copied into the archive folder by hand is dated by its file time.
- If file changes are disabled on the site (`DISALLOW_FILE_MODS`), or WordPress can't write to `wp-content` directly, archived plugins are still listed but no Archive, Unarchive or Update now is offered, and the screen says why.

On multisite all of this is in **Network Admin → Plugins**; sub-site Plugins screens don't show archived plugins. On an installation with several networks, every network shares one plugins folder, so they also share one archive: its folder name, the list of archived plugins, their updates and the log are kept on the main network, and each Network Admin shows the same archived plugins.

## Safety

- A plugin is zipped to a temporary file, the zip is checked (it opens, holds every file, and its main file is the plugin), and only then is the plugin removed from the plugins folder.
- Before anything is written, WordPress must be allowed to remove the plugin from the plugins folder. If it isn't (a plugin copied to the server by another user, for example), nothing is archived and the message names the folder in the way: correct its owner or permissions.
- Unarchive never overwrites: if the plugins folder already holds a folder (or file) of the same name, it stops and the zip is kept.
- Zips copied into, or removed from, the archive folder by hand are picked up. A zip holding files outside its plugin folder, or no plugin, is ignored.
- Mothball Inactive Plugins never deletes a plugin without archiving it first. Its files in the plugins folder are only removed once the zip is checked.
- Nothing is archived unless the archive folder's `index.php`, `.htaccess` and `web.config` are in place (they are written when missing). Unarchiving is still possible without them.
- A folder holding more than one plugin is never archived (see below), so archiving one plugin can never remove another.

### Plugins sharing a folder

WordPress treats every PHP file with a `Plugin Name:` header at the top of a plugin's folder as a plugin, so one folder can hold several, for example `my-tools/export.php` and `my-tools/import.php`, each listed on the Plugins screen and activated separately.

Archiving works on a whole folder: it is zipped and then removed from the plugins folder. For a shared folder that would remove the other plugins as well, disabling any that are active and, even if they are all inactive, hiding them while archived (an archived zip is listed as one plugin). So Mothball Inactive Plugins doesn't archive such a folder:

- each inactive plugin in it is marked **Non-archivable** on the Plugins screen instead of having an **Archive** action. The plugin's details line (with its version and author) gives the reason and names the other plugins in the folder. An active one shows neither, as for any active plugin;
- bulk **Archive** skips them, with the same reason in the notice and the archive log.

To archive such plugins, move each into a folder of its own first (deactivate it, then move its file and anything it needs), or archive none of them.

### Required plugins

A plugin can name the plugins it needs in its `Requires Plugins` header (WordPress 6.5 and later). WordPress then doesn't offer **Delete** for a plugin that another installed plugin requires, and archiving removes a plugin's files just as deleting does. So an inactive plugin that another installed plugin requires is marked **Non-archivable**; its details line names the plugins that need it, and bulk **Archive** skips it with the same reason.

Archived plugins are not installed, so they don't count: archive the plugin that needs it first, and the required one can then be archived too. The slugs are read as WordPress reads them, including its `wp_plugin_dependencies_slug` filter.

## Updates

Mothball Inactive Plugins checks the archived plugins at the same times WordPress checks installed ones: twice a day (WordPress's scheduled check), when the Plugins screen is opened and the last check is over 12 hours old, and when **Dashboard → Updates** is opened and the last check is over a minute old. Archiving a plugin, or a version change in the archive, makes the next of these check at once. WordPress's own update data is never changed.

- plugins from WordPress.org are checked with WordPress.org's update service (`api.wordpress.org/plugins/update-check/1.1/`), sending the archived plugins' header details, the language of the admin screen and a user agent with the WordPress version and site address, as WordPress's own check does;
- a plugin whose `Update URI` header names another host is not checked, and a plugin that updates itself (its updater is in its own code) can't report updates while archived: unarchive either to update it.

If WordPress.org can't be reached, or its answer can't be read, the updates already found are kept, and the check is tried again after an hour (after a minute when **Dashboard → Updates** is opened).

Updates found are counted in the admin menu's Updates totals, and shown under the archived plugin's row on the Plugins screen. **Dashboard → Updates** lists them in their own **Archived plugins** section, below WordPress's own lists: WordPress's Plugins list there only shows plugins in the plugins folder, so without it the count would point at nothing to update. Each has an **Update now** button and the section links to the Archived view. **Update now** is unarchive, update, archive in one step:

1. the new version's zip is downloaded from WordPress.org (only a package on `https://downloads.wordpress.org/` is accepted) and installed into the plugins folder with WordPress's plugin installer (it is never activated; the old version isn't unzipped first, as the update would replace it anyway),
2. it is archived straight away, replacing the old zip.

If the update fails, the old zip is kept and nothing is left in the plugins folder. If the plugins folder already holds a folder of the same name, nothing is installed. If archiving the new version fails, it is left, inactive, in the plugins folder and the message says so.

Archiving or unarchiving a plugin clears WordPress's own plugin update data (as installing a plugin does), so WordPress checks again: an archived plugin drops out of its updates, and an unarchived one is checked as usual.

### Plugins closed on WordPress.org

WordPress.org closes plugins that have a security problem, or that are withdrawn for another reason. A closed plugin gets no updates, which looks the same as being up to date. Mothball Inactive Plugins warns about closed plugins, archived and installed (active or not).

- WordPress.org's answer to an update check mentions every plugin it has. For archived plugins that is Mothball Inactive Plugins' own check; for installed ones, the answer WordPress has saved from its check, which is only read. Plugins an answer does not mention are looked up in its plugin directory (`api.wordpress.org/plugins/info/1.2/`), sending the plugin's folder name (or file name, for a single-file plugin). Plugins with another host in their `Update URI` are not looked up.
- Each is looked up at most once a day, up to five when a screen is opened and 20 in the scheduled check; any others follow the next time. A failed lookup changes nothing, never reports a plugin as closed, and is tried again after an hour.
- A closed plugin has a warning under its row on the Plugins screen, with the date and the reason if WordPress.org gives them, and a link to its page there. The warning is red for a security issue.
- WordPress.org keeps most reasons, security issues included, to itself for the first 60 days, and has none on record for some old closures. The warning then says that it could be a security issue.
- If the closed plugin's name differs from the archived plugin's, the warning says it may be a different plugin with the same folder name, and Site Health leaves it out. It can still be archived.
- An installed plugin that is closed is not archived. It is marked **Non-archivable**, with the reason in its details line, and bulk **Archive** skips it. The archive is for plugins worth keeping up to date; replace a closed one, or delete it if it is not needed.
- The warning goes when WordPress.org opens the plugin again.

A plugin that was archived before it was closed stays archived, and nothing is done to it. It can still be unarchived, but not archived again while it is closed; to remove it, unarchive it and then delete it.

## Archive log

**Plugins → Archive log** (in **Network Admin → Plugins** on multisite) lists, newest first, 50 to a page:

- plugins archived, unarchived and updated (with the old and new version), with the user and time;
- actions that failed, with the reason;
- zips added to or removed from the archive folder by hand (logged the next time the folder is read, with "WordPress" as the user when no one is logged in).

The newest 500 entries are kept, in the option `mothball_inactive_plugins_log` (on multisite, a network option of the main network). **Download as CSV** saves them all (UTF-8, times in UTC); **Clear the log** either deletes all entries or keeps only the latest 100, whichever is chosen next to it; one must be chosen, and it can't be undone. It needs the `activate_plugins` capability, so it stays visible when file changes are disabled.

## Requirements

- PHP zip extension.
- Direct write access to `wp-content` (WordPress doesn't ask for FTP credentials). Otherwise the Plugins screen shows why archiving is unavailable.

## The archive folder

The folder is created on first use, with an empty `index.php`, an `.htaccess` that refuses all requests (Apache and LiteSpeed) and a `web.config` that does the same on IIS (request filtering, which IIS has built in). If any of them can't be written, nothing is archived. A small `access-check.txt` is written for the Site Health test. Its random name is kept in the option `mothball_inactive_plugins_folder` (on multisite, a network option of the main network).

### nginx

nginx ignores `.htaccess`. The random folder name keeps the zips' addresses from being guessed, but deny the folder in the server configuration as well:

```nginx
location ^~ /wp-content/mothball-archive- {
    deny all;
}
```

Change the path if the folder name is changed.

### Site Health

**Tools → Site Health** includes the test "Archived plugins cannot be downloaded". The site asks its own web server (a `HEAD` request to its own address) for `access-check.txt` in the archive folder:

- refused (403, 404 and the like): good;
- served: critical, since the zips can be downloaded too. Add the nginx rule above, or check that `.htaccess` / `web.config` files are honoured;
- the request fails: reported as not checked (some hosts block a site's requests to itself).

Before anything is archived there is no folder, and nothing to check.

A second test, "Archived plugins closed on WordPress.org", lists the archived ones that are closed (see [Plugins closed on WordPress.org](#plugins-closed-on-wordpressorg)). It makes no request. Closed plugins are reported as recommended, not critical, since an archived plugin has no code on disk that could run.

### Changing the folder name

Set the option `mothball_inactive_plugins_folder` (on multisite, the main network's network option), or use the `mothball_inactive_plugins_folder` filter. The name is a single folder inside `wp-content`; anything else falls back to the random name in the option. A name of your own is only as hard to guess as you make it. Move existing zips to the new folder yourself.

## Uninstalling

Mothball Inactive Plugins can be deactivated and deleted like any plugin; it never refuses. While plugins are archived, its own row on the Plugins screen says how many there are and what deactivating or deleting it means for them, so the choice is an informed one.

- **Deactivated or deleted with plugins archived**: the archived plugins stay as zips in the archive folder, but nothing lists them. Deleting keeps all of Mothball Inactive Plugins' data too (`mothball_inactive_plugins_plugins`, `mothball_inactive_plugins_updates`, `mothball_inactive_plugins_log`), so reactivating or reinstalling it lists them again exactly as before. Unarchive any you want back in the plugins folder first.
- **Deleted with nothing archived**: its cached data and its log (the three options above) are removed.

The archive folder and the `mothball_inactive_plugins_folder` option are always kept, so a reinstall finds the same folder.
