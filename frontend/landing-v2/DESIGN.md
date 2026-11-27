# Professional Servers — Design Reference

> Base: **Graphite** (luminous terminal lattice). Marca: **Obsidian Cyber-Ops**. Referencias puntuales: **Neon** (consola y datos) y **Bejamas** (líneas de luz verdes en los paneles de plan).

**Theme:** dark. Todo el sitio es oscuro; el color sale de la luz, no de los fondos.

## Fuentes de referencia y qué se toma de cada una

| Fuente | Se toma | No se toma |
|---|---|---|
| Graphite | Estructura de tokens, bordes de 1px, radios, hero con polígonos luminosos, botones monocromos, escala tipográfica | Naranja de enlaces, gradiente espectral amarillo-azul |
| Obsidian Cyber-Ops (marca) | Fondo `#060807`, acento esmeralda `#10b981`, Plus Jakarta Sans y JetBrains Mono, footer obligatorio | — |
| Neon | Consola monoespaciada, verde de señal solo en acentos y gráficos de datos | Bordes de 4px en todo (solo en la consola) |
| Bejamas | Trazos de luz verde desenfocados sobre bloque negro en cada panel de plan | Fondo gris claro editorial |

## Tokens — Colores

| Nombre | Valor | Rol |
|---|---|---|
| Canvas | `#060807` | Fondo de página y pie |
| True Black | `#000000` | Fondo de medios y velos |
| Surface | `#0e1210` | Tarjetas, barra superior, consola |
| Edge | `#1c2622` | Bordes de 1px y divisores |
| Steel | `#2f3d36` | Bordes de controles seleccionados |
| Ink | `#e8f5ef` | Títulos y texto de alto contraste |
| Fog | `#8aa398` | Texto secundario, navegación |
| Ash | `#5b6e65` | Etiquetas terciarias, iconos inactivos |
| Emerald | `#10b981` | Acento de marca: botón principal, estado activo, luz del hero |
| Emerald soft | `#34d399` | Texto de acento sobre fondo oscuro |
| Plan Redstone | `#ff5a3c` | Solo borde y etiqueta del plan Redstone |
| Plan Oro | `#f5b93a` | Solo borde, etiqueta y botón del plan Oro |
| Plan Netherite | `#a78bfa` | Solo borde, etiqueta y botón del plan Netherite |

**Luz (reemplaza al Solar Spectrum):** gradiente `linear-gradient(90deg, #10b981 15%, #ffffff 40%, #34d399 60%)` solo en trazos decorativos y líneas de luz. Nunca en texto ni en fondos de sección.

## Tokens — Tipografía

- **Display y UI:** Plus Jakarta Sans (sustituto: Inter). Pesos 400, 500, 600. Nunca más de 600 en titulares (regla de Graphite).
- **Datos y consola:** JetBrains Mono (sustituto: GeistMono). Pesos 400 y 600.
- **Logo y etiquetas de plan:** JetBrains Mono en mayúsculas.

| Rol | Familia | Peso | Tamaño | Altura de línea | Tracking |
|---|---|---|---|---|---|
| micro-label | Mono | 600 | 10px | 2 | 0.12em |
| caption | Sans | 400 | 12px | 1.33 | 0 |
| nav-control | Sans | 500 | 14px | 1.43 | 0 |
| body | Sans | 400 | 16px | 1.5 | 0 |
| body-large | Sans | 400 | 18px | 1.4 | 0 |
| subheading | Sans | 500 | 20px | 1.4 | 0 |
| feature-heading | Sans | 600 | 24px | 1.17 | 0 |
| section-heading | Sans | 500 | 36px (móvil: 28px) | 1.11 | 0 |
| display | Sans | 500 | 60px (móvil: 40px) | 1.0 | -1.5px (móvil: -0.8px) |
| plan-name | Sans | 600 | 56px (móvil: 40px) | 1.0 | -1px |
| price | Sans | 600 | 56px | 1.0 | -1px |

## Tokens — Espaciado, forma y sombra

- **Unidad base:** 8px. Densidad: compacta en paneles y specs; generosa en secciones.
- **Espaciado:** 8, 16, 24, 32, 48, 56, 64, 72, 128, 224 px.
- **Ancho máximo:** 1152px. Separación entre secciones: 224px en escritorio, 96px en celular.
- **Padding de tarjeta:** 24px escritorio, 16px celular.

| Elemento | Radio |
|---|---|
| Tarjetas, paneles de plan, consola, marco de medios | 10px |
| Botones rectangulares | 8px |
| Insignias | 20px |
| Píldora (solo círculos o chips) | 9999px |

