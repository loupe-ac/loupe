import { defineCollection } from 'astro:content';
import { glob } from 'astro/loaders';
import { z } from 'astro/zod';

export const collections = {
  posts: defineCollection({
    loader: glob({ base: './posts', pattern: '*.md' }),
    schema: z.object({
      title: z.string(),
      description: z.string(),
      // Kept as the exact string the old blog published, so the dates in the
      // meta tags, the feeds and the structured data stay the same.
      publishedAt: z.string().regex(/^\d{4}-\d{2}-\d{2}T[\d:.]+\+00:00$/),
      author: z.enum(['loupe-team']),
      image: z.object({
        src: z.string().startsWith('https://media.loupe.ac/blog/'),
        width: z.number().int(),
        height: z.number().int(),
      }),
      // The imported posts keep the counts the old blog published. A new post
      // leaves them out, and the pages count its words.
      wordCount: z.number().int().positive().optional(),
      readingMinutes: z.number().int().positive().optional(),
      tags: z.array(z.string()).default([]),
    }),
  }),
};
