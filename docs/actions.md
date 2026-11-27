# Actions

The following actions are available for this plugin:

* `mothball_inactive_plugins_archived`

    Fires after a plugin has been archived. Receives the plugin basename.

* `mothball_inactive_plugins_unarchived`

    Fires after a plugin has been unarchived (put back in the plugins folder, inactive). Receives the plugin basename it had while archived, and its basename now (they differ for a single-file plugin, which comes back in a folder of its own).

* `mothball_inactive_plugins_found`

    Fires when a zip has appeared in the archive folder without being archived by this plugin (copied in by hand), the next time the folder is read. Receives the plugin basename and its cache entry (`file`, `zip`, `size`, `mtime`, `data` with the plugin headers, `archived`).

* `mothball_inactive_plugins_missing`

    Fires when a zip has disappeared from the archive folder without being unarchived by this plugin (removed by hand). Receives the plugin basename and the cache entry it had.
