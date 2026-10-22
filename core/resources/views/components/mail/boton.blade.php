@props(['url', 'texto'])
<table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin:26px auto 8px;">
  <tr><td align="center" bgcolor="#10b981" height="48" style="background-color:#10b981;border-radius:8px;height:48px;">
    <a href="{{ $url }}" target="_blank" style="display:inline-block;background-color:#10b981;color:#04110c;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:700;letter-spacing:.5px;line-height:48px;height:48px;padding:0 32px;border-radius:8px;text-decoration:none;text-transform:uppercase;">{{ $texto }}</a>
  </td></tr>
</table>
