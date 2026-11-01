/* Llaves de acceso (WebAuthn) en el navegador: convierte entre el JSON del servidor y lo que pide la API del navegador.
   Sin dependencias: lo usan index.html y la prueba en Chromium con un autenticador virtual. */

const aBytes = (b64u) => {
  const b64 = b64u.replace(/-/g, '+').replace(/_/g, '/');
  const bin = atob(b64 + '='.repeat((4 - (b64.length % 4)) % 4));
  return Uint8Array.from(bin, (c) => c.charCodeAt(0)).buffer;
};
const aB64u = (buf) => {
  let s = '';
  for (const b of new Uint8Array(buf)) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};

export const llavesSoportadas = () => !!(window.PublicKeyCredential && navigator.credentials?.create && navigator.credentials?.get);

/** Opciones del servidor → opciones de navigator.credentials (los desafíos e IDs vienen en base64url). */
function prepararOpciones(o, conUsuario) {
  const op = { ...o, challenge: aBytes(o.challenge) };
  if (conUsuario) op.user = { ...o.user, id: aBytes(o.user.id) };
  for (const k of ['excludeCredentials', 'allowCredentials']) {
    if (Array.isArray(o[k])) op[k] = o[k].map((c) => ({ ...c, id: aBytes(c.id) }));
  }
  if (!op.extensions || (Array.isArray(op.extensions) && !op.extensions.length)) delete op.extensions;
  if (Array.isArray(op.hints) && !op.hints.length) delete op.hints;
  return op;
}

/** Credencial del navegador → JSON para el servidor. */
function credencialAJson(c) {
  const r = c.response;
  const base = { id: c.id, rawId: aB64u(c.rawId), type: c.type, clientExtensionResults: c.getClientExtensionResults?.() ?? {} };
  if (c.authenticatorAttachment) base.authenticatorAttachment = c.authenticatorAttachment;
  base.response = r.attestationObject
    ? { clientDataJSON: aB64u(r.clientDataJSON), attestationObject: aB64u(r.attestationObject), transports: r.getTransports?.() ?? [] }
    : { clientDataJSON: aB64u(r.clientDataJSON), authenticatorData: aB64u(r.authenticatorData), signature: aB64u(r.signature), userHandle: r.userHandle ? aB64u(r.userHandle) : null };
  return base;
}

/** Pide al autenticador crear una llave nueva. Lanza NotAllowedError si la persona cancela. */
export async function crearLlave(opciones) {
  const c = await navigator.credentials.create({ publicKey: prepararOpciones(opciones, true) });
  if (!c) throw new Error('No se creó la llave.');
  return credencialAJson(c);
}

/** Pide al autenticador firmar el desafío con una llave del sitio. Lanza NotAllowedError si la persona cancela. */
export async function usarLlave(opciones) {
  const c = await navigator.credentials.get({ publicKey: prepararOpciones(opciones, false) });
  if (!c) throw new Error('No se usó ninguna llave.');
  return credencialAJson(c);
}
