<x-mail.ps titulo="Verificá tu correo" previa="Confirmá tu correo para activar tu cuenta de Professional Servers." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">Para terminar de crear tu cuenta en <strong style="color:#e8f5ef;">Professional Servers</strong>, confirmá que este correo es tuyo.</p>
  <x-mail.boton :url="$enlace" texto="Verificar mi correo" />
  <p style="margin:14px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">Si el botón no funciona, copiá este enlace en tu navegador:<br><span style="word-break:break-all;color:#34d399;">{{ $enlace }}</span></p>
  <x-mail.tabla titulo="🔒 Seguridad de la cuenta" :filas="array_values(array_filter([
      ['Tipo de solicitud', 'Verificación de correo'],
      ! empty($fecha) ? ['Fecha', $fecha] : null,
      ! empty($ip) ? ['IP de origen', $ip] : null,
      ! empty($dispositivo) ? ['Dispositivo', $dispositivo] : null,
  ]))" />
</x-mail.ps>
