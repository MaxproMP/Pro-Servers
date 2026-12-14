#!/usr/bin/env bash
# Avisa a IndexNow (Bing y los demás buscadores que lo usan) las URLs del sitemap publicado.
# Correr a mano después de cada publicación del frontend:  scripts/indexnow.sh   (o --prueba para ver el envío sin mandarlo)
# La clave es pública por diseño: el buscador la verifica leyendo https://www.professional-servers.com.ar/<clave>.txt
set -euo pipefail

SITIO="https://www.professional-servers.com.ar"
CLAVE="324b8c750cb0f44f46bfbc4fc2241d16"
API="https://api.indexnow.org/indexnow"

urls=$(curl -fsS "$SITIO/sitemap.xml" | grep -o '<loc>[^<]*</loc>' | sed -e 's#<loc>##' -e 's#</loc>##')
[ -n "$urls" ] || { echo "El sitemap publicado no tiene URLs." >&2; exit 1; }

lista=$(printf '%s\n' "$urls" | sed 's/.*/"&"/' | paste -sd, -)
cuerpo=$(printf '{"host":"www.professional-servers.com.ar","key":"%s","keyLocation":"%s/%s.txt","urlList":[%s]}' "$CLAVE" "$SITIO" "$CLAVE" "$lista")

if [ "${1:-}" = "--prueba" ]; then echo "$cuerpo"; exit 0; fi

# El archivo de la clave tiene que estar publicado antes de avisar.
curl -fsS "$SITIO/$CLAVE.txt" | grep -qx "$CLAVE" || { echo "Falta publicar $SITIO/$CLAVE.txt" >&2; exit 1; }

codigo=$(curl -sS -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json; charset=utf-8' --data "$cuerpo" "$API")
case "$codigo" in
  200|202) echo "IndexNow: aviso aceptado ($codigo) para $(printf '%s\n' "$urls" | wc -l) URLs." ;;
  *) echo "IndexNow respondió $codigo (400 formato, 403 clave no válida, 422 URL de otro dominio, 429 demasiados avisos)." >&2; exit 1 ;;
esac
