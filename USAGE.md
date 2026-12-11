# TADL Object Cache usage

TADL Object Cache reuses WordPress objects across dynamic requests. It works alongside a page cache on single-site WordPress. You need Redis 6 or later on the same host and PhpRedis in every PHP runtime that loads the site, including the web server, WP-CLI, and scheduled jobs. Install and activate [TADL Site Versions](https://wordpress.tools.tadl.org/plugins/tadl-site-versions/) first.

## Enable on a host with trusted local Redis

If Redis already accepts connections without credentials at `127.0.0.1:6379`, the plugin can use database `0` and generate a key prefix for the installation. Choose this setup only when you trust every local process that can connect to Redis. A prefix keeps cache operations scoped to the site, and local processes can still read and write keys directly if Redis allows it.

1. Install and activate **TADL Object Cache**.
2. Open **Settings → TADL Object Cache** and choose **Enable caching**. The plugin checks Redis and installs the WordPress `object-cache.php` drop-in without editing `wp-config.php`. If the site already uses another object cache, coordinate its removal first.
3. Confirm the status says **Active** and exercise a dynamic request such as a site search.

## Enable with a Redis ACL account

Settings displays the configured access mode before and after activation. A named account still needs server-side restrictions. Confirm that the Redis server limits each account to its own keys and commands and that other processes cannot use an unrestricted default account.

Keep Redis on loopback and configure a memory limit and a cache eviction policy such as `allkeys-lru`. Give each WordPress installation, including staging, its own Redis database number, unique prefix, and Redis ACL user. The ACL key pattern restricts the user to that installation’s data.

The Redis user needs the key pattern `~tadl:<prefix>:*` for that site and the commands listed below. Use a trusted, dedicated credential for the site because Redis stores serialized WordPress objects. Store the credential in the host’s protected configuration.

```text
+ping +select +get +mget +set +del +exists +watch +unwatch +multi +exec
```

1. Add the following settings above the line in `wp-config.php` that loads `wp-settings.php`. Substitute the site’s assigned values. Omit the optional state directory setting to let the plugin create `wp-content/tadl-object-cache-state`.

   ```php
   define( 'TADL_OBJECT_CACHE_ENABLED', true );
   define( 'TADL_OBJECT_CACHE_DATABASE', 1 );
   define( 'TADL_OBJECT_CACHE_PREFIX', 'example-library' );
   define( 'TADL_OBJECT_CACHE_USERNAME', 'example-library' );
   define( 'TADL_OBJECT_CACHE_PASSWORD', getenv( 'EXAMPLE_LIBRARY_REDIS_PASSWORD' ) );
   define( 'TADL_OBJECT_CACHE_STATE_DIR', '/var/lib/wordpress/example-library/cache-state' );
   ```

   The default endpoint is `127.0.0.1:6379`. Use `TADL_OBJECT_CACHE_HOST` for IPv6 loopback or `TADL_OBJECT_CACHE_PORT` for a custom port on the same host. The optional state directory must be specific to the installation and writable by all its PHP workers. Keep this directory on the local filesystem and preserve it across updates and purges.

2. Activate **TADL Object Cache**. On a fresh installation, the plugin checks the configured Redis connection and installs its drop-in during activation when `TADL_OBJECT_CACHE_ENABLED` is `true`. If the plugin was already active when you configured Redis, use **Settings → TADL Object Cache → Enable caching**. If the site already uses another object cache, coordinate its removal first.
3. Confirm the status says **Active** in the settings page. Exercise a dynamic request such as a site search.

For scripted installs on a preconfigured host, activate TADL Site Versions first and run `wp plugin install /path/to/tadl-object-cache.zip --activate`. Use the same filesystem identity as the PHP workers so they can write to the cache state directory after activation.

## Read the cache stats

Open **Settings → TADL Object Cache** to see recent Redis hits, misses, and objects saved or updated. The cache groups table shows where those operations happened, such as posts, terms, or options. Hit rate is the share of object lookups sent to Redis that returned a usable value. Requests served by the page cache and lookups served by WordPress’s in-memory cache are outside these counts.

The screen shows up to 24 hours of activity from a bounded log in the local cache state directory. It shows how many requests were recorded and the interval they cover. Under concurrent traffic, a busy stats file can skip a record.

## Clear, recover, or disable

- **Clear object cache** makes the current installation’s Redis keys obsolete. WordPress fills the new cache as needed. The old keys expire normally. Page HTML is managed by the page cache.
- If Redis becomes unavailable, WordPress uses request-local caching and future requests stay in bypass. Restore Redis and use **Resume caching** to start with an empty cache. The first request after existing PHP requests finish reopens caching.
- **Disable caching** puts Redis into bypass and removes the managed drop-in where filesystem policy permits. If wp-admin is unavailable, set `TADL_OBJECT_CACHE_ENABLED` to `false` in `wp-config.php`. Keep the state directory configured so the bypass is recorded for other workers. After correcting the issue, restore `true` and use **Resume caching**.
- If the update screen offers a new version, update it through **Dashboard → Updates**. The installed drop-in loads the plugin’s current runtime files.

## Storage behavior

Connections close at the end of each request. Redis stores values up to 256 KiB after serialization. The default expiration is one day for an unspecified lifetime, with explicit expirations capped at seven days. Expiration or memory pressure can remove a value earlier. WordPress keeps registered non-persistent groups and its two aggregate option snapshots in request memory. Individual options can still be cached in Redis.

A request already running at the time of a purge may retain its existing request-local values. Its invalidations also affect the active generation, and its older values are discarded from persistence. Use WordPress APIs for content and option changes so WordPress runs its normal cache invalidations.
