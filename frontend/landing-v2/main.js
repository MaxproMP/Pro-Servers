/* Professional Servers · landing. Librerías locales (vendor/): gsap + ScrollTrigger, lenis. */
await (window.PSI18N ? window.PSI18N.listo : null);   // idioma: espera al diccionario para pintar ya traducido
const tr = (x) => (window.PSI18N ? window.PSI18N.t(x) : x);
const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const small = () => innerWidth < 760;
const root = document.documentElement;
root.classList.add('js');
const hasGSAP = !!(window.gsap && window.ScrollTrigger);
if (hasGSAP) gsap.registerPlugin(ScrollTrigger);

/* ================= Scroll suave: Lenis conectado al ticker de GSAP ================= */
let lenis = null;
if (!reduce && window.Lenis) {
  lenis = new Lenis({ duration: 1.1, smoothWheel: true });
  if (hasGSAP) {
    lenis.on('scroll', ScrollTrigger.update);
    gsap.ticker.add((t) => lenis.raf(t * 1000));
    gsap.ticker.lagSmoothing(0);
  } else {
    const raf = (t) => { lenis.raf(t); requestAnimationFrame(raf); };
    requestAnimationFrame(raf);
  }
}
document.addEventListener('click', (e) => {
  const a = e.target.closest('a[href^="#"]');
  if (!a) return;
  const id = a.getAttribute('href');
  e.preventDefault();
  if (id === '#') return;                    // enlaces pendientes: no saltan
  const t = $(id); if (!t) return;
  // secciones de pantalla completa (planes, funciones, pasos, consola) aterrizan al ras del borde: si no, asoma el pie de la sección anterior bajo la nav
  const ras = t.matches('.planes,.pantalla,.consola');
  if (lenis) lenis.scrollTo(t, { offset: ras ? 0 : -88 }); else t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth' });
});

