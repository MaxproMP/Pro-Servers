# Capturas del panel (portada, bloque «Así se ve el panel»)

Poné acá 4 imágenes WebP, 16:9 (1600x900), con estos nombres exactos:

- panel.webp     — vista general: estado, dirección y recursos del servidor
- consola.webp   — consola en vivo
- archivos.webp  — administrador de archivos
- mine-ai.webp   — Mine AI analizando logs

La que falte no se muestra; si faltan las 4, el bloque entero queda oculto.
Revisá que no se vean correos, IP de clientes, tokens ni datos personales.

## Mine AI (pendiente)

Hoy el bloque muestra solo panel, consola y archivos. Para sumar Mine AI:

1. Poné mine-ai.webp acá (1600x900, vista de cliente: sin la etiqueta «Staff» y con un diagnóstico que no mencione Docker).
2. En landing-v2/index.html, dentro de <div class="cap-grid">, agregá después de la figura de archivos:
   <figure class="cap rv" style="--d:5"><img src="assets/panel/mine-ai.webp" alt="Mine AI analizando los logs de la consola en el panel de ProServers." width="1600" height="900" loading="lazy" decoding="async"><figcaption>Mine AI: diagnóstico de los logs.</figcaption></figure>
3. En landing-v2/styles.css, pasá .cap-grid a repeat(2,1fr) (2x2) y subí el ?v= de styles.css en index.html.
