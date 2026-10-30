<x-mail.ps titulo="¡Bienvenido a Professional Servers!" previa="Tu cuenta está lista. Estos son los primeros pasos." :nombre="$nombre ?? null">
  <p style="margin:0 0 12px;">Tu cuenta se creó con éxito. Ya podés armar tu servidor de Minecraft, Java o Bedrock, con modpacks de CurseForge y Modrinth.</p>
  <x-mail.tabla titulo="🚀 Tus primeros pasos" :filas="array_values(array_filter([
      ['1. Elegí un plan', 'Compará Redstone, Oro y Netherite y activá la prueba gratis si está disponible.'],
      ['2. Creá tu servidor', 'Nombre, edición y motor en tres pasos.'],
      ['3. Compartí la dirección', 'Tus amigos entran con la dirección de tu servidor.'],
      ! empty($plan) ? ['Tu plan', $plan] : null,
  ]))" />
  <x-mail.boton :url="$panelUrl ?? 'https://www.professional-servers.com.ar/index.html'" texto="Ir al panel de control" />
  <p style="margin:14px 0 0;font-size:13px;color:#9fb8ac;text-align:center;">¿Dudas? Abrí un ticket desde el panel o respondé este correo.</p>
</x-mail.ps>
