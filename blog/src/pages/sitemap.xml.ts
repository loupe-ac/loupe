import type { APIRoute } from 'astro';
import { authorUrl, escapeXml, isoDate, postUrl, posts } from '../posts';
import { AUTHORS, BLOG_URL } from '../site.mjs';

export const GET: APIRoute = async () => {
  const all = await posts();
  const newest = all[0] ? isoDate(all[0].data.publishedAt) : undefined;
  const entry = (loc: string, lastmod?: string, image?: string) =>
    [
      `<url><loc>${escapeXml(loc)}</loc>`,
      lastmod ? `<lastmod>${lastmod}</lastmod>` : '',
      image ? `<image:image><image:loc>${escapeXml(image)}</image:loc></image:image>` : '',
      '</url>',
    ].join('');

  const xml = [
    '<?xml version="1.0" encoding="UTF-8"?>',
    '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">',
    entry(BLOG_URL, newest),
    ...all.map((post) => entry(postUrl(post), isoDate(post.data.publishedAt), post.data.image.src)),
    ...Object.keys(AUTHORS).map((author) => entry(authorUrl(author as keyof typeof AUTHORS))),
    '</urlset>',
    '',
  ].join('\n');

  return new Response(xml, { headers: { 'Content-Type': 'application/xml; charset=utf-8' } });
};
