const fs = require('fs');
const path = require('path');

const LOGO_REL = '../assets/brand/invitees-network-logo.png';
const LOGO_AUTH = '../../assets/brand/invitees-network-logo.png';

function walk(dir, files = []) {
  for (const n of fs.readdirSync(dir)) {
    const f = path.join(dir, n);
    if (fs.statSync(f).isDirectory()) walk(f, files);
    else if (n.endsWith('.html')) files.push(f);
  }
  return files;
}

const pagesRoot = 'D:/Story for you/Invitees_Project/wifi/pages';
for (const file of walk(pagesRoot)) {
  let h = fs.readFileSync(file, 'utf8');
  const o = h;
  const logo = file.includes(`${path.sep}auth${path.sep}`) ? LOGO_AUTH : LOGO_REL;
  // Replace lucide wifi brand-mark blocks with logo image
  h = h.replace(
    /<div class="brand-mark">\s*<i data-lucide="wifi"[^>]*><\/i>\s*<\/div>/g,
    `<div class="brand-mark brand-mark-logo"><img src="${logo}" alt="INVITEES NETWORK" /></div>`
  );
  h = h.replace(
    /<div class="brand-mark" style="width:34px;height:34px;">\s*<i data-lucide="wifi"[^>]*><\/i>\s*<\/div>/g,
    `<div class="brand-mark brand-mark-logo" style="width:34px;height:34px;"><img src="${logo}" alt="INVITEES NETWORK" /></div>`
  );
  if (h !== o) {
    fs.writeFileSync(file, h);
    console.log('logo', path.relative(pagesRoot, file));
  }
}
