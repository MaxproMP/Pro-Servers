<x-mail.ps titulo="Recuperá tu cuenta" previa="Pediste cambiar la contraseña de tu cuenta de Professional Servers." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">Recibimos una solicitud para restablecer la contraseña de tu cuenta de <strong style="color:#e8f5ef;">Professional Servers</strong>. Confirmala con el botón de abajo.</p>
  <x-mail.tabla titulo="🔒 Seguridad de la cuenta" :filas="array_values(array_filter([
      ['Tipo de solicitud', 'Recuperación de cuenta / cambio de contraseña'],
      ! empty($fecha) ? ['Fecha y hora', $fecha] : null,
      ! empty($ip) ? ['IP de origen', $ip] : null,
      ! empty($dispositivo) ? ['Dispositivo', $dispositivo] : null,
  ]))" />
  <x-mail.boton :url="$enlace" texto="Recobrar contraseña" />
  @if (! empty($expira))
  <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">Este enlace caduca en {{ $expira }} minutos.</p>
  @endif
</x-mail.ps>