/* ================= Planes: imagen y orden fijos; precio, specs y estado salen de /api/plans (config/planes.php) ================= */
const PLANES = [
  { id: 'redstone', img: 'assets/planes/redstone-cofre.webp' },
  { id: 'oro', img: 'assets/planes/oro-cofre.webp' },
  { id: 'netherite', img: 'assets/planes/netherite-cofre.webp' },
];
const el = (tag, cls, txt) => { const e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; };
const list = $('#plan-list');
const titulo = (id) => id.replace(/-/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
/* Sin catálogo (todavía cargando o sin conexión) cada columna muestra "—": nunca un precio inventado. */
function pintarPlanes(cat) {
  list.replaceChildren();
  PLANES.forEach((p, i) => {
    const d = cat?.[p.id], nombre = d?.titulo || titulo(p.id), cotizar = d && d.estado !== 'publicado';
    const col = el('article', `col plan-${p.id}`); col.id = p.id; col.setAttribute('aria-label', tr('Plan {0}').replace('{0}', nombre));
    const bg = el('div', 'col-bg'); bg.setAttribute('aria-hidden', 'true');
    const im = el('img'); im.src = p.img; im.alt = ''; im.width = 2576; im.height = 1438; im.decoding = 'async'; im.loading = 'lazy'; bg.append(im);
    const inn = el('div', 'col-in');
    const top = el('div', 'col-top'); top.append(el('p', 'plan-tag', `Plan ${String(i + 1).padStart(2, '0')} / ${String(PLANES.length).padStart(2, '0')}`), el('h3', 'plan-name', nombre));
    // Créditos mensuales de Mine AI: solo los planes a la venta los publican (1 crédito = 1 consulta).
    if (d && !cotizar && d.consultas_ia) top.append(el('span', 'badge', tr('Mine AI · {0} créditos/mes').replace('{0}', Number(d.consultas_ia).toLocaleString(window.PSI18N?.locale || 'es-AR'))));
    const bot = el('div', 'col-bot');
    const price = el('p', 'price');
    if (cotizar) price.append(el('b', 'tbd', d.presupuesto ? tr('A medida') : tr('Precio a definir')));
    else price.append(el('b', null, d ? `$${Number(d.precio_mensual)}` : '—'), el('small', null, tr('/mes')));
    bot.append(price);
    const specs = el('div', 'specs');
    const v = (x, f) => (d && x !== undefined ? f(x) : '—');
    [['RAM', v(d?.memoria_mb, n => `${Math.round(n / 1024)} GB`)], ['CPU', v(d?.cpu_cores, n => tr('{0} núcleos').replace('{0}', n))],
      [tr('Disco'), v(d?.almacenamiento_gb, n => `${n} GB`)], [tr('Jugadores'), v(d?.max_jugadores, n => (n === null ? (cotizar ? tr('A definir') : tr('Ilimitados')) : String(n)))]]
      .forEach(([k, val]) => { const sp = el('div', 'spec'); sp.append(el('em', null, k), el('strong', null, val)); specs.append(sp); });
    const btn = el('a', 'btn-plan', cotizar ? (d.presupuesto ? tr('Solicitar presupuesto') : tr('Consultar')) : tr('Elegir {0}').replace('{0}', nombre)); btn.href = '/planes.html';
    bot.append(specs, btn); inn.append(top, bot);
    col.append(bg, el('div', 'col-veil'), inn); list.append(col);
  });
}
pintarPlanes(null);
fetch('/api/plans', { headers: { Accept: 'application/json' } }).then(r => (r.ok ? r.json() : null))
  .then(d => { if (Array.isArray(d?.planes)) pintarPlanes(Object.fromEntries(d.planes.map(x => [x.nombre, x]))); }).catch(() => {});

/* ================= Consola: texto real, letra por letra, barra sincronizada ================= */
const LINEAS = ['> Iniciando Professional Servers...', '> Cargando panel de control', '> Creando servidor Minecraft Java...', '> Preparando el mundo', '> Instalando modpack desde CurseForge...', '> Configurando consola y archivos del servidor', '> Asignando la dirección del servidor (IP y puerto)...', '> Conectando con Pro Server Bot en Discord', '> Activando Mine AI para diagnóstico de logs', '> Servidor listo. Compartí la dirección con tus amigos.', '> Listo. Bienvenido a Professional Servers.'].map(tr);   // flujo de ejemplo: sin estados reales ni datos de sesión
const term = $('#term'), termBar = $('#termBar');
const CHAR_MS = 25, LINEA_MS = 400;                  // ritmo del tipeado
/* Pinta las líneas completas hasta n y, si hay línea activa, su texto parcial; el cursor va al final de la última línea pintada. Texto fijo, sin datos de sesión ni del backend. */
function pintarTerm(n, parcial, ch) {
  term.replaceChildren();
  const hasta = parcial != null ? n + 1 : n;
  for (let i = 0; i < hasta; i++) {
    const txt = i < n ? LINEAS[i] : LINEAS[i].slice(0, ch);
    const l = el('span', i === LINEAS.length - 1 ? 'ok' : null, txt);
    if (i === hasta - 1) l.append(el('span', 'cur'));
    term.append(l);
    if (i < hasta - 1) term.append('\n');
  }
  term.scrollTop = term.scrollHeight;                // si no entran, el texto se desplaza solo hacia la última línea
}
let termIniciada = false;
function escribirConsola() {
  if (termIniciada) return; termIniciada = true;
  let l = 0, c = 0;
  const paso = () => {
    if (l >= LINEAS.length) { pintarTerm(LINEAS.length); termBar.style.width = '100%'; return; }   // al terminar: cursor parpadeando en la última línea
    const txt = LINEAS[l];
    if (c <= txt.length) {
      pintarTerm(l, true, c);
      termBar.style.width = `${((l + c / txt.length) / LINEAS.length) * 100}%`;
      c++; setTimeout(paso, CHAR_MS);
    } else { l++; c = 0; setTimeout(paso, LINEA_MS); }
  };
  paso();
}
if (reduce) { pintarTerm(LINEAS.length); termBar.style.width = '100%'; }   // movimiento reducido: todo visible, cursor fijo

const clamp01 = (x) => Math.min(1, Math.max(0, x));
const suave = (t) => t * t * (3 - 2 * t);
/* ================= Planes: tres columnas; entrada ligada al scroll (clip-path de abajo hacia arriba, desfase 0,15) ================= */
const cols = $$('.col');
function revelar(tl, col, at, dur, ease) {
  tl.fromTo(col, { clipPath: 'inset(100% 0% 0% 0%)' }, { clipPath: 'inset(0% 0% 0% 0%)', duration: dur, ease }, at)
    .fromTo($('.col-bg', col), { scale: 1.15 }, { scale: 1, duration: dur, ease }, at)
    .fromTo($('.col-in', col), { opacity: 0, y: 24 }, { opacity: 1, y: 0, duration: dur * 0.5, ease }, at + dur * 0.5);   // el texto entra después de la imagen
}
if (!reduce && hasGSAP && cols.length) gsap.matchMedia().add({ desk: '(min-width:768px)', mob: '(max-width:767px)' }, (ctx) => {
  if (ctx.conditions.desk) {
    const tl = gsap.timeline({ scrollTrigger: { trigger: '#planes', start: 'top 95%', end: 'top 20%', scrub: true } });
    cols.forEach((c, i) => revelar(tl, c, i * 0.15, 0.7, 'power2.out'));
  } else {
    cols.forEach((c) => { const tl = gsap.timeline({ scrollTrigger: { trigger: c, start: 'top 85%', once: true } }); revelar(tl, c, 0, 0.7, 'power2.out'); });
  }
});

/* ================= Hero: video que avanza con el scroll ================= */
const heroSec = $('#inicio'), vid = $('#heroVideo'), logo = $('#heroLogo'), logoImg = $('img', logo), copy = $('#heroCopy'), veilTxt = $('#heroVeilText');
window.__scrub = { seeks: [], lag: 0 };          // métricas para pruebas
/* Logo sobre el sol: posición calculada sobre el área real del video (object-fit: cover, 1920×1080), no sobre la ventana */
const SOL = { x: 0.5, y: 0.395, W: 1920, H: 1080 };
function ubicarLogo() {
  const stick = logo.parentElement, W = stick.clientWidth, H = stick.clientHeight;
  const k = Math.max(W / SOL.W, H / SOL.H), rw = SOL.W * k, rh = SOL.H * k;
  logo.style.left = `${(W - rw) / 2 + SOL.x * rw}px`; logo.style.top = `${(H - rh) / 2 + SOL.y * rh}px`;
}
ubicarLogo(); addEventListener('resize', ubicarLogo);
(function hero() {
  // Movimiento reducido o pantalla chica (mismo corte que styles.css): poster, logo y texto estáticos; el video no se descarga
  if (reduce || matchMedia('(max-width: 759px)').matches) { heroSec.classList.add('estatico'); ubicarLogo(); return; }
  let listo = false, rafId = 0, visible = true;
  const caer = () => { heroSec.classList.add('no-video'); };       // sin video: queda poster.jpg de fondo
  vid.addEventListener('error', caer, true);
  vid.addEventListener('loadedmetadata', () => { listo = Number.isFinite(vid.duration); }, { once: true });
  vid.addEventListener('stalled', () => { if (!listo && vid.readyState < 1) vid.load(); });
  let tSet = 0;
  vid.addEventListener('seeking', () => { tSet = performance.now(); });
  vid.addEventListener('seeked', () => { if (tSet && window.__scrub.seeks.length < 2000) window.__scrub.seeks.push(Math.round((performance.now() - tSet) * 10) / 10); });
  vid.src = vid.dataset.src; vid.pause();
  const cuadro = () => {
    const top = heroSec.getBoundingClientRect().top + scrollY, max = heroSec.offsetHeight - innerHeight;
    const p = max > 0 ? clamp01((scrollY - top) / max) : 0;
    if (listo) {
      const target = p * vid.duration;
      if (Math.abs(vid.currentTime - target) >= 0.03) vid.currentTime = target;
      window.__scrub.lag = Math.abs(vid.currentTime - target);
    }
    const lp = suave(clamp01((p - 0.62) / 0.22));                  // logo: aparece pasando 0,62 (escala 0,6 → 1)
    logo.style.opacity = lp; logoImg.style.transform = `scale(${0.6 + 0.4 * lp})`;   // opacidad en el contenedor, escala en la imagen, sombra en un nodo aparte (CSS)
    const cp = suave(clamp01((p - 0.8) / 0.15));                   // texto final: desde 0,8
    copy.style.opacity = cp; copy.style.transform = `translateY(${(1 - cp) * 20}px)`; veilTxt.style.opacity = cp;
    window.__scrub.p = p;
    rafId = visible ? requestAnimationFrame(cuadro) : 0;
  };
  new IntersectionObserver((es) => { visible = es[0].isIntersecting; if (visible && !rafId) rafId = requestAnimationFrame(cuadro); }, { rootMargin: '20% 0px' }).observe(heroSec);
  rafId = requestAnimationFrame(cuadro);
})();

/* ================= Aurora: un canvas WebGL por zona (consola y Cómo funciona), por tiempo (ciclo de 20 s), a media resolución y 30 fps ================= */
const AURORA_VS = 'attribute vec2 a;void main(){gl_Position=vec4(a,0.,1.);}';
const AURORA_FS = `precision mediump float;
uniform float uPh;uniform vec2 uRes;uniform float uMax;
float h(vec2 p){return fract(sin(dot(p,vec2(12.9898,78.233)))*43758.5453);}
void main(){
  vec2 p=gl_FragCoord.xy/uRes; float px=p.x*uRes.x/uRes.y;
  vec3 em=vec3(.063,.725,.506), cy=vec3(.133,.827,.933);
  float acc=0.; vec3 col=vec3(0.);
  for(int i=0;i<3;i++){
    float f=float(i), ph=f*2.1;
    float c=.30+.20*f+.11*sin(px*1.7+ph+uPh)+.06*sin(px*3.9-ph*1.3-2.*uPh)+.03*sin(px*7.3+ph+3.*uPh);
    float d=p.y-c; float w=d>0.?.17:.05;
    float g=exp(-d*d/(w*w));
    float m=.4+.6*sin(px*3.1+f*1.7+uPh*(2.+f));
    float I=g*m*(.75-.12*f);
    col+=mix(em,cy,.5+.5*sin(px*1.3+ph+uPh))*I; acc+=I;
  }
  float a=clamp(acc,0.,1.)*uMax;
  gl_FragColor=vec4((col/max(acc,.001))*a+(h(gl_FragCoord.xy)-.5)/255.*a,a);
}`;
window.__aurora = [];
function aurora(cv) {
  const zona = cv.parentElement, est = { running: false, frames: 0, vis: false, gl: false };
  window.__aurora.push(est);
  const gl = cv.getContext('webgl', { alpha: true, premultipliedAlpha: true, antialias: false, powerPreference: 'low-power' });
  if (!gl) { cv.remove(); zona.classList.add('aurora-css'); return; }          // sin WebGL: degradado CSS estático
  const sh = (t, s) => { const o = gl.createShader(t); gl.shaderSource(o, s); gl.compileShader(o); return gl.getShaderParameter(o, gl.COMPILE_STATUS) ? o : null; };
  const vs = sh(gl.VERTEX_SHADER, AURORA_VS), fs = sh(gl.FRAGMENT_SHADER, AURORA_FS), pg = gl.createProgram();
  if (!vs || !fs) { cv.remove(); zona.classList.add('aurora-css'); return; }
  gl.attachShader(pg, vs); gl.attachShader(pg, fs); gl.linkProgram(pg);
  if (!gl.getProgramParameter(pg, gl.LINK_STATUS)) { cv.remove(); zona.classList.add('aurora-css'); return; }
  est.gl = true; gl.useProgram(pg);
  const buf = gl.createBuffer(); gl.bindBuffer(gl.ARRAY_BUFFER, buf);
  gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
  const loc = gl.getAttribLocation(pg, 'a'); gl.enableVertexAttribArray(loc); gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
  const uPh = gl.getUniformLocation(pg, 'uPh'), uRes = gl.getUniformLocation(pg, 'uRes');
  gl.uniform1f(gl.getUniformLocation(pg, 'uMax'), parseFloat(cv.dataset.max) || 0.25);   // opacidad máxima de la zona
  gl.enable(gl.BLEND); gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA); gl.clearColor(0, 0, 0, 0);
  const tamano = () => {                                                       // media resolución, sin pasar de 1×
    const w = Math.max(2, Math.round(cv.clientWidth * 0.5)), h = Math.max(2, Math.round(cv.clientHeight * 0.5));
    if (cv.width !== w || cv.height !== h) { cv.width = w; cv.height = h; gl.viewport(0, 0, w, h); gl.uniform2f(uRes, w, h); }
  };
  const dibujar = (fase) => { tamano(); gl.uniform1f(uPh, fase); gl.clear(gl.COLOR_BUFFER_BIT); gl.drawArrays(gl.TRIANGLES, 0, 3); est.frames++; };
  if (reduce) { dibujar(1.1); addEventListener('resize', () => dibujar(1.1)); return; }   // un cuadro estático
  const CICLO = 15000, T0 = performance.now(); let raf = 0, last = 0;
  const bucle = (t) => {
    raf = 0; if (!est.running) return;
    raf = requestAnimationFrame(bucle);
    if (t - last < 33) return;                                                 // 30 fps como máximo
    last = t; dibujar(((t - T0) % CICLO) / CICLO * Math.PI * 2);
  };
  const actualizar = () => {
    est.running = est.vis && !document.hidden;
    if (est.running && !raf) raf = requestAnimationFrame(bucle);
    if (!est.running && raf) { cancelAnimationFrame(raf); raf = 0; }
  };
  new IntersectionObserver((es) => { est.vis = es[0].isIntersecting; actualizar(); }, { rootMargin: '0px' }).observe(zona);
  document.addEventListener('visibilitychange', actualizar);
}
$$('.aurora').forEach(aurora);
// Capturas del panel (assets/panel/): la que todavía no existe no se muestra; sin ninguna, se oculta la sección.
$$('.cap img').forEach((img) => {
  const ocultar = () => { const fig = img.closest('.cap'); if (fig) fig.hidden = true; const sec = $('#panel'); if (sec && !sec.querySelector('.cap:not([hidden])')) sec.hidden = true; };
  if (img.complete && img.naturalWidth === 0) ocultar(); else img.addEventListener('error', ocultar, { once: true });
});

/* ================= Loader de bloque (1,8 s) y arranque ================= */
const loader = $('#loader');
function listo() {
  root.classList.add('ready');
  if (loader) loader.classList.add('done');
  // revelado por bloques
  const rvs = $$('.rv');
  if (reduce || !hasGSAP) rvs.forEach((e) => e.classList.add('in'));
  else ScrollTrigger.batch(rvs, { start: 'top bottom-=24', once: true, onEnter: (b) => b.forEach((e) => e.classList.add('in')) });
  if (!reduce) { if (hasGSAP) ScrollTrigger.create({ trigger: '.term', start: 'top 80%', once: true, onEnter: escribirConsola }); else escribirConsola(); }
}
if (reduce) listo(); else setTimeout(listo, 1800);
