<x-mail.ps titulo="Soporte restableció tu acceso" previa="Nuestro equipo de soporte restableció el acceso a tu cuenta." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">Soporte generó un enlace seguro para que <strong style="color:#e8f5ef;">restablezcas tu contraseña</strong>.</p>
  @if ($resetLink)
    <x-mail.boton :url="$resetLink" texto="Restablecer contraseña" />
    <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">Si el botón no funciona, copiá este enlace en tu navegador:<br><span style="word-break:break-all;color:#34d399;">{{ $resetLink }}</span></p>
  @endif
  <x-mail.boton :url="$loginUrl" texto="Ir a Professional Servers" />
</x-mail.ps>
