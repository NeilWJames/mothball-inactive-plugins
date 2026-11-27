=== Mothball Inactive Plugins ===

Contributors: nwjames
Tags: plugins, archive, inactive plugins, security, site health
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Keep inactive plugins out of the plugins folder: archive them as zip files, put them back when they are needed, and keep them updated meanwhile.

== Description ==

Every plugin in the plugins folder is code a web request can reach, active or not, and Site Health recommends removing inactive plugins for that reason. But some inactive plugins are worth keeping: one used a few times a year, a tool kept for emergencies, or one waiting to be tried.

Mothball Inactive Plugins moves those plugins out of the plugins folder into an archive folder in `wp-content` (named `plugins-archive-` and random letters and digits, so its address cannot be guessed), each stored as a zip file. There is no PHP from them on disk to run, but they are still listed and still updated.

It does just two things, both on your own server:

* **Archive** compresses the plugin's folder into a zip and moves it into the archive folder; the plugin is then removed from the plugins folder.
* **Unarchive** uncompresses the zip and moves the plugin back into the plugins folder; the zip is then removed.

Everything happens on the web server, inside `wp-content`. Nothing is downloaded to your browser or uploaded from it, archived zips never leave the server, and archiving and unarchiving send nothing anywhere. The only connections Mothball Inactive Plugins makes are for updates to archived plugins, described under External services, and a Site Health check that asks your own web server for one small file in the archive folder.

* The Plugins screen lists archived plugins alongside installed ones, marked **Archived**, and in their own **Archived** view.
* An inactive plugin gets an **Archive** action. Active plugins must be deactivated first (on multisite, on every site where they are active).
* An archived plugin's only action is **Unarchive**, which puts it back in the plugins folder, inactive. From there it can be activated, or deleted, as usual.
* Archive and Unarchive are also bulk actions.
* Updates for archived plugins are checked at the same times WordPress checks its own, and are counted with them. **Update now** installs the new version and archives it again in place of the old one; it is never activated on the way.
* Each archived plugin shows when it was archived and how long it has been in the archive.
* **Plugins → Archive log** lists who archived, unarchived or updated which plugin and when (old and new version for updates), failures with their reasons, and zips added to or removed from the archive folder by hand. The newest 500 entries are kept; the log can be downloaded as CSV or cleared.
* A **Site Health** test checks that the archive folder cannot be read from the web, which catches a server that ignores the folder's protection (nginx, for example).

Mothball Inactive Plugins never deletes a plugin without archiving it first, and never overwrites one: a plugin's files are only removed from the plugins folder once its zip is complete and checked, and Unarchive refuses if a plugin of the same name is already there. Nothing is archived unless the archive folder's protection (`index.php`, `.htaccess` for Apache and LiteSpeed, `web.config` for IIS) is in place. If file changes are disabled on the site (`DISALLOW_FILE_MODS`), archived plugins are still listed but no actions are offered.

On multisite, plugins belong to the network, so archived plugins are managed in Network Admin.

= External services =

To find updates for archived plugins, Mothball Inactive Plugins uses the WordPress.org plugin update service, exactly as WordPress itself does for installed plugins:

* **When:** at the same times WordPress checks for plugin updates (twice a day, and when the Plugins or Updates screen is opened); a change in the archived plugins makes the next of these checks run straight away.
* **What is sent:** to `https://api.wordpress.org/plugins/update-check/1.1/`, the archived plugins' header details (name, version, folder and file name, and the other plugin header fields), the language of the admin screen, and a user agent with the WordPress version and site address, as in WordPress's own check.
* **Update now** downloads the new version's zip from WordPress.org (`downloads.wordpress.org`) with WordPress's own installer. Nothing is downloaded from anywhere else.

WordPress.org's [privacy policy](https://wordpress.org/about/privacy/) applies to these requests. Plugins whose `Update URI` header names another host are not sent anywhere, and get no updates while archived.

The Site Health test (Tools → Site Health) requests one file in the archive folder from your own site's address, to check the web server refuses it. Nothing is sent to anyone else.

