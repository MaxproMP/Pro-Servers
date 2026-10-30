// Copia a vendor/ lo mínimo de node_modules para servir la landing sin CDN.
// Uso: npm run vendor   (si falta un archivo de origen, falla con código 1)
const fs = require('fs'), path = require('path');
const NM = path.join(__dirname, '..', 'node_modules'), OUT = path.join(__dirname, '..', 'vendor');
const T = 'three', F = '@fontsource';
const jobs = [
  // [origen dentro de node_modules, destino dentro de vendor/]
  [`${T}/build/three.module.js`, 'three/three.module.js'],
  [`${T}/build/three.core.js`, 'three/three.core.js'],
  [`${T}/examples/jsm/loaders/FontLoader.js`, 'three/addons/loaders/FontLoader.js'],
  [`${T}/examples/jsm/geometries/TextGeometry.js`, 'three/addons/geometries/TextGeometry.js'],
  [`${T}/LICENSE`, 'three/LICENSE'],
  ['gsap/dist/gsap.min.js', 'gsap/gsap.min.js'],
  ['gsap/dist/ScrollTrigger.min.js', 'gsap/ScrollTrigger.min.js'],
  ['lenis/dist/lenis.min.js', 'lenis/lenis.min.js'],
  ['lenis/LICENSE', 'lenis/LICENSE'],
];
for (const w of [400, 500, 600]) jobs.push([`${F}/plus-jakarta-sans/files/plus-jakarta-sans-latin-${w}-normal.woff2`, `fonts/plus-jakarta-sans-latin-${w}-normal.woff2`]);
for (const w of [400, 600]) jobs.push([`${F}/jetbrains-mono/files/jetbrains-mono-latin-${w}-normal.woff2`, `fonts/jetbrains-mono-latin-${w}-normal.woff2`]);
jobs.push([`${F}/plus-jakarta-sans/LICENSE`, 'fonts/LICENSE-plus-jakarta-sans.txt'], [`${F}/jetbrains-mono/LICENSE`, 'fonts/LICENSE-jetbrains-mono.txt']);

// La fuente helvetiker_bold NO viene en el paquete npm de three: se baja una vez del repo oficial, fijada al tag r186.
const REPO = 'https://raw.githubusercontent.com/mrdoob/three.js/r186/examples/fonts/';
async function bajar(nombre, dst) {
  const r = await fetch(REPO + nombre); if (!r.ok) throw new Error(nombre + ' -> HTTP ' + r.status);
  const b = path.join(OUT, dst); fs.mkdirSync(path.dirname(b), { recursive: true });
  fs.writeFileSync(b, Buffer.from(await r.arrayBuffer())); console.log('baj.   vendor/' + dst + '  (' + fs.statSync(b).size + ' B)');
}
// licencias opcionales (se avisa si no están en el paquete)
for (const [src, dst] of [['gsap/LICENSE', 'gsap/LICENSE'], ['gsap/LICENSE.md', 'gsap/LICENSE.md'], ['gsap/license.txt', 'gsap/license.txt']]) {
  const a = path.join(NM, src); if (fs.existsSync(a)) { fs.mkdirSync(path.join(OUT, 'gsap'), { recursive: true }); fs.copyFileSync(a, path.join(OUT, dst)); console.log('ok     vendor/' + dst); }
}
let falta = 0;
for (const [src, dst] of jobs) {
  const a = path.join(NM, src), b = path.join(OUT, dst);
  if (!fs.existsSync(a)) { console.error('FALTA  ' + src); falta++; continue; }
  fs.mkdirSync(path.dirname(b), { recursive: true }); fs.copyFileSync(a, b);
  console.log('ok     vendor/' + dst + '  (' + fs.statSync(b).size + ' B)');
}
// @font-face locales (solo subconjunto latin: cubre español)
const face = (fam, w, file) => `@font-face{font-family:"${fam}";font-style:normal;font-weight:${w};font-display:swap;src:url("./${file}") format("woff2");unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}`;
const css = [400, 500, 600].map(w => face('Plus Jakarta Sans', w, `plus-jakarta-sans-latin-${w}-normal.woff2`)).concat([400, 600].map(w => face('JetBrains Mono', w, `jetbrains-mono-latin-${w}-normal.woff2`))).join('\n') + '\n';
fs.writeFileSync(path.join(OUT, 'fonts', 'fonts.css'), '/* Generado por scripts/vendor.js */\n' + css);
console.log('ok     vendor/fonts/fonts.css');
(async () => {
  try { await bajar('helvetiker_bold.typeface.json', 'three/fonts/helvetiker_bold.typeface.json'); await bajar('LICENSE', 'three/fonts/LICENSE-MgOpen.txt'); }
  catch (e) { console.error('FALTA  ' + e.message); falta++; }
  if (falta) { console.error(falta + ' archivo(s) faltan'); process.exit(1); }
})();
if (false) { console.error(falta + ' archivo(s) de origen faltan'); process.exit(1); }
