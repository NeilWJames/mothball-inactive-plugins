# Mothball Inactive Plugins test suite

## Running

PHPUnit 9.6 with the WordPress test library and `yoast/phpunit-polyfills`.

```bash
# One-off: WordPress, the test library and a test database.
bash script/install-wp-tests wordpress_test <db-user> <db-pass> localhost latest
composer install

composer test                       # single site
WP_MULTISITE=1 composer test        # multisite
```

CI (`.github/workflows/ci.yml`) runs PHP 8.2, 8.3 and 8.4 against the latest WordPress, PHP 8.2 against WordPress 6.5 (the oldest supported), and PHP 8.4 multisite.

The tests need the PHP zip extension, and write to the test WordPress's `wp-content`.

## Bootstrap and fixtures

- `tests/bootstrap.php` loads the plugin on `muplugins_loaded` and, since its classes normally load only in the admin, requires them directly.
- `Mothball_Inactive_Plugins_TestCase` (`tests/class-mothball-inactive-plugins-testcase.php`) is the base class; it uses the `Mothball_Inactive_Plugins_Fixtures` trait (`tests/trait-mothball-inactive-plugins-fixtures.php`):
  - archive folder `wp-content/mip-test-archive` (via the `mothball_inactive_plugins_folder` filter), emptied before and after each test (after only if set up got as far as setting it);
  - `make_plugin()` creates dummy plugins named `mip-test-*` (folder plugins with a sub-folder, an empty folder and a readme, or single-file plugins); all `mip-test-*` plugins are removed after each test. Real plugins are never touched;
  - `add_plugin_file()` adds a second plugin file to a dummy folder plugin (a folder holding two plugins);
  - `make_package()` builds a plugin zip outside the plugins folder (an update package);
  - `fake_api()` answers the WordPress.org update API through `pre_http_request` and counts requests;
  - `serve_package()` hands core's installer a local zip for a `downloads.wordpress.org` package URL (`upgrader_pre_download`), so updates are tested without network;
  - `write_file()`, `read_file()`, `remove_path()` go through `$wp_filesystem`;
  - `login_admin()` (super admin on multisite), `expect_redirect()` (redirects throw `Mothball_Inactive_Plugins_Redirect_Exception`), `queued_notices()`;
  - core's own checks after an upgrade (`wp_version_check`, `wp_update_plugins`, `wp_update_themes`, language packs) are unhooked, as the tests have no network.

## Test classes

PHPUnit picks up `tests/class-mothball-inactive-plugins-test-*.php` (`phpunit9.xml`). The tests pass the full `phpcs.ruleset.xml` (no exclusions for `tests/`), so Plugin Check on the development folder reports nothing for them either.

