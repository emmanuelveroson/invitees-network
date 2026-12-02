import { cp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.dirname(fileURLToPath(import.meta.url));
const output = path.join(root, 'dist');
const routes = ['pricing', 'become-wakala', 'about', 'contact', 'login'];

await rm(output, { recursive: true, force: true });
await mkdir(output, { recursive: true });
for (const file of ['index.html', 'styles.css', 'app.js', 'dashboard-blue.svg', 'dashboard-orange.svg', 'brand-mark.svg']) {
  await cp(path.join(root, file), path.join(output, file));
}
for (const route of routes) {
  const directory = path.join(output, route);
  await mkdir(directory, { recursive: true });
  await writeFile(path.join(directory, 'index.html'), await readFile(path.join(root, 'index.html')));
}
console.log(`Built static site with ${routes.length + 1} routes in dist/`);
