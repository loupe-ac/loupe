// @ts-check
import { defineConfig } from 'astro/config';
import { satteri } from '@astrojs/markdown-satteri';
import { collapsedHeadingIds } from './heading-ids.mjs';
import { BLOG_ORIGIN } from './src/site.mjs';

// The blog is served under /blog on the site host. Each post is one file with
// no trailing slash, so /blog/<slug> maps to <slug>.html and nginx redirects
// the slash form.
export default defineConfig({
  site: BLOG_ORIGIN,
  base: '/blog',
  trailingSlash: 'never',
  build: {
    format: 'file',
  },
  markdown: {
    // The old blog kept straight quotes and plain dashes, so smart punctuation
    // stays off.
    processor: satteri({ features: { smartPunctuation: false }, hastPlugins: [collapsedHeadingIds] }),
  },
});
