# Blog

The blog at `loupe.ac/blog` is a static Astro build. The production image builds it, and the web container stamps the site bar and footer into each page at start, as it does for the docs. nginx serves it when `BLOG_STATIC` is on. `docs/reference/environment.md` describes that variable.

## Add a post

Add a Markdown file to `posts/`. The file name is the slug, so `posts/agentic-sdlc.md` answers at `/blog/agentic-sdlc`. Start it with this frontmatter:

```yaml
---
title: "Agentic SDLC: A Practical Guide for Modern Teams"
description: "One or two sentences. The page, the feed and the sitemap use it."
publishedAt: "2026-10-17T06:42:27.117089+00:00"
author: "loupe-team"
image:
  src: "https://media.loupe.ac/blog/<id>/<name>.jpg"
  width: 1672
  height: 941
tags:
  - "agentic sdlc"
---
```

Images live in the public media bucket under `blog/`, and never in the repository. `src/content.config.ts` refuses an image on another host.

## Build and check

```bash
just blog          # dev server at http://localhost:4321/blog
just blog-build    # static build into blog/dist, then check-blog-build.mjs
```

`check-blog-build.mjs` fails on a missing page, a chrome marker that is not there exactly once, a link into the blog that names no page or heading, a feed that misses a post, or an address on the old image host. The image build runs the same check.
