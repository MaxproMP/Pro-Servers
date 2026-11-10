/* ProServers · consentimiento de cookies y almacenamiento local.
   Guarda la elección en la cookie propia "ps_consent" (180 días, SameSite=Lax) y avisa a la página con el evento "ps:consent".
   Categorías: necesarias (siempre), pref (idioma y menús), media (contenido de terceros: YouTube) y analytics (hoy no se usa ninguna).
   Sin una decisión guardada se asume que NO: nada opcional se activa antes de que la persona elija.
   API: PSConsent.has('pref'|'media'|'analytics'), .get(), .open(), .onChange(fn). */
(() => {
  'use strict';
  const COOKIE = 'ps_consent', VERSION = 1, DIAS = 180;
  const CATS = ['pref', 'media', 'analytics'];

  const leer = () => {
    try {
      const m = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]+)'));
      if (!m) return null;
      const d = JSON.parse(decodeURIComponent(m[1]));
      return d && d.v === VERSION ? d : null;
    } catch { return null; }
  };
  let estado = leer();
  const oyentes = [];

  const escribir = (sel) => {
    estado = { v: VERSION, t: Date.now(), pref: !!sel.pref, media: !!sel.media, analytics: !!sel.analytics };
    document.cookie = `${COOKIE}=${encodeURIComponent(JSON.stringify(estado))}; Max-Age=${DIAS * 86400}; Path=/; SameSite=Lax${location.protocol === 'https:' ? '; Secure' : ''}`;
    // Lo que ya se guardó sin permiso se limpia si ahora se retira.
    if (!estado.pref) { try { localStorage.removeItem('ps-admin-sidebar'); } catch { /* sin almacenamiento */ } }
    if (window.PSI18N) window.PSI18N.persistir();
    oyentes.forEach((f) => { try { f(estado); } catch { /* un oyente roto no frena a los demás */ } });
    document.dispatchEvent(new CustomEvent('ps:consent', { detail: estado }));
  };

  const API = {
    version: VERSION,
    get: () => (estado ? { ...estado } : null),
    has: (cat) => cat === 'necesarias' || (!!estado && CATS.includes(cat) && estado[cat] === true),
    onChange: (f) => { if (typeof f === 'function') oyentes.push(f); },
    open: () => abrirPanel(),
  };
  window.PSConsent = API;

  /* ---------- interfaz ---------- */
  const T = (s) => s; // los textos están en español: el motor de idiomas los traduce al insertarse en el DOM
  const el = (tag, attrs = {}, hijos = []) => {
    const n = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) { if (k === 'class') n.className = v; else if (k === 'text') n.textContent = v; else n.setAttribute(k, v); }
    (Array.isArray(hijos) ? hijos : [hijos]).forEach((h) => h && n.appendChild(h));
    return n;
  };

  let banner = null, panel = null, previo = null;

  const cerrarBanner = () => { if (banner) { banner.remove(); banner = null; } };
  const aceptarTodas = () => { escribir({ pref: true, media: true, analytics: true }); cerrarBanner(); cerrarPanel(); };
  const soloNecesarias = () => { escribir({ pref: false, media: false, analytics: false }); cerrarBanner(); cerrarPanel(); };

  function mostrarBanner() {
    if (banner || estado) return;
    const titulo = el('h2', { id: 'pscc-t', text: T('Tu privacidad, tu elección') });
    const desc = el('p', { id: 'pscc-d', text: T('Usamos almacenamiento propio para que el panel funcione (sesión y seguridad). Con tu permiso también recordamos tus preferencias y cargamos contenido de terceros, como videos de YouTube. Podés cambiarlo cuando quieras desde el pie de página.') });
    const enlace = el('a', { href: '/legal.html#privacidad', text: T('Política de privacidad') });
    const bAceptar = el('button', { type: 'button', class: 'pscc-btn pscc-pri', text: T('Aceptar todas') });
    const bNecesarias = el('button', { type: 'button', class: 'pscc-btn', text: T('Solo necesarias') });
    const bConfig = el('button', { type: 'button', class: 'pscc-btn pscc-link', text: T('Configurar') });
    bAceptar.addEventListener('click', aceptarTodas);
    bNecesarias.addEventListener('click', soloNecesarias);
    bConfig.addEventListener('click', abrirPanel);
    banner = el('section', { id: 'ps-cc', class: 'pscc', role: 'region', 'aria-labelledby': 'pscc-t', 'aria-describedby': 'pscc-d' }, [
      el('div', { class: 'pscc-txt' }, [titulo, desc, enlace]),
      el('div', { class: 'pscc-acts' }, [bConfig, bNecesarias, bAceptar]),
    ]);
    document.body.appendChild(banner);
  }

  const FILAS = [
    { id: 'necesarias', fija: true, t: 'Necesarias', d: 'Mantienen tu sesión iniciada (Firebase), protegen el sitio contra abusos (Cloudflare) y recuerdan esta elección. Sin ellas el sitio no funciona.' },
    { id: 'pref', t: 'Preferencias', d: 'Recuerdan entre visitas tu idioma y el estado de los menús del panel. Si las rechazás, el idioma vale solo durante esta sesión.' },
    { id: 'media', t: 'Contenido de terceros', d: 'Permite mostrar el video de YouTube del fondo de la pantalla de ingreso. YouTube puede guardar sus propias cookies.' },
    { id: 'analytics', t: 'Analíticas', d: 'Hoy no usamos herramientas de análisis. Si las incorporamos, solo se activarán con tu permiso.' },
  ];

  function abrirPanel() {
    if (panel) return;
    previo = document.activeElement;
    const actual = estado || { pref: false, media: false, analytics: false };
    const cuerpo = el('div', { class: 'pscc-rows' });
    const sw = {};
    FILAS.forEach((f) => {
      const id = 'pscc-sw-' + f.id;
      const input = el('input', { type: 'checkbox', id, role: 'switch', class: 'pscc-sw' });
      if (f.fija) { input.checked = true; input.disabled = true; } else input.checked = actual[f.id] === true;
      sw[f.id] = input;
      cuerpo.appendChild(el('div', { class: 'pscc-row' }, [
        el('div', { class: 'pscc-rt' }, [
          el('label', { for: id, text: T(f.t) }),
          f.fija ? el('span', { class: 'pscc-fija', text: T('Siempre activas') }) : null,
          el('p', { id: id + '-d', text: T(f.d) }),
        ]),
        input,
      ]));
      input.setAttribute('aria-describedby', id + '-d');
    });
    const bCerrar = el('button', { type: 'button', class: 'pscc-x', 'aria-label': T('Cerrar'), text: '×' });
    const bGuardar = el('button', { type: 'button', class: 'pscc-btn pscc-pri', text: T('Guardar selección') });
    const bTodas = el('button', { type: 'button', class: 'pscc-btn', text: T('Aceptar todas') });
    const bNec = el('button', { type: 'button', class: 'pscc-btn', text: T('Solo necesarias') });
    bGuardar.addEventListener('click', () => { escribir({ pref: sw.pref.checked, media: sw.media.checked, analytics: sw.analytics.checked }); cerrarBanner(); cerrarPanel(); });
    bTodas.addEventListener('click', aceptarTodas);
    bNec.addEventListener('click', soloNecesarias);
    bCerrar.addEventListener('click', cerrarPanel);
    const caja = el('div', { class: 'pscc-box', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'pscc-pt' }, [
      el('div', { class: 'pscc-head' }, [el('h2', { id: 'pscc-pt', text: T('Configurar cookies y almacenamiento') }), bCerrar]),
      el('p', { class: 'pscc-sub', text: T('Elegí qué categorías querés permitir. Podés cambiarlo cuando quieras desde "Gestionar cookies", en el pie de página.') }),
      cuerpo,
      el('div', { class: 'pscc-acts pscc-acts-end' }, [bNec, bTodas, bGuardar]),
    ]);
    panel = el('div', { class: 'pscc-ov' }, [caja]);
    panel.addEventListener('mousedown', (e) => { if (e.target === panel) cerrarPanel(); });
    panel.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') { e.preventDefault(); cerrarPanel(); return; }
      if (e.key !== 'Tab') return;
      const foco = [...caja.querySelectorAll('button, input:not([disabled]), a[href]')];
      if (!foco.length) return;
      const primero = foco[0], ultimo = foco[foco.length - 1];
      if (e.shiftKey && document.activeElement === primero) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primero.focus(); }
    });
    document.body.appendChild(panel);
    document.documentElement.classList.add('pscc-abierto');
    (sw.pref || bGuardar).focus();
  }

  function cerrarPanel() {
    if (!panel) return;
    panel.remove(); panel = null;
    document.documentElement.classList.remove('pscc-abierto');
    if (previo && typeof previo.focus === 'function' && document.contains(previo)) previo.focus();
    if (!estado) mostrarBanner();
  }

  const iniciar = () => { mostrarBanner(); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();

  // Cualquier botón con [data-ps-cookies] (p. ej. el del pie) reabre el panel.
  document.addEventListener('click', (e) => { const b = e.target.closest && e.target.closest('[data-ps-cookies]'); if (b) { e.preventDefault(); abrirPanel(); } });
})();
