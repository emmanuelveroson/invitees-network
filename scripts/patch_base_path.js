const fs = require('fs');

const PREAMBLE = `const BASE = (typeof window !== 'undefined' && window.INVITEES_BASE) || (typeof location !== 'undefined' && location.pathname.indexOf('/wifi') === 0 ? '/wifi' : '');
const API = BASE + '/api';
const abs = (p) => BASE + (String(p).charAt(0) === '/' ? p : '/' + p);
`;

function patchAppJs(p) {
  let t = fs.readFileSync(p, 'utf8');
  if (t.includes('const abs = (p)')) {
    console.log('already patched', p);
    return;
  }
  if (t.startsWith("const API = '/api';")) {
    t = PREAMBLE + t.slice("const API = '/api';".length);
  } else if (t.startsWith('const API = "/api";')) {
    t = PREAMBLE + t.slice('const API = "/api";'.length);
  } else {
    console.log('unexpected start', p);
    return;
  }
  // Replace absolute paths in template strings carefully
  t = t.replace(/(href|src)="(\/[^"]*)"/g, (_, attr, path) => `${attr}="\${abs("${path}")}"`);
  fs.writeFileSync(p, t);
  console.log('patched', p);
}

function patchHtml(file) {
  let h = fs.readFileSync(file, 'utf8');
  if (h.includes('window.INVITEES_BASE')) return;
  if (!h.includes('<head>')) return;
  h = h.replace(
    '<head>',
    `<head>\n<script>window.INVITEES_BASE=(location.pathname.indexOf('/wifi')===0?'/wifi':'');</script>`
  );
  // Prefix root-absolute assets when under /wifi via <base> tag
  if (!h.includes('<base ')) {
    h = h.replace(
      '<head>\n<script>window.INVITEES_BASE=(location.pathname.indexOf(\'/wifi\')===0?\'/wifi\':\'\');</script>',
      `<head>\n<script>window.INVITEES_BASE=(location.pathname.indexOf('/wifi')===0?'/wifi':'');document.write(window.INVITEES_BASE?'<base href=\"'+window.INVITEES_BASE+'/\" />':'');</script>`
    );
  }
  fs.writeFileSync(file, h);
  console.log('html', file);
}

function walk(dir, fn) {
  for (const name of fs.readdirSync(dir)) {
    const f = dir + '/' + name;
    if (fs.statSync(f).isDirectory()) walk(f, fn);
    else fn(f);
  }
}

patchAppJs('D:/Story for you/Invitees_Project/wifi/app/app.js');
patchAppJs('D:/Story for you/Invitees_Project/wifi/app/dist/app.js');
walk('D:/Story for you/Invitees_Project/wifi/app/dist', (f) => {
  if (f.endsWith('.html')) patchHtml(f);
});
walk('D:/Story for you/Invitees_Project/wifi/app', (f) => {
  if (f.endsWith('index.html') && f.includes('D:/Story for you/Invitees_Project/wifi/app/index.html')) patchHtml(f);
});
if (fs.existsSync('D:/Story for you/Invitees_Project/wifi/index.html')) {
  patchHtml('D:/Story for you/Invitees_Project/wifi/index.html');
}
