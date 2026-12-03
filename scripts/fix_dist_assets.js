const fs = require('fs');
const path = require('path');

const HEAD_SCRIPT = `<script>
window.INVITEES_BASE=(location.pathname.indexOf('/wifi')===0?'/wifi':'');
(function(b){
  var v='20261203b';
  var l=document.createElement('link');l.rel='stylesheet';l.href=b+'/styles.css?v='+v;document.head.appendChild(l);
  var s=document.createElement('script');s.defer=true;s.src=b+'/app.js?v='+v;document.head.appendChild(s);
})(window.INVITEES_BASE);
</script>`;

function fixHtml(file) {
  let h = fs.readFileSync(file, 'utf8');
  const o = h;
  // Remove prior base/bootstrap injections and static asset tags
  h = h.replace(/\n?<script>window\.INVITEES_BASE[\s\S]*?<\/script>/g, '');
  h = h.replace(/\s*<link rel="stylesheet" href="\/?styles\.css"\s*\/?>/g, '');
  h = h.replace(/\s*<script defer src="\/?app\.js"><\/script>/g, '');
  if (!h.includes('window.INVITEES_BASE')) {
    h = h.replace('<head>', '<head>\n' + HEAD_SCRIPT);
  }
  if (h !== o) {
    fs.writeFileSync(file, h);
    console.log('fixed', file);
  }
}

function walk(d) {
  for (const n of fs.readdirSync(d)) {
    const f = path.join(d, n);
    if (fs.statSync(f).isDirectory()) walk(f);
    else if (n.endsWith('.html')) fixHtml(f);
  }
}

walk('D:/Story for you/Invitees_Project/wifi/app/dist');
[
  'D:/Story for you/Invitees_Project/wifi/app/index.html',
  'D:/Story for you/Invitees_Project/wifi/index.html',
].forEach((f) => {
  if (fs.existsSync(f)) fixHtml(f);
});
