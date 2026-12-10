# TADL Object Cache

Reuse WordPress data across editor, search, and other dynamic requests. TADL Object Cache puts WordPress’s object cache in a Redis service using the PhpRedis extension.

- Enable caching in WordPress settings with trusted local Redis. On hosts that configure Redis access ahead of time, WordPress can enable caching during plugin activation.
- Check cache status, see Redis hit rates and activity by WordPress cache group, and clear the cache in **Settings → TADL Object Cache**.
- Keep serving WordPress during a Redis outage. Resume with a fresh cache when Redis is ready.
- Use bounded object sizes and expiration times. WordPress keeps large values and designated cache groups in request memory.

[Set up and manage TADL Object Cache](https://wordpress.tools.tadl.org/plugins/tadl-object-cache/usage)