**Sombras:** usar las de Graphite (`rgba(0,0,0,0.25) 0 4px 4px` para navegación, `rgba(0,0,0,0.3) 0 8px 10px` para tarjetas flotantes). Nada de sombras pastel. El efecto de luz sale de los trazos, no de las sombras.

## Componentes

### Barra de anuncio (opcional)
Franja `#0e1210` con borde inferior `#1c2622`, texto centrado 14px/600 Ink y enlace de Fog al final. Altura de 8px de padding vertical.

### Navegación flotante
Contenedor `#060807` con borde `#1c2622`, radio 10px, padding 16px horizontal. Logo "PROFESSIONAL SERVERS" en mono 600. Enlaces 14px/500 Fog (Planes, Consola, Soporte). Botón principal a la derecha. En celular se ocultan los enlaces y queda solo el botón.

### Botón principal (conversión)
Fondo Emerald `#10b981`, texto `#04110c` 15px/600, radio 8px, altura 48px, padding 0 28px. Hover: elevación de 2px y brillo esmeralda. Es el único botón de color.

### Botón secundario
Fondo `#0e1210`, texto Ink 14px/500, borde 1px `#2f3d36`, radio 8px, altura 44px.

### Botón fantasma
Sin fondo, texto Ink, borde 1px `#1c2622`. Hover: borde emerald y fondo `rgba(16,185,129,0.08)`.

### Hero: video de scroll (excepción aprobada)
- Sustituye al hero 3D descrito abajo (que queda como referencia de la versión anterior). Video 1920×1080, 10 s, 240 cuadros clave, controlado por el scroll en una sección de 500vh con contenedor sticky de 100vh. Velo de `#060807`, logo (escudo PS) que entra al 62 % del recorrido y texto final al 80 %.
- Logo del hero: `img/logo_1.png` (RGBA) sobre el sol del video, en x 50 % / y 39,5 % del cuadro 1920×1080 calculado sobre el área real de `object-fit: cover` y recalculado en resize; ancho `clamp(120px, 18vw, 240px)`, aparece desde el 62 % del scroll. Brillo dorado suave (`drop-shadow`) detrás: excepción aprobada de color cálido, solo en este logo. `poster.jpg` es el cuadro del segundo 7 (1920×1080).
- El logo usa `assets/logo-hero.png` (480×480) y tres nodos separados: contenedor (posición y opacidad), nodo con el `drop-shadow` e imagen (escala), todos con fondo transparente. La nav y el pie usan `img/logo-128.png`; favicon `img/favicon-32.png` y `img/apple-touch-icon.png` (180×180). `img/logo_1.png` es el original.
- Al 66–78 % del recorrido, con el logo a medio fundido, se ve un recuadro claro: es el sol cuadrado del propio video asomando por la transparencia, no un defecto del PNG ni del CSS.
- Titular: Plus Jakarta Sans 500, 60px escritorio / 40px celular. Fallback: `poster.jpg`. Con movimiento reducido: poster, logo y texto estáticos.
- Esta excepción alcanza a la regla «No poner videos de fondo» solo para el hero; los planes ya no llevan video.

### Hero anterior (Graphite + 3D)
- Fondo `#060807` con un anillo de hexágonos luminosos girando detrás de las letras. Trazos Ink y emerald, con duplicados desenfocados para dar profundidad. Centro hueco.
- Letras "PROFESSIONAL / SERVERS" en 3D (Three.js), esmeralda con brillo, entran cayendo y siguen el mouse con un leve giro.
- Texto de apoyo: etiqueta mono en emerald, tagline en 60px/500 (Ink), botones principales debajo.
- Sin fotos. El gráfico es el protagonista.

### Consola (Neon)
- Contenedor `#0e1210` con borde 1px `#1c2622`, radio 10px, cabecera con tres puntos y el texto `consola@proservers`.
- Texto en JetBrains Mono 16px, color Ink. Líneas con texto real, escritas letra por letra.
- Barra de progreso de 4px en emerald, sincronizada con las líneas.
- Sin colores fuera del verde de señal y el Ink.

