/* Copia de frontend/assets/proservers-footer.js para la landing nueva: íconos locales (assets/icons), logo propio y texto PROFESSIONAL SERVERS. Íconos: simple-icons 13.21.0 (CC0). */
/* ProServers · pie institucional compartido.
   Uso: <footer data-ps-footer></footer> (+ data-compact para la versión de una línea)
   Estado del servicio en vivo: /ping y /api/ping, cada 60 s. */
(() => {
  'use strict';
  // Redes oficiales (las mismas que usa el panel a través de window.PSSocial).
  const SOC = [
    ['Discord', 'discord', 'https://discord.gg/JheUtgsNR6'],
    ['Instagram', 'instagram', 'https://www.instagram.com/professionalservers?xtok=MWZuZm9lMmxkMDRheg=='],
    ['TikTok', 'tiktok', 'https://www.tiktok.com/@proservershost?_r=1&_t=ZS-9AaneWmDFFS'],
    ['YouTube', 'youtube', 'https://youtube.com/@professionalservers-y9p?si=9ebb0XGQ87gGohFM'],
  ];
  window.PSSocial = SOC.map(([nombre, slug, url]) => ({ nombre, slug, url, icono: `assets/icons/${slug}.svg` }));
  const ic = (n) => `icons/${n}.svg`;   // se resuelve contra proservers-footer.css (carpeta assets/)

  const html = () => `
  <div class="psf-wrap">
    <div class="psf-grid">
      <div class="psf-about">
        <a href="#inicio" class="psf-brand"><img src="img/logo-128.png" alt="" width="26" height="26">ProServers</a>
        <div class="psf-socials">${SOC.map(([n, s, u]) => `<a class="psf-soc" href="${u}" target="_blank" rel="noopener noreferrer" aria-label="ProServers en ${n} (abre en una pestaña nueva)" title="${n}"><i style="--ic:url(${ic(s)})"></i></a>`).join('')}</div>
      </div>
      <nav aria-label="Plataforma"><h4>Plataforma</h4><ul>
        <li><a href="/index.html">Panel de control</a></li>
        <li><a href="/crear.html">Desplegar servidor</a></li>
        <li><a href="/planes.html">Planes y precios</a></li>
        <li><a href="/index.html#perfil">Mi cuenta</a></li>
      </ul></nav>
      <nav aria-label="Soporte"><h4>Soporte</h4><ul>
        <li><a href="/index.html#soporte">Centro de ayuda</a></li>
        <li><a href="#funciones">Mine AI</a></li>
        <li><a href="https://discord.gg/JheUtgsNR6" target="_blank" rel="noopener noreferrer">Comunidad en Discord</a></li>
        <li><a href="/legal.html#terminos">Uso aceptable</a></li>
      </ul></nav>
      <nav aria-label="Legal"><h4>Legal</h4><ul>
        <li><a href="/legal.html#terminos">Términos de servicio</a></li>
        <li><a href="/legal.html#privacidad">Privacidad</a></li>
        <li><a href="/legal.html#eula">Licencia (EULA)</a></li>
        <li><a class="psf-regret" href="/legal.html#arrepentimiento">Botón de Arrepentimiento</a></li>
      </ul></nav>
      <div><h4>Estado del servicio</h4>
        <div class="psf-status" role="status" aria-live="polite">
          <div class="psf-node" data-s="" data-ps-node="/ping,/api/ping"><span class="psf-led"></span><b>Servicio</b><span>…</span></div>
        </div>
      </div>
    </div>
    <div class="psf-bottom">
      <span>© ${new Date().getFullYear()} ProServers · Professional Servers. Todos los derechos reservados. Minecraft es marca de Mojang AB; no afiliado.</span>
      <span class="psf-tools">
        <button type="button" class="psf-cookies" data-ps-cookies>Gestionar cookies</button>
        <label class="psf-lang"><span>Idioma</span>
          <select name="idioma" data-ps-lang aria-label="Idioma"><option value="es" translate="no">Español (LatAm)</option><option value="en" translate="no">English</option><option value="zh" translate="no">中文（简体）</option></select>
        </label>
      </span>
      <span class="psf-sign">PROFESSIONAL SERVERS V1.0 | BY @MAXPRO</span>
    </div>
    <div class="psf-mega" aria-hidden="true">PROFESSIONAL SERVERS</div>
  </div>`;

  async function ping(el) {
    let ok = false;
    try { ok = (await Promise.all(el.dataset.psNode.split(',').map(u => fetch(u, { cache: 'no-store', headers: { Accept: 'application/json' } })))).every(r => r.ok); } catch { ok = false; }
    el.dataset.s = ok ? 'ok' : 'down';
    el.lastElementChild.textContent = ok ? 'Operativo' : 'Sin datos';
  }

  function montar() {
    const pies = document.querySelectorAll('footer[data-ps-footer]');
    if (!pies.length) return;
    pies.forEach(f => {
      f.classList.add('psf');
      if (f.hasAttribute('data-compact')) f.classList.add('psf-compact');
      f.innerHTML = html();
      const sel = f.querySelector('select[data-ps-lang]');
      if (sel) {
        sel.value = (window.PSI18N && window.PSI18N.lang) || 'es';
        sel.addEventListener('change', () => { if (window.PSI18N) window.PSI18N.setLang(sel.value); });
      }
    });
    const revisar = () => document.querySelectorAll('[data-ps-node]').forEach(ping);
    revisar();
    setInterval(() => { if (!document.hidden) revisar(); }, 60000);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', montar); else montar();
})();
