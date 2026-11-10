@use('App\Support\Idioma', 'I')
@props(['titulo', 'filas' => []])
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0;border-collapse:collapse;border:1px solid #0f3c2c;border:1px solid rgba(16,185,129,0.25);">
  <tr><td colspan="2" align="center" bgcolor="#10241c" style="background-color:#10241c;border:1px solid #0f3c2c;padding:12px 14px;font-size:13px;font-weight:700;letter-spacing:1px;color:#34d399;text-transform:uppercase;">{{ $titulo }}</td></tr>
  @foreach ($filas as $i => [$k, $v])
  <tr bgcolor="{{ $i % 2 ? '#101a15' : '#0e1210' }}" style="background-color:{{ $i % 2 ? '#101a15' : '#0e1210' }};">
    <td width="42%" valign="top" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;font-weight:700;color:#e8f5ef;">{{ $k }}</td>
    <td valign="top" style="border:1px solid #0f3c2c;padding:10px 14px;font-size:13px;color:#cfe3d9;">{{ $v }}</td>
  </tr>
  @endforeach
</table>
