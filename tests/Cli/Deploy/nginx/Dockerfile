# A real nginx and PHP-FPM for NginxVhostTest: Debian's own packages over the slim image, so the
# vhost `oz deploy init` generates is read by the nginx a bare server runs. The entry points are
# stubs reporting what PHP received; OZone reads that back on the host.
FROM debian:13-slim

RUN apt-get update \
	&& apt-get install -y --no-install-recommends nginx libnginx-mod-http-brotli-filter php-fpm curl \
	&& rm -rf /var/lib/apt/lists/* \
	&& rm -f /etc/nginx/sites-enabled/default \
	&& ln -s /usr/sbin/php-fpm* /usr/local/sbin/php-fpm

COPY pools/ /tmp/pools/
RUN cp /tmp/pools/*.conf /etc/php/*/fpm/pool.d/

COPY entry.php /srv/app/public/www/index.php
COPY entry.php /srv/app/public/api/index.php

# Each scope's public files through a link into its data directory, as `oz project link` makes it.
RUN mkdir -p /srv/app/data/www/static /srv/app/data/api/static /run/php \
	&& echo www-static > /srv/app/data/www/static/hello.txt \
	&& echo api-static > /srv/app/data/api/static/hello.txt \
	&& ln -s /srv/app/data/www/static /srv/app/public/www/static \
	&& ln -s /srv/app/data/api/static /srv/app/public/api/static

CMD ["sh", "-c", "php-fpm -D && nginx -g 'daemon off;'"]