### Planes: tres columnas con cofre de fondo
- Una sola pantalla (`100svh`, mínimo 560px) con tres columnas altas lado a lado, separadas por una línea vertical de 1px `#1c2622`. Sin pin ni recorrido horizontal. Cada columna usa su cofre (`assets/planes/{redstone,oro,netherite}-cofre.jpg`) a toda la altura (`object-fit: cover`) con un velo negro de abajo hacia arriba para que se lea el texto.
- Arriba: «PLAN 0X / 03» en mono con el color del plan y el nombre (Sans 600, `clamp(32px, 3.6vw, 56px)` para que «Netherite» entre cuando su columna se achica). Oro lleva la insignia «Incluye Mine AI» (borde esmeralda) debajo del nombre. Abajo: precio 56px/600 con «/mes» en mono Fog, specs en 2 columnas (etiqueta mono 11px Fog, valor 18px/600 Ink, borde izquierdo 2px Edge) y botón de ancho completo en el color del plan (`#ff5a3c`, `#f5b93a`, `#a78bfa`), texto oscuro, 48px. El color de plan solo aparece dentro de su columna.
- Hover (solo `hover:hover` + `pointer:fine`, ≥768px; también `:focus-within`): la columna pasa de `flex-grow` 1 a 1,6 en 500ms `ease-out`, las otras se achican y la imagen hace zoom a 1,05. **Excepción aprobada:** `flex-grow` y `clip-path` se animan aunque la regla general pida solo `transform` y `opacity`; no se anima ningún otro dato de layout.
- Entrada ligada al scroll (ScrollTrigger con `scrub`, de `top 95%` a `top 20%`): cada columna se revela de abajo hacia arriba con `clip-path` (`inset(100% 0 0 0)` → `inset(0)`), con desfase de 0,15 del progreso; la imagen pasa de escala 1,15 a 1 y el texto entra después de la imagen (opacidad y 24px).
- Celular (<768px): columnas apiladas de `80svh`, mismo revelado una sola vez al entrar en pantalla. Movimiento reducido: sin animaciones ni zoom, todo visible.
- Precio, specs y estado se leen de `/api/plans` (fuente: `core/config/planes.php`); el JS solo fija qué tres planes se muestran y sus imágenes. Sin catálogo se ve «—», nunca un precio fijo. Un plan «solo a cotizar» muestra «A medida» y «Solicitar presupuesto». Los botones llevan a `/planes.html`.

### Pantallas de funciones y pasos
- Dos secciones de al menos 100svh: Funciones (CurseForge, Mine AI, Pro Server Bot, Playit.gg) y Cómo funciona (4 pasos). Sin cifras.
- Fondo de Funciones: `assets/planes/marco-cian.jpg` a opacidad 0,6 con `filter: contrast(1.2) brightness(1.15)` y un velo de `#060807` más suelto (0,6 / 0,15 / 0,6) que deja legibles las tarjetas, que son opacas.
- Tarjetas de función: banner arriba a todo el ancho (`<picture>` WebP con JPG de respaldo, `assets/funciones/*.{webp,jpg}`, 1024×572, `loading="lazy"`, `width`/`height` declarados, `object-fit: cover` centrado con relación 1024/572 para no recortar nada, por ejemplo los islotes de Playit), fundido hacia el color de la tarjeta en el borde inferior y texto debajo. Hover (solo con mouse): zoom de la imagen a 1,04 en 400ms y borde esmeralda tenue (`rgba(16,185,129,.4)`).
- **Mine AI (excepción aprobada):** borde punteado esmeralda e insignia «Solo Plan Oro»; en hover el borde se mantiene esmeralda pleno.
- Las secciones de pantalla completa (planes, consola, funciones, pasos) aterrizan al ras del borde superior al usar la navegación (`scroll-margin-top: 0` y offset 0); si no, asoma el pie de la sección anterior, con sus botones, debajo de la nav.

### Aurora (excepción aprobada)
- Ondas de luz horizontales y suaves tipo aurora boreal, en esmeralda `#10b981` con un toque de cian `#22d3ee`, opacidad máxima 0,25 y bordes difuminados, **solo** en dos zonas oscuras: entre el final del hero y la consola (incluida la consola) y Cómo funciona. Van detrás del contenido y se desvanecen arriba y abajo con una máscara.
- Es un efecto decorativo que alcanza a la regla de que el gráfico de luz sale solo de los trazos; no se usa en ningún otro lugar.
- Animada por tiempo, no por scroll: ciclo de 20 s (las frecuencias temporales son enteras, así que el bucle es continuo). Un canvas WebGL por zona, a media resolución y 30 fps como máximo. Se pausa fuera de pantalla (`IntersectionObserver`) y con la pestaña oculta (`visibilitychange`).
- Sin WebGL: degradado CSS estático (`.aurora-css`). Movimiento reducido: un solo cuadro estático, sin bucle.

