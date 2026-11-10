@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('Soporte restableció tu acceso')" :previa="I::t('Nuestro equipo de soporte restableció el acceso a tu cuenta.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{!! I::h('Soporte generó un enlace seguro para que :accion.', [], [':accion' => '<strong style="color:#e8f5ef;">'.e(I::t('restablezcas tu contraseña')).'</strong>']) !!}</p>
  @if ($resetLink)
    <x-mail.boton :url="$resetLink" :texto="I::t('Restablecer contraseña')" />
    <p style="margin:12px 0 0;font-size:12px;color:#9fb8ac;text-align:center;">{{ I::t('Si el botón no funciona, copiá este enlace en tu navegador:') }}<br><span style="word-break:break-all;color:#34d399;">{{ $resetLink }}</span></p>
  @endif
  <x-mail.boton :url="$loginUrl" :texto="I::t('Ir a Professional Servers')" />
</x-mail.ps>
