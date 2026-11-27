<div align="center">

# 🚀 ProServers | Cloud & Game Hosting Automation

![Status](https://img.shields.io/badge/Status-v1.0%20en%20curso-success?style=for-the-badge)
![Auth](https://img.shields.io/badge/Auth-2FA%20%2B%20WebAuthn-8A2BE2?style=for-the-badge)
![Database](https://img.shields.io/badge/DB-SQL%20Server%203FN%20%2B%20MongoDB-0078D4?style=for-the-badge)
![Testing](https://img.shields.io/badge/Pest-76%20pruebas%20en%20verde-brightgreen?style=for-the-badge)
![UI](https://img.shields.io/badge/UI-Obsidian%20Cyber--Ops-black?style=for-the-badge)

*Plataforma automatizada de despliegue, gestión y auditoría de servidores de Minecraft (Java y Bedrock).*

Sitio en producción: [https://www.professional-servers.com.ar](https://www.professional-servers.com.ar)

</div>

---

## 📌 Estado Actual del Proyecto (v1.0)

El proyecto se encuentra en la **v1.0**, dedicada íntegramente al rediseño de la experiencia de cliente, la página principal y el panel de administración bajo la estética **"Obsidian Cyber-Ops"** (Glassmorphism oscuro + temática dinámica). La arquitectura opera sobre un monorepo híbrido (Laravel + Node.js) publicado bajo el dominio oficial con HTTPS.

### Puntos clave de la versión actual

- **Landing Page Inmersiva (`landing-v2`):** nueva página principal en producción, con scroll interactivo, paisaje dinámico de Minecraft y consola simulada mostrando el proceso real de aprovisionamiento.
- **Planes Comerciales:** integración completa de tiers (Redstone $6, Oro $15, Netherite $45) con especificaciones cerradas y conectadas al backend.
- **Centro de Comando Admin:** rediseño total del panel administrativo con telemetría en tiempo real: motor de contenedores, SQL Server 3FN, MongoDB, "Demonio de nodos" (latencia en ms), MRR, Zona de Hielo y Resumen Ejecutivo.
- **Paneles de Usuario Glassmorphic:** despliegue de servidores en 3 pasos, integración in-panel de CurseForge/Modrinth, y Mine AI (Llama 3.3) operando en producción para diagnóstico de logs.

### Estado de Acceso Compartido (Work in Progress)

- **Frontend (listo):** pestaña "Compartir" operativa con advertencias de responsabilidad y eliminación en dos pasos.
- **Backend (pendiente):** falta la validación de permisos por persona; actualmente los invitados tienen acceso de administración completo (excepto eliminar y clonar).

---

## 🛠️ Arquitectura Tecnológica (Monorepo v1.0)

El sistema está diseñado bajo una arquitectura de microservicios robusta y separada por dominios de responsabilidad:

- 🧠 **El Cerebro (API Core):** Laravel (PHP 8.4) + Pest 5. Se encarga del enrutamiento de la API, autenticación, modelos de negocio, integraciones externas (Groq, CurseForge), pagos, emisión de PDFs y proxy firmado hacia el demonio.
- ⚙️ **El Demonio (Infraestructura):** Node.js 20 & Express + Dockerode. Un microservicio aislado que tiene el control absoluto de los contenedores Minecraft, túneles, aplicación de límites de RAM/CPU por plan, I/O de archivos y telemetría de red.
- 🔒 **Seguridad y Datos:**
  - **Microsoft SQL Server (Azure SQL):** base de datos relacional estricta 3FN para la jerarquía clientes → suscripciones → servidores y facturación (con Soft Deletes y `ON DELETE RESTRICT`).
  - **MongoDB Atlas:** almacenamiento rápido para logs, auditorías y eventos.
  - **Firebase Auth / TOTP / WebAuthn:** identidad verificada con verificación en dos pasos, Passkeys biométricas y login social federado.
- 🌐 **Redes y Conectividad:** Nginx (proxy HTTPS y DNS anti-502) + Playit.gg (túneles TCP/UDP dinámicos).
- 🤖 **Inteligencia Artificial:** Groq API integrada nativamente para "Mine AI" (análisis de logs).
- 💬 **Pro Server Bot (Discord):** alertas de estado y facturación vinculadas directamente a la comunidad.
- 🎨 **Frontend (Obsidian Cyber-Ops):** vistas web (HTML/CSS/JS nativo + Three.js) renderizadas por Nginx, con diseño Glassmorphic oscuro, interfaz por roles y un motor de movimiento de 4 patrones.

---

## 📜 Historia y Evolución (El Origen y el 🚫 de Copilot)

El nacimiento de ProServers no fue corporativo, sino el resultado de iteraciones, fracasos y maduración técnica cursando la carrera de Técnico Superior Analista en Sistemas en el ISAM (Leandro N. Alem, Misiones).

- **v0.0 Pre-Alpha (2024) - "El proyecto que casi no fue":** Empezó en primer año como un proyecto físico con un compañero que no prosperó. Para salvar la nota, hubo que fusionarse de apuro con otro grupo. Las primeras pruebas intentando orquestar la infraestructura en AWS con Jenkins terminaron en un colapso total.
- **v0.1 a v0.4 Beta (2025/2026) - "El salto en solitario y el pánico en vivo":** En segundo año para la materia Práctica Profesional Laboratorio II, tomé la decisión de separar caminos y seguir el desarrollo completamente solo. Llegó el día de la defensa final ante todo el cuerpo docente. Para levantar el servidor a tiempo, metí Kubernetes. El backend funcionó (el server de Minecraft prendió en plena presentación), pero la interfaz web colapsó por culpa de unas sugerencias de GitHub Copilot que acepté a último minuto. Literalmente, el botón de encendido quedó trabado con el ícono 🚫 frente a todos los profesores. Solo andaban la consola y los archivos.
- **v0.5 a v0.8 Beta - "El abandono de K8s y el nacimiento de la Plataforma":** Descarté Kubernetes por su complejidad innecesaria para este caso de uso y armé una integración pura y directa con la API de Docker local. Acá nació el primer panel web estable y funcional, con consola RCON y métricas reales.
- **v0.9 Beta - "La Independencia Absoluta":** Desarrollo 100% propio sin depender de código ajeno. Introduje el Modo CEO para administración global, la implacable "Zona de Hielo" para cuentas morosas, el primer prototipo de Mine AI y el sistema de clonación de nodos.
- **v0.9.5 Beta - "El Punto de Inflexión Híbrido":** Me di cuenta de que Node.js no debía manejar la infraestructura de bajo nivel y la plata de los clientes al mismo tiempo. Se dividió el sistema: Laravel y SQL Server pasaron a ser el "Cerebro" comercial y de seguridad (2FA, Passkeys, 3FN, reembolsos), dejando a Node.js aislado como el "Demonio" dedicado exclusivamente a Docker y el disco.
- **v1.0 Oficial (Actual) - "Obsidian Cyber-Ops":** La madurez visual y técnica. Se implementó el motor de movimiento, la landing inmersiva y el Panel Admin en 3D, transformando un proyecto que empezó a los golpes en la facultad en un SaaS comercial real y sólido.

---

## 🗺️ Roadmap de Desarrollo

### FASE 1: Core de Infraestructura (v0.1 - v0.8) ✅

- [x] Arquitectura base de nodos, contenedores Docker y Demonio Node.js.
- [x] Gestor de archivos integrado, consola RCON y descarga de modpacks masivos.

### FASE 2: Control Avanzado (v0.9) ✅

- [x] Panel Superadmin (CEO), WebSockets en vivo y Zona de Hielo (suspensión).
- [x] Mine AI (diagnóstico de logs) e instalación in-panel de CurseForge/Modrinth.
- [x] Clonación de servidores automática.
- [ ] **Acceso compartido: parcial.** La interfaz visual está terminada; la validación de permisos en el backend está pendiente.

### FASE 3: El Punto de Inflexión Híbrido (v0.9.5) ✅

- [x] Monorepo (Laravel + Node.js), proxy HTTPS (`professional-servers.com.ar`).
- [x] Seguridad de infraestructura: Firebase, Socket.io autenticado, anti-SSRF y proxy de secretos interno.
- [x] Modelado SQL 3FN sin seeders, auditoría MongoDB, 2FA, WebAuthn y login OAuth.
- [x] Sistema de reembolsos y sincronización anti-bucles de sesión.
- [x] Catálogo interactivo (`planes.html`) con escalado de hardware y descuentos por ciclo.
- [x] Suite Pest validada (76 pruebas en verde - Fase 1).

### FASE 4: Rediseño de Interfaz, Experiencia y Marca (v1.0 - En curso) 🚀

- [x] **Evolución de Mine AI:** Completado (en producción).
- [x] **Inmersión de la Página Principal (`index.html`):** Completado (landing con video scroll publicada).
- [x] **Limpieza de textos técnicos y legales (Footer):** Completado.
- [x] **Creación de un nuevo logo corporativo:** Descartado (se mantiene el original).
- [x] **Rediseño del Panel de Usuario:** En progreso (estilo glass listo, falta backend de permisos compartidos).
- [x] **Reestructuración del checkout y planes:** Pendiente de confirmar.
- [x] **Retiro del legado `users` y rotación de secretos:** Pendiente de confirmar.
- [x] **Auditoría pre-lanzamiento y pruebas E2E:** Pendiente de confirmar.
- [x] **Estrategia de ads, SEO y redes sociales:** Pendiente.
- [x] Lanzamiento comercial definitivo v1.0.

### Pendientes técnicos identificados

- [x] Validación de permisos por persona en el backend del acceso compartido y registro de la advertencia de responsabilidad.
- [x] Alertas de aprobaciones (dirección) y notificaciones de fallos de nodo/pagos.
- [x] Limpieza de la IP quemada por defecto en el endpoint de dirección del servidor (el panel actual ya lee el túnel real).

---

<p align="center">Desarrollado con 💻, noches sin dormir y mucho café por Máximo Joaquín Rodas en Misiones, Argentina.</p>