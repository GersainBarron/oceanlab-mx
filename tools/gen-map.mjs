import fs from 'node:fs';
import { feature } from 'topojson-client';
import { geoMercator, geoPath, geoGraticule } from 'd3-geo';
const topo = JSON.parse(fs.readFileSync('node_modules/world-atlas/countries-50m.json'));
const countries = feature(topo, topo.objects.countries);
const W = 1000, H = 700;
const box = { type: 'Feature', geometry: { type: 'MultiPoint', coordinates: [[-119.5, 12.5], [-85.5, 33.5]] } };
const proj = geoMercator().fitExtent([[0, 0], [W, H]], box);
const [x0,y0]=proj([-119.5,33.5]);const [x1,y1]=proj([-85.5,12.5]);
proj.clipExtent([[x0,y0],[x1,y1]]);
const path = geoPath(proj).digits(1);
const mex = countries.features.filter(f => f.properties.name === 'Mexico');
const others = countries.features.filter(f => f.properties.name !== 'Mexico');
const d = (fs) => fs.map(f => path(f)).filter(Boolean).join('');
const grat = geoGraticule().extent([[-120, 10], [-85, 35]]).step([5, 5]);
const out = {
  license: 'Natural Earth 1:50m (dominio público) vía world-atlas 2.0.2; proyección Mercator generada con d3-geo.',
  width: Math.round(x1 - x0), height: Math.round(y1 - y0), offset: [x0, y0],
  scale: proj.scale(), translate: proj.translate(),
  mexico: d(mex), others: d(others), graticule: path(grat()),
};
fs.writeFileSync('mexico-map.json', JSON.stringify(out));
console.log(out.width, out.height, x0, y0, (fs.statSync('mexico-map.json').size/1024).toFixed(1)+'KB');
