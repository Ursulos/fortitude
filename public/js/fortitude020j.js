/* 020-J — SVG local, aucun CDN, aucun calcul financier côté navigateur. */
(() => {
  'use strict';
  const NS = 'http://www.w3.org/2000/svg';
  const make = (tag, attrs = {}, content = null) => {
    const node = document.createElementNS(NS, tag);
    Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, String(value)));
    if (content !== null) node.textContent = String(content);
    return node;
  };
  const euro = (n) => {
    if (!Number.isFinite(n)) return '—';
    const a = Math.abs(n);
    const scale = a >= 1e9 ? 1e9 : a >= 1e6 ? 1e6 : a >= 1e3 ? 1e3 : 1;
    const suffix = scale === 1e9 ? ' Md' : scale === 1e6 ? ' M' : scale === 1e3 ? ' k' : '';
    return new Intl.NumberFormat('fr-FR', {maximumFractionDigits:scale === 1 ? 0 : 1}).format(n/scale) + suffix;
  };
  const fmt = n => new Intl.NumberFormat('fr-FR', {maximumFractionDigits:2}).format(n) + ' Ar';
  const isValid = v => /^-?\d+(?:\.\d+)?$/.test(String(v)) && Number.isFinite(Number(v)) && Number(v)>=0;
  function parse(el) {
    const labels = JSON.parse(el.dataset.ftChartLabels || '[]');
    const items = JSON.parse(el.dataset.ftChartSeries || '[]');
    if (!Array.isArray(labels) || !Array.isArray(items) || items.length > 72 ||
        !items.every(r => typeof r.label==='string' && r.label.length<=180 &&
           Array.isArray(r.values) && r.values.length===labels.length && r.values.every(isValid))) return null;
    return {labels:labels.map(String).slice(0,3), items};
  }
  function renderLine(svg, data) {
    const W=760,H=268, L=67,R=19,T=20,B=35;
    const aw=W-L-R, ah=H-T-B;
    svg.setAttribute('viewBox',`0 0 ${W} ${H}`);
    const values=data.items.flatMap(r=>r.values.map(Number));
    const max=Math.max(0,...values);
    const top=max===0?1:max*1.12;
    const x=i=>L+(data.items.length<2?aw/2:i*aw/(data.items.length-1));
    const y=v=>T+ah-(v/top)*ah;
    for(let i=0;i<=4;i++){
      const yy=T+ah*i/4;
      svg.append(make('line',{x1:L,x2:W-R,y1:yy,y2:yy,class:'ft-grid-020j'}));
      svg.append(make('text',{x:L-10,y:yy+4,'text-anchor':'end',class:'ft-axis-020j'},euro(top*(4-i)/4)));
    }
    data.items.forEach((r,i)=>{
      if(i%Math.max(1,Math.ceil(data.items.length/12))!==0)return;
      svg.append(make('text',{x:x(i),y:H-9,'text-anchor':'middle',class:'ft-axis-020j'},r.label));
    });
    data.labels.slice(0,2).forEach((label, k)=>{
      const cls=k===0?'primary':'secondary';
      const points=data.items.map((r,i)=>`${x(i).toFixed(2)},${y(Number(r.values[k])).toFixed(2)}`).join(' ');
      svg.append(make('polyline',{points,fill:'none','stroke-width':3,'stroke-linecap':'round','stroke-linejoin':'round',class:`ft-line-${cls}-020j`}));
      data.items.forEach((r,i)=>{
        const dot=make('circle',{cx:x(i),cy:y(Number(r.values[k])),r:4,class:`ft-dot-${cls}-020j`});
        dot.append(make('title',{},`${r.label} — ${label} : ${fmt(Number(r.values[k]))}`));
        svg.append(dot);
      });
    });
  }
  function renderBar(svg, data) {
    const n=data.items.length, W=760, rowH=37, H=Math.max(105,n*rowH+30), L=180, R=82;
    const aw=W-L-R;
    svg.setAttribute('viewBox',`0 0 ${W} ${H}`);
    const max=Math.max(0,...data.items.map(r=>Number(r.values[0])));
    const top=max===0?1:max*1.07;
    [0,.5,1].forEach(p=>{
      const xx=L+p*aw;
      svg.append(make('line',{x1:xx,x2:xx,y1:8,y2:H-12,class:'ft-grid-020j'}));
    });
    data.items.forEach((r,i)=>{
      const yy=13+i*rowH;
      const value=Number(r.values[0]);
      const safeLabel=r.label.length>26?r.label.slice(0,25)+'…':r.label;
      svg.append(make('text',{x:L-12,y:yy+16,'text-anchor':'end',class:'ft-axis-020j'},safeLabel));
      const bar=make('rect',{x:L,y:yy,width:Math.max(0,value/top*aw),height:21,rx:3,class:'ft-bar-020j'});
      bar.append(make('title',{},`${r.label} : ${fmt(value)}`));
      svg.append(bar);
      svg.append(make('text',{x:L+Math.max(0,value/top*aw)+7,y:yy+16,class:'ft-axis-020j'},euro(value)));
    });
    if(n===0){svg.append(make('text',{x:W/2,y:65,'text-anchor':'middle',class:'ft-axis-020j'},'Aucune société enregistrée'));}
  }
  function draw(el){
    if(el.dataset.ftRendered==='1' || el.closest('details:not([open])'))return;
    let data;
    try {data=parse(el);}catch(_){data=null;}
    if(!data || !['line','bar'].includes(el.dataset.ftChartType))return;
    const svg=make('svg',{role:'img','aria-label':el.dataset.ftChartTitle||'Graphique',preserveAspectRatio:'xMinYMin meet'});
    const title=make('title',{},el.dataset.ftChartTitle||'Graphique');
    svg.append(title);
    try {
      if(el.dataset.ftChartType==='line')renderLine(svg,data);
      else renderBar(svg,data);
    }catch(_){return;}
    const legend=document.createElement('div'); legend.className='ft-chart-legend-020j';
    if(el.dataset.ftChartType==='line'){
      data.labels.slice(0,2).forEach(label=>{
        const span=document.createElement('span'), mark=document.createElement('i');
        span.append(mark,document.createTextNode(label));legend.append(span);
      });
    }
    el.replaceChildren(svg,legend);
    el.dataset.ftRendered='1';
  }
  function init(){
    const nodes=[...document.querySelectorAll('.ft-chart-020j[data-ft-chart-series]')];
    nodes.forEach(el=>{
      const owner=el.closest('details');
      if(owner){owner.addEventListener('toggle',()=>{if(owner.open)draw(el);});}
      else draw(el);
    });
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});
  else init();
})();
