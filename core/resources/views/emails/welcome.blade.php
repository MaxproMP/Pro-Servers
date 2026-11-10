@use('App\Support\Idioma', 'I')
<x-mail.ps :titulo="I::t('¡Bienvenido a Professional Servers!')" :previa="I::t('Tu cuenta está lista. Estos son los primeros pasos.')" :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">{{ I::t('Tu cuenta se creó con éxito. Ya podés armar tu servidor de Minecraft, Java o Bedrock, con modpacks de CurseForge y Modrinth.') }}</p>
  <x-mail.tabla :titulo="I::t('🚀 Tus primeros pasos')" :filas="array_values(array_filter([
      [I::t('1. Elegí un plan'), I::t('Compará Redstone, Oro y Netherite y activá la prueba gratis si está disponible.')],
      [I::t('2. Creá tu servidor'), I::t('Nombre, edición y motor en tres pasos.')],
      [I::t('3. Compartí la dirección'), I::t('Tus amigos entran con la dirección de tu servidor.')],
      ! empty($plan) ? [I::t('Tu plan'), $plan] : null,
  ]))" />
  <x-mail.boton :url="$panelUrl ?? 'https://www.professional-servers.com.ar/index.html'" :texto="I::t('Ir al panel de control')" />
  <p style="margin:14px 0 0;font-size:13px;color:#9fb8ac;text-align:center;">{{ I::t('¿Dudas? Abrí un ticket desde el panel o respondé este correo.') }}</p>
</x-mail.ps>
