# The site-review widget is a third-party embed pulled in on every page of every
# customer site, so its size is paid by their visitors. The readable source stays
# in the repo and is what dev serves; only the image carries the compressed file,
# written to the same URL so embeds already on customer pages keep working.
# The node tag floats with each Node patch and each Alpine bump, so the digest
# keeps the widget file and the docs pages the same for the same commit. Both
# node stages use one digest. To move it:
#   docker buildx imagetools inspect node:22-alpine --format '{{.Manifest.Digest}}'
FROM node:22-alpine@sha256:1314fb30ec37592d5845e5a160d522c0e680972aa534549940b8d73bde88481a AS widget
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts=false --no-audit --no-fund
COPY public/live-review/widget.js public/live-review/widget.js
RUN npm run build:widget

# The Mermaid ES module build for the review page, installed from the npm
# package that package-lock.json pins and written to the path the app imports.
FROM node:22-alpine AS mermaid
RUN apk add --no-cache bash
WORKDIR /build
COPY package.json package-lock.json ./
COPY bin/vendor-mermaid.sh bin/vendor-mermaid.sh
RUN bin/vendor-mermaid.sh /build/out

# Pinned by digest so the same Dockerfile always produces the same base layer:
# `php:8.5-fpm-alpine` is a mutable tag that is rebuilt on every patch release
# and every Alpine bump, so without this two builds a week apart ship different
# PHP binaries and different system libraries. The tag is kept alongside the
# digest purely for readability — Docker resolves the digest, not the tag.
#
# This is a multi-platform manifest-list digest, so it resolves on arm64 (a
# local `just shell-prod`) as well as on the amd64 `just build-prod` target.
#
# To move to a newer base:
#   docker buildx imagetools inspect php:8.5-fpm-alpine --format '{{.Manifest.Digest}}'
#
# `base` holds what both the build and the runtime need. The two stages share it
# rather than each installing PHP extensions, so the extensions the image runs
# are the same binaries the build ran.
FROM php:8.5-fpm-alpine@sha256:c15690bd932bd6d33f43ccae6ddd8d60acb93cee50c16afc6e699265d5d86583 AS base

# Both stages use the same path. `cache:warmup` writes absolute paths into the
# warmed cache, so a build stage that worked elsewhere would produce a cache
# pointing at a directory the runtime does not have.
WORKDIR /var/www/html

# Runtime libs stay; build-only headers/compilers go into a .build-deps virtual
# package that is removed after the extensions compile, so the final image ships
# no toolchain.
# pdo_pgsql: Postgres driver. intl: locale/translation. zip: composer/asset
# handling. xsl: XSLT support. bcmath: arbitrary-precision arithmetic.
# excimer: the sampling profiler that Sentry profiles need. It comes from the
# upstream GitHub tag, pinned by checksum, rather than from an unverified PECL download.
# OPcache is already built into php:8.5-fpm-alpine — it just needs tuning (opcache.ini).
#
# su-exec is how a worker container drops to www-data *after* the entrypoint has
# run as root (it needs to write .env.local.php, which the project directory
# only lets root create, because the runtime stage closes the folder). It
# matters when web and worker share an export volume: the
# local Flysystem adapter writes archives 0600, so an archive written by a root
# worker is unreadable to the web container's www-data php-fpm workers. su-exec
# replaces itself with the command rather than forking, so the consumer keeps
# PID 1 and still receives SIGTERM for a graceful shutdown — busybox `su` does
# not. See docker/compose/prod.yaml.
# rsvg-convert draws the share preview images from SVG. It finds fonts through
# fontconfig. font-dejavu is the fallback for a glyph the brand fonts lack, so only
# its regular and bold faces stay.
RUN apk add --no-cache postgresql-libs libzip libxslt icu-libs icu-data-full bash nginx supervisor su-exec rsvg-convert fontconfig font-dejavu \
 && find /usr/share/fonts/dejavu -type f ! -name 'DejaVuSans.ttf' ! -name 'DejaVuSans-Bold.ttf' -delete \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev libzip-dev libxslt-dev icu-dev \
 && docker-php-ext-install bcmath pdo_pgsql zip intl xsl \
 && pecl install apcu \
 && docker-php-ext-enable apcu \
 && curl -fsSL -o /tmp/excimer.tgz https://github.com/wikimedia/php-excimer/archive/refs/tags/1.2.6.tar.gz \
 && echo "0f4cb07ed735cb8d517d837ade3dde43de7967ea5e02fee194a1deaef8f3850e  /tmp/excimer.tgz" | sha256sum -c - \
 && mkdir /tmp/excimer && tar xzf /tmp/excimer.tgz -C /tmp/excimer --strip-components=1 \
 && docker-php-ext-install /tmp/excimer \
 && rm -rf /tmp/excimer /tmp/excimer.tgz \
 && apk del .build-deps

# Copied from the official image rather than curl-piped from getcomposer.org: the
# installer was unversioned and its checksum unverified. The minor tag takes each
# patch release on purpose, to get Composer security fixes with no edit.
# Composer stays in the final image because entrypoint.sh runs `dump-env prod`.
COPY --from=composer:2.11 /usr/bin/composer /usr/local/bin/composer

