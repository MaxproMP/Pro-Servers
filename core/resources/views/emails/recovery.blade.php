<x-mail.ps titulo="Soporte restableció tu acceso" previa="Nuestro equipo de soporte restableció el acceso a tu cuenta." :nombre="$nombre ?? null">
  @if ($modo === 'reset_2fa')
    <p style="margin:0 0 12px;">Nuestro equipo de soporte <strong style="color:#e8f5ef;">desactivó la verificación en dos pasos</strong> de tu cuenta, tal como lo pediste. Ya podés iniciar sesión solo con tu contraseña.</p>
  @elseif ($modo === 'reset_password')
    <p style="margin:0 0 12px;">Soporte generó un enlace seguro para que <strong style="color:#e8f5ef;">restablezcas tu contraseña</strong>.</p>
  @else
    <p style="margin:0 0 12px;">Soporte hizo una <strong style="color:#e8f5ef;">recuperación completa</strong> de tu acceso: se desactivó la verificación en dos pasos y se generó un enlace para elegir una contraseña nueva.</p>
  @endif
  @if ($resetLink)
    <x-mail.boton :url="$resetLink" texto="Restablecer contraseña" />
    <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">Si el botón no funciona, copiá este enlace en tu navegador:<br><span style="word-break:break-all;color:#34d399;">{{ $resetLink }}</span></p>
  @endif
  <p style="margin:18px 0 0;">Después de entrar, te recomendamos <strong style="color:#e8f5ef;">volver a activar el 2FA</strong> desde tu perfil.</p>
  <x-mail.boton :url="$loginUrl" texto="Ir a Professional Servers" />
</x-mail.ps>
