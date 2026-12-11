=== TADL Object Cache ===
Requires at least: 6.5
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Use Redis to reduce repeated database work on dynamic WordPress requests.

== Description ==

Enable a site-scoped Redis object cache with local fallback and operator-controlled recovery. Requires a local Redis service, PhpRedis, and TADL Site Versions. Setup and recovery instructions are available at https://wordpress.tools.tadl.org/plugins/tadl-object-cache/usage.

== Changelog ==

= 0.3.1 =
* Show the Redis access mode and guidance for isolating sites on shared hosts.
* Batch Redis writes and deletes during WordPress cache priming with bounded pipelines.
* Share catalog update checks and verify downloaded ZIPs against the published SHA-256 checksum.

= 0.3.0 =
* Enable caching on plugin activation when the host has configured Redis and explicitly enabled it in wp-config.php.
* Add one-click setup in Settings for trusted loopback Redis that accepts connections without credentials.

= 0.2.0 =
* Show recent Redis hits, misses, hit rate, and successful writes by WordPress cache group in Settings.

= 0.1.0 =
* Add Redis persistence for the WordPress object cache.
* Add per-installation and per-group cache clearing.
* Add request-local fallback and fresh-cache recovery after an outage.