ENV APP_ENV=prod

# The docs fold the unreleased changelog fragments into docs/CHANGELOG.md, which
# is PHP. --keep leaves the fragments alone, because nothing commits the result.
# Its own stage keeps PHP out of the Node stage below.
FROM base AS docs-changelog
WORKDIR /repo
COPY bin/changelog.php bin/changelog.php
COPY changelog.d changelog.d
COPY docs docs
RUN php bin/changelog.php --keep

# The docs are Astro with Starlight. The build reads no host name: the entrypoint
# puts the site bar and footer of the running instance into the built pages, so
# the same output serves any deployment. `npm run check` fails the image build on
# a page that lacks a chrome marker or its page navigation. Layout matters: the
# content is ../docs and the fonts are ../assets/fonts, relative to website/.
# sharp ships prebuilt binaries as optional packages, so its install script is not
# needed and --ignore-scripts keeps every dependency script out of the build.
FROM node:22-alpine@sha256:1314fb30ec37592d5845e5a160d522c0e680972aa534549940b8d73bde88481a AS docs
WORKDIR /repo/website
COPY website/package.json website/package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY website/ ./
COPY assets/fonts /repo/assets/fonts
# The API operations pages read the committed public spec, at ../openapi.
COPY openapi/public.json /repo/openapi/public.json
COPY --from=docs-changelog /repo/docs /repo/docs
RUN npm run build && npm run check -- --built-only

# The blog is a second Astro build, served under /blog. Like the docs it reads
# no host name for its chrome, which the entrypoint stamps. `npm run check`
# fails the image build on a missing page, a chrome marker, or a link into the
# blog that names no page.
FROM node:22-alpine@sha256:1314fb30ec37592d5845e5a160d522c0e680972aa534549940b8d73bde88481a AS blog
WORKDIR /repo/blog
COPY blog/package.json blog/package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY blog/ ./
COPY assets/fonts /repo/assets/fonts
RUN npm run build && npm run check

# rsvg-convert reads TTF and OTF, and the repo holds WOFF2. The conversion tool
# lives in this stage alone, so the image that serves traffic gets the fonts and
# not the tool.
FROM base AS fonts
RUN apk add --no-cache woff2
COPY assets/fonts /tmp/fonts
RUN set -eux; \
	mkdir -p /usr/share/fonts/loupe; \
	for font in /tmp/fonts/DMSans-*.woff2 /tmp/fonts/Manrope-*.woff2; do \
		woff2_decompress "$font"; \
		mv "${font%.woff2}.ttf" /usr/share/fonts/loupe/; \
	done

# Everything below this line runs at build time only. Nothing here reaches the
# final image except the files the runtime stage copies, so a tool installed
# here needs no uninstall and a large download needs no prune to stay out.
FROM base AS build

# No limit for a stage that serves no request. Warming the cache compiles every
# Twig template in one process, and PHP's 128 MB default is what the template set
# outgrew. A runtime ceiling is a different question from a build one, so this
# deliberately does not follow the image.
RUN printf 'memory_limit=-1\n' > /usr/local/etc/php/conf.d/zz-build.ini

COPY . .

# The docs and blog builds copied their inputs into the context. The image
# serves the built output, so neither Astro project nor the Markdown stays in
# the tree.
RUN rm -rf website docs blog

COPY --from=widget /build/var/widget.min.js public/live-review/widget.js
COPY --from=mermaid /build/out public/vendor/mermaid

RUN set -eux; \
	mkdir -p var/cache var/log var/share var/tailwind var/exports; \
	chmod +x bin/console;

# Composer retries a failed download three times and never falls back to a git
# clone, so the build stage needs no git.
RUN composer install --no-dev --prefer-dist --optimize-autoloader --classmap-authoritative
RUN bin/console importmap:install
# The bundle downloads this itself, through a plain HttpClient with no retry, so
# one 5xx from GitHub fails the whole image build. It skips the download when the
# binary is already at var/tailwind/<version>/<name>, so Docker fetches it here
# instead and the build opens no socket of its own.
#
# The checksum is what makes the bytes verifiable rather than merely present, and
# it is what lets BuildKit cache the URL. Both sums come from the release's own
# sha256sums.txt. They move with binary_version in
# config/packages/symfonycasts_tailwind.yaml, and a version bumped in one place
# alone fails here on a mismatch, which is the failure you want.
ARG TARGETARCH
ADD --checksum=sha256:d861210e7c772e3b8a8b302d51bd4c8e2ab2e6f5dcb7545b16da6e9676c99079 \
	https://github.com/tailwindlabs/tailwindcss/releases/download/v4.3.0/tailwindcss-linux-x64-musl \
	var/tailwind/v4.3.0/tailwindcss-linux-x64-musl
ADD --checksum=sha256:9c106e815ce7ea99a65f91c13be2c51f00388dd3c0127c7a13a38f76cd1e26aa \
	https://github.com/tailwindlabs/tailwindcss/releases/download/v4.3.0/tailwindcss-linux-arm64-musl \
	var/tailwind/v4.3.0/tailwindcss-linux-arm64-musl

