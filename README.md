# TADL Object Cache

TADL Object Cache stores WordPress objects in a shared, local Redis service. Use the [setup and recovery guide](https://wordpress.tools.tadl.org/plugins/tadl-object-cache/usage) when enabling it on a site.

## Development

The plugin installs a small loader as `wp-content/object-cache.php`. The loader runs before normal plugins and delegates to the package under `tadl-object-cache/includes`. It leaves WordPress to load its native cache when Redis is unavailable at bootstrap. The persistent runtime subclasses the WordPress core cache and uses PhpRedis for cross-request operations.

Each installation holds its generation and group generations in a small host-local state file. A Redis error latches bypass first, then the operator resumes with a new generation after the old requests drain. Cache mutations use the active generation while holding the state lock. Requests already underway keep their own snapshot for non-forced reads. A group purge changes only that group’s generation. A site purge changes the installation’s generation and makes room for new group revisions. Keys from prior generations expire under the normal TTL and Redis memory bounds.

Bulk adds, sets and deletes use a pipeline of at most 16 Redis commands per shared state lock. Each key keeps its own result and expiration. Values are serialized outside the lock. The acceptance suite rotates a group between batches and checks two Redis ACL accounts against separate key prefixes.

Run the acceptance suite with local WordPress and SQLite Database Integration archives. The script creates disposable WordPress installations and a separate loopback Redis service, then verifies activation, cache operations, group and site isolation, and outage recovery. Leave TCP port 6379 free to exercise the setup with the default Redis endpoint. PHP needs both PhpRedis and PDO SQLite. Set `TADL_TEST_PHP` to use a specific PHP binary and `TADL_TEST_REDIS_EXTENSION` to supply a locally built extension.

```sh
tests/acceptance.sh /path/to/wordpress.zip /path/to/sqlite-database-integration.zip
```

The test uses the sibling `tadl-site-versions` checkout by default. Pass its path as the third argument when working outside the TADL WordPress workspace.

## Release

Keep `tadl-wordpress.json` in sync with the package contents. Test the catalog-generated ZIP in WordPress before publishing. Update the native version, `readme.txt` stable tag, and changelog together. Record the verified WordPress version under **Tested up to**. See the [TADL WordPress development guide](https://github.com/tadl/TADLWordpress/blob/main/AGENTS.md).

## License

[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html)
