@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('Recuperá tu cuenta')" :previa="I::t('Pediste cambiar la contraseña de tu cuenta de Professional Servers.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{!! I::h('Recibimos una solicitud para restablecer la contraseña de tu cuenta de :marca. Confirmala con el botón de abajo.', [], [':marca' => '<strong style="color:#e8f5ef;">Professional Servers</strong>']) !!}</p>
  <x-mail.tabla :titulo="I::t('🔒 Seguridad de la cuenta')" :filas="array_values(array_filter([
      [I::t('Tipo de solicitud'), I::t('Recuperación de cuenta / cambio de contraseña')],
      ! empty($fecha) ? [I::t('Fecha y hora'), $fecha] : null,
      ! empty($ip) ? [I::t('IP de origen'), $ip] : null,
      ! empty($dispositivo) ? [I::t('Dispositivo'), $dispositivo] : null,
  ]))" />
  <x-mail.boton :url="$enlace" :texto="I::t('Recobrar contraseña')" />
  @if (! empty($expira))
  <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">{{ I::t('Este enlace caduca en :min minutos.', [':min' => $expira]) }}</p>
  @endif
</x-mail.ps>
