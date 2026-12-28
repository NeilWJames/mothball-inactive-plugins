=== Mothball Inactive Plugins ===

Contributors: nwjames
Tags: plugins, archive, inactive plugins, security, site health
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.6
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Keep inactive plugins out of the plugins folder: archive them as zip files, put them back when they are needed, and keep them updated meanwhile.

== Description ==

Every plugin in the plugins folder is code a web request can reach, active or not, and Site Health recommends removing inactive plugins for that reason. But some inactive plugins are worth keeping: one used a few times a year, a tool kept for emergencies, or one waiting to be tried.

Mothball Inactive Plugins moves those plugins out of the plugins folder into an archive folder in `wp-content` (named `mothball-archive-` and random letters and digits, so its address cannot be guessed), each stored as a zip file. There is no PHP from them on disk to run, but they are still listed and still updated.

While a plugin is archived, WordPress does not load it, scan it or count it as installed, so it takes no server resources and there is none of its code for a web request to reach. You are still told when a new version is available, along with WordPress's own updates, so you can choose to update it while it stays archived and have it up to date whenever you unarchive it.

It does just two things, both on your own server:

* **Archive** compresses the plugin's folder into a zip and moves it into the archive folder; the plugin is then removed from the plugins folder.
* **Unarchive** uncompresses the zip and moves the plugin back into the plugins folder; the zip is then removed.

Everything happens on the web server, inside `wp-content`. Nothing is downloaded to your browser or uploaded from it, archived zips never leave the server, and archiving and unarchiving send nothing anywhere. The only connections Mothball Inactive Plugins makes are to WordPress.org about plugins (updates for archived ones, and whether any has been closed), described under External services, and a Site Health check that asks your own web server for one small file in the archive folder.

* The Plugins screen lists archived plugins alongside installed ones, marked **Archived**, and in their own **Archived** view.
* An inactive plugin gets an **Archive** action. Active plugins must be deactivated first (on multisite, on every network and every site where they are active). A plugin whose folder also holds another plugin, or that another installed plugin requires, is marked **Non-archivable**, since archiving would remove both or break the other. So is one closed on WordPress.org.
* An archived plugin's only action is **Unarchive**, which puts it back in the plugins folder, inactive. From there it can be activated, or deleted, as usual.
* Archive and Unarchive are also bulk actions.
* Updates for archived plugins are checked at the same times WordPress checks its own, and are counted with them. They are listed on the Plugins screen and in their own section of **Dashboard → Updates**. **Update now** installs the new version and archives it again in place of the old one; it is never activated on the way.
* A plugin, archived or installed, that has been closed on WordPress.org has a warning under its row, with the date and the reason if they are given.
* Each archived plugin shows when it was archived and how long it has been in the archive.
* **Plugins → Archive log** lists who archived, unarchived or updated which plugin and when (old and new version for updates), failures with their reasons, and zips added to or removed from the archive folder by hand. The newest 500 entries are kept; the log can be downloaded as CSV or cleared.
* A **Site Health** test checks that the archive folder cannot be read from the web, which catches a server that ignores the folder's protection (nginx, for example). Another lists archived plugins closed on WordPress.org.

Mothball Inactive Plugins never deletes a plugin without archiving it first, and never overwrites one: a plugin's files are only removed from the plugins folder once its zip is complete and checked, and Unarchive refuses if a plugin of the same name is already there. Nothing is archived unless the archive folder's protection (`index.php`, `.htaccess` for Apache and LiteSpeed, `web.config` for IIS) is in place. If file changes are disabled on the site (`DISALLOW_FILE_MODS`), archived plugins are still listed but no actions are offered.

On multisite, plugins belong to the network, so archived plugins are managed in Network Admin. With several networks, all of them share one plugins folder and so one archive: each Network Admin lists the same archived plugins.

= External services =

To find updates for archived plugins, Mothball Inactive Plugins uses the WordPress.org plugin update service, exactly as WordPress itself does for installed plugins:

* **When:** at the same times WordPress checks for plugin updates (twice a day, and when the Plugins or Updates screen is opened); a change in the archived plugins makes the next of these checks run straight away.
* **What is sent:** to `https://api.wordpress.org/plugins/update-check/1.1/`, the archived plugins' header details (name, version, folder and file name, and the other plugin header fields), the language of the admin screen, and a user agent with the WordPress version and site address, as in WordPress's own check.
* **Closed plugins:** a plugin, archived or installed, that the update service's answer does not mention (for installed plugins, the answer WordPress itself got) is looked up at `https://api.wordpress.org/plugins/info/1.2/`, at most once a day, to see whether it has been closed. The plugin's folder name (or file name, for a single-file plugin) is sent, with the same user agent.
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

`location ^~ /wp-content/mothball-archive- { deny all; }`

