<x-mail.ps pie="pago" titulo="Tu comprobante de pago" previa="Recibimos tu pago. Acá está el detalle de tu compra." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">Tu pago se procesó con éxito. Gracias por confiar en <strong style="color:#e8f5ef;">Professional Servers</strong> para tu comunidad de Minecraft.</p>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0;border-collapse:collapse;border:1px solid #0f3c2c;">
    <tr><td colspan="3" align="center" bgcolor="#10241c" style="background-color:#10241c;border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;font-weight:700;letter-spacing:1px;color:#34d399;">🧾 FACTURA DE COMPRA</td></tr>
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Factura Nº</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $factura ?? '—' }}</td></tr>
    <tr bgcolor="#101a15" style="background-color:#101a15;"><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Fecha de cobro</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $fecha ?? '—' }}</td></tr>
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Método de pago</td><td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $metodo ?? '—' }}</td></tr>
    <tr bgcolor="#10241c" style="background-color:#10241c;">
      <td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">DESCRIPCIÓN</td>
      <td align="center" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">CANTIDAD</td>
      <td align="right" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;font-weight:700;letter-spacing:.5px;color:#34d399;">MONTO</td>
    </tr>
    <tr>
      <td valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;line-height:1.6;color:#cfe3d9;">
        <strong style="color:#e8f5ef;">{{ $plan ?? '—' }}</strong> · Alojamiento para servidores de Minecraft{{ ! empty($periodo) ? ' · '.$periodo : '' }}
        @if (! empty($incluye))
          <br><br>📦 <strong style="color:#e8f5ef;">Tu plan incluye (activo):</strong><br>
          @foreach ($incluye as $linea)• {{ $linea }}<br>@endforeach
        @endif
      </td>
      <td align="center" valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;color:#cfe3d9;">{{ $periodo ?? '1' }}</td>
      <td align="right" valign="top" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;color:#cfe3d9;">{{ $precio ?? '—' }}</td>
    </tr>
    <tr bgcolor="#10241c" style="background-color:#10241c;"><td colspan="2" style="border:1px solid #0f3c2c;border-top:2px solid #34d399;padding:12px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">TOTAL PAGADO</td><td align="right" style="border:1px solid #0f3c2c;border-top:2px solid #34d399;padding:12px 14px;font-size:14px;font-weight:700;color:#34d399;">{{ $precio ?? '—' }}</td></tr>
    @if (! empty($ultimos4))
    <tr><td colspan="3" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:12px;color:#9fb8ac;">💳 Facturado a la tarjeta terminada en **** {{ $ultimos4 }}</td></tr>
    @endif
  </table>
  <x-mail.boton :url="$panelUrl ?? 'https://www.professional-servers.com.ar/index.html'" texto="Ir al panel de control" />
  <p style="margin:14px 0 0;font-size:13px;color:#9fb8ac;text-align:center;">¿Algún problema con tu servidor o tus mods? Abrí un ticket desde el panel o respondé este correo.</p>
</x-mail.ps>
