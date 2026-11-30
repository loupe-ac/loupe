// Fails the build when the output breaks a promise of the blog: every post
// page, the feeds, the chrome markers for the stamp step, and links that
// resolve. Run it after `astro build`.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BLOG_URL, FOOTER_MARKER, NAV_MARKER } from './src/site.mjs';

const root = path.dirname(fileURLToPath(import.meta.url));
const dist = path.join(root, 'dist');
const posts = fs
  .readdirSync(path.join(root, 'posts'))
  .filter((name) => name.endsWith('.md'))
  .map((name) => name.slice(0, -3));
const problems = [];

const read = (relative) => {
  const file = path.join(dist, relative);
  if (!fs.existsSync(file)) {
    problems.push(`${relative} is missing`);
    return '';
  }
  return fs.readFileSync(file, 'utf8');
};

const pages = ['index.html', 'author/loupe-team.html', ...posts.map((slug) => `${slug}.html`)];
const built = new Set(['', 'rss.xml', 'sitemap.xml', ...pages.map((page) => page.replace(/(index)?\.html$/, '').replace(/\/$/, ''))]);

for (const page of [...pages, '404.html']) {
  const html = read(page);
  for (const marker of [NAV_MARKER, FOOTER_MARKER]) {
    if (html.split(marker).length !== 2) problems.push(`${page} needs ${marker} exactly once`);
  }
}

let internalLinks = 0;
for (const slug of posts) {
  const html = read(`${slug}.html`);
  const ids = new Set([...html.matchAll(/\sid="([^"]+)"/g)].map((match) => match[1]));
  for (const [, href] of html.matchAll(/href="([^"]+)"/g)) {
    if (href.startsWith('#') && !ids.has(decodeURIComponent(href.slice(1)))) {
      problems.push(`${slug}: the anchor ${href} names no id`);
    }
    if (href.startsWith(`${BLOG_URL}/`) || href === BLOG_URL) {
      internalLinks += 1;
      const [target, hash] = href.slice(BLOG_URL.length).replace(/^\//, '').split('#');
      if (!built.has(target)) problems.push(`${slug}: ${href} names no blog page`);
      if (hash && target !== '' && built.has(target) && target !== 'author/loupe-team') {
        const other = read(`${target}.html`);
        if (!other.includes(` id="${hash}"`)) problems.push(`${slug}: ${href} names no heading`);
      }
    }
  }
}

for (const file of fs.readdirSync(dist, { recursive: true })) {
  const full = path.join(dist, file);
  if (!/\.(html|xml)$/.test(file) || !fs.statSync(full).isFile()) continue;
  if (fs.readFileSync(full, 'utf8').includes('cdnimg.co')) problems.push(`${file} still names cdnimg.co`);
}

const rss = read('rss.xml');
const items = rss.match(/<item>/g)?.length ?? 0;
if (items !== posts.length) problems.push(`rss.xml has ${items} items for ${posts.length} posts`);

const sitemap = read('sitemap.xml');
const urls = [...sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)].map((match) => match[1]);
const expected = [BLOG_URL, ...posts.map((slug) => `${BLOG_URL}/${slug}`), `${BLOG_URL}/author/loupe-team`];
if (urls.length !== expected.length || expected.some((url) => !urls.includes(url))) {
  problems.push(`sitemap.xml lists ${urls.length} URLs, expected ${expected.length}`);
}

if (problems.length > 0) {
  console.error(problems.join('\n'));
  process.exit(1);
}
console.log(`Blog build OK: ${posts.length} posts, ${urls.length} sitemap URLs, ${internalLinks} links into the blog.`);