Tools → Site Health then shows whether the folder is protected.

== Frequently Asked Questions ==

= Does anything leave my server? =

No. Archiving compresses a plugin and moves it into the archive folder; unarchiving uncompresses it and moves it back. Both are file operations on the server itself. Nothing is downloaded to or uploaded from your computer. The only network use is the check with WordPress.org for updates and closed plugins, for **Update now** the download of the new version from WordPress.org (see External services), and the Site Health check's request to your own site.

= Where are archived plugins kept? =

In a folder in `wp-content` named `mothball-archive-` and 12 random letters and digits (chosen when it is first needed), one zip per plugin, named after the plugin's folder (for example `hello-dolly.zip`). The folder name can be changed with the `mothball_inactive_plugins_folder` option or filter.

= What happens to a single-file plugin such as Hello Dolly? =

It can be archived like any other. When it is unarchived, WordPress's installer puts it in a folder of its own (`hello.php` comes back as `hello/hello.php`), as it does when such a plugin is uploaded. It works the same.

= Why is a plugin marked Non-archivable? =

Another installed plugin requires it (its `Requires Plugins` header names it), its folder also holds another plugin, or it is closed on WordPress.org. The plugin's details line on the Plugins screen gives the reason.

A required plugin is treated as WordPress treats it for deleting: archiving it would leave the plugin that needs it unable to work, so it is archived only once nothing installed requires it (for example after archiving the plugin that needs it).

A shared folder: its folder also holds another plugin (WordPress allows several plugin files in one folder). Archiving zips and removes the whole folder, which would remove the other plugin too, so such a folder is never archived. The plugin's details line on the Plugins screen says which other plugins share the folder. To archive them, give each plugin a folder of its own first.

= Can an archived plugin be activated or deleted? =

Not while it is archived. Unarchive it first; it is then an ordinary inactive plugin.

= Which archived plugins get updates? =

Only plugins from WordPress.org, and updates are only downloaded from WordPress.org. A plugin updated from anywhere else (its own updater, or another host named in its `Update URI` header) gets no updates while archived: unarchive it to update it.

= What does "closed on WordPress.org" mean? =

WordPress.org has withdrawn the plugin: for a security problem, at its author's request, or for another reason. It can't be downloaded there and gets no updates while it is closed. An installed plugin that is closed is not archived: replace it, or delete it if it is not needed.

A plugin archived before it was closed stays archived. The archived copy is not changed and none of its code can run while it is archived, but check the reason before you unarchive it: it can't be archived again while it is closed. To remove it, unarchive it and then delete it.

If the closed plugin has a different name from yours, the warning says so: a plugin of your own may just have the same folder name.

= Is there a record of what was archived? =

Yes: **Plugins → Archive log** (in Network Admin on multisite). It records archiving, unarchiving and updates, with the user, the time and the versions, failures with their reasons, and zips added to or removed from the archive folder by hand. The newest 500 entries are kept. It can be downloaded as a CSV file, or cleared (all entries, or all but the latest 100), and it is removed when Mothball Inactive Plugins is deleted with nothing archived.

= What happens if I uninstall Mothball Inactive Plugins? =

It can be deactivated and deleted like any plugin; that choice is yours. While plugins are archived, its row on the Plugins screen says how many and what happens to them.

Archived plugins stay as zip files in the archive folder in `wp-content`, but nothing lists them while Mothball Inactive Plugins is inactive or deleted. Reactivating or reinstalling it lists them again, as before: while plugins are archived, deleting it keeps its data (archived plugins, pending updates, log). Unarchive any plugins you want back in the plugins folder before deleting it.

With nothing archived, deleting it removes its cached data and its log. The archive folder and its name are always kept, so a reinstall finds it again.

== Changelog ==

= 0.6 (2026-12-28) =

* NEW: A warning under a plugin's row on the Plugins screen, installed or archived, when it has been closed on WordPress.org, with the date and the reason if WordPress.org gives them (if not, it says that it could be a security issue). Closed plugins get no updates, so until now one looked up to date. A new Site Health test lists the archived ones.
* NEW: An installed plugin that is closed on WordPress.org is not archived: it is marked Non-archivable, with the reason.
* FIX: When WordPress.org could not be reached, updates already found for archived plugins disappeared until the next good check, up to 12 hours later. They are now kept, and the check is tried again after an hour (after a minute on Dashboard → Updates).
* FIX: A plugin that WordPress is not allowed to remove (its files belong to another user on the server, for example) is refused before anything is archived. It was archived but left in the plugins folder as well.

= 0.5 (2026-12-17) =

* Initial release.

== Upgrade Notice ==

= 0.6 =

Warns when a plugin, archived or installed, has been closed on WordPress.org, and doesn't archive a closed one. Refuses to archive a plugin it could not remove.

= 0.5 =

Initial release.
