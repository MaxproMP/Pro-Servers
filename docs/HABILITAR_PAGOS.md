# Habilitar medios de pago: transferencias y Ualá Bis

Guía para cargar a mano los datos de cobro en `core/.env` de producción y encender cada medio. Ningún valor real va
en el repo, en tickets ni en chats: se cargan solo en `core/.env` del servidor.

Mercado Pago (con tarjetas dentro de su checkout) es el único medio activo. Google Pay no existe en el sistema.

## 0. Qué ve el cliente en cada medio

| Medio | Qué ve el cliente | Cómo se acredita | Comisión |
|---|---|---|---|
| Tarjeta / Mercado Pago | Lo llevamos al checkout de Mercado Pago (tarjetas, dinero en cuenta, efectivo). | Solo: webhook de MP, el plan se activa y vuelve al panel. | Pendiente de confirmar en la cuenta de MP de Máximo. |
| **Transferencia con Mercado Pago** | "Pagá con tu saldo de Mercado Pago, o transferí desde tu banco a tu cuenta de Mercado Pago". Lo llevamos al mismo checkout de MP; no se excluye ningún medio (`account_money` incluido). | Solo, igual que Mercado Pago: es la misma preferencia y el mismo webhook. | Pendiente de confirmar en la cuenta de MP de Máximo (la de pagos con dinero en cuenta). |
| **Transferencia bancaria** (CBU/alias) | Alias, CBU, titular, monto exacto en pesos, una referencia única para el concepto y el vencimiento. Aviso: "La transferencia se confirma a mano, puede demorar en acreditarse". | **A mano**: el staff la confirma en el Panel Admin (sección 4). Al confirmar, el plan se activa y la página del cliente lo lleva al panel. | Pendiente de confirmar con el banco de la cuenta que recibe (normalmente sin costo entre cuentas en pesos). |
| Ualá Bis | Lo llevamos al link de cobro de Ualá. | Solo: aviso de Ualá, que el sistema verifica reconsultando la orden. | Pendiente de confirmar en la cuenta de Ualá Bis de Máximo. |

Mercado Pago no avisa las transferencias que entran directo a un alias o CVU (no hay webhook para eso), por eso la
transferencia bancaria se confirma a mano y la "Transferencia con Mercado Pago" pasa por su checkout.

## 1. Variables de `core/.env`

### Generales y Mercado Pago

| Variable | Qué es | Dónde se obtiene |
|---|---|---|
| `PAGOS_ACTIVOS` | Interruptor general. `false`: ningún medio cobra (503) y todos muestran "Próximamente". | Lo decide el dueño. |
| `MP_MODO` | `prueba` (exige token `TEST-`) o `productivas` (exige `APP_USR-`). | Lo decide el dueño. |
| `MP_ACCESS_TOKEN` | Token privado de la aplicación de Mercado Pago. | Mercado Pago Developers → Tus integraciones → la aplicación → Credenciales (de prueba o de producción, según `MP_MODO`). |
| `MP_PUBLIC_KEY` | Clave pública de la misma aplicación. | Mismo lugar. |
| `MP_WEBHOOK_SECRET` | Clave secreta para verificar la firma de los webhooks. | La aplicación → Webhooks. El webhook apunta a `https://www.professional-servers.com.ar/api/webhooks/mercadopago`. |
| `MP_TASA_ARS` | Pesos por dólar que se cobran. Sin tasa, nada cobra. | La define el dueño. |
| `MP_TRANSFERENCIA_HABILITADA` | Medio "Transferencia con Mercado Pago". `false`: "Próximamente". `true` con las credenciales de MP: activo. `true` sin credenciales: no se muestra. No lleva datos propios. | Lo decide el dueño (sección 2). |

### Transferencia bancaria

| Variable | Qué es | Dónde se obtiene |
|---|---|---|
| `TRANSFERENCIA_HABILITADA` | `false`: "Próximamente". `true` con alias, CBU y titular: activo. `true` con alguno vacío: no se muestra. | Lo decide el dueño (sección 2). |
| `TRANSFERENCIA_ALIAS` | Alias de la cuenta que recibe el dinero. | Home banking o app del banco → datos de la cuenta (CBU y alias). |
| `TRANSFERENCIA_CBU` | CBU o CVU de 22 dígitos de esa cuenta. | Mismo lugar. |
| `TRANSFERENCIA_TITULAR` | Nombre del titular como lo muestra el banco al transferir. | Mismo lugar. |
| `TRANSFERENCIA_VENCE_HORAS` | Horas que tiene el cliente para transferir (por defecto 72). Después, `pagos:vencer-transferencias` lo marca vencido. | Lo decide el dueño. |

### Ualá Bis

