import { getCollection, type CollectionEntry } from 'astro:content';
import { AUTHORS, BLOG_URL } from './site.mjs';

export type Post = CollectionEntry<'posts'>;

/** Every post, newest first. */
export async function posts(): Promise<Post[]> {
  const all = await getCollection('posts');

  return all.sort((a, b) => Date.parse(b.data.publishedAt) - Date.parse(a.data.publishedAt));
}

export function postUrl(post: Post): string {
  return `${BLOG_URL}/${post.id}`;
}

export function authorUrl(author: keyof typeof AUTHORS): string {
  return `${BLOG_URL}/author/${author}`;
}

export function authorName(author: keyof typeof AUTHORS): string {
  return AUTHORS[author].name;
}

/** The date with milliseconds and a Z, as in 2026-10-17T06:42:27.117Z. */
export function isoDate(value: string): string {
  return new Date(value).toISOString();
}

/** The RFC 822 date of RSS, as in Sun, 29 Nov 2026 09:12:51 GMT. */
export function rssDate(value: string): string {
  return new Date(value).toUTCString();
}

/** The date a reader sees, as in Oct 17, 2026. */
export function displayDate(value: string): string {
  return new Date(value).toLocaleDateString('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    timeZone: 'UTC',
  });
}

/** The words of the Markdown source, without its images, link targets and tags. */
export function wordCount(post: Post): number {
  if (post.data.wordCount !== undefined) return post.data.wordCount;
  const text = (post.body ?? '')
    .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
    .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/<[^>]+>/g, ' ');

  return text.split(/\s+/).filter((word) => /\w/.test(word)).length;
}

export function readingMinutes(post: Post): number {
  return post.data.readingMinutes ?? Math.max(1, Math.round(wordCount(post) / 230));
}

export function escapeXml(value: string): string {
  return value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&apos;');
}
