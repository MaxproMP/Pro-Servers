<x-mail.ps titulo="Recuperá tu verificación en dos pasos" previa="Enlace de un solo uso para recuperar el acceso a tu cuenta." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">
    @if ($pidioSoporte)
      Nuestro equipo de soporte te envió este enlace porque pediste ayuda con la verificación en dos pasos de tu cuenta.
    @else
      Pediste recuperar el acceso a tu cuenta porque no podés usar la verificación en dos pasos.
    @endif
    Al usarlo, vas a tener que <strong style="color:#e8f5ef;">volver a iniciar sesión</strong> para confirmar que sos vos; después se desactiva el 2FA y podés activarlo de nuevo.
  </p>
  <x-mail.boton :url="$enlace" texto="Recuperar mi acceso" />
  <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">Si el botón no funciona, copiá este enlace en tu navegador:<br><span style="word-break:break-all;color:#34d399;">{{ $enlace }}</span></p>
  <p style="margin:18px 0 0;">El enlace sirve <strong style="color:#e8f5ef;">una sola vez</strong> y vence en <strong style="color:#e8f5ef;">{{ $minutos }} minutos</strong>. Soporte no puede desactivar tu 2FA por su cuenta: solo vos, con este enlace y tu inicio de sesión.</p>
  <p style="margin:12px 0 0;">Si no lo pediste, ignorá este correo: sin tu inicio de sesión el enlace no sirve de nada.</p>
</x-mail.ps>
