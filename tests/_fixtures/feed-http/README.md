# Feed exposure HTTP fixture

Use a disposable installed PHP and WordPress environment with its own empty
MariaDB database and Composer dependencies. The fixture starts WordPress and
uses its normal REST request path. It creates synthetic XML and credentials.
The WordPress configuration must set `WOODEV_FEED_HTTP_FIXTURE` to an absolute
writable directory shared by both PHP servers and the probe runner. Set
`WOODEV_FEED_HTTP_WP` in the environment to the WordPress core directory.

Run `php tests/_fixtures/feed-http/router.php install` against the disposable
database. Start two local servers using the fixture as the router, one with
`php -d output_buffering=4096 -S 127.0.0.1:9079 tests/_fixtures/feed-http/router.php`
and a second with `php -d output_buffering=On -S 127.0.0.1:9080 tests/_fixtures/feed-http/router.php`.
If using containers, publish the servers to a loopback address and mount the
same fixture directory on each.

Provide an executable launcher that forwards its arguments to
`php tests/_fixtures/feed-http/router.php` in the same WordPress environment.
Then run the probes from the repository root.

```sh
python3 tests/_fixtures/feed-http/probe.py /path/to/launcher \
  http://127.0.0.1:9079 http://127.0.0.1:9080 /path/to/fixture/abort-status
```

The abort probe sends an actual TCP reset. Use a fresh fixture directory for
each run so the probe can read the connection state written by that request.
