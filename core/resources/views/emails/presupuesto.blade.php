<x-mail.ps titulo="Pedido de presupuesto" :previa="'Nuevo pedido de presupuesto para '.$plan" :seguridad="false">
  <p style="margin:0 0 12px;">Llegó un pedido de presupuesto desde la página de planes. Respondé este correo para escribirle al cliente; el pedido también quedó en su ticket de soporte.</p>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0;border-collapse:collapse;border:1px solid #0f3c2c;">
    <tr><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Plan</td><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $plan }}</td></tr>
    <tr><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Cuenta</td><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">PS-{{ str_pad((string) $clienteId, 6, '0', STR_PAD_LEFT) }} · {{ '@'.$usuario }}</td></tr>
    <tr><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">Correo</td><td style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;">{{ $correoCliente }}</td></tr>
    <tr><td colspan="2" style="border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;line-height:1.6;color:#cfe3d9;white-space:pre-wrap;">{{ $mensaje }}</td></tr>
  </table>
</x-mail.ps>