### Tarjeta de característica
Fondo `#060807`, borde 1px `#1c2622`, radio 10px, padding 16px. Título 24px/600 Ink, texto 16px Fog, enlace con flecha en emerald.

### Pie de página (restaurado, excepción aprobada)
- Es el pie institucional original de ProServers (`frontend/assets/proservers-footer.{js,css}`, que se monta con `<footer data-ps-footer>`); en landing-v2 hay una copia en `assets/` y el original no se modifica. **Conserva su aspecto original por decisión del dueño** (fondo `#030406`, bordes blancos translúcidos, pesos de hasta 800 y marca de agua), aunque no siga los tokens de esta guía. El pie anterior de una línea queda descartado.
- Estructura: columna de marca (logo `img/logo-128.png` + «ProServers», descripción y redes Discord, Instagram, TikTok, YouTube con íconos locales), Plataforma, Soporte, Legal, Estado de nodos y línea inferior con «© 2026 ProServers · Professional Servers. Todos los derechos reservados. Minecraft es marca de Mojang AB; no afiliado.» a la izquierda y «PROFESSIONAL SERVERS V1.0 | BY @MAXPRO» (mono esmeralda) a la derecha, con el texto «PROFESSIONAL SERVERS» gigante de marca de agua.
- Cambios respecto del original: descripción «Servidores de Minecraft Java y Bedrock con panel propio, consola en vivo, túneles Playit.gg y diagnóstico con Mine AI.» (sin Docker), logo propio, íconos locales en vez de CDN, redes de 44px, y «Mine AI» apunta a `#funciones` de la landing (el panel no abre `#ai`).
- Botón de Arrepentimiento en ámbar `#fcd34d` (excepción aprobada: color cálido fuera de los tokens y fuera de un plan).
- Estado de nodos real: `fetch` a `/ping` (daemon) y `/api/ping` (Laravel) cada 60s; muestra los milisegundos medidos, «Sin respuesta» si falla. Nunca números fijos.
- Enlaces a destinos del panel: `/index.html`, `/crear.html`, `/planes.html`, `/legal.html#terminos|privacidad|eula|arrepentimiento`, `/index.html#perfil|#soporte`.

## Movimiento

- **Loader:** bloque que crece en pasos (`steps(4)`) con "Loading terrain...", 1.8 s.
- **Revelado por bloques:** cada bloque de contenido entra con `steps(4)` y un desfase de 120 ms.
- **Hero 3D:** las letras caen y el anillo gira lento. Parallax con el mouse.
- **Scroll:** Lenis para desplazamiento suave. Los planes se revelan con `clip-path` ligado al scroll.
- **Movimiento reducido:** todo queda estático en su posición final y el contenido aparece de una vez.

## Do's y Don'ts

### Do
- Usar `#060807` como fondo dominante y separar módulos con bordes de 1px `#1c2622`.
- Usar Emerald solo para el botón principal, estados activos y la luz del hero.
- Usar el display de 60px/500 solo para el titular principal del hero.
- Mantener en el pie, a la derecha, el texto exacto "PROFESSIONAL SERVERS V1.0 | BY @MAXPRO".
- Revisar cada pantalla en 390px y en 1440px.
- Botones de 44px de alto como mínimo.

### Don't
- No usar naranja de Graphite en enlaces. Los enlaces van en Emerald soft.
- No usar colores de plan fuera de su tarjeta.
- No poner texto de cuerpo en color saturado.
- No usar sombras pastel ni píldoras en tarjetas (radio máximo 10px).
- No poner fotos de stock. Videos de fondo solo en el hero (excepción aprobada).
- No dejar placeholders del tipo "Título" o "Botón" en el resultado final.

## Imágenes y medios
- Gráficos abstractos y 3D, nunca fotos.
- Open Graph: 1200×630 px.
- Las capturas de panel (si aparecen) van dentro de un marco de 1px `#1c2622` con radio 10px y desvanecido en los bordes.

## Checklist antes de publicar
- [ ] Revisado en 390px y 1440px, sin scroll horizontal.
- [ ] Todos los botones de 44px o más.
- [ ] Ningún texto con color de plan fuera de su tarjeta.
- [ ] Pie restaurado con «PROFESSIONAL SERVERS V1.0 | BY @MAXPRO» exacto y estado de nodos real.
- [ ] Movimiento reducido probado.
- [ ] Precios y specs de planes iguales a los del dueño (datos fijos).