For more information see the [Mothball Inactive Plugins documentation](https://github.com/NeilWJames/mothball-inactive-plugins/blob/main/docs/usage.md).

== Installation ==

1. Install and activate Mothball Inactive Plugins as usual.
2. Go to **Plugins**. Inactive plugins now have an **Archive** action.

Requirements:

* The PHP zip extension.
* WordPress must be able to write to the `wp-content` folder directly (no FTP credentials needed). If it can't, the Plugins screen says so and the actions are not offered.

= nginx =

The archive folder gets an `.htaccess` file (and a `web.config` for IIS) that stops its zips being downloaded, and a random name so its address cannot be guessed. nginx ignores both files, so on nginx also add this to the site's server block and reload nginx:

`location ^~ /wp-content/plugins-archive- { deny all; }`

Tools → Site Health then shows whether the folder is protected.

== Frequently Asked Questions ==

= Does anything leave my server? =

No. Archiving compresses a plugin and moves it into the archive folder; unarchiving uncompresses it and moves it back. Both are file operations on the server itself. Nothing is downloaded to or uploaded from your computer. The only network use is the update check with WordPress.org, for **Update now** the download of the new version from WordPress.org (see External services), and the Site Health check's request to your own site.

= Where are archived plugins kept? =

In a folder in `wp-content` named `plugins-archive-` and 12 random letters and digits (chosen when it is first needed), one zip per plugin, named after the plugin's folder (for example `hello-dolly.zip`). The folder name can be changed with the `mothball_inactive_plugins_folder` option or filter.

= What happens to a single-file plugin such as Hello Dolly? =

It can be archived like any other. When it is unarchived, WordPress's installer puts it in a folder of its own (`hello.php` comes back as `hello/hello.php`), as it does when such a plugin is uploaded. It works the same.

= Can an archived plugin be activated or deleted? =

Not while it is archived. Unarchive it first; it is then an ordinary inactive plugin.

= Which archived plugins get updates? =

Only plugins from WordPress.org, and updates are only downloaded from WordPress.org. A plugin updated from anywhere else (its own updater, or another host named in its `Update URI` header) gets no updates while archived: unarchive it to update it.

= Is there a record of what was archived? =

Yes: **Plugins → Archive log** (in Network Admin on multisite). It records archiving, unarchiving and updates, with the user, the time and the versions, failures with their reasons, and zips added to or removed from the archive folder by hand. The newest 500 entries are kept. It can be downloaded as a CSV file, or cleared (all entries, or all but the latest 100), and it is removed when Mothball Inactive Plugins is uninstalled.

= What happens if I uninstall Mothball Inactive Plugins? =

Mothball Inactive Plugins cannot be deleted while any plugins are archived: once it is gone nothing would list them. Unarchive them first; deleting Mothball Inactive Plugins is refused (and its files kept) until the archive is empty.

Its cached data and its log are then removed. The archive folder is kept, so reinstalling Mothball Inactive Plugins finds it again.

== Changelog ==

= 0.1.0 (in development) =

* NEW: Archive inactive plugins (compress into a zip and move to an archive folder in `wp-content` with a random name), and unarchive them (uncompress and move back). All on the server.
* NEW: Archived plugins listed on the Plugins screen (Archived view, and in All), with Unarchive as their only action.
* NEW: Bulk Archive and Unarchive.
* NEW: Updates for archived plugins: checked with WordPress's own plugin update check, counted in the Updates totals, and applied by installing the new version and archiving it again.
* NEW: Mothball Inactive Plugins cannot be deleted while plugins are archived.
* NEW: Archive log (Plugins → Archive log): archive, unarchive and update, failures, and zips added or removed by hand; CSV download.
* NEW: Archived plugins show when they were archived.
* NEW: Site Health test that the archive folder cannot be read from the web.
* NEW: `web.config` protection for IIS; nothing offered when file changes are disabled (`DISALLOW_FILE_MODS`).

== Upgrade Notice ==

= 0.1.0 =

First release.
