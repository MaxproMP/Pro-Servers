#!/usr/bin/env bash
# Verificación de solo lectura del .env de PRODUCCIÓN de ProServers antes del lanzamiento.
# No modifica nada, no hace llamadas de red y NUNCA imprime valores: solo OK / FALLA / AVISO por variable.
#
# Uso (en la VM de producción, desde la raíz del repo):
#   bash verificar-env-produccion.sh                 # lee ./core/.env
#   bash verificar-env-produccion.sh /ruta/a/.env    # otro archivo
# Opcional: segundo argumento con la ruta del JSON de Firebase Admin para comprobar que NO es el proyecto de pruebas.
#   bash verificar-env-produccion.sh core/.env backend/firebase-adminsdk.json
#
# Código de salida: 0 si no hay FALLA, 1 si hay al menos una.

set -u
ENV_FILE="${1:-core/.env}"
FIREBASE_JSON="${2:-}"
fallas=0; avisos=0

if [ ! -r "$ENV_FILE" ]; then echo "FALLA  no se puede leer el archivo: $ENV_FILE"; exit 1; fi

# Último valor de la variable, sin comillas ni espacios alrededor. Se guarda en una variable de shell, nunca se imprime.
val() {
  local l
  l=$(grep -E "^[[:space:]]*(export[[:space:]]+)?$1=" "$ENV_FILE" | tail -1) || true
  [ -z "$l" ] && { printf '%s' "__NO_EXISTE__"; return; }
  l=${l#*=}; l=${l%%[[:space:]]#*}
  l=$(printf '%s' "$l" | sed -E "s/^[[:space:]]*[\"']?//; s/[\"']?[[:space:]]*$//")
  printf '%s' "$l"
}
ok()    { printf 'OK     %-30s %s\n' "$1" "$2"; }
falla() { printf 'FALLA  %-30s %s\n' "$1" "$2"; fallas=$((fallas+1)); }
aviso() { printf 'AVISO  %-30s %s\n' "$1" "$2"; avisos=$((avisos+1)); }

igual() {   # igual VAR esperado (comparación sin distinguir mayúsculas)
  local v; v=$(val "$1")
  if [ "$v" = "__NO_EXISTE__" ]; then falla "$1" "no está en el archivo (debe ser $2)"
  elif [ "$(printf '%s' "$v" | tr 'A-Z' 'a-z')" = "$(printf '%s' "$2" | tr 'A-Z' 'a-z')" ]; then ok "$1" "= $2"
  else falla "$1" "no es $2"; fi
}
definida() {  # definida VAR [descripción]
  local v; v=$(val "$1")
  if [ "$v" = "__NO_EXISTE__" ]; then falla "$1" "no está en el archivo"
  elif [ -z "$v" ] || [ "$v" = "null" ]; then falla "$1" "vacía"
  else ok "$1" "definida${2:+ ($2)}"; fi
}

echo "== Archivo: $ENV_FILE  (permisos $(stat -c '%a' "$ENV_FILE"), dueño $(stat -c '%U' "$ENV_FILE"))"
case "$(stat -c '%a' "$ENV_FILE")" in 600|640|400|440) ;; *) aviso "permisos" "el .env es legible por otros usuarios; recomendado 600 o 640";; esac
echo

echo "== Aplicación"
igual APP_ENV production
igual APP_DEBUG false
definida APP_KEY
u=$(val APP_URL)
if [ "$u" = "__NO_EXISTE__" ] || [ -z "$u" ]; then falla APP_URL "vacía o ausente"
elif printf '%s' "$u" | grep -qiE 'localhost|127\.0\.0\.1|preview\.|100\.97\.|:[0-9]+'; then falla APP_URL "apunta a localhost, preview, IP de pruebas o lleva puerto"
elif ! printf '%s' "$u" | grep -qiE '^https://www\.professional-servers\.com\.ar/?$'; then falla APP_URL "no es https://www.professional-servers.com.ar (el dominio sin www responde 301 y MP no sigue redirecciones en los avisos)"
else ok APP_URL "https://www.professional-servers.com.ar"; fi
pu=$(val PUBLIC_URL)
if [ "$pu" != "__NO_EXISTE__" ] && [ -n "$pu" ] && printf '%s' "$pu" | grep -qiE 'localhost|preview\.|100\.97\.'; then falla PUBLIC_URL "apunta a localhost o a preview"; fi
echo

