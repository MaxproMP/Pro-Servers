@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="$ultimo ? I::t('Mañana se eliminan los archivos de tu servidor') : I::t('Tu servidor está suspendido')" :previa="I::t('Descargá los archivos de tu servidor antes de que se eliminen.')" :nombre="$nombre">
  @if ($ultimo)
    <p style="margin:0 0 12px;">{{ I::t('Mañana, :fecha, se eliminan los archivos del servidor :servidor. Hoy es el último día para descargarlos.', [':fecha' => $fechaEliminacion, ':servidor' => $servidor]) }}</p>
  @else
    <p style="margin:0 0 12px;">{{ I::t('El servidor :servidor está suspendido porque tu plan venció. Sus archivos se eliminan el :fecha.', [':servidor' => $servidor, ':fecha' => $fechaEliminacion]) }}</p>
  @endif
  <x-mail.tabla :titulo="I::t('🧊 Zona de Hielo')" :filas="[
      [I::t('Servidor'), $servidor],
      [I::t('Descarga disponible hasta'), $disponibleHasta],
      [I::t('Fecha de eliminación'), $fechaEliminacion],
  ]" />
  <p style="margin:0 0 12px;">{{ I::t('Entrá al panel y tocá “Descargar mis archivos (.zip)”. Para guardarlos en Google Drive o OneDrive, descargá el .zip y subilo desde tu cuenta.') }}</p>
  <p style="margin:0 0 12px;">{{ I::t('Si renovás tu plan antes de esa fecha, el servidor vuelve con todos sus archivos. Tus pagos, facturas, tickets y créditos no se eliminan.') }}</p>
  <x-mail.boton :url="$panelUrl" :texto="I::t('Descargar mis archivos')" />
</x-mail.ps>
