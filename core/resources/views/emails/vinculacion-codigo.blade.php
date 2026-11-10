@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('Vinculá tu cuenta de Discord')" :previa="I::t('Tu código de un solo uso para vincular Discord con Professional Servers.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{!! I::h('Alguien pidió vincular esta cuenta con un usuario de Discord. Para confirmarlo, escribí este código en Discord con el comando :cmd:', [], [':cmd' => '<strong style="color:#e8f5ef;">/verificar</strong>']) !!}</p>
  <p style="margin:18px 0;text-align:center;font-family:'Courier New',Courier,monospace;font-size:32px;letter-spacing:8px;font-weight:bold;color:#34d399;">{{ $codigo }}</p>
  <p style="margin:0;font-size:12px;color:#9fb8ac;text-align:center;">{{ I::t('El código sirve una sola vez y vence en :min minutos.', [':min' => $minutos]) }}</p>
  <x-mail.tabla :titulo="I::t('🔒 Seguridad de la cuenta')" :filas="[[I::t('Tipo de solicitud'), I::t('Vinculación con Discord')]]" />
</x-mail.ps>