echo "== Pagos"
igual PAGOS_ACTIVOS true
igual MP_MODO productivas
definida MP_ACCESS_TOKEN
t=$(val MP_ACCESS_TOKEN); case "$t" in TEST-*) falla MP_ACCESS_TOKEN "tiene prefijo TEST- (credencial de prueba)";; esac
definida MP_PUBLIC_KEY
k=$(val MP_PUBLIC_KEY); case "$k" in TEST-*) falla MP_PUBLIC_KEY "tiene prefijo TEST- (credencial de prueba)";; esac
definida MP_WEBHOOK_SECRET
tasa=$(val MP_TASA_ARS)
if printf '%s' "$tasa" | grep -qE '^[0-9]+([.][0-9]+)?$' && awk "BEGIN{exit !($tasa>0)}"; then ok MP_TASA_ARS "numérica y > 0"; else falla MP_TASA_ARS "vacía, ausente o no numérica"; fi
igual MP_TRANSFERENCIA_HABILITADA true
igual TRANSFERENCIA_HABILITADA true
definida TRANSFERENCIA_ALIAS
definida TRANSFERENCIA_CBU
cbu=$(val TRANSFERENCIA_CBU); if [ -n "$cbu" ] && [ "$cbu" != "__NO_EXISTE__" ] && ! printf '%s' "$cbu" | grep -qE '^[0-9]{22}$'; then falla TRANSFERENCIA_CBU "no tiene 22 dígitos"; fi
definida TRANSFERENCIA_TITULAR
igual UALA_HABILITADO false
echo

echo "== Correo"
m=$(val MAIL_MAILER)
case "$(printf '%s' "$m" | tr 'A-Z' 'a-z')" in
  smtp|ses|postmark|resend|mailgun|sendmail) ok MAIL_MAILER "envía correo real";;
  log|array|"__no_existe__"|"") falla MAIL_MAILER "no envía correos reales (log/array/vacía)";;
  *) aviso MAIL_MAILER "valor no habitual: revisar";;
esac
for v in MAIL_HOST MAIL_PORT MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS MAIL_FROM_NAME; do definida "$v"; done
fa=$(val MAIL_FROM_ADDRESS); printf '%s' "$fa" | grep -qi '@example\.' && falla MAIL_FROM_ADDRESS "usa un dominio @example"
echo

echo "== Restos del entorno de pruebas (no deben aparecer)"
restos=$(grep -ciE 'proservers_prueba|proservers-prueba|preview\.professional-servers|100\.97\.63\.4|3747545671' "$ENV_FILE" || true)
if [ "${restos:-0}" -gt 0 ]; then falla "restos de pruebas" "$restos línea(s) con base, Firebase, dominio, IP o cuenta MP de pruebas"; else ok "restos de pruebas" "ninguno"; fi
if [ -n "$FIREBASE_JSON" ]; then
  if [ -r "$FIREBASE_JSON" ]; then
    pid=$(python3 -I -c "import json,sys;print(json.load(open(sys.argv[1])).get('project_id',''))" "$FIREBASE_JSON" 2>/dev/null)
    if [ "$pid" = "proservers-prueba" ]; then falla "Firebase Admin" "el JSON es del proyecto de PRUEBAS"
    elif [ -z "$pid" ]; then falla "Firebase Admin" "no se pudo leer project_id"
    else ok "Firebase Admin" "no es el proyecto de pruebas"; fi
  else falla "Firebase Admin" "no se puede leer $FIREBASE_JSON"; fi
fi
echo
echo "Resumen: $fallas FALLA, $avisos AVISO"
[ "$fallas" -eq 0 ]
