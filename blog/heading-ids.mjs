import Slugger from 'github-slugger';

// The old blog collapsed a run of hyphens in a heading id, so "Windsurf /
// Devin Desktop" became windsurf-devin-desktop. Links into the posts use those
// ids. Astro keeps an id that is already set, so this plugin runs first.
export const collapsedHeadingIds = () => {
  const slugger = new Slugger();

  return {
    name: 'collapsed-heading-ids',
    element: {
      filter: ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
      visit(node, ctx) {
        if (typeof node.properties?.id === 'string') return;
        ctx.setProperty(node, 'id', slugger.slug(ctx.textContent(node)).replace(/-{2,}/g, '-'));
      },
    },
  };
};
