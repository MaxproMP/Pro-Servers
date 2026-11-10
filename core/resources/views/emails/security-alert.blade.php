@use('App\Support\Idioma', 'I')
@php($textos = [
    '2fa_activado' => ['Activaste la verificación en dos pasos', 'Se activó el 2FA en tu cuenta. A partir de ahora te vamos a pedir un código al iniciar sesión.', 'Verificación en dos pasos activada'],
    '2fa_desactivado' => ['Se desactivó tu verificación en dos pasos', 'El 2FA de tu cuenta se desactivó. Tu cuenta quedó protegida solo por la contraseña.', 'Verificación en dos pasos desactivada'],
    'nuevo_dispositivo' => ['Inicio de sesión desde un dispositivo nuevo', 'Detectamos un inicio de sesión en tu cuenta desde un dispositivo que no habíamos visto antes.', 'Inicio de sesión desde un dispositivo nuevo'],
])
@php($t = array_map(fn ($s) => I::t($s), $textos[$evento ?? 'nuevo_dispositivo'] ?? $textos['nuevo_dispositivo']))
<x-mail.ps :titulo="$t[0]" :previa="I::t('Aviso de seguridad de tu cuenta de Professional Servers.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{{ $t[1] }}</p>
  <x-mail.tabla :titulo="I::t('🔒 Seguridad de la cuenta')" :filas="array_values(array_filter([
      [I::t('Evento'), $t[2]],
      ! empty($fecha) ? [I::t('Fecha y hora'), $fecha] : null,
      ! empty($ip) ? [I::t('IP de origen'), $ip] : null,
      ! empty($dispositivo) ? [I::t('Dispositivo'), $dispositivo] : null,
  ]))" />
  <p style="margin:0 0 12px;">{{ I::t('Si fuiste vos, no tenés que hacer nada. Si no, cambiá tu contraseña y revisá tu seguridad ahora mismo.') }}</p>
  <x-mail.boton :url="$panelUrl ?? 'https://www.professional-servers.com.ar/index.html#perfil'" :texto="I::t('Revisar mi seguridad')" />
</x-mail.ps>