| Class | File | Tests | Covers |
|---|---|---|---|
| `Mothball_Inactive_Plugins_Test_Store` | `class-mothball-inactive-plugins-test-store.php` | 27 | Archive folder and guards (`index.php`, `.htaccess`, `web.config`, access-check file; `web.config` required), `DISALLOW_FILE_MODS` (nothing written), archive date recorded, random folder name kept in the option, folder-name checks (falling back to the random name), nothing archived without guards (unarchive still works), archiving folder and single-file plugins, refusals (active, active on another site (multisite only), network-active on another network or active on a site of another network (multisite only), required by another installed plugin (`Requires Plugins`, with core's `wp_plugin_dependencies_slug` filter; archivable once that plugin is archived), a folder holding another plugin (active or not; both files kept), self, unknown, existing zip), unarchive round trip (folder plugin; single-file plugin back in its own folder), no overwrite, cache following the folder, bad zips, an invalid zip name, the main file chosen in a zip with several plugin files (`<slug>/<slug>.php`, else the first alphabetically), plugins that are or contain a symbolic link not archived (skipped on Windows), headers as `get_plugin_data()`, uninstall keeps all data while plugins are archived and removes cache, updates and log once the archive is empty (folder name always kept), one archive for every network (folder and cache seen from a second network; multisite only) |
| `Mothball_Inactive_Plugins_Test_Updates` | `class-mothball-inactive-plugins-test-updates.php` | 15 | Check hooked to core's update-check events at core's intervals, re-checked when the archive changes; core's update data cleared on archive/unarchive; version comparison; other Update URI hosts not checked, nor `Update URI: false` (plugins without one, or with a WordPress.org one, are); only `downloads.wordpress.org` packages installed; Updates counts; update round trip (install, archive); failed update keeps the zip; failed, refused or unreadable API answers find nothing; a failed download gives its reason and keeps the zip; a new version that can't be archived again is left inactive in the plugins folder, with the zip and the update kept; no update; no install over an existing folder; an updated plugin keeps its archive date |
| `Mothball_Inactive_Plugins_Test_Admin` | `class-mothball-inactive-plugins-test-admin.php` | 30 | `plugins_list` (search finds archived plugins case-insensitively; an update is flagged), sub-site (multisite only), view label, own row's note while plugins are archived (count, what deactivating or deleting means; none when nothing is archived), row actions (Non-archivable label, plain text, not a link, for a folder holding another plugin or a plugin another one requires; its reason visible in the row's details line; none for an active plugin), capabilities, row meta (archive date) and auto-update toggle, no actions and a notice when file changes are disabled, bulk actions and core bulk actions skipping archived plugins (top or bottom menu), admin actions with nonces (bad nonce stops Archive, Unarchive, Update now and bulk actions; a nonce only works for its own plugin; users without the capability are stopped, with a valid nonce, for Archive, Unarchive, Update now and bulk actions; no plugin given), Unarchive (inactive, logged, notice), failures of Archive, Unarchive and Update now logged and shown with the plugin's name, notices (also on Dashboard → Updates), update row, Archived plugins section on Dashboard → Updates (caption and a row header per plugin; shown only with updates and to users who can update plugins; without file changes, the reason and no Update now), core list table rendering archived rows |
| `Mothball_Inactive_Plugins_Test_Log` | `class-mothball-inactive-plugins-test-log.php` | 18 | Newest 500 kept; archive and unarchive (bulk) logged with name, version and user, and no "added by hand" entry; failures logged with the message; Update now logged with old and new version; zips added and removed by hand logged once; CSV (header, quoting, formula-like cells); download (dated .csv name, UTF-8 byte-order mark then the CSV; a bad nonce or a user who cannot activate plugins is stopped); entries without a user shown as "WordPress"; log screen and Clear refused to users who cannot activate plugins; Clear (delete all, or keep the latest 100; nothing cleared without a choice or with an unknown one; redirect; bad nonce stops it); log screen (empty, paging, Download, Clear's two required, unselected choices in a fieldset with a legend, before its button, escaped messages); its styles added to core's stylesheet on that screen only; menu only in Network Admin on multisite |
| `Mothball_Inactive_Plugins_Test_Health` | `class-mothball-inactive-plugins-test-health.php` | 6 | Registered as a direct Site Health test; no archive folder: good, no request; HEAD request for the access-check file: 403 good, 200 critical, request error recommended; missing access-check file written first |

Total: 96 tests (four skipped on single site; one more on Windows).

## Planned

- `uninstall.php` itself (a two-line call to `Mothball_Inactive_Plugins_Store::uninstall()`, which is tested).
- Archive folder not writable / no zip extension (notices, no actions).
- Update with a package whose folder name differs from the installed one.
- End-to-end (Playwright) tests of the Plugins screen.

## Change log

- 2026-12-08: Deleting Mothball Inactive Plugins is no longer refused: `test_uninstall_check` replaced by `test_uninstall_keeps_data_while_archived` (store; `Mothball_Inactive_Plugins_Store::uninstall()` keeps all data while plugins are archived); `test_own_row_note_while_archived` added (admin); `test_archive_shared_by_all_networks` no longer checks the uninstall refusal. 96 tests.
- 2026-12-08: Review of likely WordPress.org issues: `test_archive_refuses_plugin_required_by_another` and `test_archive_shared_by_all_networks` (store; the second swaps `$current_site` to a second network and restores it), `test_non_archivable_when_required` (admin), `test_update_uri_without_host_not_checked` (updates; a regression check: `Update URI: false` was already left out). 95 tests.
- 2026-12-08: WordPress.org review 3: the multisite active check covers every network. `test_archive_refuses_plugin_active_on_another_network` added (store; creates a second network with the network factory); `test_archive_refuses_plugin_active_on_another_site` expects the reworded message (no longer "of the network"). 91 tests.
- 2026-11-28: Accessibility review fixes: the Non-archivable reason moved from a tooltip to the row's details line (`test_non_archivable_for_folder_with_another_plugin` checks it there, and that an active or ordinary plugin gets none); the Dashboard → Updates table has a caption and row headers (`test_updates_screen_section`); the log's Clear choices come before the button (`test_render_log`). Still 90 tests.
- 2026-11-28: Coverage gaps found with Codecov (91.4% on `7e7a3cae`): 12 tests added. Admin: `test_handle_unarchive`, `test_single_actions_report_failures`, `test_actions_check_capability_and_plugin`, `test_plugins_list_search_and_update_flag`, `test_updates_screen_section_without_file_changes`, and the bottom bulk menu (`action2`) in `test_core_bulk_actions_skip_archived`. Store: `test_read_zip_name_and_main_file`, `test_symbolic_links_are_not_archived`. Updates: `test_bad_api_answers_find_nothing`, `test_upgrade_download_error`, `test_upgrade_rearchive_failure`. Log: `test_user_name_without_user`, `test_log_screen_and_clear_need_capability`. 90 tests.
- 2026-11-28: Archive log download covered: its checks and file moved from `handle_log_csv()` (which sends headers and exits, so `@codeCoverageIgnore`) into `log_csv_file()`; `test_log_csv_file`, `test_log_csv_bad_nonce` and `test_log_csv_needs_capability` added (log). 78 tests.
- 2026-11-28: Dashboard → Updates lists archived plugins with updates: `test_updates_screen_section` and `test_notices_on_updates_screen` added (admin). 75 tests.
- 2026-11-28: Archive folder prefix `plugins-archive-` → `mothball-archive-`: `test_default_folder_is_random_and_kept` and `test_folder_name_is_checked` expect the new prefix. Still 73 tests.
- 2026-11-28: WordPress.org review 2: a folder holding more than one plugin is never archived. `test_archive_refuses_folder_with_another_plugin` (store) and `test_non_archivable_for_folder_with_another_plugin` (admin) added; new fixture `add_plugin_file()`. 73 tests.
- 2026-11-22: Accessibility: `test_update_row` checks Update now's `aria-label`; `test_render_log` checks the table caption and the pages `nav`; `test_update_logged` checks `version_html()` (arrow hidden, "to" for screen readers). Still 71 tests.
- 2026-11-22: The Clear row is a flex row (button and choices centred on one line; the choices in a fieldset with a screen-reader legend): `test_render_log` checks the markup, `test_log_styles` added. 71 tests.
- 2026-11-22: Clear the log offers two required choices after the button, Delete all entries or Keep the latest 100 entries, instead of a confirmation box: `test_clear` → `test_clear_all`, `test_clear_needs_confirmation` → `test_clear_needs_choice`, `test_clear_keep_latest` added; `test_render_log` checks the choices. 70 tests.
- 2026-11-22: Clear the log needs its confirmation box ticked: `test_clear_needs_confirmation` added, `test_clear` ticks it, `test_render_log` checks the box is there and required. 69 tests.
- 2026-11-22: Archive log, archive dates, Site Health test, `web.config`, `DISALLOW_FILE_MODS`. New classes `Mothball_Inactive_Plugins_Test_Log` (10 tests) and `Mothball_Inactive_Plugins_Test_Health` (6); store +4 (file mods, guard files, `web.config` required, archive date), updates +1 (date kept on update), admin +1 (no actions with file changes disabled) and row meta checks the date. The fixtures empty the log before each test. 68 tests, passing on WordPress 7.1.4 single site and multisite.
- 2026-11-22: PHPStan on the tests (`phpstan-tests.neon.dist`, level 6): docblocks say what arrays hold, `_get_list_table()` gets the screen ID, and the `expect_redirect()` callback is declared `never`. Two `ignoreErrors` entries: `wp_get_update_data()`'s `title` key (the stubs call it `update_title`) and the deliberately throwing `wp_redirect` callback. Still 46 tests.
- 2026-11-22: Renamed Inactive Plug-in Archive → Mothball Inactive Plugins: classes `Inactive_Plug_In_Archive_*` → `Mothball_Inactive_Plugins_*`, files `class-inactive-plug-in-archive-*.php` → `class-mothball-inactive-plugins-*.php`, fixtures `ipa-test-*` → `mip-test-*`, `$this->ipa` → `$this->mip`, `ipa_set_up()`/`ipa_tear_down()` → `mip_set_up()`/`mip_tear_down()`. Still 46 tests.
- 2026-11-18: WordPress.org review 1. `test_default_folder_is_random_and_kept`, `test_archive_refused_without_guards`, `test_archive_refuses_plugin_active_on_another_site` (multisite only), `test_upgrade_only_from_wporg` added; `test_folder_name_is_checked` now expects the random fallback; `test_third_party_updater_filter` replaced by `test_other_hosts_not_checked`; update tests use `downloads.wordpress.org` URLs served by the new `serve_package()` fixture (a failed update is served a file that isn't a zip). 46 tests, passing on WordPress 7.1.4 single site and multisite, PHP 8.3.
- 2026-11-18: `ipa_tear_down()` skips the archive folder when set up failed before setting it (no more `file_exists()`/`is_link()` null deprecations hiding the real error). Still 42 tests.
- 2026-11-18: Renamed Code Archive → Inactive Plug-in Archive: classes `Code_Archive_*` → `Inactive_Plug_In_Archive_*`, files `class-code-archive-*.php` → `class-inactive-plug-in-archive-*.php`, fixtures `ca-test-*` → `ipa-test-*`, `$this->ca` → `$this->ipa`, `ca_set_up()`/`ca_tear_down()` → `ipa_set_up()`/`ipa_tear_down()`. Still 42 tests.
- 2026-11-13: `test_uninstall_check`: deleting Inactive Plug-in Archive is refused while plugins are archived. 42 tests.
- 2026-11-13: Renamed Plugin Archive → Code Archive: classes `Code_Archive_*`, files `class-code-archive-*.php`, fixtures `ca-test-*`, `$this->ca`, `ca_set_up()`/`ca_tear_down()`.
- 2026-11-09: Nonce tests: `test_handle_archive_bad_nonce`, `test_nonce_is_per_plugin`, `test_handle_update_bad_nonce`, `test_handle_bulk_bad_nonce`; the bulk handler now checks the `bulk-plugins` nonce itself, so the bulk tests set one. 41 tests.
- 2026-11-09: Unarchive goes through core's plugin installer (Plugin Check reports `unzip_file()` into the plugins folder): `test_unarchive_single_file_plugin_into_folder` added; unarchive returns the new basename. 37 tests.
- 2026-11-09: Updates no longer use core's update transient (Plugin Check flags it): `test_check_follows_core_schedule` and `test_archive_and_unarchive_refresh_core_updates` replace the transient-based tests; `test_upgrade_refuses_when_target_exists` added. 36 tests.
- 2026-11-09: Tests made phpcs-clean under the plugin's full ruleset: classes renamed `Plugin_Archive_Test_*` (files `class-plugin-archive-test-*.php`), base class `Plugin_Archive_TestCase`, file operations through `$wp_filesystem`, request data read back with nonce check, unslash and sanitizing. Still 35 tests.
- 2026-11-05: First suite, 35 tests. Passing on WordPress 7.1.3 and 6.5.5, single site and multisite, PHP 8.3.
