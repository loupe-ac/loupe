// Facts about the blog that the pages, the feeds and the build check share.

export const BLOG_ORIGIN = 'https://loupe.ac';
export const BLOG_URL = `${BLOG_ORIGIN}/blog`;
export const BLOG_NAME = 'Loupe';
export const BLOG_DESCRIPTION =
  'Loupe is a workflow platform that orchestrates coding agents across product design, technical design, implementation, and review.';
export const TWITTER_SITE = '@loupehq';

// The images live in a public bucket behind this host, under blog/.
export const MEDIA_ORIGIN = 'https://media.loupe.ac';

export const AUTHORS = {
  'loupe-team': { name: 'Loupe Team' },
};

// The stamp step of the app replaces each marker with the rendered site bar or
// footer of the running instance. The docs build uses the same strings.
export const NAV_MARKER = '<!--LOUPE_SITE_NAV-->';
export const FOOTER_MARKER = '<!--LOUPE_SITE_FOOTER-->';
