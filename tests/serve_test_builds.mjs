import { readFile } from 'node:fs/promises';
import { extname, resolve, sep } from 'node:path';

const mimeTypes = {
  '.css': 'text/css',
  '.js': 'application/javascript',
  '.webp': 'image/webp',
  '.svg': 'image/svg+xml',
};

export async function serveTestBuilds(page) {
  const builds = new Map();
  for (const name of ['WEB', 'PANEL']) {
    const directory = process.env['IWE_TEST_' + name + '_BUILD'];
    if (directory) {
      const { origin } = new URL(process.env['IWE_TEST_' + name + '_URL']);
      builds.set(origin, resolve(directory));
    }
  }
  if (builds.size === 0) return;

  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    const root = builds.get(url.origin);
    if (!root || url.pathname.startsWith('/api/')) return route.abort();
    const extension = extname(url.pathname);
    const path = resolve(root, extension ? '.' + url.pathname : 'index.html');
    if (!path.startsWith(root + sep)) return route.abort();
    try {
      const body = await readFile(path);
      await route.fulfill({ body, contentType: !extension ? 'text/html' :
        mimeTypes[extension] || 'application/octet-stream' });
    } catch (error) {
      if (error.code !== 'ENOENT') throw error;
      await route.fulfill({ status: 404, body: 'Not Found' });
    }
  });
}