| Variable | Qué es | Dónde se obtiene |
|---|---|---|
| `UALA_HABILITADO` | `false`: "Próximamente". `true` con las tres credenciales y un modo válido: activo. `true` con alguna vacía: no se muestra. | Lo decide el dueño (sección 2). |
| `UALA_MODO` | `prueba` (ambiente stage, sin dinero real) o `productivas`. | Lo decide el dueño. |
| `UALA_USERNAME` | Usuario de la API de Cobros Online. | App Ualá Bis → Cobros online → integraciones / API. Las credenciales de stage y de producción son distintas. |
| `UALA_CLIENT_ID` | Client ID de la API. | Mismo lugar. |
| `UALA_CLIENT_SECRET_ID` | Client secret de la API. Es secreto. | Mismo lugar. |

Ualá no firma sus webhooks: al recibir un aviso, el sistema vuelve a consultar la orden con estas credenciales antes de
activar nada. No hay variable de secreto de webhook.

### Aplicar un cambio en `core/.env`

Los contenedores leen `core/.env` al crearse. Después de cada cambio:

```bash
cd ~/Proservers && docker compose up -d --force-recreate --no-build laravel-api scheduler
```

Se verifica con `GET /api/checkout/pasarelas` (campo `estados`): cada medio dice `activo`, `proximamente` u `oculto`.

## 2. Orden de habilitación

Un paso por vez. Si algo falla, volver a `PAGOS_ACTIVOS=false` y recrear: corta todos los cobros sin tocar código.

1. **Con `PAGOS_ACTIVOS=false`**, cargar las variables del medio con su flag en `false`. Recrear y comprobar que
   `estados` sigue igual (todo `proximamente`).
2. **Compra de prueba en sandbox**: la prueba real se hace siempre en sandbox, nunca con dinero real. Con
   `MP_MODO=prueba` (o `UALA_MODO=prueba`) y credenciales de prueba, encender `PAGOS_ACTIVOS` y el flag del medio
   **en el entorno de prueba de pagos**, no en producción con clientes. Comprar el plan más barato y comprobar que
   la suscripción pasa a `activa` y llega el comprobante. Para "Transferencia con Mercado Pago", pagar con el saldo
   de un usuario comprador de prueba y confirmar que el webhook llega con `payment_type_id` `account_money` y el
   comprobante dice medio "saldo".
3. **Reembolso de prueba**: desde el Panel Admin → Contabilidad → Reembolsar ese pago. El sistema da de baja la
   suscripción y registra la auditoría. La devolución del dinero se hace en la consola del medio (o con una
   transferencia de vuelta, en el caso de transferencia).
4. **Recién después**, en producción: credenciales productivas, `PAGOS_ACTIVOS=true` y encender un medio por vez
   (`MP_TRANSFERENCIA_HABILITADA=true`, `TRANSFERENCIA_HABILITADA=true` o `UALA_HABILITADO=true`), recreando
   después de cada cambio. Comprobar `estados`.

## 3. Si Ualá devuelve error al crear el cobro

Qué ve el cliente: "La pasarela no respondió. Probá de nuevo en unos minutos." (502), o "Ualá Bis no acepta este
monto" (422, monto fuera de 100 a 9.999.999 pesos). En el 502 el pedido no queda colgado: el pago pasa a `fallido`
y la suscripción a `cancelada`, así que el cliente puede reintentar o elegir otro medio.

1. Buscar en el log de Laravel `Ualá: no se pudo crear la orden`: trae el id del pago y el error de la API.
2. Causas típicas:
   - Credenciales de un ambiente con el `UALA_MODO` del otro.
   - Credencial mal copiada (espacios o saltos de línea).
   - Ualá caído.
3. Si se cambió solo `UALA_CLIENT_SECRET_ID`, el token anterior sigue en caché hasta 24 horas. Para descartarlo,
   recrear y limpiar la caché de Laravel (`php artisan cache:clear` dentro de `laravel-api`).
4. Si el error sigue, apagar el medio (`UALA_HABILITADO=false` y recrear). Vuelve a "Próximamente" y los demás medios
   siguen funcionando.

## 4. Si una transferencia no se confirma

- **Quién la confirma**: el staff, a mano. No hay aviso automático del banco. Al ver el ingreso en la cuenta con la
  referencia en el concepto, Panel Admin → Contabilidad → Confirmar el pago (medio `transferencia`). Eso activa el
  plan igual que un webhook. Nadie puede confirmar un pago de su propia cuenta.
- **Si no llega el dinero**: el pedido vence a las `TRANSFERENCIA_VENCE_HORAS`. `pagos:vencer-transferencias` (cada
  hora, en el `scheduler`) lo marca `vencido` y cancela la suscripción pendiente. No hay que hacer nada.
- **Si el dinero llegó después del vencimiento**: confirmar marcando "acreditar aunque esté vencido". Sin esa marca
  el sistema responde 409.
- **Si llegó un monto distinto o sin referencia**: no confirmar. Pedir al cliente el comprobante por el ticket y
  devolver la diferencia, o el total, por transferencia desde el banco.
- **Si se confirmó por error**: Panel Admin → Contabilidad → Reembolsar ese pago. Da de baja la suscripción y deja la
  auditoría. Si el dinero había entrado, devolverlo por transferencia desde el banco.
