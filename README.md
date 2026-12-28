# Mothball Inactive Plugins

[![CI](https://github.com/NeilWJames/mothball-inactive-plugins/actions/workflows/ci.yml/badge.svg)](https://github.com/NeilWJames/mothball-inactive-plugins/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/NeilWJames/mothball-inactive-plugins/branch/main/graph/badge.svg)](https://codecov.io/gh/NeilWJames/mothball-inactive-plugins)

A WordPress plugin that keeps inactive plugins out of the plugins folder by archiving them as zip files, puts them back when they are needed, and keeps them updated meanwhile.

**[Documentation](docs/usage.md)** | **[Changelog](docs/changelog.md)** | **[Filters](docs/filters.md)** | **[Actions](docs/actions.md)**

## Why

Every plugin in `wp-content/plugins` is code a web request can reach, active or not; Site Health recommends removing inactive plugins for that reason. Mothball Inactive Plugins lets you keep the plugins you use now and then without leaving them there.

## How it works

Mothball Inactive Plugins runs entirely on the web server, and does just two file operations:

- **Archive** = compress and move: the plugin's folder is compressed into a zip, moved into the archive folder (`wp-content/mothball-archive-<random>`), and removed from `wp-content/plugins`.
- **Unarchive** = uncompress and move: the zip is uncompressed, the plugin moved back into `wp-content/plugins` (inactive), and the zip removed.

Nothing is downloaded to or uploaded from your browser, and archived zips never leave the server. The only network use is asking WordPress.org about plugins (updates for archived ones, and whether any has been closed), and downloading an update when you choose **Update now**, as WordPress does for installed plugins.

While a plugin is archived, WordPress doesn't load it, scan it or count it as installed, so it takes no server resources. You are still told when a new version is available, along with WordPress's own updates, so you can update it while it stays archived and have it up to date whenever you unarchive it.

## Key features

- **Archive** an inactive plugin: it becomes `<folder>.zip` in the archive folder. No PHP from it is left on disk.
- Archived plugins stay on the Plugins screen (Archived view, and in All), with **Unarchive** as their only action.
- **Unarchive** puts the plugin back in the plugins folder, inactive.
- Bulk Archive and Unarchive.
- **Updates** for archived plugins are found with WordPress's own update check, counted in the Updates totals, and applied by installing the new version and archiving it again.
- Never deletes or overwrites a plugin.
- Multisite: managed in Network Admin.
- **Closed plugins**: a warning when a plugin, archived or installed, has been closed on WordPress.org, with the reason if it is given. A closed plugin is not archived.
- **Archive log** of archives, unarchives and updates (CSV download), archive dates on archived rows, and a Site Health test that the archive folder can't be read from the web.

## Requirements

- **WordPress:** 6.5 or higher
- **PHP:** 8.2 or higher, with the zip extension
- Direct write access to `wp-content`
- **nginx:** deny the archive folder in the server configuration (see [docs/usage.md](docs/usage.md#nginx))

## Development

- Lint: `composer lint` (WPCS 3 + PHPCompatibilityWP, `phpcs.ruleset.xml`)
- Static analysis: `composer phpstan` (PHPStan with the WordPress extension: level 8 for the plugin code, level 6 for the tests)
- Tests: `bash script/install-wp-tests wordpress_test <db-user> <db-pass> localhost latest`, then `composer test` (add `WP_MULTISITE=1` for multisite). See [tests/test_suite.md](tests/test_suite.md).
