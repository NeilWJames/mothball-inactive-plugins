# Changelog

## Version 0.6 (2026-12-28)

### Changes

* NEW: A warning under a plugin's row on the Plugins screen, installed or archived, when it has been closed on WordPress.org, with the date and the reason if WordPress.org gives them (if not, it says that it could be a security issue). Closed plugins get no updates, so until now one looked up to date. A new Site Health test lists the archived ones.
* NEW: An installed plugin that is closed on WordPress.org is not archived: it is marked Non-archivable, with the reason.
* FIX: When WordPress.org could not be reached, updates already found for archived plugins disappeared until the next good check, up to 12 hours later. They are now kept, and the check is tried again after an hour (after a minute on Dashboard → Updates).
* FIX: A plugin that WordPress is not allowed to remove (its files belong to another user on the server, for example) is refused before anything is archived. It was archived but left in the plugins folder as well.
* DEV: PHPStan on the tests: the ignored rule's identifier follows `szepeviktor/phpstan-wordpress` 2.0.6, now the lowest version (run `composer update`).

## Version 0.5 (2026-12-17)

### Changes

* Initial release.

#### Pre-release

* NEW: Archive inactive plugins (compress into a zip and move to an archive folder in `wp-content`, one zip per plugin), and unarchive them (uncompress and move back into the plugins folder, inactive). Everything happens on the server; nothing is downloaded or uploaded. Unarchive uses WordPress's own plugin installer (a single-file plugin comes back in a folder of its own). A plugin is only removed once its zip is complete and checked; unarchive never overwrites.
* NEW: Plugins screen: archived plugins in their own Archived view and in All (and search), marked Archived, with Unarchive as their only action and no auto-update toggle. Archive action for inactive plugins (on multisite, inactive on every network and every site).
* NEW: Bulk Archive and Unarchive. WordPress's own bulk actions skip archived plugins.
* NEW: Updates for archived plugins: checked with WordPress.org at the same times as WordPress's own check, counted in the Updates totals, shown under the archived row, and applied by installing the new version (downloaded from WordPress.org only) and archiving it in place of the old zip. WordPress's own update data is not changed; archiving and unarchiving clear it so WordPress checks again.
* NEW: Archive folder named `mothball-archive-` and 12 random letters and digits, so its zips' addresses cannot be guessed, and protected by `index.php`, `.htaccess` and `web.config` (nothing is archived if they can't be written); nginx rule documented.
* NEW: Multisite: managed in Network Admin.
* NEW: Archive log (Plugins → Archive log; Network Admin on multisite): archive, unarchive and update (old and new version), failures with their messages, and zips added to or removed from the archive folder by hand, with the time and user. Newest 500 entries; CSV download, and Clear (delete all entries, or keep the latest 100; one must be chosen). Removed on uninstall when nothing is archived.
* NEW: Archived rows show when the plugin was archived and how long ago; an updated plugin keeps its original date.
* NEW: Site Health test: the site asks its own web server for a small file in the archive folder and reports a critical problem if it is served (nginx without the deny rule, ignored `.htaccess`).
* NEW: `web.config` in the archive folder for IIS, required like `index.php` and `.htaccess`.
* NEW: With file changes disabled (`DISALLOW_FILE_MODS`), archived plugins are listed but no Archive, Unarchive or Update now is offered, and the Plugins screen says why.
* NEW: While plugins are archived, Mothball Inactive Plugins' own row on the Plugins screen says how many and that, if it is deactivated or deleted, they stay as zips but are no longer listed until it is reactivated or reinstalled. Deleting it is never refused; with plugins archived it keeps its data, so a reinstall lists them again.
* FIX: Multisite with several networks: a plugin is only archived when it is inactive on every network and every site of every network, since all networks share the plugins folder (WordPress.org review 3). Only the current network was checked.
* FIX: Multisite with several networks: all networks share one archive (folder name, archived plugins, updates and log are kept on the main network), as they share the plugins folder. Each network had its own, so a plugin archived from one network disappeared from the others' Plugins screens.
* FIX: A plugin that another installed plugin requires (`Requires Plugins`, WordPress 6.5) is not archived, as WordPress doesn't offer to delete it; it is marked Non-archivable with the reason.
* FIX: A folder holding more than one plugin is never archived, since archiving removes the whole folder and would take the other plugins with it (WordPress.org review 2). Their inactive plugins are marked Non-archivable on the Plugins screen, with the reason.
* FIX: Dashboard → Updates lists archived plugins with updates in an Archived plugins section, with Update now. They were counted in the Updates totals but not listed there, so the screen showed nothing to update.
* FIX: Accessibility: the reason a plugin is Non-archivable is shown as text in its row (it was only a tooltip, out of reach of keyboard and touch users); the Archived plugins table on Dashboard → Updates has a caption and row headers; on the archive log, Clear's choices come before its button.
* DEV: Filters `mothball_inactive_plugins_folder`, `mothball_inactive_plugins_updates`; actions `mothball_inactive_plugins_archived`, `mothball_inactive_plugins_unarchived`, `mothball_inactive_plugins_found`, `mothball_inactive_plugins_missing`.
* DEV: Plugin header licence matches the readme (GPLv3 or later); `.phpunit.result.cache` is not shipped.
* DEV: PHPUnit tests (single site and multisite), phpcs, PHPStan (level 8; tests level 6), GitHub workflows (CI, Generate POT file).
* DEV: WordPress Playground blueprint (`assets/blueprints/blueprint.json`) for the Live Preview on WordPress.org: installs Mothball Inactive Plugins with one plugin archived and one inactive, and opens the Plugins screen.
