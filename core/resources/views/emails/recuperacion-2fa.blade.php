@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('Recuperá tu verificación en dos pasos')" :previa="I::t('Enlace de un solo uso para recuperar el acceso a tu cuenta.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">
    @if ($pidioSoporte)
      {{ I::t('Nuestro equipo de soporte te envió este enlace porque pediste ayuda con la verificación en dos pasos de tu cuenta.') }}
    @else
      {{ I::t('Pediste recuperar el acceso a tu cuenta porque no podés usar la verificación en dos pasos.') }}
    @endif
    {!! I::h('Al usarlo, vas a tener que :accion para confirmar que sos vos; después se desactiva el 2FA y podés activarlo de nuevo.', [], [':accion' => '<strong style="color:#e8f5ef;">'.e(I::t('volver a iniciar sesión')).'</strong>']) !!}
  </p>
  <x-mail.boton :url="$enlace" :texto="I::t('Recuperar mi acceso')" />
  <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">{{ I::t('Si el botón no funciona, copiá este enlace en tu navegador:') }}<br><span style="word-break:break-all;color:#34d399;">{{ $enlace }}</span></p>
  <p style="margin:18px 0 0;">{!! I::h('El enlace sirve :una y vence en :min. Soporte no puede desactivar tu 2FA por su cuenta: solo vos, con este enlace y tu inicio de sesión.', [], [':una' => '<strong style="color:#e8f5ef;">'.e(I::t('una sola vez')).'</strong>', ':min' => '<strong style="color:#e8f5ef;">'.e(I::t(':n minutos', [':n' => $minutos])).'</strong>']) !!}</p>
  <p style="margin:12px 0 0;">{{ I::t('Si no lo pediste, ignorá este correo: sin tu inicio de sesión el enlace no sirve de nada.') }}</p>
</x-mail.ps>
