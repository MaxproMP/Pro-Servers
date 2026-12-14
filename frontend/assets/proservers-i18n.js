/* ProServers · idiomas: español (LatAm), English y 中文（简体）.
   El español es el texto original de cada página. Para en/zh se carga /assets/i18n/<lang>.json (clave = texto en español)
   y se traduce todo el DOM, incluido lo que el JavaScript de cada página inserta después (MutationObserver).
   Se carga en <head> sin defer para empezar antes del primer pintado. Con español no hace nada. */
(() => {
  'use strict';
  const VERSION = '12';
  const IDIOMAS = {
    es: { locale: 'es-AR', html: 'es-419', nombre: 'Español (LatAm)' },
    en: { locale: 'en-US', html: 'en', nombre: 'English' },
    zh: { locale: 'zh-CN', html: 'zh-Hans', nombre: '中文（简体）' },
  };
  const CLAVE = 'ps-lang';
  const ATRIBUTOS = ['placeholder', 'title', 'aria-label', 'alt'];
  const SALTAR = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEXTAREA', 'CODE', 'PRE', 'IFRAME', 'SVG', 'svg', 'TEMPLATE']);

  // El idioma se guarda en localStorage solo si la persona aceptó "Preferencias"; si no, vale durante la sesión.
  const prefAceptada = () => {
    try { const m = document.cookie.match(/(?:^|; )ps_consent=([^;]+)/); return !!m && JSON.parse(decodeURIComponent(m[1])).pref === true; } catch { return false; }
  };
  const guardado = () => { try { return localStorage.getItem(CLAVE) || sessionStorage.getItem(CLAVE); } catch { return null; } };
  const guardar = (l) => {
    try { localStorage.removeItem(CLAVE); sessionStorage.removeItem(CLAVE); (prefAceptada() ? localStorage : sessionStorage).setItem(CLAVE, l); } catch { /* sin almacenamiento: vale para esta carga */ }
  };
  const detectar = () => {
    const q = new URLSearchParams(location.search).get('lang');
    if (IDIOMAS[q]) { guardar(q); return q; }
    const g = guardado();
    if (IDIOMAS[g]) return g;
    for (const l of (navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language])) {
      const p = String(l || '').slice(0, 2).toLowerCase();
      if (IDIOMAS[p]) return p;
    }
    return 'es';
  };

  const lang = detectar();
  const de = document.documentElement;
  de.lang = IDIOMAS[lang].html;

  const exacto = new Map();
  const patrones = [];
  const norm = (s) => s.replace(/\s+/g, ' ').trim();
  const compilar = (clave, valor) => {
    const fuente = clave.replace(/[.*+?^$()|[\]\\]/g, '\\$&').replace(/\{(\d+)\}/g, '([\\s\\S]+?)');
    return { re: new RegExp('^' + fuente + '$'), valor };
  };

  /** Devuelve la traducción conservando los espacios de los bordes, o null si no hay entrada. */
  const traducir = (s) => {
    if (lang === 'es' || typeof s !== 'string') return null;
    const t = norm(s);
    if (!t) return null;
    let r = exacto.get(t);
    if (r === undefined) {
      for (const p of patrones) {
        const m = p.re.exec(t);
        if (m) { r = p.valor.replace(/\{(\d+)\}/g, (_, i) => m[+i + 1]); break; }
      }
    }
    if (r === undefined || r === t) return null;
    const ini = s.match(/^\s*/)[0], fin = s.match(/\s*$/)[0];
    return ini + r + fin;
  };

  const excluido = (el) => !!el && typeof el.closest === 'function' && !!el.closest('[translate="no"],[data-no-i18n]');

  const texto = (nodo) => {
    const p = nodo.parentNode;
    if (!p || SALTAR.has(p.nodeName) || excluido(p.nodeType === 1 ? p : p.parentElement)) return;
    const r = traducir(nodo.nodeValue);
    if (r !== null && r !== nodo.nodeValue) nodo.nodeValue = r;
  };
  const atributo = (el, nombre) => {
    if (excluido(el)) return;
    const v = el.getAttribute(nombre);
    if (!v) return;
    const r = traducir(v);
    if (r !== null && r !== v) el.setAttribute(nombre, r);
  };
  const boton = (el) => { // <input type=submit|button value="…">
    if (el.nodeName === 'INPUT' && ['submit', 'button', 'reset'].includes(el.type)) atributo(el, 'value');
  };
  const recorrer = (raiz) => {
    if (raiz.nodeType === 3) return texto(raiz);
    if (raiz.nodeType !== 1 && raiz.nodeType !== 11) return;
    if (raiz.nodeType === 1) {
      if (raiz.hasAttribute('data-no-i18n') || raiz.getAttribute('translate') === 'no') return;
      ATRIBUTOS.forEach((a) => atributo(raiz, a)); boton(raiz);   // los atributos (p. ej. el placeholder de un textarea) se traducen siempre
      if (SALTAR.has(raiz.nodeName)) return;                       // pero no se baja a los hijos de script, textarea, code…
    }
    for (let h = raiz.firstChild; h; h = h.nextSibling) recorrer(h);
  };

  let obs = null;
  const vigilar = () => {
    obs = new MutationObserver((lista) => {
      for (const m of lista) {
        if (m.type === 'childList') m.addedNodes.forEach(recorrer);
        else if (m.type === 'characterData') texto(m.target);
        else if (m.type === 'attributes') atributo(m.target, m.attributeName);
      }
    });
    obs.observe(de, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ATRIBUTOS });
  };

  const meta = () => {
    const d = document.querySelector('meta[name="description"]');
    if (d) { const r = traducir(d.content); if (r) d.content = r; }
    const og = document.querySelector('meta[property="og:description"]');
    if (og) { const r = traducir(og.content); if (r) og.content = r; }
    const ot = document.querySelector('meta[property="og:title"]');
    if (ot) { const r = traducir(ot.content); if (r) ot.content = r; }
  };

  // Los diálogos nativos no están en el DOM: se traducen al invocarlos.
  const envolver = () => {
    ['alert', 'confirm', 'prompt'].forEach((f) => {
      const original = window[f].bind(window);
      window[f] = (msg, ...r) => original(traducir(String(msg ?? '')) ?? msg, ...r);
    });
  };

  let resolver; const listo = new Promise((r) => { resolver = r; });
  const terminar = () => { de.classList.remove('ps-i18n-espera'); resolver(); };

  if (lang !== 'es') {
    // Oculta la página hasta tener el diccionario (máx. 1,5 s) para no mostrar español un instante.
    // visibility (no opacity): al mostrarse se pinta de nuevo y el navegador registra el primer pintado y el LCP.
    const st = document.createElement('style');
    st.textContent = 'html.ps-i18n-espera body{visibility:hidden}';
    document.head.appendChild(st);
    de.classList.add('ps-i18n-espera');
    const tope = setTimeout(terminar, 1500);
    fetch(`/assets/i18n/${lang}.json?v=${VERSION}`, { headers: { Accept: 'application/json' } })
      .then((r) => (r.ok ? r.json() : {}))
      .catch(() => ({}))
      .then((d) => {
        for (const [k, v] of Object.entries(d)) {
          if (k.includes('{')) patrones.push(compilar(k, v)); else exacto.set(norm(k), v);
        }
        patrones.sort((a, b) => b.re.source.length - a.re.source.length); // primero los más específicos
        const pasar = () => { recorrer(de); meta(); vigilar(); envolver(); clearTimeout(tope); terminar(); };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', pasar, { once: true }); else pasar();
      });
  } else {
    resolver();
  }

  // El idioma viaja en cada llamada a /api: Laravel lo usa para responder, y para los correos y facturas de la cuenta.
  const fetchOriginal = window.fetch;
  if (typeof fetchOriginal === 'function') {
    window.fetch = function (entrada, opciones) {
      try {
        const url = new URL(typeof entrada === 'string' ? entrada : (entrada && entrada.url) || '', location.href);
        if (url.origin === location.origin && url.pathname.startsWith('/api/')) {
          const cabeceras = new Headers((opciones && opciones.headers) || (entrada && entrada.headers) || undefined);
          if (!cabeceras.has('X-Lang')) cabeceras.set('X-Lang', lang);
          opciones = Object.assign({}, opciones, { headers: cabeceras });
        }
      } catch { /* si algo falla, la llamada sigue sin la cabecera */ }
      return fetchOriginal.call(this, entrada, opciones);
    };
  }

  // Selector flotante: está en todas las pantallas (login, planes, panel, admin…), además del que hay en el pie.
  const CSS_SELECTOR = `
.psl{position:fixed;left:16px;bottom:16px;z-index:2147482000;font:600 13px/1 'Plus Jakarta Sans',system-ui,sans-serif}
.psl-b{display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 14px 0 12px;border-radius:999px;cursor:pointer;color:#e8eaf0;
  background:rgba(11,13,19,.88);border:1px solid rgba(255,255,255,.16);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:0 10px 30px rgba(0,0,0,.45);
  font:inherit;transition:border-color .18s,background .18s}
.psl-b:hover{border-color:rgba(255,255,255,.3);background:rgba(20,24,34,.94)}
.psl-b svg{width:16px;height:16px;flex:none;color:#10B981}
.psl-m{position:absolute;left:0;bottom:calc(100% + 8px);margin:0;padding:6px;list-style:none;min-width:190px;border-radius:14px;
  background:rgba(11,13,19,.97);border:1px solid rgba(255,255,255,.16);box-shadow:0 18px 50px rgba(0,0,0,.55)}
.psl-m[hidden]{display:none}
.psl-o{display:flex;width:100%;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px;border:0;border-radius:9px;background:transparent;color:#e8eaf0;cursor:pointer;font:inherit;text-align:left}
.psl-o:hover{background:rgba(255,255,255,.07)}
.psl-o[aria-selected="true"]{color:#10B981}
.psl-o[aria-selected="true"]::after{content:'✓'}
.psl-b:focus-visible,.psl-o:focus-visible{outline:2px solid #10B981;outline-offset:2px}
@media (max-width:720px){.psl{left:12px;bottom:calc(88px + env(safe-area-inset-bottom,0px))}}
@media print{.psl{display:none}}`;
  const GLOBO = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>';
  const CORTO = { es: 'ES', en: 'EN', zh: '中文' };
  const montarSelector = () => {
    if (document.querySelector('.psl') || !document.body) return;
    const st = document.createElement('style'); st.textContent = CSS_SELECTOR; document.head.appendChild(st);
    const caja = document.createElement('div');
    caja.className = 'psl'; caja.setAttribute('translate', 'no'); caja.setAttribute('data-no-i18n', '');
    caja.innerHTML = `<button type="button" class="psl-b" aria-haspopup="listbox" aria-expanded="false" aria-label="Idioma / Language / 语言">${GLOBO}<span>${CORTO[lang]}</span></button>`
      + `<ul class="psl-m" role="listbox" hidden>${Object.keys(IDIOMAS).map((l) => `<li role="presentation"><button type="button" class="psl-o" role="option" lang="${IDIOMAS[l].html}" data-l="${l}" aria-selected="${l === lang}">${IDIOMAS[l].nombre}</button></li>`).join('')}</ul>`;
    document.body.appendChild(caja);
    const b = caja.querySelector('.psl-b'), m = caja.querySelector('.psl-m');
    const abrir = (si) => { m.hidden = !si; b.setAttribute('aria-expanded', String(si)); if (si) (m.querySelector('[aria-selected="true"]') || m.querySelector('.psl-o')).focus(); };
    b.addEventListener('click', () => abrir(m.hidden));
    m.addEventListener('click', (e) => { const o = e.target.closest('.psl-o'); if (o) window.PSI18N.setLang(o.dataset.l); });
    document.addEventListener('click', (e) => { if (!m.hidden && !caja.contains(e.target)) abrir(false); });
    caja.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !m.hidden) { abrir(false); b.focus(); } });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', montarSelector, { once: true }); else montarSelector();

  window.PSI18N = {
    lang, listo, idiomas: IDIOMAS, locale: IDIOMAS[lang].locale,
    /** Traduce un texto suelto en español (devuelve el mismo si no hay entrada). */
    t: (s) => { const r = traducir(String(s)); return r === null ? s : r; },
    /** Cambia el idioma y recarga: todo el contenido dinámico se vuelve a construir ya traducido. */
    setLang(nuevo) {
      if (!IDIOMAS[nuevo] || nuevo === lang) return;
      guardar(nuevo);
      const u = new URL(location.href); u.searchParams.delete('lang');
      location.assign(u.toString());
    },
    /** Reubica el idioma elegido en localStorage o sessionStorage según el consentimiento actual. */
    persistir() { guardar(lang); },
  };
})();
