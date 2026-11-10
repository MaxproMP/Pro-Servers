@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('Verificá tu correo')" :previa="I::t('Confirmá tu correo para activar tu cuenta de Professional Servers.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{!! I::h('Para terminar de crear tu cuenta en :marca, confirmá que este correo es tuyo.', [], [':marca' => '<strong style="color:#e8f5ef;">Professional Servers</strong>']) !!}</p>
  <x-mail.boton :url="$enlace" :texto="I::t('Verificar mi correo')" />
  <p style="margin:14px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">{{ I::t('Si el botón no funciona, copiá este enlace en tu navegador:') }}<br><span style="word-break:break-all;color:#34d399;">{{ $enlace }}</span></p>
  <x-mail.tabla :titulo="I::t('🔒 Seguridad de la cuenta')" :filas="array_values(array_filter([
      [I::t('Tipo de solicitud'), I::t('Verificación de correo')],
      ! empty($fecha) ? [I::t('Fecha'), $fecha] : null,
      ! empty($ip) ? [I::t('IP de origen'), $ip] : null,
      ! empty($dispositivo) ? [I::t('Dispositivo'), $dispositivo] : null,
  ]))" />
</x-mail.ps>
