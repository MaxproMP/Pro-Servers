# Cambios al Documento Legal Maestro (versión 1.1)

Texto para pasar al PDF "DOCUMENTO LEGAL MAESTRO Proservers.pdf". La web (`frontend/legal.html`) ya tiene estos mismos
cambios en la rama `feature/planes-creditos-bedrock`. El PDF no se modificó.

Cada cambio indica dónde va, el texto actual del PDF y el texto nuevo, listo para copiar.

---

## 1. Fecha de actualización (página 1)

**Texto actual:**

> Última actualización: [FECHA DE HOY]

**Texto nuevo:**

> Última actualización: 28 de noviembre de 2026

La web dice lo mismo ("Versión 1.1 · Última actualización: 28 de noviembre de 2026"). Si los cambios se publican otro
día, poné la fecha de publicación en los dos lugares.

En la portada y el pie, "Versión 1.0 (Ago. 2026)" pasa a "Versión 1.1 (Nov. 2026)".

---

## 2. §2.3 Pagos y "Zona de Hielo" (Suspensión): se agrega un punto

Va como tercer punto de la lista, después de "El servidor permanecerá inactivo pero intacto a la espera de la
regularización del pago."

**Texto nuevo:**

> • Mientras la cuenta esté en la Zona de Hielo no se pueden usar consultas de Mine AI, ni las del cupo mensual ni las
> extra compradas, tampoco desde las cuentas invitadas a sus servidores.

---

## 3. §2.6 Precios y Créditos: cláusula nueva

Va después de §2.5 (Exención de Responsabilidad por Software de Terceros), al final de la Parte 2.

**Texto nuevo:**

> **2.6. Precios y Créditos**
>
> • Los precios están sujetos a cambios. Se expresan en dólares estadounidenses (USD) y se cobran en pesos al tipo de
> cambio informado en el checkout. Los cambios de precio se avisan con anticipación por el panel de control o por
> correo electrónico.
>
> • Cada plan incluye un cupo mensual de consultas a Mine AI que se renueva cada mes desde la fecha de inicio de la
> suscripción. Las consultas del cupo que no se usan no se acumulan para el mes siguiente.
>
> • Se pueden comprar paquetes de consultas extra, que se usan cuando se termina el cupo del mes. **Los créditos extra
> vencen al finalizar el período del plan vigente, incluso si la cuenta se cancela. Los créditos mensuales del plan se
> renuevan cada mes.**
>
> • Si la suscripción se cancela o vence antes de terminar su período, los créditos extra vencen en esa misma fecha. Al
> cambiar de plan, los créditos extra vigentes se mantienen hasta el fin del período en curso y después vencen; el cupo
> mensual pasa a ser el del plan nuevo.
>
> • Cada consulta descuenta un crédito de la cuenta dueña del servidor, también cuando la hace un miembro invitado.
>
> • Si Mine AI no responde o falla al procesar la consulta, el crédito descontado se devuelve.

---

## 4. §3.2 Asistencia Técnica Automatizada ("Mine AI"): se reemplaza el párrafo

**Texto actual:**

> Al utilizar el botón "Analizar Log" de nuestra inteligencia artificial (Mine AI), el Cliente consiente que un fragmento
> de los registros recientes de su consola sea procesado de forma temporal y automatizada a través de la API de un
> proveedor externo (Groq / OpenAI / Anthropic) con el único fin de diagnosticar errores técnicos.

**Texto nuevo** (se quita OpenAI):

> Al utilizar el botón "Analizar registros" de nuestra inteligencia artificial (Mine AI), el Cliente consiente que un
> fragmento de los registros recientes de su consola sea procesado de forma temporal y automatizada a través de la API
> de un proveedor externo (Groq, o Anthropic (Claude) a través de Amazon Web Services (Bedrock)) con el único fin de
> diagnosticar errores técnicos. Cada consulta descuenta un crédito de la cuenta dueña del servidor.

El botón del panel se llama "Analizar registros", no "Analizar Log". Por eso el texto nuevo usa el nombre del panel.

---

## 5. Diferencias que no se pidieron cambiar

Estas diferencias entre el PDF y la web ya existían. No se tocaron. Quedan anotadas por si conviene alinearlas:

- **§2.1:** el PDF dice "encapsulada (contenedores Docker)". La web dice "automatizados y aislados entre sí", sin
  nombrar Docker.
- **§2.5:** el PDF menciona solo CurseForge. La web dice "CurseForge y Modrinth".
- **§3.1:** el PDF pide "fecha de nacimiento y país". La web lista nombre, apellido, usuario, correo y teléfono opcional.
