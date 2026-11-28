# Filters

The following filters are available for this plugin:

* `mothball_inactive_plugins_folder`

    Changes the archive folder name (relative to `wp-content`). Default: the `mothball_inactive_plugins_folder` option, which is set to `mothball-archive-` and 12 random letters and digits when the folder is first needed. Must be a single folder level; anything else falls back to the option's name.

* `mothball_inactive_plugins_updates`

    Changes the updates found for archived plugins after each check. Receives the updates (objects as in WordPress's `update_plugins` transient, keyed by plugin basename) and the archived plugins. **Update now** only installs a package from `https://downloads.wordpress.org/`; any other package is refused.
