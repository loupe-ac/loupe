import type { APIRoute } from 'astro';
import { authorName, escapeXml, postUrl, posts, rssDate } from '../posts';
import { BLOG_DESCRIPTION, BLOG_NAME, BLOG_URL } from '../site.mjs';

export const GET: APIRoute = async () => {
  const all = await posts();
  const items = all.map((post) => {
    const url = escapeXml(postUrl(post));

    return [
      '<item>',
      `<title>${escapeXml(post.data.title)}</title>`,
      `<link>${url}</link>`,
      `<guid isPermaLink="true">${url}</guid>`,
      `<pubDate>${rssDate(post.data.publishedAt)}</pubDate>`,
      `<description>${escapeXml(post.data.description)}</description>`,
      `<dc:creator>${escapeXml(authorName(post.data.author))}</dc:creator>`,
      `<media:content url="${escapeXml(post.data.image.src)}" medium="image"/>`,
      '</item>',
    ].join('');
  });

  const xml = [
    '<?xml version="1.0" encoding="UTF-8"?>',
    '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/">',
    '<channel>',
    `<title>${escapeXml(BLOG_NAME)}</title>`,
    `<link>${BLOG_URL}</link>`,
    `<description>${escapeXml(BLOG_DESCRIPTION)}</description>`,
    '<language>en</language>',
    all[0] ? `<lastBuildDate>${rssDate(all[0].data.publishedAt)}</lastBuildDate>` : '',
    `<atom:link href="${BLOG_URL}/rss.xml" rel="self" type="application/rss+xml"/>`,
    ...items,
    '</channel>',
    '</rss>',
    '',
  ].join('\n');

  return new Response(xml, { headers: { 'Content-Type': 'application/rss+xml; charset=utf-8' } });
};
