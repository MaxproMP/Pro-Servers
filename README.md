# ProServers · Automatización de servidores de juego en la nube

![Estado](https://img.shields.io/badge/Estado-v1.0%20en%20curso-success?style=for-the-badge)
![Auth](https://img.shields.io/badge/Auth-2FA%20%2B%20WebAuthn-8A2BE2?style=for-the-badge)
![Base de datos](https://img.shields.io/badge/DB-Azure%20SQL%203FN%20%2B%20MongoDB-0078D4?style=for-the-badge)
![Pruebas](https://img.shields.io/badge/Pest-76%20pruebas%20en%20verde-brightgreen?style=for-the-badge)

*Plataforma automatizada de despliegue, gestión y auditoría de servidores de Minecraft (Java y Bedrock).*

Sitio en producción: <https://www.professional-servers.com.ar>

---

## Estado actual

El proyecto está en la **v1.0**, dedicada al rediseño de la experiencia de cliente, la página principal y el panel de administración. La arquitectura es un monorepo híbrido (Laravel + Node.js) publicado bajo el dominio oficial con HTTPS.

| Área | Estado |
| :--- | :--- |
| Despliegue de servidores Java y Bedrock en tres pasos | Operativo |
| Inicio, detención y reinicio; consola en vivo; gestor de archivos | Operativo |
| Modpacks (CurseForge y Modrinth) e instalación por URL validada contra SSRF | Operativo |
| Autenticación: Firebase, 2FA (TOTP), Passkeys (WebAuthn), login social | Operativo |
| Facturación 3FN, reembolsos, facturas y tickets en PDF | Operativo |
| Mine AI (diagnóstico de logs con Groq) | Operativo, en producción |
| Landing nueva (`landing-v2`) como página principal | Publicada |
| Panel de administración con estilo glass, sidebar por roles, resumen y reportes CSV | Publicado |
| Panel de usuario con estilo glass | Publicado |
| Acceso compartido: permisos por persona | **Parcial** (ver más abajo) |

### Acceso compartido: qué existe y qué falta

- **Existe:** la pestaña Compartir del panel de usuario. El dueño agrega cuentas por usuario o correo, ve solo el `@username` de cada miembro, puede quitar el acceso con confirmación en dos pasos y apagar el uso compartido. Antes de agregar a alguien acepta una advertencia de responsabilidad.
- **Falta (backend):** hoy un miembro agregado tiene acceso de administración completo (consola, encendido, red y configuración; no puede eliminar, clonar ni sumar a otros). El servidor **no valida permisos por persona**, así que los 15 interruptores de permisos están deshabilitados y marcados como pendientes. Tampoco se guarda quién aceptó la advertencia ni cuándo.

---

## Arquitectura

| Capa | Tecnología | Responsabilidad |
| :--- | :--- | :--- |
| Cerebro (`core/`) | Laravel 13, PHP 8.4, Pest 5 | API, autenticación, planes, suscripciones, pagos, tickets, PDFs, proxy firmado hacia el demonio |
| Demonio (`backend/`) | Node.js 20, Express, Socket.io, Dockerode | Contenedores de Minecraft y túneles, límites de RAM y CPU por plan, archivos, consola en vivo, telemetría |
| Datos relacionales | Azure SQL (Microsoft SQL Server) | Usuarios, planes, suscripciones, servidores y pagos en 3FN |
| Datos NoSQL | MongoDB Atlas | Auditoría, eventos y telemetría |
| Identidad | Firebase Auth, TOTP, WebAuthn | Tokens verificados en Laravel y Node |
| Redes | Playit.gg | Túneles TCP y UDP por servidor |
| IA | Groq (Llama 3.3) | Mine AI: análisis de logs y diagnóstico |
| Discord | `proservers-bot/` | Alertas de estado, facturación y control remoto |
| Entrada | Nginx | Proxy HTTPS, cabeceras de seguridad, DNS dinámico anti-502, WebSockets |
| Frontend (`frontend/`) | HTML, CSS y JavaScript propios; Three.js en el panel admin | Landing, planes, crear, checkout, panel de usuario y panel admin |

Los servicios corren con Docker Compose (`proxy`, `frontend`, `laravel-api`, `backend`, `discord-bot`).

### Reglas de datos

- Jerarquía `usuarios → suscripciones → servidores`; un servidor pertenece a una suscripción, no a un usuario.
- `pagos` se vincula solo con `id_suscripcion` (3FN) y distingue pasarela de medio de pago.
- Borrado lógico en tablas financieras y `ON DELETE RESTRICT` hacia pagos para conservar el historial contable.
- Validaciones `CHECK` de dominio (memoria, CPU, almacenamiento, precios, montos y puertos).

### Seguridad

- Las APIs del demonio exigen token de Firebase y control de propiedad; la comunicación Laravel → Node usa un secreto interno firmado.
- WebSocket autenticado; instalación por URL con protección anti-SSRF.
- Las credenciales viven en archivos `.env` fuera del repositorio. Ver [SECURITY.md](SECURITY.md) para reportar vulnerabilidades.

### Calidad

- La suite Pest contiene 14 archivos de pruebas de funcionalidad. El último registro de ejecución (Fase 1) fue de **76 pruebas en verde**. No se volvió a ejecutar durante el rediseño de la v1.0.
- Las pruebas usan SQLite en memoria para no tocar la base de producción.

---

## Estructura del repositorio

```text
core/            Laravel (API, modelos, migraciones, pruebas Pest)
backend/         Demonio Node.js (contenedores, archivos, consola, telemetría)
proservers-bot/  Bot de Discord
frontend/        Sitio y paneles (nginx sirve esta carpeta)
  landing-v2/    Página principal (scroll con video)
  assets/        Estilos y scripts compartidos (glass, pie, movimiento)
nginx.conf       Proxy HTTPS y enrutamiento
docker-compose.yml
```

---

## Historia del proyecto

La historia completa, en orden, con las decisiones y sus motivos.

### v0.0 · Pre-alpha (2024): el proyecto de facultad
Nació en el primer año del terciario. La idea original era un proyecto físico con un compañero, pero no prosperó. Para salvar la nota hubo una fusión obligada con otro grupo. Las primeras pruebas de despliegue fueron un caos: se intentó orquestar en AWS con Jenkins y falló.

### v0.1 a v0.4 · Beta (2025 y 2026): el camino solo y la presentación
En segundo año de la carrera de Técnico Superior Analista de Sistemas, el autor dejó el grupo original y siguió por su cuenta. Llegó el día de presentar ante todos los profesores. **Decisión: usar Kubernetes** para levantar el primer servidor a las apuradas. El backend funcionó (el servidor de Minecraft prendió), pero la interfaz quedó rota por integrar sugerencias de último minuto: solo andaban la consola y el gestor de archivos, y el botón de encendido quedó trabado con el ícono 🚫.

### v0.5 a v0.8 · Beta: la plataforma
**Decisión: abandonar Kubernetes** por la complejidad y migrar a una integración directa con la API de Docker local. Nació el primer panel web real, con gestor de archivos estable, consola RCON y métricas.

### v0.9 · Beta: independencia
Reestructuración total y desarrollo propio, sin código de terceros. Se sumaron el modo CEO, la Zona de Hielo (suspensión inmediata de cuentas), Mine AI, el acceso compartido básico y la clonación de servidores.

### v0.9.5 · Beta: el punto de inflexión híbrido
**Decisión: separar responsabilidades.** Node.js no debía manejar a la vez la facturación y el control de contenedores. Se migró a un **monorepo** con Laravel y SQL Server como cerebro comercial, y Node.js quedó como demonio de infraestructura. Sobre esa base llegaron:

- **2FA y WebAuthn:** verificación en dos pasos con TOTP, Passkeys y login social (Google, GitHub, Microsoft), con sesión sincronizada entre Firebase y Laravel.
- Reembolsos y contabilidad en 3FN, integración con el bot de Discord y auditoría en MongoDB.

### v1.0 · En curso: panel admin, paneles glass y landing
- **Panel Admin:** núcleo 3D, telemetría real, directorio de cuentas, Recovery de 2FA y contraseña, facturas y tickets en PDF.
- **Rediseño con estilo glass** (octubre de 2026):
  - Panel admin con sidebar por secciones y roles, resumen ejecutivo, reportes CSV, filtros de auditoría y confirmación en dos pasos para acciones destructivas.
  - Panel de usuario con el mismo estilo, dirección del servidor basada solo en el túnel real, y la pestaña Compartir con control del dueño.
- **Landing con scroll de video** (`landing-v2`) publicada como página principal; la entrada anterior quedó archivada.
- **Limpieza de textos de infraestructura** en las páginas públicas (planes, crear, legal, landing y pie): el cliente compra un servidor de Minecraft y no necesita saber dónde se aloja.
- **Pie compartido** simplificado, con un único estado del servicio basado en el ping real.

---

## Roadmap

### Fase 1 · Núcleo de infraestructura (v0.1 a v0.8) ✅
- Arquitectura base de servidores y contenedores.
- Demonio Node.js de despliegue con variables inyectadas.
- Gestor de archivos y descarga de modpacks.
- Panel de usuario con consola RCON y métricas.

### Fase 2 · Control avanzado (v0.9)
- ✅ Panel Superadmin (CEO): hardware, ingresos y acceso a servidores.
- ✅ Soporte en vivo por WebSocket y roles de staff.
- ✅ Zona de Hielo: suspensión inmediata de cuentas morosas o baneadas.
- ✅ Mine AI: diagnóstico de logs.
- ✅ Ecosistema de mods: búsqueda e instalación de CurseForge y Modrinth.
- ✅ Clonación de servidores.
- 🟡 **Acceso compartido: parcial.** La interfaz existe; la validación de permisos por persona en el backend está pendiente.

### Fase 3 · Punto de inflexión híbrido (v0.9.5) ✅
- Monorepo, dominio con HTTPS, demonio enfocado en infraestructura y persistencia de volúmenes.
- Seguridad de infraestructura (Firebase, propiedad, Socket.io autenticado, anti-SSRF, secreto interno).
- CurseForge, Modrinth y Mine AI con proxies seguros.
- Panel Admin, modelado 3FN, auditoría en MongoDB, 2FA, WebAuthn, login social, reembolsos y bot de Discord.
- Catálogo en vivo (`planes.html`) con descuentos por ciclo y prueba de 15 días.

### Fase 4 · Rediseño de interfaz, experiencia y marca (v1.0, en curso)

| Ítem | Estado |
| :--- | :--- |
| Creación de un nuevo logo corporativo | ❌ Descartado (no se hará) |
| Rediseño del panel de usuario | 🔄 En progreso: estilo glass listo y pestaña Compartir con control del dueño; falta la validación de permisos en el backend |
| Evolución de Mine AI | ✅ Completado (en producción) |
| Inmersión de la página principal | ✅ Completado (`landing-v2` publicada como raíz) |
| Reestructuración del checkout | ❓ Pendiente de confirmar |
| Retiro del legado `users` y rotación de secretos | ❓ Pendiente de confirmar |
| Auditoría pre-lanzamiento y pruebas E2E | ❓ Pendiente de confirmar |
| Estrategia de Google Ads, SEO y redes sociales | ⏳ Pendiente |
| Lanzamiento comercial de la v1.0 | ⏳ Pendiente |

### Pendientes de backend identificados en el rediseño

- Permisos por persona en servidores compartidos (validación por acción, respuesta 403 y registro de cambios).
- Estado persistente de "compartir acceso" por servidor y registro de la aceptación de responsabilidad.
- Aprobaciones pendientes e historial de decisiones (panel de dirección).
- Notificaciones (nodo caído, cobro fallido, ticket sin respuesta), sesiones activas y estado de 2FA por staff.
- Backups, plantillas de respuesta de soporte, historial de cambios de precios y filtros de auditoría en el servidor.
- El endpoint que informa la dirección del servidor aún conserva una IP por defecto escrita en el código; el panel ya no la usa.

---

Desarrollado por Máximo Rodas en Misiones, Argentina.
