@use('App\Support\Idioma', 'I')
<x-mail.ps pie="pago" :titulo="I::t('Tu comprobante de pago')" :previa="I::t('Recibimos tu pago. Acá está el detalle de tu compra.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{!! I::h('Tu pago se procesó con éxito. Gracias por confiar en :marca para tu comunidad de Minecraft.', [], [':marca' => '<strong style="color:#e8f5ef;">Professional Servers</strong>']) !!}</p>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0;border-collapse:collapse;border:1px solid #0f3c2c;">
    <tr><td colspan="3" align="center" bgcolor="#10241c" style="background-color:#10241c;border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;font-weight:700;letter-spacing:1px;color:#34d399;">{{ I::t('🧾 FACTURA DE COMPRA') }}</td></tr>
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ I::t('Factura Nº') }}</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $factura ?? '—' }}</td></tr>
    <tr bgcolor="#101a15" style="background-color:#101a15;"><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ I::t('Fecha de cobro') }}</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $fecha ?? '—' }}</td></tr>
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ I::t('Método de pago') }}</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $metodo ?? '—' }}</td></tr>
    <tr bgcolor="#10241c" style="background-color:#10241c;">
      <td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">{{ I::t('DESCRIPCIÓN') }}</td>
      <td align="center" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">{{ I::t('CANTIDAD') }}</td>
      <td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">{{ I::t('MONTO') }}</td>
    </tr>
    <tr>
      <td valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;line-height:1.6;color:#cfe3d9;">
        <strong style="color:#e8f5ef;">{{ $plan ?? '—' }}</strong>@if (empty($creditos)) · {{ I::t('Alojamiento para servidores de Minecraft') }}{{ ! empty($periodo) ? ' · '.$periodo : '' }}@endif
        @if (! empty($incluye))
          <br><br><strong style="color:#e8f5ef;">{{ empty($creditos) ? I::t('📦 Tu plan incluye (activo):') : I::t('📦 Tu compra incluye:') }}</strong><br>
          @foreach ($incluye as $linea)• {{ $linea }}<br>@endforeach
        @endif
        @if (! empty($nota))
          <br><span style="font-size:12px;color:#9fb8ac;">{{ $nota }}</span>
        @endif
      </td>
      <td align="center" valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;color:#cfe3d9;">{{ $cantidad ?? $periodo ?? '1' }}</td>
      <td align="right" valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;color:#cfe3d9;">{{ $precio ?? '—' }}</td>
    </tr>
    <tr bgcolor="#10241c" style="background-color:#10241c;"><td colspan="2" style="border:1px solid #0f3c2c;border-top:2px solid #34d399;padding:12px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ I::t('TOTAL PAGADO') }}</td><td align="right" style="border:1px solid #0f3c2c;border-top:2px solid #34d399;padding:12px 14px;font-size:14px;font-weight:700;color:#34d399;">{{ $precio ?? '—' }}</td></tr>
    @if (! empty($precioArs))
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ I::t('TOTAL EN ARS') }}</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ $precioArs }}</td></tr>
    @if (! empty($tasaArs) && ! empty($fechaTasa))
    <tr><td colspan="3" style="border:1px solid #0f3c2c;padding:8px 14px;font-size:12px;color:#9fb8ac;">{{ I::t('Tipo de cambio aplicado: 1 USD = :tasa ARS (:fecha)', [':tasa' => $tasaArs, ':fecha' => $fechaTasa]) }}</td></tr>
    @endif
    @endif
    @if (! empty($ultimos4))
    <tr><td colspan="3" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;color:#9fb8ac;">{{ I::t('💳 Facturado a la tarjeta terminada en **** :n', [':n' => $ultimos4]) }}</td></tr>
    @endif
  </table>
  <x-mail.boton :url="$panelUrl ?? 'https://www.professional-servers.com.ar/index.html'" :texto="I::t('Ir al panel de control')" />
  <p style="margin:14px 0 0;font-size:13px;color:#9fb8ac;text-align:center;">{{ I::t('¿Algún problema con tu servidor o tus mods? Abrí un ticket desde el panel o respondé este correo.') }}</p>
</x-mail.ps>