# ADD arrives 0644 and the bundle execs it. Only the one this platform runs is
# kept, so the other architecture's 110 MB never reaches the Tailwind step.
RUN set -eux; \
	case "$TARGETARCH" in \
		amd64) keep=tailwindcss-linux-x64-musl ;; \
		arm64) keep=tailwindcss-linux-arm64-musl ;; \
		*) echo "no Tailwind binary pinned for TARGETARCH=$TARGETARCH" >&2; exit 1 ;; \
	esac; \
	find var/tailwind/v4.3.0 -mindepth 1 ! -name "$keep" -delete; \
	chmod +x "var/tailwind/v4.3.0/$keep";

# Only app.built.css is needed past build time. The runtime stage copies this
# stage's final tree rather than its layers, so this removal is real wherever it
# sits.
RUN bin/console tailwind:build --minify \
	&& find var/tailwind -mindepth 1 -maxdepth 1 ! -name 'app.built.css' -exec rm -rf {} +
RUN bin/console asset-map:compile \
	&& test -n "$(find public/assets -name '*.gz' -print -quit)"
RUN bin/console cache:warmup --env=prod
# Creates every attribute of every routed controller, as a request would. A
# class that the vendor tree lacks fails here and not on the first request.
RUN bin/console app:check-controller-attributes

# Build identity for the About page, written as a file rather than an env var so
# that its ABSENCE is meaningful: an image this build did not produce has no
# file, and the app says so instead of printing a version nobody set. Last of
# the build steps, so bumping it does not invalidate composer or the assets.
ARG APP_VERSION=""
RUN if [ -n "$APP_VERSION" ]; then printf '%s' "$APP_VERSION" > var/build-version; fi

# php-fpm workers run as www-data, and cache pools and prod logs are written
# lazily at runtime; without this, www-data cannot create those dirs and the
# writes (incl. any cache-backed rate limiter) silently fail.
#
# Done here rather than after the copy: a chown in the runtime stage rewrites
# every file it touches into a new layer, which cost 32 MB. COPY --from carries
# ownership, so this costs nothing. Only var/ changes hands, so the code stays
# root-owned and a request cannot rewrite the application it is serving.
RUN chown -R www-data:www-data var

# The image that serves traffic. It carries no compiler, no git, no Tailwind
# binary and no raised memory limit, because none of those were installed here.
FROM base AS runtime

COPY docker/prod/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/prod/upload.ini /usr/local/etc/php/conf.d/zz-upload.ini
COPY docker/prod/security.ini /usr/local/etc/php/conf.d/zz-security.ini
COPY docker/prod/php-fpm-memory.conf /usr/local/etc/php-fpm.d/zz-memory.conf
COPY docker/prod/nginx.conf /etc/nginx/http.d/default.conf
COPY docker/prod/nginx-common.conf /etc/nginx/snippets/common.conf
COPY docker/prod/supervisord.conf /etc/supervisord.conf
COPY docker/prod/worker-supervisord.conf /etc/worker-supervisord.conf

COPY --from=fonts /usr/share/fonts/loupe /usr/share/fonts/loupe
RUN fc-cache -f

# The whole tree in one copy, rather than a list of the directories that matter.
# A list is the failure this boundary invites: miss `var/cache` or the compiled
# assets and the image builds, starts, and fails on its first request.
COPY --from=build /var/www/html /var/www/html
# The PHP base creates the folder as www-data with mode 1777. The owner of a
# folder can rename any entry in it, so a request with code execution could swap
# vendor/ or src/ for its own copy. Root owns the folder, and var/ stays www-data.
RUN chown root:root /var/www/html && chmod 755 /var/www/html

# The built docs stay outside the web root. At start the entrypoint copies them
# to /var/www/docs with the site bar and footer of the running instance, and
# only the site server of nginx reads that folder. www-data owns it because
# the stamp runs as www-data.
COPY --from=docs /repo/website/dist /var/www/docs-build
RUN install -d -o www-data -g www-data /var/www/docs

# The same for the blog. nginx serves /var/www/blog as the root of /blog, so
# the stamped pages go one folder down, in /var/www/blog/blog.
COPY --from=blog /repo/blog/dist /var/www/blog-build
RUN install -d -o www-data -g www-data /var/www/blog /var/www/blog/blog

# Provenance for the published package: GitHub links a container to its
# repository through image.source, and an AGPL image should say so where a tool
# can read it. An ARG rather than a literal for the same reason APP_SOURCE_URL
# is one — a fork's image must not claim upstream as the source of code it is
# not running. Labels are inherited, so the demo image built FROM this one
# needs no copy of them.
ARG APP_SOURCE_URL=https://github.com/loupe-ac/loupe
LABEL org.opencontainers.image.source=$APP_SOURCE_URL
LABEL org.opencontainers.image.licenses=AGPL-3.0-or-later

EXPOSE 80 8080

ENTRYPOINT ["docker/prod/entrypoint.sh"]
CMD ["/usr/bin/supervisord","-c","/etc/supervisord.conf"]
