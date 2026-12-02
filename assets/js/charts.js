function themeColors(){
  const cs = getComputedStyle(document.documentElement);
  return {
    text: cs.getPropertyValue('--text').trim(),
    dim: cs.getPropertyValue('--text-dim').trim(),
    grid: cs.getPropertyValue('--chart-grid').trim(),
    accent: cs.getPropertyValue('--accent').trim(),
    accent2: cs.getPropertyValue('--accent-2').trim(),
    success: cs.getPropertyValue('--success').trim(),
    warning: cs.getPropertyValue('--warning').trim(),
    danger: cs.getPropertyValue('--danger').trim(),
    info: cs.getPropertyValue('--info').trim(),
  };
}

function hexToRgba(hex, a){
  let c = hex.trim();
  if(c[0] !== '#') return c; // already rgba/hsl etc, best effort
  c = c.substring(1);
  if(c.length === 3) c = c.split('').map(x=>x+x).join('');
  const num = parseInt(c,16);
  const r=(num>>16)&255, g=(num>>8)&255, b=num&255;
  return `rgba(${r},${g},${b},${a})`;
}

// Registry so we can rebuild charts on theme change
window._dimariaCharts = window._dimariaCharts || [];

function registerChart(builderFn){
  const chart = builderFn();
  window._dimariaCharts.push({ builder: builderFn, chart });
}

window.addEventListener('dimaria-theme-change', ()=>{
  window._dimariaCharts.forEach(entry=>{
    entry.chart.destroy();
    entry.chart = entry.builder();
  });
});
