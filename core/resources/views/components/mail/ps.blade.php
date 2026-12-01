@use('App\Support\Idioma', 'I')
@props(['titulo', 'previa' => '', 'nombre' => null, 'pie' => 'general', 'seguridad' => true])
@php($base = rtrim((string) config('services.public_url', 'https://www.professional-servers.com.ar'), '/'))
@php($img = 'https://www.professional-servers.com.ar/email-assets')
@php($fondo = $img.'/fondo-deepslate-16x9.jpg')
<!doctype html>
<html lang="{{ I::actual() }}" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="supported-color-schemes" content="dark">
<title>{{ $titulo }}</title>
<style>
  :root { color-scheme: dark; supported-color-schemes: dark; }
  body, table, td { -webkit-text-size-adjust: 100%; }
  a { color: #34d399; }
  @media (max-width: 620px) { .ps-card { width: 100% !important; } .ps-pad { padding-left: 20px !important; padding-right: 20px !important; } .ps-side { display: none !important; } }
</style>
</head>
<body style="margin:0;padding:0;background-color:#0b1013;color:#e8f5ef;font-family:Arial,Helvetica,sans-serif;">
<!--[if gte mso 9]>
<v:background xmlns:v="urn:schemas-microsoft-com:vml" fill="t"><v:fill type="tile" src="{{ $fondo }}" color="#0b1013" size="450pt,251pt"/></v:background>
<![endif]-->
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#060807;">{{ $previa }}&#8199;&#847;&#8199;&#847;&#8199;&#847;</div>
<!-- Fondo deepslate 16:9 en mosaico (600px), respaldo #0b1013 -->
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#0b1013" background="{{ $fondo }}" style="background-color:#0b1013;background-image:url('{{ $fondo }}');background-size:600px auto;background-repeat:repeat;">
<tr><td align="center" style="padding:28px 12px;">
  <table role="presentation" class="ps-card" width="600" cellspacing="0" cellpadding="0" border="0" bgcolor="#0a0d0c" style="width:100%;max-width:600px;background-color:#0a0d0c;background-color:rgba(6,8,7,0.82);border:1px solid #0f3c2c;border:1px solid rgba(16,185,129,0.25);border-radius:16px;">
    <tr><td align="center" style="padding:32px 32px 8px;">
      <img src="{{ $img }}/logo-ps.png" width="120" height="120" alt="Professional Servers" style="display:block;border:0;width:120px;height:120px;">
    </td></tr>
    <tr><td align="center" class="ps-pad" style="padding:8px 40px 0;">
      <h1 style="margin:0;font-size:24px;line-height:1.3;color:#34d399;font-weight:700;">{{ $titulo }}</h1>
    </td></tr>
    @if ($nombre)
    <tr><td class="ps-pad" style="padding:22px 40px 0;font-size:18px;line-height:1.4;color:#e8f5ef;">
      <span style="color:#34d399;font-weight:700;">{{ I::t('¡Hola, :nombre! 👋', [':nombre' => $nombre]) }}</span>
    </td></tr>
    @endif
    <tr><td class="ps-pad" style="padding:14px 40px 0;font-size:15px;line-height:1.65;color:#cfe3d9;">
      {{ $slot }}
    </td></tr>
    @if($seguridad) {{-- avisos internos (pedido de presupuesto) no llevan la línea de seguridad --}}
    <tr><td class="ps-pad" style="padding:26px 40px 0;font-size:13px;line-height:1.6;color:#9fb8ac;border-top:0;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td style="border-top:1px solid #0f3c2c;padding-top:18px;font-size:13px;line-height:1.6;color:#9fb8ac;">
        {{ I::t('🔒 Si no fuiste vos, respondé este correo de inmediato.') }}
      </td></tr></table>
    </td></tr>
    @endif
    <tr><td class="ps-pad" style="padding:20px 24px 28px;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr>
        <td class="ps-side" width="{{ $pie === 'pago' ? 120 : 124 }}" align="center" valign="middle">
          @if($pie === 'pago')
          <img src="{{ $img }}/mc-pickaxe.png" width="48" height="48" alt="{{ I::t('Pico de Minecraft') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          <img src="{{ $img }}/mc-deepslate-block.png" width="48" height="48" alt="{{ I::t('Bloque de pizarra abismal de Minecraft') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          @else
          <img src="{{ $img }}/ps-bot-logo.png" width="104" height="104" alt="{{ I::t('Logo de Pro Server Bot') }}" style="display:block;border:0;width:104px;height:104px;">
          @endif
        </td>
        <td align="center" valign="middle" style="font-size:14px;line-height:1.7;color:#e8f5ef;">
          {{ I::t('Atentamente,') }}<br>
          <strong>{{ I::t('El equipo de Professional Servers') }}</strong><br>
          🌐 <a href="https://www.professional-servers.com.ar" style="color:#34d399;text-decoration:none;">professional-servers.com.ar</a>
        </td>
        <td class="ps-side" width="132" align="center" valign="middle">
          @if($pie === 'pago')
          <img src="{{ $img }}/mc-diamond.png" width="48" height="48" alt="{{ I::t('Diamante de Minecraft') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          <img src="{{ $img }}/mc-block.png" width="48" height="48" alt="{{ I::t('Bloque de pasto de Minecraft') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          @else
          <img src="{{ $img }}/ic-mail.png" width="48" height="48" alt="{{ I::t('Sobre de correo') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          <img src="{{ $img }}/mc-deepslate-block.png" width="48" height="48" alt="{{ I::t('Bloque de pizarra abismal de Minecraft') }}" style="display:inline-block;border:0;width:48px;height:48px;">
          @endif
        </td>
      </tr></table>
    </td></tr>
    <tr><td align="center" style="padding:0 24px 26px;font-family:'Courier New',Courier,monospace;font-size:11px;letter-spacing:1.5px;color:#34d399;">
      PROFESSIONAL SERVERS V1.0 | BY @MAXPRO
    </td></tr>
  </table>
</td></tr>
</table>
</body>
</html>
