# Task008 — Bloque 01: revisión del diseño de coordinación checkout ↔ reserva

> **Estado:** propuesta de diseño v15 (cierre documental de la fase de diseño), pendiente de aprobación explícita antes de implementar.
> **No implementada.** No modifica código, esquema, dependencias ni datos. Esta revisión documental no ejecuta pruebas, operaciones de base de datos, commits ni despliegues. Las sondas SQL de T1–T4a y la sonda experimental T4b se ejecutaron en fases separadas y se clasifican en este documento como evidencia experimental del diseño, no como pruebas de integración de la aplicación.
> **Sustituye** a la v14 e incorpora las correcciones documentales v4.1 aprobadas: reserva inicial recibida después de `E`, semántica de `ALREADY_RELEASED` y estado persistido, `deadlineMismatch` y validación del fingerprint original, carrera entre POST y retry HTTP con respuesta canónica persistida, delimitación de B51 y fila §1.8 de idempotencia. Conserva la arquitectura, las decisiones ya aprobadas B46, B47-B, B47-B-1, B50-A y B51, y las resoluciones B22–B45 y B48–B50.
> **Alcance:** coordinación entre Orders e Inventory en el inicio del checkout. Sin Payments, reembolsos, tokens ni notificaciones. El bloque 01 **no habilita checkout real** (B47-B).

---

## 0. Resumen

**v15 (esta revisión documental).** Incorpora las correcciones aprobadas de v4.1 sin reabrir decisiones ni cambiar la arquitectura:

1. **Reserva inicial recibida después de `E`.** Una evidencia `RESERVED` con líneas `ACTIVE` solo puede escribir `Active` si el `decision_time` post-lock de Orders cumple `decision_time < expiresAt`. Si `decision_time >= expiresAt`, Orders no escribe `Active`: consulta obligatoriamente `GetReservationRequest(R, expiresAt)` con la misma `reservationRequestId`; si todas las líneas siguen `ACTIVE`, pasa a cierre/liberación con la misma `R` y sin crear reservas nuevas; si ya están cerradas, aplica la validación E-B completa; si el resultado es incompleto o desconocido, permanece no terminal en `UNKNOWN` y lo recupera el worker.
2. **`ALREADY_RELEASED` y estado real de las reservas.** Se separan la operación solicitada, el resultado (`RELEASED`/`ALREADY_RELEASED`), el origen real del cierre, el estado persistido de cada línea y el motivo original. La compatibilidad se determina por estado persistido y motivo original: `expired` exige líneas `EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity` exigen líneas `RELEASED`. Una llamada `Release` con resultado `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración.
3. **`deadlineMismatch` y fingerprint original.** El fingerprint `F_R` es inmutable y se calcula con los parámetros originales de `R`. Orders valida `response.fingerprint == expectedFingerprint` y `storedExpiresAt == E`; nunca recalcula `F_R` sustituyendo el deadline original por `storedExpiresAt` ni por el `expiresAt` de la llamada `Release`. `deadlineMismatch` es un campo independiente de `Release` que compara el `expiresAt` enviado en la llamada con `storedExpiresAt`. Con `storedExpiresAt == E`, `deadlineMismatch=true` implica necesariamente que el caller envió un deadline distinto de `E`: es una anomalía de parámetros del caller, no un cambio legítimo del deadline. Se definen los campos obligatorios de cada operación, las combinaciones válidas de integridad y las que producen `UNKNOWN`/incidencia. `Get` y el replay de `ReserveStockBatch` no devuelven `deadlineMismatch`.
4. **Carrera entre POST original y retry HTTP.** El replay de respuestas persistidas es literal. Si la respuesta aún está `NULL` tras el commit del intento, se aplica el protocolo de primera respuesta canónica desde el estado autoritativo y una actualización condicional atómica. Cualquier proceso que intente completar o enviar la respuesta debe devolver la respuesta canónica persistida; si pierde la actualización condicional, relee la fila y devuelve el `response_status`/`response_body` persistidos con `Idempotent-Replayed: true`, nunca su resultado local alternativo. La transición del intento es independiente de la persistencia de la respuesta y el worker nunca escribe idempotencia.
5. **Delimitación B51.** Se separan la semántica aprobada, las pruebas con muestras simuladas, el evaluador/consulta read-only runtime y la infraestructura externa de muestras/deduplicación/alertas. El evaluador/consulta runtime y la infraestructura externa no son imprescindibles para Block 01 y quedan fuera de su implementación (F0–F6); F5 se limita a worker/recuperación y F6 conserva las pruebas de invariantes runtime que Block 01 sí posee y las pruebas semánticas test-side con muestras simuladas.
6. **Fila §1.8 completa.** Se sustituye la fila de idempotencia «Misma clave, mismo contenido» por el texto completo con replay literal, protocolo de primera respuesta canónica y resolución de la carrera de escritura.

Se corrige además la clasificación explícita de `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`: terminal `Failed(incident) + Released` con `reason=incident`, salvo `closingReason=cancelled` que conserva la precedencia B44 (`Cancelled + Released`); Orders conserva `reservationState=Released`, `reservation_release_reason=expired` y auditoría del sweep, nunca lo clasifica como `Expired` normal ni afirma que `Release` cerró el hold.

El plan de Block 01 incluye la captura del snapshot comercial del pedido y la copia/validación del intento (B47-B-1), sin habilitar checkout real ni montar rutas públicas `POST/GET /orders/{orderId}/checkout` ni añadir tokens, feature flags o rutas públicas de recuperación; B7 sigue abierto y el reemplazo de líneas §8.2 sigue propuesto y fuera de Block 01.

**v14 (base de esta revisión).** Corrige la semántica temporal de `Expired` sin cambiar la arquitectura de la v13:

1. **B42 — guarda atómica con `decision_time` post-lock.** La transición a `Expired` abre transacción, adquiere el lock exclusivo de la fila del intento (`SELECT ... FOR UPDATE`), mantiene el lock, lee `SELECT UTC_TIMESTAMP(6)` en una sentencia **independiente y posterior** al lock y usa ese instante como `decision_time`. El `UPDATE` que escribe el terminal conserva `reservation_deadline <= :decision_time` junto con las guardas de tuple y lease. No se usa `UTC_TIMESTAMP()` dentro del `UPDATE` para decidir el deadline ni se calcula `decision_time` antes de esperar el lock.
2. **B49 — semántica temporal por contexto.** `UTC_TIMESTAMP()` sigue fijándose al inicio de la sentencia. En Inventory (P) la comprobación sigue siendo una sentencia posterior a los locks. En Orders, la sentencia que puede esperar es el `SELECT ... FOR UPDATE`; el reloj se lee después, en otra sentencia, y el `UPDATE` ya no espera la fila porque la mantiene bloqueada. Así desaparece la limitación de «inicio de sentencia» para la guarda de `Expired`.
3. **T4b — expectativas corregidas y ejecutadas experimentalmente.** Si la transición espera el lock más allá de `E`, la **primera** transición posterior al lock debe detectar el deadline y escribir `Expired` (1 fila), tanto desde `AwaitingPayment + Pending` como desde `Releasing + ReleasePending`. Se añaden controles negativos: si el status, el lease, `reservation_state` o `closing_reason` ya no coinciden, el `UPDATE` afecta 0 filas y no hay terminal. Los 7 escenarios (2 positivos + 5 controles negativos) se ejecutaron en la batería experimental v15.2 sobre MySQL 8.0.32/InnoDB con conexiones independientes y bloqueos reales; los 7 métodos de T4b superaron (batería completa 17/17). Se documentan los isolation witnesses: demuestran semántica efectiva del servidor para READ COMMITTED y REPEATABLE READ en sesiones independientes, pero **no** demuestran el aislamiento efectivo de las conexiones actoras. Los cinco controles negativos N1–N5 no producen expiración indebida. Esta ejecución **no** declara aprobado el Bloque 01 ni Task008; los resultados son evidencia experimental del diseño.
4. **Sin cambios en B37, B38, B41, B48, B50-A, B51 ni en el alcance de T1–T4a.** La autoridad del reloj de Orders, la ausencia estable, el orden de `t0`, el riesgo de failover y las alertas conservan su significado. T4a sigue acreditando experimentalmente la comprobación de P después de los locks y no se modifica.
5. **Matrices actualizadas.** Se actualizan decisión, riesgos, invariantes, pruebas y trazabilidad para reflejar el protocolo post-lock y las nuevas expectativas de T4b.

**Clasificación de evidencia de esta revisión.** No se mezclan tres categorías distintas:

- **Prueba diseñada, no ejecutada:** existe protocolo y aserciones, pero no resultados. T1–T4b ya no pertenecen a esta categoría tras la batería experimental v15.2.
- **Sonda SQL ejecutada:** se probó MySQL/InnoDB con conexiones independientes, bloqueos y esperas reales y tablas `probe_*`, mediante SQL directo. Es el caso de **T1–T4a**. Acredita el comportamiento experimental del protocolo de diseño, pero **no** acredita la aplicación, sus adaptadores, el mapeo de errores a `UNKNOWN` ni los criterios de aceptación funcionales.
- **Prueba de integración de aplicación:** se valida el comportamiento a través de los componentes reales. **No existe todavía** para este bloque.

**Evidencia experimental de T1–T4b (fase separada).** Se ejecutó la batería v15.2 con 17 métodos sobre MySQL 8.0.32/InnoDB, conexiones independientes, bloqueos y esperas reales y tablas `probe_*` mediante SQL directo. 17/17 PASS, 470 assertions, 0 failures. Acreditan el comportamiento experimental del protocolo de diseño (lectura bloqueante, ausencia estable, timeout real y comprobación tras el lock, identidad de bloqueadores por transacción, decisión temporal post-lock, controles negativos). **No** acreditan la aplicación, sus adaptadores, el mapeo de errores a `UNKNOWN` ni los criterios de aceptación funcionales. T4b consta como **EJECUTADA** (evidencia experimental); T1–T4a constan como sondas SQL ejecutadas. Ninguna de estas categorías aprueba el Bloque 01 ni cierra Task008.

Las referencias históricas de las bases v8–v13 a «T1–T4 NO EJECUTADAS» describen el estado de esas versiones, no el de la v14. T1–T4a constan como sondas SQL ejecutadas y T4b consta como **EJECUTADA** (evidencia experimental); ninguna de las dos categorías aprueba el Bloque 01.

**Base de la v13, sin cambios de arquitectura.** Resuelve la frontera del snapshot comercial sin cambiar la arquitectura de la v12:

1. **B47-B-1 — opción 1 aprobada.** Orders captura el snapshot comercial al crear el pedido y en cada reemplazo explícito de líneas; el intento copia líneas, precios, moneda, totales y `lineRevision` sin leer `product_prices` ni repreciar. La copia se valida antes del `COMMIT`; si falta o no cuadra, se aborta antes de llamar a Inventory. Hay una sola fuente de captura y la copia del intento es un registro derivado e inmutable.
2. **Contradicciones documentales corregidas.** FR-16 se alinea con attempt-first y con la copia; FR-17 y AC-32 se precisan; `architecture.md`, ADR 006, `guest-checkout-and-payments.md` y `domain-model.md` distinguen captura de copia; se añade AC-40.
3. **Riesgos conservados como pendientes.** Se acepta que un pedido pueda conservar un precio anterior si se encadenan intentos; no se introduce edad máxima ni revalidación automática. Los pedidos antiguos sin snapshot no son checkoutables y su recuperación (reemplazo explícito o pedido nuevo) queda para Block 02; el backfill automático sigue prohibido.
4. **Sin cambios en B46, B50-A, B51 ni T1–T4.** B46 sigue aprobada pero no implementada; en v13 T1–T4 seguían **NO EJECUTADAS**; la plataforma de muestras/deduplicación de alertas sigue pendiente. Los drills de failover/reloj siguen siendo operativos.
5. **Matrices actualizadas.** Se actualizan decisión, riesgos, invariantes, pruebas y trazabilidad para reflejar B47-B-1 y sus criterios de aceptación.

**Base de la v12, sin cambios de arquitectura:**

1. **B50-A — failover como riesgo residual operativo.** Se acepta el failover como supuesto operativo, **sin fencing, generación de primaria, epoch ni clock ID**. No es una garantía técnica. Se documentan los supuestos (primaria única, promoción con la anterior fenced, replicación que preserva reservas, UTC con NTP/slew, detección externa, invalidación de evidencias pendientes), los escenarios (failover antes de la evidencia, después de la evidencia y antes del terminal, anomalía de reloj antes/después) y R42. Las pruebas de failover y salto de reloj se reclasifican como **drills operativos**, no como pruebas de una garantía inexistente.
2. **B46 — `reason` en `inventory.stock_released` v1 (aprobado).** Campo opcional en el esquema v1, **obligatorio en todo evento nuevo**, con valor `effectiveReleaseReason`; la ausencia en eventos históricos significa «desconocido» y no se infiere. `release_reason` se persiste antes de construir y publicar el evento. No se crea un evento de expiración separado. Se detallan los cambios en `ReservationReleasedDomainEvent`, `toPrimitives()`, `fromPrimitives()`, mapper, contrato, consumidor, migración y pruebas.
3. **B47-B — checkout deshabilitado hasta el bloque 02 (aprobado).** El bloque 01 no habilita checkout real ni permite intentos comerciales utilizables sin snapshot. El bloque 02 garantiza el snapshot comercial completo en la creación inicial del intento —copiado del snapshot del pedido y validado antes del `COMMIT`—, con líneas/producto, cantidad, precio unitario, moneda y totales de línea/pedido. Prohibido el backfill con precios actuales. Se documentan la dependencia, el criterio de habilitación y el punto de control; no se inventa un feature flag. La v13 resuelve B47-B-1 con la opción 1.
4. **Alertas de estancamiento (aprobado).** Se separan tres señales: `stale` (ausencia de progreso entre observaciones sucesivas), `warning` (`reservation_deadline + 5 min`) y `critical` (`reservation_deadline + 15 min`). `warning` y `critical` son independientes de `updated_at` y de `stale`; no terminalizan, no liberan reservas y no sustituyen E-A/E-B. `updated_at` solo cambia por estado/evidencia relevante, no por claims, lease o backoff. No se cambia la semántica de `reservation_attempt_count`, no se añaden contadores y no se crea tabla de muestras; la comparación y la deduplicación viven en la monitorización externa.
5. **T1–T4 quedaron especificadas y NO EJECUTADAS en v12.** La especificación completa (objetivo, setup, conexiones, pasos, observaciones, aserciones, criterio de fallo y procedimiento si T1 falla) está en §2.2.1. Siguen siendo condición técnica de aprobación de la garantía de ausencia estable y de la semántica temporal. En v14: T1–T4a se registran como sondas SQL ejecutadas y T4b consta como **NO EJECUTADA**.

En v15.2: batería T1–T4b ejecutada, 17/17 métodos superados, 470 assertions, 0 failures.

**Base de la v11, sin cambios de arquitectura:**

1. **B48 — orden temporal de la ausencia.** `t0` se captura **antes** del `SELECT ... FOR SHARE`; capturarlo después permite que una petición válida insertada entre la lectura y la comprobación del reloj produzca un `ABSENT_STABLE` falso. La v10 no fijaba ese orden y queda corregida.
2. **B49 — semántica de `UTC_TIMESTAMP()` y locks.** MySQL fija el valor de `UTC_TIMESTAMP()` una vez al inicio de la sentencia. La comprobación de reserva de Inventory es una sentencia posterior a los locks. Para `Expired`, la v14 sustituye la lectura de reloj dentro de la sentencia que espera por un `decision_time` leído tras adquirir el lock de la fila; el predicado de deadline permanece en el `UPDATE`. `SYSDATE()` sigue prohibido.
3. **B50 — reloj de pared y failover.** Se registra que `UTC_TIMESTAMP()` no es monótono y que un ajuste hacia atrás o un failover con reloj distinto puede invalidar la evidencia de ausencia. La v12 acepta este riesgo como supuesto operativo (B50-A) y documenta su alcance real; no lo convierte en garantía.

**Base de la v10, sin cambios de arquitectura:**

1. **B41 — ausencia estable y cancelación temprana.** Se demuestra que `Cancelled + None` puede escribirse antes del deadline de Orders cuando Inventory ya acreditó `ABSENT_STABLE`, sin riesgo de hold tardío: toda reserva inserta primero la petición, bloquea stock y comprueba su propio reloj después; la lectura de ausencia bloqueante impide que una inserción en vuelo se escape. La matriz de 11 escenarios fija qué operación y terminal permite cada evidencia.
2. **B42 — guarda atómica de `Expired`.** La comprobación `reservation_deadline <= :decision_time` forma parte del mismo `UPDATE` que escribe `Expired`, tanto en HTTP como en worker; `decision_time` se captura después de adquirir el lock de la fila del intento y antes del `UPDATE`, en la misma transacción. Una comprobación previa, un valor calculado antes del lock o `UTC_TIMESTAMP()` dentro del `UPDATE` no sustituyen la guarda. Si la guarda afecta 0 filas, no hay terminal y se reintenta.
3. **B43 — contrato público `status`/`reservationState`.** Se separan explícitamente el estado del intento y el estado de coordinación de la reserva; `awaiting_payment + active` es válido y no se exponen `reservation_blocker`, `originalReleaseReason` ni `closingReason`.
4. **B44 — cancelación con incidencia.** La cancelación prevalece sobre una liberación por incidencia: `Cancelled + Released` conserva `originalReleaseReason=incident` para auditoría y métrica, sin convertirse en `Failed`.
5. **B45 — operativa de estancamiento.** Se concretan consulta, detección de worker parado, error persistente de Inventory, lock prolongado, datos del operador, acciones permitidas/prohibidas, registro y verificación posterior. La v12 separa `stale`, `warning` y `critical` y corrige la consulta y la deduplicación.
6. **B46 — evento de liberación.** Aprobado en v12: `reason=effectiveReleaseReason` en `inventory.stock_released` v1, sin evento de expiración separado.
7. **B47-B — snapshot comercial.** Aprobado: el bloque 01 no habilita checkout real; el bloque 02 garantiza el snapshot completo en la creación inicial del intento (copia del snapshot del pedido, sin repreciar) y se prohíbe el backfill. La v13 resuelve B47-B-1 con la opción 1.


**Base de la v9, sin cambios de arquitectura:**

1. **B37 — `Expired` sin hold.** La evidencia E-A (`DEADLINE_PASSED` o `ABSENT_STABLE`) solo terminaliza como `Expired` si el reloj de Orders ya alcanzó `expiresAt`. Si no, el intento sigue `Pending`/`ReleasePending` y se reintenta en el deadline de Orders. En E-A `originalReleaseReason` es `null`: la causa efectiva es la evidencia más `closingReason=deadline`.
2. **B38 — autoridad temporal.** Inventory aporta evidencia sobre la reserva; la decisión de escribir `Expired` se valida siempre con el reloj de Orders en la misma transacción del terminal. Un desfase entre bases no inventa evidencia: se registra y se reintenta.
3. **B39 — vector dorado literal.** Se fijan `NAMESPACE_RESERVATION_LINE_V1`, UUIDs de ejemplo, bytes canónicos, SHA-256 esperado, `reservationId` esperados y perturbaciones. El vector es independiente de la implementación de ambos contextos.
4. **B40 — intentos no terminales.** Se concreta la política operativa: `warning` a `reservation_deadline + 5 min`, `critical` a `+15 min` y `stale` por ausencia de progreso entre muestras (B51), con responsable, evidencias exigidas y runbook que prohíbe terminalizar sin E-A/E-B o liberar un hold no localizado. El contrato público sigue sin cambios.
5. T1–T4 seguían siendo condición técnica de aprobación; si T1 falla, rige el procedimiento de parada y aprobación expresa de §2.2.1, no un cambio automático de aislamiento.

**Base de la v8, sin cambios de arquitectura:**

1. **B32/B35 — orden normativo de idempotencia.** Validar formato → buscar clave → comparar huella → replay (incluido el `409` histórico) o `422 idempotency_key_reuse` → elegibilidad → creación/conflicto. Una clave con huella distinta devuelve `422` **aunque su respuesta histórica fuera un `409`**; la huella manda sobre el replay.
2. **B33 — separación interno/público.** Orders persiste el motivo específico del bloqueo (`fingerprint_conflict`, `unreachable`, `unknown_result`) en `reservation_blocker`; el presentador HTTP lo traduce a un conjunto público cerrado. Nunca se serializa el valor interno.
3. **B34 — `blocker` público cerrado.** `null` = sin bloqueo; `incident` = requiere intervención o recuperación. No hay valores anticipatorios ni estados internos expuestos.
4. **B36 — `reason` terminal público estable.** La respuesta `200` de un intento terminal incluye `reason ∈ {stock_rejected, expired, cancelled, incident}`. `originalReleaseReason` sigue siendo interno y no se expone.
5. B27 queda cerrado para el replay del `409`, subordinado a la coincidencia de huella (B32).

**Base de la v7, sin cambios de arquitectura:**

1. El lease inicial se genera y persiste en la transacción de creación; el proceso HTTP conserva ese token para la primera llamada. Solo la recuperación reclama un lease vencido o liberado (B22).
2. Todo replay de `ReserveStockBatch` se clasifica antes de escribir: `Active` exige respuesta completa, todas las líneas `ACTIVE`, `originalReleaseReason=null`, deadline vigente, fingerprint/deadline coherentes y guarda por tuple (B23).
3. Un hold con **todas** las líneas `ACTIVE` y `DB now >= expiresAt` conduce al cierre; la presencia de una línea `ACTIVE` con el deadline vencido ya impide `Active`. Un estado mixto `ACTIVE`/terminal es `UNKNOWN` + incidencia, nunca un cierre parcial (B24).
4. `NOT_FOUND NOT_STABLE` solo se produce con lectura completada, fila ausente y deadline futuro; timeout, lock wait timeout o error de transporte son `UNKNOWN` (B25).
5. El cierre separa `closeRequest` (adquiere el lock y delega) de `closeLockedRequest` (exige el lock ya adquirido); el sweep llama a la segunda. Una sola adquisición por petición y transacción (B26).
6. El replay literal del `409 active_checkout_attempt` se documenta como excepción del contrato HTTP; la v8 lo subordina a la coincidencia de huella (B32).
7. `Releasing + Pending` queda restringido a `closingReason=cancelled`; el UUIDv5 de línea, el vector dorado y el diagrama de expiración concurrente se precisan (B28–B31).
8. T1–T4 seguían siendo condición técnica de aprobación; si T1 falla, rige el procedimiento de parada y aprobación expresa de §2.2.1, no un cambio automático de aislamiento.

**Base de la v6, sin cambios de arquitectura:**

1. `requestedReleaseReason`, `effectiveReleaseReason` y `originalReleaseReason` se separan; el motivo original se persiste y un replay devuelve la causa real del cierre (B18).
2. La clasificación terminal usa la causa efectiva persistida, nunca el instante en que se descubre el cierre (B19).
3. La política de cierre enumera los cinco predicados y `active → confirmed_hold` es una transición local de Inventory (B20/B21).

**Base de la v5, sin cambios de arquitectura:**

1. `closingReason` y `releaseReason` se separan: la discrepancia de deadline es una excepción de integridad que libera sin contradecir el motivo de negocio de Orders (B16).
2. La guarda terminal de `ReleasePending` incluye `status` y los estados de origen válidos (B17).
3. El snapshot comercial se captura en la creación del pedido y en cada reemplazo explícito de líneas; el intento lo copia y no puede rellenarlo después con precios vigentes. La v13 resuelve B47-B-1 con la opción 1.
4. `AwaitingPayment + Active` se reclama al vencer el deadline (`next_attempt_at = expiresAt`) y pasa a `Releasing + ReleasePending`.

**Decisiones confirmadas en la revisión anterior** (no se reabren): attempt-first y G1, identidad e idempotencia de Inventory, semántica `None`/`Released`, y deadline absoluto propiedad de Orders. Las decisiones B46, B47-B, B50-A y B51 se incorporan como aprobadas; B47-B-1 se resuelve en v13 con la opción 1; T1–T4a constan como sondas SQL ejecutadas (evidencia experimental del diseño, no integración de aplicación) y T4b consta como sonda experimental ejecutada (7/7 PASS).

**Base de la v3, sin cambios de arquitectura:** fija una única semántica para cada evidencia, un único orden de locks y un único camino de cierre.

1. `None` y `Released` quedan separados por un criterio objetivo: **hubo hold o no hubo hold**. `ReleasePending → None` es una transición válida cuando se demuestra que la petición nunca existió.
2. La cancelación con reserva desconocida se representa como `Releasing + Pending` (solo con `closingReason=cancelled`), y solo se terminaliza con evidencia.
3. La expiración usa **una sola** estrategia de locking: `SELECT ... FOR UPDATE SKIP LOCKED` sobre la petición y procesamiento en la misma transacción.
4. El claim del worker se describe como transacción explícita `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE`, nunca como `UPDATE ... FOR UPDATE`.
5. La regla de evidencia se divide en tres categorías y deja de contradecirse.
6. La prueba de ausencia fija el aislamiento y exige tres demostraciones sobre MySQL real.
7. `ReleaseReservationBatch` distingue `NOT_FOUND` estable de no estable.
8. El flujo principal ya no salta de `Pending` a `Expired` con un cierre desconocido.
9. El contrato HTTP de idempotencia persiste también los `409` dependientes de estado.
10. La relación entre cancelación, estado del pedido, estado del intento y estado de reserva queda tabulada.

---

# 1. Diseño revisado

## 1.1 Principios

| ID | Principio |
|---|---|
| P1 | El intento y su snapshot se crean **antes** de llamar a Inventory, dentro de la transacción que bloquea `orders`. |
| P2 | Ninguna llamada entre contextos se hace con locks de Orders tomados. |
| P3 | Orders es dueño del deadline de negocio y lo envía como instante absoluto. Inventory lo persiste y nunca lo recalcula. |
| P4 | Inventory no crea una reserva si, en la comprobación con reloj de base de datos **después** de adquirir los locks, `DB now >= expiresAt`. La carrera residual entre esa comprobación y el commit produce un hold que nace vencido; el sweep lo cierra y Orders no lo marca `Active`. |
| P5 | Un timeout, un error de transporte o un lock agotado son **desconocimiento**, no fallo. |
| P6 | El intento solo se cierra con evidencia clasificada: ausencia de hold demostrada o cierre de hold confirmado. |
| P7 | La corrección depende de la idempotencia de Inventory y de la unicidad de la identidad de petición. El lease es una optimización, no la barrera. |
| P8 | Un conflicto de identidad no es un fallo de negocio: es una incidencia que se investiga y se resuelve sin liberar a ciegas ni abrir un segundo checkout. |
| P9 | `None` y `Released` no son sinónimos: `None` = nunca hubo hold; `Released` = hubo hold y ya no existe. |

## 1.2 Flujo de inicio de checkout

1. El cliente envía `POST /orders/{orderId}/checkout` con `Idempotency-Key`.
2. Orders valida sintaxis y semántica **antes** de abrir transacción (`404` si el pedido no existe, `422` si la petición es inválida, falta la clave o su formato no cumple `8..255` caracteres).
3. Abre transacción y ejecuta como **primera** sentencia `SELECT ... FROM orders WHERE id = ? FOR UPDATE`.
4. Lee las líneas con lectura bloqueante (`SELECT ... FROM orders_order_lines WHERE order_id = ? FOR UPDATE`). Sin lecturas consistentes previas: se evita el read view de REPEATABLE READ.
5. **Busca la clave de idempotencia antes de comprobar elegibilidad** (B14/B32/B35). Ámbito: pedido + endpoint. Las lecturas de los pasos 3–4 son precondiciones de consistencia y no evalúan elegibilidad: la secuencia decisoria es clave → huella → replay/`422` → elegibilidad.
6. Si existe con otra huella → `422 idempotency_key_reuse`. Sin efectos. **La comparación de huella precede a cualquier replay**: aunque la respuesta persistida bajo esa clave fuera un `409`, no se replica; la huella distinta decide el `422`.
7. Si existe con la misma huella → replay de §1.8: si `response_status`/`response_body` están persistidos, devuelve exactamente esa respuesta con `Idempotent-Replayed: true`, **incluido el `409` histórico**; si son `NULL` por interrupción tras el commit del intento, completa la primera respuesta real desde el estado autoritativo mediante actualización condicional, sin crear intento, sin reclamar lease, sin llamar a Inventory y sin marcar replay si gana la escritura (§1.8/§1.9). **No** se evalúa elegibilidad ni se crea nada. Esto evita que un reintento legítimo se confunda con un segundo checkout.
8. Si no existe → revalida elegibilidad: el pedido está `Pending` y no hay intento no terminal.
9. Si hay otro intento no terminal → persiste `409 active_checkout_attempt`, confirma y responde.
10. Si no lo hay → calcula `expiresAt` una sola vez con `UTC_TIMESTAMP()` truncado a segundos y el TTL de negocio; genera `attemptId` (UUIDv4), `reservationRequestId` (UUIDv4), un `reservationId` por línea (UUIDv5, §4.6.1) y `leaseToken` (UUIDv4) para el proceso HTTP que crea el intento.
11. Inserta el intento con snapshot de coordinación inmutable y copia validada del snapshot comercial del pedido (líneas, producto, cantidad, precio unitario, moneda, totales y `lineRevision`) en la misma transacción, antes del `COMMIT` y antes de llamar a Inventory (B47-B-1), `reservationState=Pending`, `reservationBlocker=NULL`, `closingReason=NULL`, `reservation_lease_token=:creatorToken` y `reservation_lease_until=now+budget`. Este es el **lease inicial** y se escribe en la misma transacción que crea el intento; no se reclama después en otra transacción.
12. Inserta el registro de idempotencia con la huella de la petición HTTP, `attemptId` y `response_status`/`response_body` NULL; la respuesta se persiste tras resolver el intento o al completar la primera respuesta (§1.8/§1.9).
13. Commit. El intento es el único no terminal y bloquea a cualquier otro.
14. Llama a Inventory **fuera** de la transacción y sin locks de Orders, reutilizando `:creatorToken` como propietario de la primera llamada.
15. Interpreta la respuesta con §1.3. **Toda escritura de este paso es condicional** por `(status, reservation_state, closing_reason, lease_token)`; si afecta 0 filas, otro proceso avanzó y se relee el estado autoritativo (§1.9, B12). Antes de escribir, clasifica el resultado completo:
    - `RESERVED` con respuesta completa, todas `ACTIVE`, `originalReleaseReason=null`, `decision_time` post-lock `< expiresAt` y fingerprint/deadline coherentes con el intento → `Active`.
    - `RESERVED` con el conjunto completo de líneas, estado persistido compatible con `originalReleaseReason` (§1.3) y todas terminales → se clasifica por `originalReleaseReason` de §5.3, no por el mero paso del reloj: `expired`/`deadline` → `Released` + `Expired` si `decision_time` post-lock `>= expiresAt`; si `decision_time < expiresAt`, gate E-B de no terminal (se conserva el estado no terminal, `next_attempt_at=expiresAt`, se limpia el lease condicionado por token y se reintenta; **nunca** `Expired + Released` ni `Failed(incident) + Released`); `cancelled` → `Released` + `Cancelled`; `incident`/`explicit`/`integrity` o `deadlineMismatch=true` → `Released` + `Failed(incident)` con incidencia; `null` o combinación estado/motivo incompatible → `UNKNOWN` y no se cierra. Si falta una línea, es `UNKNOWN`.
    - Toda evidencia `RESERVED` con líneas `ACTIVE` solo puede escribir `Active` si la validación completa es correcta y el `decision_time` post-lock de Orders cumple `decision_time < expiresAt`. Si `decision_time >= expiresAt`, nunca se escribe `Active`: se consulta `GetReservationRequest(R, expiresAt)` con la misma `reservationRequestId`; si todas las líneas esperadas siguen `ACTIVE`, se pasa a `Releasing + ReleasePending` con `closingReason=deadline` y se ejecuta `ReleaseReservationBatch(R, requestedReleaseReason=deadline, expiresAt)` sin crear reservas nuevas; si el estado autoritativo ya es terminal, se aplica validación E-B completa y §5.3; si el resultado es incompleto o desconocido, el intento permanece no terminal en `UNKNOWN` y lo recupera el worker con la misma `R`. **Nunca** `Expired` directo: el cierre aún es desconocido. Secuencia: `Pending → ReleasePending + Releasing → Released → terminal según §5.3` (`Expired` si la causa efectiva es `expired`/`deadline` y no hay `deadlineMismatch`; `Failed`/`Cancelled` en otro caso).
    - `RESERVED` con líneas `ACTIVE` y líneas terminales a la vez, con cualquier deadline → `UNKNOWN` + incidencia, sin escritura de estado. El cierre de un batch es atómico: un estado mixto no es una liberación válida.
    - `RESERVED` con `originalReleaseReason` no nulo y alguna línea `ACTIVE` → `UNKNOWN` + incidencia.
    - Respuesta incompleta, `outcome` nulo o fingerprint/deadline/líneas/motivo incoherentes o ausentes → `UNKNOWN` + incidencia.
    - `REJECTED` → `None` y `Failed(stock_rejected)`.
    - `DEADLINE_PASSED` → `None` y `Expired(deadline)` **solo si el reloj de Orders ya alcanzó `expiresAt`**. Si el reloj de Orders aún no ha llegado, no se terminaliza: se conserva `Pending`, se registra la discrepancia temporal y se reintenta en `expiresAt` (§5.3, B37/B38).
    - `NOT_FOUND STABLE` → `None`. Con `closingReason=cancelled` se escribe `Cancelled + None` **aunque el reloj de Orders aún no haya alcanzado `expiresAt`**: la cancelación no decide por deadline y la ausencia estable de Inventory impide un hold posterior (§1.4, B41). Ese caso temprano exige desfase de relojes o failover; con relojes sincronizados la escritura es posterior a `expiresAt` (B50). Con `closingReason=deadline` se escribe `Expired` solo si el reloj de Orders ≥ `expiresAt`; si no, se conserva el estado y se reintenta.
    - `reservation_request_conflict` → `Pending` + `reservation_blocker=fingerprint_conflict` (interno; el HTTP lo presenta como `blocker=incident`, §4.7); no `Failed`.
    - `5xx`/timeout → `Pending` + `reservation_blocker=unreachable|unknown_result` (interno; público `blocker=null` mientras el worker pueda resolverlo); el worker resuelve.

    Todos los `DB now`/`decision_time` de este paso son el reloj de **Orders**; para escribir `Active` o `Expired` se usa el `decision_time` post-lock de §2.4 (B42). La evidencia de Inventory sobre el deadline es necesaria pero no suficiente para escribir `Expired` (§2.4, B37/B38).
16. Responde `202` mientras el intento se esté resolviendo (`Pending` o `Releasing`); `200` cuando esté `Active` o terminal (con `reason` si es terminal, §4.7); `409 active_checkout_attempt` si otro intento no terminal existe y la clave es distinta. El replay y el caso de respuesta no persistida siguen §1.8/§1.9.

## 1.3 Evidencia: categorías cerradas, ninguna ambigua

La v2 decía "las cuatro primeras evidencias" e incluía cinco filas. Se sustituye por tres categorías de evidencia (E-A, E-B, E-R) y una de no-evidencia (E-C).

### E-A. Evidencia de que **no hubo** hold → `None`

| Evidencia | Origen | Prueba |
|---|---|---|
| `EXECUTED_REJECTED` | `ReserveStockBatch`/`GetReservationRequest` con `outcome=REJECTED` | La petición se ejecutó y no reservó nada |
| `EXECUTED_DEADLINE_PASSED` | Igual, `outcome=DEADLINE_PASSED` | La petición se ejecutó fuera de plazo y no reservó |
| `NO_HOLD` | `ReleaseReservationBatch` devuelve `NO_HOLD`, o la petición existe con `REJECTED`/`DEADLINE_PASSED` | La petición existe pero nunca generó hold |
| `ABSENT_STABLE` | `NOT_FOUND` con `absence=STABLE` | No existe petición y no puede aparecer |

### E-B. Evidencia de que **hubo** hold y ya no existe → `Released(originalReleaseReason)`

| Origen | Qué certifica | `effectiveReleaseReason` | `originalReleaseReason` | Efecto en Orders |
|---|---|---|---|---|
| `ReserveStockBatch` inicial | Primera ejecución de `R`: crea o rechaza atómicamente. El outcome original es inmutable. | No aplica; `null` | `null` si el hold sigue activo | **Solo puede dar `Active`** si la validación completa es correcta, todas las líneas esperadas están `ACTIVE`, motivo nulo, fingerprint/deadline coherentes y el `decision_time` post-lock de Orders cumple `decision_time < expiresAt`. Si `decision_time >= expiresAt`, **nunca** se activa, aunque la respuesta recibida diga `ACTIVE`; se aplica el flujo de consulta/cierre de §1.5. `REJECTED`/`DEADLINE_PASSED` son E-A. Respuesta incompleta o incoherente: `UNKNOWN`. |
| `ReserveStockBatch` replay | Misma `R` y huella: devuelve outcome original persistido **más estado actual** y motivo original si ya estaba cerrado. No reejecuta ni recalcula motivo. | `null` si ya cerrado | Persistido si cerrado; `null` si activo | Validación completa. Líneas terminales + motivo válido + metadatos coherentes: E-B. Líneas activas + `decision_time < expiresAt`: E-R. No se promueve a `Active` un hold cerrado. `decision_time >= expiresAt` con líneas activas sigue el flujo de cierre, nunca `Active`. |
| `GetReservationRequest` | Lectura autoritativa actual sin efectos. | No aplica | Persistido si cerrado | Estado actual completo: activo → E-R solo con `decision_time < expiresAt`; terminal completo con motivo → E-B; `REJECTED`/`DEADLINE_PASSED`/`ABSENT_STABLE` → E-A; incompleto, `outcome=null`, mixto, incoherente o `UNKNOWN` → E-C. |
| `Release` → `RELEASED` | La llamada actual cerró un hold que estaba activo. | No nulo; motivo aplicado y persistido; igual a `originalReleaseReason`. Solo puede diferir de `requested` por `integrity`. | Igual al efectivo persistido | E-B. Las líneas persistidas quedan `RELEASED`. Sin `deadlineMismatch`, `effective=requested=original`; con `deadlineMismatch=true`, `effective=original=integrity`. Clasificación según §5.3; nunca `Expired` si hay `deadlineMismatch`. |
| `Release` → `ALREADY_RELEASED` | El hold ya estaba cerrado antes de esta llamada. Esta llamada no aplicó política y no reescribió el motivo. | **Siempre `null`** | Motivo persistido real; nunca el solicitado | E-B válida si el estado persistido es compatible con el motivo original. Si el cierre original fue el sweep de expiración, las líneas pueden y deben estar `EXPIRED`; no se exige `RELEASED`. La última operación solicitada no determina el estado esperado. |

Precisión de `HOLD_CLOSED` / `ALREADY_RELEASED`: no basta con que no aparezca ninguna reserva activa. La respuesta debe contener una reserva por cada línea esperada de la petición (una por `productId`), todas en estado terminal, y el `originalReleaseReason` persistido. Si falta una línea, sobra, el estado es desconocido o falta el motivo, la evidencia es incompleta y se trata como `UNKNOWN`/incidencia, nunca como `Released`. El estado terminal (`released`/`expired`) no reconstruye la causa: el motivo es un dato aparte y obligatorio.

**Compatibilidad estado/motivo (persisted-state compatibility):** la compatibilidad se determina por el origen real del cierre y el estado persistido de cada línea, no por la última operación solicitada:

- `originalReleaseReason=expired` (cierre por sweep de expiración de Inventory): todas las líneas deben estar `EXPIRED`.
- `originalReleaseReason ∈ {deadline, cancelled, incident, explicit, integrity}` (cierre mediante `ReleaseReservationBatch`): todas las líneas deben estar `RELEASED`.
- `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración; en ese caso exige `EXPIRED`.
- Cualquier otra combinación, estado distinto o mezcla es `UNKNOWN`/incidencia.

E-B exige respuesta completa y coherente; cualquier campo de identidad, huella, deadline, líneas, motivo o estado ausente o incoherente produce `UNKNOWN`/incidencia y nunca terminal.

### Validación obligatoria E-B (11 puntos)

Toda respuesta candidata a E-B debe superar todas las comprobaciones antes de escribir:

1. **Identidad:** `reservationRequestId` devuelto coincide con el solicitado.
2. **Fingerprint:** debe existir y ser coherente con los parámetros autoritativos. En el flujo normal coincide con la huella canónica esperada del intento. Las anomalías de deadline se rigen por «`deadlineMismatch` y fingerprint original»; cualquier otra divergencia no es E-B ordinaria y se trata como conflicto/integridad.
3. **Deadline:** se valida según «`deadlineMismatch` y fingerprint original». Un campo ausente no se supone `false` ni se infiere; produce `UNKNOWN`.
4. **Outcome y fallos:** `outcome=RESERVED` para E-B; `failures` vacío; no puede haber mezcla de reservas y fallos.
5. **Completitud:** `expectedLineCount` coincide con el número de líneas esperadas del snapshot de coordinación. Existe exactamente una línea por `productId` esperado; sin desconocidas, duplicadas, faltantes ni sobrantes.
6. **Contenido de línea:** `(productId, quantity, reservationId)` coincide con el snapshot esperado; `reservationId` coincide con el UUIDv5 determinista de `R + productId`; sin duplicados de producto ni de reservationId.
7. **Estado terminal:** todas las líneas están en estado terminal, nunca `ACTIVE`, nunca `CONFIRMED_HOLD`, nunca mezcla activo/terminal ni estado desconocido.
8. **Motivo original:** presente y pertenece a `{expired, deadline, cancelled, incident, explicit, integrity}`. Motivo nulo o desconocido con líneas terminales es `UNKNOWN`.
9. **Compatibilidad estado/motivo:** se valida con la tabla de compatibilidad anterior, derivada del origen real del cierre y no de la última operación.
10. **Coherencia de la operación con el resultado:**
    - `RELEASED`: `effectiveReleaseReason` no nulo, igual a `originalReleaseReason`; la operación actual es la que cerró; líneas `RELEASED`; `deadlineMismatch=false` → efectivo = solicitado; `deadlineMismatch=true` → efectivo = original = `integrity`.
    - `ALREADY_RELEASED`: `effectiveReleaseReason=null`; `originalReleaseReason` es el persistido y no se sustituye por el solicitado; las líneas deben ser compatibles con el motivo original según la tabla anterior. No se exige `RELEASED` si el motivo original es `expired`; en ese caso se exige `EXPIRED`.
11. **Sin respuesta parcial:** respuesta truncada, campos ausentes, `outcome` nulo, fallos pendientes o incoherencia de identidad/huella/deadline/estado/motivo → `UNKNOWN` + incidencia, sin mutar estado ni reserva y sin terminalizar.

### `deadlineMismatch` y fingerprint original

`deadlineMismatch=true` significa que el parámetro `expiresAt` enviado en la llamada `ReleaseReservationBatch` **no coincide** con el deadline autoritativo `storedExpiresAt` persistido en la petición `R`. Es un campo declarado por Inventory en respuestas de `Release` que encuentran la petición; no es inferido por Orders ni una autorización para ignorar el deadline.

El fingerprint devuelto por Inventory es el fingerprint inmutable `F_R` calculado al crear `R` con sus parámetros originales: `orderId`, deadline original persistido (informado como `storedExpiresAt`), líneas y `reservationId`s originales. Orders nunca recalcula `F_R` sustituyendo el deadline original por `storedExpiresAt` ni por el `expiresAt` de la llamada `Release`. Orders calcula una sola vez `expectedFingerprint` con los parámetros originales esperados del intento (`orderId`, `E`, líneas esperadas y `reservationId`s esperados) y exige `response.fingerprint == expectedFingerprint`. Además exige `response.storedExpiresAt == E`. Si el fingerprint o `storedExpiresAt` faltan o no coinciden, la respuesta no es E-B ordinaria: es conflicto/`UNKNOWN`/integridad y nunca produce `Active` ni `Expired`. `deadlineMismatch` es un campo independiente de `Release`: Inventory lo calcula comparando el `expiresAt` enviado en la llamada `Release` con el deadline original persistido `storedExpiresAt`, sin modificar `R`, sin reescribir `storedExpiresAt` y sin alterar `F_R`. Orders valida que `deadlineMismatch === (expiresAtEnviadoEnRelease !== storedExpiresAt)`.

Cuando `deadlineMismatch=true` y `storedExpiresAt == E`, esto significa necesariamente que Orders envió a `Release` un `expiresAt` distinto de `E`. Es una anomalía en los parámetros enviados por el caller, no un cambio legítimo del deadline de la reserva: no se reescribe `storedExpiresAt`, no se altera `F_R` y no se interpreta como un nuevo deadline autorizado. Si `storedExpiresAt != E`, ya no es esta anomalía de caller: es una incoherencia de identidad/integridad y produce `UNKNOWN`/conflicto, nunca E-B ordinaria.

| Operación | Campos de deadline/huella | `deadlineMismatch` | Interpretación |
|---|---|---|---|
| `ReserveStockBatch` inicial/replay | `reservationRequestId`, `fingerprint`, `expiresAt` autoritativo persistido | No se devuelve ni se infiere | Orders compara `expiresAt` con el deadline del intento `E`. Si coincide, normal. Si no coincide, el fingerprint esperado del intento no puede ser coherente con el almacenado: no es E-B/E-R ordinaria; `UNKNOWN`/integridad o runbook de conflicto. Nunca `Active` ni `Expired`. Campo ausente → `UNKNOWN`. |
| `GetReservationRequest` `FOUND` | `reservationRequestId`, `fingerprint`, `expiresAt` autoritativo persistido | No se devuelve ni se infiere | Igual que replay: si `expiresAt ≠ E` o falta, `UNKNOWN`/integridad; nunca E-B ordinaria, `Active` ni `Expired`. `NOT_FOUND` usa el `E` solicitado para ausencia; no es E-B. |
| `Release` `RELEASED` | Obligatorios: `reservationRequestId`, `fingerprint`, `outcome=RESERVED`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch` booleano, `requestedReleaseReason`, `effectiveReleaseReason`, `originalReleaseReason`, `reservations[]` completas, `failures=[]` | Presente obligatoriamente | Si `false`: `storedExpiresAt` debe igualar el `expiresAt` enviado; cierre normal. Si `true`: `storedExpiresAt ≠ expiresAt` enviado; Inventory cerró aplicando integridad. |
| `Release` `ALREADY_RELEASED` | Los mismos campos; `effectiveReleaseReason=null`; `originalReleaseReason` persistido | Presente obligatoriamente | Si `false`: normal, deadline coincide. Si `true`: la llamada detectó divergencia respecto al deadline almacenado, pero **no reescribió** el motivo ni el estado original; se valida la combinación de integridad de abajo. |
| `Release` `NO_HOLD` | `reservationRequestId`, `fingerprint`, `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch` booleano, `requestedReleaseReason`, `originalReleaseReason:null` | Presente obligatoriamente | Evidencia E-A de `None`. Si `true`, registra incidencia de integridad; nunca permite `Expired` por deadline. `outcome=REJECTED` puede clasificar `Failed(stock_rejected)`; `DEADLINE_PASSED` con divergencia no justifica `Expired` y queda sin terminal/incidencia si no aplica otra regla. |
| `Release` `HOLD_ACTIVE` | `storedExpiresAt`, `deadlineMismatch` | Presente obligatoriamente | No es E-B. Solo válido con `deadlineMismatch=false` y solicitud `deadline`; si `true` o falta → `UNKNOWN`/incidencia. |
| `Release` `NOT_FOUND`/`UNKNOWN` | No aplica | No aplica | No es E-B; `NOT_STABLE`/`UNKNOWN` mantienen `ReleasePending`. |

Todos los campos anteriores son obligatorios en su variante. La ausencia de `fingerprint`, `storedExpiresAt`, `deadlineMismatch`, `originalReleaseReason`, `outcome` o líneas produce `UNKNOWN`, nunca `false` implícito.

**Combinaciones válidas de integridad:**

1. `RELEASED + deadlineMismatch=true`: exige `storedExpiresAt == E`, `fingerprint == expectedFingerprint`, `deadlineMismatch === (expiresAtEnviadoEnRelease !== storedExpiresAt)`, `effectiveReleaseReason=integrity`, `originalReleaseReason=integrity`, `outcome=RESERVED`, `failures` vacío, conjunto completo de líneas esperadas y todas en `RELEASED`. Es evidencia E-B válida de cierre por integridad; nunca `Expired` ni `Active`. Si falla fingerprint, `storedExpiresAt`, coherencia de `deadlineMismatch`, motivos o líneas → conflicto/`UNKNOWN`, sin terminal ordinario.
2. `ALREADY_RELEASED + deadlineMismatch=true`: exige `storedExpiresAt == E`, `fingerprint == expectedFingerprint`, `deadlineMismatch === (expiresAtEnviadoEnRelease !== storedExpiresAt)`, `effectiveReleaseReason=null`, `originalReleaseReason` persistido sin sobrescribir, conjunto completo de líneas esperadas y estado persistido compatible con el motivo original según la tabla de compatibilidad. Es evidencia válida de un cierre ya existente con anomalía de deadline; no se reescribe el motivo original ni se atribuye al `Release` actual el cierre. No produce `Active` ni `Expired`: clasificación de integridad con precedencia de cancelación; se conserva el motivo original para auditoría. Si el caso concreto es `originalReleaseReason=expired` con todas las líneas `EXPIRED`, la clasificación terminal es la de §5.3.
3. `NO_HOLD + deadlineMismatch=true`: válido solo como E-A de `None` (nunca E-B); nunca `Expired`; se registra incidencia.
4. Combinaciones inválidas → `UNKNOWN`/incidencia, sin terminal: `deadlineMismatch=false` pero `storedExpiresAt ≠ expiresAt` enviado; `deadlineMismatch=true` pero `storedExpiresAt = expiresAt` enviado; `deadlineMismatch=true` en `RELEASED` con efectivo/original distinto de `integrity`; `deadlineMismatch=true` en `HOLD_ACTIVE` o en `ALREADY_RELEASED` con huella/líneas/motivo incoherentes; `Get`/replay con `expiresAt` distinto de `E` intentando clasificarse como E-B ordinaria o `Expired`; cualquier campo ausente o huella no coherente con el deadline almacenado y las líneas esperadas.

### E-R. Evidencia de hold **utilizable** → `Active`

| Evidencia | Condición |
|---|---|
| `RESERVED_ACTIVE_VALID` | `outcome=RESERVED`, **todas** las líneas `ACTIVE`, `originalReleaseReason=null`, `decision_time` post-lock de Orders `< expiresAt` y fingerprint/deadline coherentes con el intento |

`CONFIRMED_HOLD` no acredita `Active` en el bloque 01. Es un estado de la reserva confirmada por pagos, fuera del alcance de este bloque (§5.7). Si apareciera en una respuesta del bloque 01, es una violación de invariante: no se avanza y se registra incidencia.

### E-C. Evidencia insuficiente → nunca terminaliza

`UNKNOWN` (transporte, `5xx`, `lock wait timeout`), `NOT_FOUND` con `absence=NOT_STABLE`, respuesta con el conjunto de líneas incompleto, `CONFIRMED_HOLD` en bloque 01, `409 reservation_request_conflict` (exige investigación), huella/deadline/líneas/motivo incoherentes o ausentes, y cualquier respuesta que no supere la validación E-B completa.

Un `RESERVED` con líneas `ACTIVE` y `decision_time` post-lock `>= expiresAt` **no** es E-C: es un hold conocido que exige consulta autoritativa `GetReservationRequest` con la misma `R` y cierre/liberación, nunca `Active` ni un terminal directo (B24, §1.5).

### Regla única

- `Failed`, `Expired` y `Cancelled` requieren **E-A o E-B**.
- `Active` requiere **E-R**.
- `Released` requiere **E-B**.
- `None` requiere **E-A**.
- `Pending` y `ReleasePending` no requieren evidencia: son estados de no-evidencia.

No hay ninguna otra combinación válida.

### Clasificación previa a cualquier escritura (B23/B24)

Todo resultado de `ReserveStockBatch` (primera llamada o replay), `Get` o `Release` se clasifica con esta tabla **antes** de escribir el intento, usando el `decision_time` post-lock de Orders. Las filas se evalúan en orden; cualquier caso no cubierto es `UNKNOWN`:

| Resultado completo | `decision_time` / deadline | `originalReleaseReason` / estado persistido | Clasificación |
|---|---|---|---|
| Todas las líneas `ACTIVE`, fingerprint y deadline coherentes | `decision_time < expiresAt` | `null` | `Active` (E-R) |
| Todas las líneas `ACTIVE`, fingerprint y deadline coherentes | `decision_time >= expiresAt` | `null` | Nunca `Active`: `GetReservationRequest(R, expiresAt)` obligatorio con la misma `R` (§1.5); si sigue activo → `Releasing + ReleasePending` con `closingReason=deadline` y `ReleaseReservationBatch` con la misma `R` sin nuevas reservas |
| Todas las líneas `ACTIVE` | cualquiera | no `null` | `UNKNOWN` + incidencia |
| Mezcla de líneas `ACTIVE` y terminales | cualquiera | cualquiera | `UNKNOWN` + incidencia; el batch no es un cierre válido |
| Todas las líneas terminales compatibles con el motivo | `decision_time >= expiresAt` o causa no dependiente del deadline | motivo válido (`expired`/`deadline`/`cancelled`/`incident`/`explicit`/`integrity`) y estado compatible (`expired`→`EXPIRED`; resto→`RELEASED`) | §5.3 |
| Todas las líneas terminales compatibles con `originalReleaseReason ∈ {expired, deadline}` | `decision_time < expiresAt` | motivo válido | Sin terminal: conservar estado no terminal, `next_attempt_at=expiresAt`, limpiar lease condicionado y reintentar; nunca `Expired+Released` ni `Failed(incident)+Released` (gate §5.3) |
| Todas las líneas terminales con estado incompatible con `originalReleaseReason` o motivo nulo/desconocido | cualquiera | incompatible | `UNKNOWN` + incidencia |
| Respuesta incompleta, duplicada, con línea desconocida, campos ausentes o huella/`expiresAt` incoherentes | cualquiera | cualquiera | `UNKNOWN` + incidencia |
| `deadlineMismatch` con combinación inválida (§1.3) | cualquiera | cualquiera | `UNKNOWN` + incidencia, sin terminal |
| `RELEASED + deadlineMismatch=true` válido | cualquiera | `effective=original=integrity`; líneas `RELEASED` | E-B de cierre por integridad → §5.3 |
| `ALREADY_RELEASED + deadlineMismatch=true` válido | cualquiera | `effective=null`; motivo persistido; estado compatible | E-B de cierre existente con anomalía → §5.3; si `original=expired` y líneas `EXPIRED`, terminal `Failed(incident)+Released` salvo cancelación |
| `REJECTED`/`DEADLINE_PASSED` sin reservas | cualquiera | `null` | E-A; `Expired` solo si `decision_time >= expiresAt` |

Reglas:

- La transición a `Active` exige **simultáneamente**: respuesta completa y validación E-B/E-R, todas las líneas esperadas `ACTIVE`, `originalReleaseReason=null`, `decision_time` post-lock `< expiresAt`, fingerprint y deadline coherentes, y guarda de escritura por el tuple completo. La guarda de Orders no sustituye esta comprobación.
- Un hold con **todas** las líneas `ACTIVE` y `decision_time >= expiresAt` ya no puede usarse: nunca se escribe `Active`; se consulta obligatoriamente `GetReservationRequest` con la misma `reservationRequestId` y se conduce al cierre. Si además hay líneas terminales, el estado es mixto y se trata como `UNKNOWN`.
- La compatibilidad estado/motivo se determina por el origen real del cierre: `originalReleaseReason=expired` exige líneas `EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity` exigen líneas `RELEASED`. Una respuesta `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración. La última operación solicitada no define el estado esperado.
- Una mezcla de líneas activas y terminales no se interpreta como liberación parcial: el cierre de Inventory es atómico por petición, así que el estado es incoherente.
- Un replay no convierte un hold cerrado en `Active`: la evidencia terminal manda sobre el `outcome` histórico.
- Un hold cerrado por `expired`/`deadline` con `decision_time < expiresAt` no se terminaliza ni muta estado/reserva: se conserva la información de reintento hasta que `decision_time >= expiresAt` (gate E-B, §5.3).

## 1.4 Deadline y resultado desconocido

### Las tres situaciones

1. **Petición confirmada.** Inventory devuelve el outcome original y el estado actual de cada reserva. Es evidencia aunque el deadline haya vencido.
2. **Petición inexistente acreditada.** Solo con `absence=STABLE`, que exige simultáneamente:
   - el `expiresAt` del snapshot se envía en la propia llamada `Get`/`Release`; Inventory no lo infiere ni lo recalcula;
   - lectura bloqueante `SELECT ... FROM inventory_reservation_requests WHERE id = ? FOR SHARE` (o `FOR UPDATE` solo si una decisión expresa aprueba esa estrategia tras un fallo de T1) en una transacción con el aislamiento fijado en §2.2;
   - sin `SKIP LOCKED`;
   - sin `lock wait timeout`;
   - `t0 := UTC_TIMESTAMP()` capturado **antes** del `FOR SHARE`, en la misma conexión y en la sentencia inmediatamente anterior (B48);
   - `t0 >= expiresAt` (comparación unificada, ver §2.1).
3. **Desconocido.** Todo lo demás. Un timeout de lock **no** es ausencia.

### Por qué el deadline no demuestra ausencia

El deadline solo demuestra que Inventory no aceptará una petición nueva. No demuestra que no exista una creada antes. Sin lectura bloqueante, una consulta normal puede no ver una inserción no confirmada.

### Por qué `NOT_FOUND` antes del deadline no cierra

Aunque una lectura bloqueante podría demostrar en ese instante que no existe fila, el diseño no lo acepta como cierre. Motivo: la prueba dependería de que Orders no vuelva a emitir una reserva para la misma identidad, que es un invariante del estado del intento y no una garantía de Inventory. Se prefiere una regla que no dependa de esa disciplina: **la ausencia solo se acredita cuando el reloj capturado antes de la lectura ya alcanzó el deadline**. La lectura puede completarse después; lo que no vale es capturar el reloj después de leer (B48). Es una decisión de defensa en profundidad, no una limitación técnica.

Consecuencia aceptada: una cancelación sin hold puede tardar hasta `expiresAt` en terminalizar. El pedido ya está cancelado, así que no bloquea ningún checkout nuevo.

### Prueba de no aparición tardía de holds (B41)

La pregunta es si un intento puede terminalizar como `Cancelled + None` antes del deadline del reloj de Orders (porque Inventory ya alcanzó el suyo) y, aun así, recibir un hold válido después. La respuesta es **no**, con las condiciones que se demuestran aquí.

Notación:

- `R` es la identidad de la petición (`reservationRequestId`), única e inmutable.
- `expiresAt` es el deadline absoluto del snapshot, idéntico en la huella, en la fila de la petición y en Orders.
- `t_I` es el reloj de Inventory; `t_O` el de Orders.
- `ABSENT_STABLE(R, t0)` es la lectura de ausencia de §2.2: transacción propia, aislamiento y locking que las sondas SQL de T1–T4a acreditan experimentalmente y que las pruebas de integración deberán confirmar, `t0 := UTC_TIMESTAMP()` capturado **antes** del `SELECT ... FOR SHARE` sobre la PK, sin `SKIP LOCKED`, sin timeout, fila ausente y `t0 >= expiresAt`. `t0` y el `FOR SHARE` son sentencias consecutivas de la misma conexión: capturar `t0` después del `FOR SHARE` no acredita ausencia (B48).

Protocolo obligatorio de creación (P):

1. Insertar la fila de `inventory_reservation_requests` con `R` como **primera** escritura de la transacción.
2. Bloquear los stock items en orden ascendente.
3. Leer `t_I` y, si `t_I >= expiresAt`, escribir `outcome=DEADLINE_PASSED` sin reservas.
4. Si `t_I < expiresAt`, crear las reservas `active` y confirmar en la misma transacción.

Ningún camino puede crear una reserva sin una fila de petición confirmada con el mismo `R`; la relación es 1:1 y la identidad no se reutiliza. La fila y sus reservas se confirman en la **misma** transacción: no existe un commit intermedio con `outcome=null` que la lectura de ausencia pudiera interpretar como «sin hold».

**Teorema.** Si `ABSENT_STABLE(R, t0)` con `t0 >= expiresAt`, no puede confirmarse un hold de `R` en ningún `t1 > t0`.

**Demostración.** Supóngase un hold confirmado en `t1 > t0`. Por P, su transacción insertó `R` y pasó la comprobación con `t_check < expiresAt`. Si la inserción de `R` ocurriera después de `t0`, entonces `t_check > t0 >= expiresAt`, contradiciendo `t_check < expiresAt`. Por tanto, la inserción ocurrió antes de `t0` y la lectura comienza después de `t0`. Caben dos casos:

1. La transacción estaba sin confirmar al comenzar la lectura. La lectura bloqueante de `ABSENT_STABLE` no puede completarse como `NOT_FOUND` mientras una inserción de la misma PK está en vuelo: espera (T1) y, si la transacción confirma, ve la fila; si revierte, no puede confirmar un hold después. Contradicción.
2. La transacción ya estaba confirmada antes de la lectura. Si su `outcome` es `RESERVED`, el hold ya existía y la lectura habría devuelto `FOUND`, no ausencia. Si es `REJECTED`/`DEADLINE_PASSED`, no creó reservas y un replay idempotente no las crea después. Contradicción.

Por tanto, no hay hold tardío. ∎

**Intercalado que refuta la captura tardía (B48).** Si `t0` se capturara después del `FOR SHARE`, el siguiente orden produce un `ABSENT_STABLE` falso:

```
t_read < E:                 FOR SHARE no ve fila
t_read < t_insert < E:      la petición inserta R, bloquea stock,
                            comprueba t_check < E y crea holds
commit > E:                 el hold queda confirmado
t0 > E:                     comprobación tardía del reloj -> STABLE
```

La lectura no bloqueó porque la inserción empezó después de ella; el hold es válido porque se creó antes de `E`. Por eso B48 exige capturar `t0` antes de la lectura y no después. La captura de `t0` y el `FOR SHARE` deben ser sentencias consecutivas de la misma conexión y transacción: si entre ambas se ejecuta lógica de aplicación que pueda esperar o cambiar de conexión, el orden deja de estar garantizado y la evidencia no es válida.

**Condiciones de validez.** La prueba depende de:

- que **todo** camino de creación use P; una inserción directa de reservas sin fila de petición, o un `UPDATE` manual que reactive líneas, invalida la garantía y es una violación de invariante;
- que `t0` se capture antes del `FOR SHARE`; capturarlo después permite el intercalado de B48 y no demuestra ausencia;
- que la lectura de ausencia use el aislamiento y el locking que T1–T4a deben validar; si T1 falla bajo `READ COMMITTED`, se detiene la batería T1–T4a y se sigue el procedimiento de §2.2.1: no se adopta otra estrategia sin una decisión expresa;
- que `expiresAt` sea inmutable y el mismo en la huella, la petición y el snapshot de Orders;
- que la inserción, la comprobación de deadline y la lectura de ausencia se ejecuten contra la **misma primaria**, sin réplicas de lectura ni cachés que puedan retrasar la visibilidad;
- que el reloj de Inventory no retroceda y que un ajuste de reloj o un failover no introduzca un reloj distinto. Se exige NTP en modo slew, verificación de offset tras failover y alerta ante un salto hacia atrás; un salto o failover detectado invalida la evidencia de ausencia y se trata como incidencia, no como terminal (B50);
- que no exista un hold creado por una identidad distinta para las mismas líneas: la identidad de la petición es la que se prueba; la protección contra dobles reservas de otro intento es la unicidad de intento activo y el lock de `orders`, no esta prueba.

**Corolario 1 — `Cancelled + None` antes del deadline de Orders.** Si el pedido ya está cancelado y `ABSENT_STABLE` se obtuvo con el reloj de Inventory, el intento puede escribirse como `Cancelled + None` aunque `t_O < expiresAt`. No es un terminal por deadline: la cancelación es la causa de negocio y no afirma que el deadline de Orders haya vencido. La prueba anterior garantiza que no aparecerá un hold después. El reloj de Orders solo se exige cuando el terminal propuesto es `Expired` (§2.4, B38).

**Alcance real de ese corolario (B50).** Con relojes sincronizados y una respuesta secuencial, `t_O` es posterior a la lectura que produjo `ABSENT_STABLE`, y esa lectura exige `t0 >= E`; por tanto, `t_O >= E` y el caso `t_O < E` no se materializa en la operación normal. Solo es alcanzable si Inventory va por delante de Orders (desfase de relojes), si el reloj de Orders retrocede o si un failover introduce una primaria con otro reloj. La matriz de §1.11 etiqueta ese caso como `t_I >= E > t_O`. Se conserva la regla porque el diseño no asume sincronía perfecta; no se presenta como una ruta normal ni como una autorización para escribir `Expired` antes del deadline. El tiempo que un intento puede permanecer en `Releasing` se acota en §1.13 (B50).

**Corolario 2 — `Expired + None`.** Si el cierre es por deadline, además de `ABSENT_STABLE` se exige `t_O >= expiresAt` en la misma transacción del terminal. Con ambos relojes vencidos, la misma prueba impide un hold tardío.

**Corolario 3 — petición en vuelo.** Si en `t0` existe una inserción sin confirmar de `R`, la lectura bloqueante no puede devolver `ABSENT_STABLE`: espera o ve la fila. Por eso una cancelación con petición en vuelo permanece `Releasing + Pending` hasta que la petición confirme o revierta; nunca se terminaliza como `None` por un `NOT_FOUND` observado mientras la inserción está en vuelo.

La misma conclusión vale para E-A `REJECTED`/`DEADLINE_PASSED`: el outcome es inmutable y no crea reservas; un replay no las crea después. La ausencia estable es la única E-A que depende de la lectura bloqueante, y por eso es la que se demuestra.

**Qué no demuestra la prueba.** No demuestra que un hold no exista antes de `t0`; para eso está E-B. No autoriza a liberar un hold no localizado. No convierte `UNKNOWN` en ausencia. No permite omitir la comprobación de completitud de líneas ni la guarda por tuple.

### Tabla de decisión para una lectura de ausencia

| Momento | Resultado | Acción |
|---|---|---|
| `now < expiresAt` | `NOT_FOUND` con `absence=NOT_STABLE` | No cerrar; reintentar con la misma identidad |
| `now < expiresAt` | `UNKNOWN` | `Pending`, backoff |
| `now >= expiresAt` | `REJECTED` o `DEADLINE_PASSED` | E-A: `None` + terminal. Si el terminal es `Expired`, Orders debe confirmar su propio reloj ≥ `expiresAt`; si no, sigue `Pending` |
| `now >= expiresAt` | `RESERVED` con todas las líneas terminales | E-B: clasificar por `originalReleaseReason` (§5.3) |
| `now >= expiresAt` | `RESERVED` con todas las líneas `ACTIVE` | `Releasing + ReleasePending`; nunca `Active` |
| `now >= expiresAt` | `RESERVED` mixto (`ACTIVE` + terminal) | `UNKNOWN` + incidencia; no hay cierre parcial |
| `now >= expiresAt` | `NOT_FOUND STABLE` | `None`. Con cierre por cancelación, `Cancelled + None` no requiere el reloj de Orders. Si el terminal es `Expired`, Orders debe confirmar su propio reloj ≥ `expiresAt`; si no, sigue `Pending` |
| `now >= expiresAt` | `UNKNOWN` | Sigue `Pending`; no se cierra por reloj |

El `now` de esta tabla es el reloj de **Inventory**, que decide si puede crear una reserva y si una ausencia es estable. La escritura del terminal `Expired` exige además el reloj de **Orders** en la misma transacción (§2.4, B38). `Cancelled` y `Failed(stock_rejected)` no son terminales por deadline y no requieren esa segunda comprobación.

## 1.5 La reserva expira antes de registrarse en Orders

Escenario: Inventory confirmó `RESERVED` con `expiresAt = E`, pero la respuesta inicial llega o se persiste cuando `DB now >= E`. También cubre cualquier evidencia `RESERVED` con líneas `ACTIVE` cuyo `decision_time` post-lock de Orders sea `>= E`.

1. Llega `RESERVED` con el conjunto completo de líneas. Orders mantiene el lock de la fila del intento y usa un `decision_time` post-lock válido (§2.4).
2. Si `decision_time < E`, la evidencia puede seguir la validación E-R completa hacia `Active`; si `decision_time >= E`, **nunca** se escribe `Active`, aunque la respuesta recibida diga `ACTIVE`.
3. Orders consulta obligatoriamente el estado autoritativo con `GetReservationRequest(R, expiresAt)` usando la **misma** `reservationRequestId`. No crea una identidad nueva, no emite una nueva reserva y no crea otro intento.
4. Si `Get` devuelve el conjunto completo esperado, todas las líneas `ACTIVE`, ninguna terminal, `originalReleaseReason=null` y metadatos coherentes → transición no terminal a `Releasing + ReleasePending` con `closingReason=deadline` y `ReleaseReservationBatch(R, requestedReleaseReason=deadline, expiresAt)` con la misma `R`. Una mezcla de `ACTIVE` y terminales, o un motivo no nulo con líneas activas, es `UNKNOWN` + incidencia, sin cierre parcial (B23).
5. Si `Get` devuelve el conjunto completo esperado con todas las líneas terminales y `originalReleaseReason` válido → se aplica la validación E-B completa de §1.3 (incluida la compatibilidad estado/motivo y las combinaciones de `deadlineMismatch`) y la clasificación de §5.3. Si `decision_time < E` y la causa es `expired`/`deadline`, rige la regla 0 de §5.3: sin terminal, sin mutación de estado/reserva, reintento cuando `decision_time >= E`. Con `originalReleaseReason=expired` las líneas deben ser `EXPIRED`; con `deadline`/`cancelled`/`incident`/`explicit`/`integrity`, `RELEASED`.
6. `Get` con `expiresAt` autoritativo distinto de `E`, ausente, o con fingerprint/líneas/motivo incoherentes → `UNKNOWN`/integridad, nunca E-B ordinaria, `Active` ni `Expired`.
7. `HOLD_ACTIVE` o un resultado incompleto, timeout, error o cualquier lectura no concluyente → el intento permanece no terminal en `UNKNOWN`/evidencia insuficiente y lo recupera el worker con la misma `R` (`Get`/replay de `Reserve`/`Release` según estado), sin terminalizar ni activar.
8. Si la propia respuesta inicial es incompleta o desconocida, se aplica la misma regla: nunca `Active`; se conserva el intento no terminal recuperable por el worker con la misma identidad.

Orders nunca escribe `Active` con `decision_time >= E`, comprobado dentro de la transacción que actualiza el intento. Tampoco crea nuevas reservas ni reutiliza una identidad distinta para cerrar el hold tardío.

## 1.6 Conflicto de fingerprint

Inventory ya tiene la identidad `R` con otra huella. Implica que pudo ejecutar un efecto con parámetros distintos de los que Orders cree haber enviado.

No se hace: marcar `Failed`, liberar a ciegas, generar identidad nueva o permitir otro checkout.

Se hace: `reservationState=Pending`, `reservation_blocker=fingerprint_conflict` (interno; el contrato público lo presenta como `blocker=incident`, §4.7), `conflict_detected_at`, `conflict_expected_fingerprint`, `conflict_observed_fingerprint`, `conflict_mismatch ∈ {expires_at, lines, order_id, version}`. El intento sigue siendo el único no terminal.

Runbook:

1. `GetReservationRequest(R, expiresAt)` devuelve `outcome`, `expiresAt`, `fingerprint` y estado actual.
2. Comparar `(productId, quantity)` ejecutado con el snapshot.
3. Resolución:
   - hold con líneas distintas → esperar `expiresAt` o `ReleaseReservationBatch(R, requestedReleaseReason=incident, expiresAt)`; después `Released(originalReleaseReason=incident)` y `Failed(incident)`.
   - hold con las mismas líneas y metadatos distintos → **no adoptar**: rompería P3 y trasladaría la inconsistencia al pago. Liberar con `requestedReleaseReason=incident` y reiniciar con identidad nueva.
   - sin hold (`REJECTED`/`DEADLINE_PASSED`) → `None` y `Failed(incident)`.
4. Registrar `conflict_resolved_at` y `conflict_resolution`.

Alerta crítica `checkout_reservation_fingerprint_conflict` con `orderId`, `attemptId`, `reservationRequestId`, ambas huellas y el mismatch.

## 1.7 Expiración atómica por petición

### Un único camino de cierre, dos contratos de lock

El cierre tiene **dos operaciones con contrato de lock distinto** (B26):

| Operación | Contrato | Quién la usa |
|---|---|---|
| `closeRequest(reservationRequestId, requestedReleaseReason)` | Adquiere el lock de la petición (`SELECT ... FOR UPDATE`), deriva la política efectiva y delega; es el punto de entrada público | `ReleaseReservationBatch` |
| `closeLockedRequest(lockedRequest, effectiveReleaseReason)` | Exige que el lock de la petición ya esté adquirido; **nunca** vuelve a seleccionar ni bloquear la petición; aplica la política ya derivada | Sweep de expiración y `Release` después de bloquear |

`closeLockedRequest` es la única parte que cierra líneas, actualiza contadores, persiste `release_reason` y escribe Outbox. El argumento `effectiveReleaseReason` es la política que se aplica; `closeRequest` la deriva del `requestedReleaseReason` salvo que detecte `deadlineMismatch`, en cuyo caso usa `integrity`. El cierre escribe `inventory_reservation_requests.release_reason = effectiveReleaseReason` en la misma transacción local, de forma inmutable: si la petición ya estaba cerrada, no se reescribe y la respuesta devuelve ese valor como `originalReleaseReason`. Disparadores: `expired` (sweep), `deadline`, `cancelled`, `incident`. `explicit` existe en el contrato para una liberación operativa, pero el bloque 01 no la origina. `integrity` no es un disparador independiente: solo lo aplica `Release` cuando detecta `deadlineMismatch`.

### Estrategia de locking (única)

La v2 mezclaba "seleccionar con `SKIP LOCKED`" y "volver a bloquear con `FOR UPDATE`". Se fija una sola:

1. **Una petición por transacción.**
2. `BEGIN`.
3. `SELECT id FROM inventory_reservation_requests WHERE <candidata> ORDER BY expires_at LIMIT 1 FOR UPDATE SKIP LOCKED`.
4. Si no hay fila, `COMMIT` y fin del ciclo.
5. La fila ya está bloqueada por esta transacción: **no se vuelve a adquirir**. El sweep llama directamente a `closeLockedRequest`.
6. Bloquear los stock items de la petición en `product_id` ascendente.
7. `closeLockedRequest`: cerrar todas las líneas, persistir `release_reason` si es el primer cierre, actualizar contadores y escribir Outbox.
8. `COMMIT`.
9. Repetir el ciclo hasta que no haya candidatas o se alcance el presupuesto del ciclo.

La selección y el procesamiento comparten transacción: no hay ventana entre selección y cierre. `SKIP LOCKED` evita que dos workers esperen por la misma petición; la que ya está bloqueada se salta y se reintenta en el siguiente ciclo.

Alternativa descartada: seleccionar un lote de N con `SKIP LOCKED` y procesarlo entero en la misma transacción. Bloquearía N peticiones y luego N conjuntos de stock items, aumentando el riesgo de deadlock entre peticiones y alargando la transacción. Se descarta.

### Orden global de locks

```
inventory_reservation_requests   → fila de la petición (PK)
inventory_stock_items            → product_id ascendente
inventory_stock_reservations     → filas de la petición (por PK)
```

La reserva inserta la fila de petición primero y luego bloquea stock en orden ascendente. La liberación y la expiración bloquean la petición primero. La expiración no bloquea nunca dos peticiones a la vez.

### Deadlocks

- El orden global los previene entre operaciones de lote.
- `StockItemTransaction` mantiene el reintento de errores de concurrencia.
- Un deadlock agotado se traduce a `UNKNOWN` en Orders y no cierra el intento.

### Contadores y eventos

```
reserved := reserved - SUM(qty de reservas de R que pasan de active a expired/released)
```

Invariantes en la misma transacción:

```
reserved >= 0
reserved <= on_hand
reserved == SUM(qty de reservas active o confirmed_hold del stock item)
```

La transición depende de la **política efectiva de liberación** (`effectiveReleaseReason`), no del motivo de negocio que decidió Orders (`closingReason`):

| `effectiveReleaseReason` | Predicado sobre la reserva |
|---|---|
| `expired` (sweep) | `status = 'active' AND expires_at <= DB now` |
| `deadline` | `status = 'active' AND expires_at <= DB now` |
| `cancelled`, `incident`, `explicit` | `status = 'active'` (sin condición de deadline) |
| `integrity` (solo `Release` con `deadlineMismatch`) | `status = 'active'` (sin condición de deadline) |

`closingReason` es la decisión de negocio de Orders (`deadline`, `cancelled`, `incident`, `stock_rejected`). `effectiveReleaseReason` es la política que Inventory aplica en la transacción. En una discrepancia entre el `expiresAt` recibido y el persistido, `effectiveReleaseReason=integrity` y `deadlineMismatch=true`: se libera igualmente porque el deadline no es fiable y el cierre seguro prevalece. Orders **conserva** su `closingReason` y registra la incidencia; no se reescribe una cancelación o una expiración como `incident`.

### Motivo solicitado, aplicado y original (B18)

Inventory distingue tres valores y los expone por separado:

| Concepto | Significado | Cuándo existe |
|---|---|---|
| `requestedReleaseReason` | Motivo de la llamada actual | Siempre en `Release` |
| `effectiveReleaseReason` | Motivo que Inventory aplica **en esta transacción** | Solo si esta llamada cierra el hold |
| `originalReleaseReason` | Motivo con el que el hold se cerró realmente, ya persistido | Si el hold ya estaba cerrado |

Persistencia: `inventory_reservation_requests.release_reason` (nullable, inmutable una vez escrito) se escribe **en la misma transacción local** que cierra las reservas y los contadores. No se deduce del estado `released`/`expired`: el estado no permite reconstruir la causa. `originalReleaseReason` es ese valor persistido.

Reglas:

- Si la llamada cierra el hold, `effectiveReleaseReason` es la política aplicada (normalmente igual a la solicitada; `integrity` si hay discrepancia de deadline) y se persiste como `originalReleaseReason`.
- Si el hold ya estaba cerrado, la operación es `ALREADY_RELEASED`, `effectiveReleaseReason` es `null` y `originalReleaseReason` es el valor persistido. **Nunca** se devuelve el motivo solicitado como si hubiera sido el aplicado.
- Un replay no cambia el motivo original, los contadores ni los eventos.
- `GetReservationRequest` y el replay de `ReserveStockBatch` devuelven `originalReleaseReason` cuando el hold ya está cerrado. Si todas las líneas son terminales y el motivo persistido es `NULL`, la respuesta es `UNKNOWN`/incidencia: no hay evidencia de la causa.
- `requestedReleaseReason` y `effectiveReleaseReason` solo pueden diferir en la transacción que aplica `integrity`. En `ALREADY_RELEASED` no hay política aplicada, por eso `effectiveReleaseReason=null`.

`confirmed_hold` no se cierra en el bloque 01: pertenece a la frontera con pagos (§5.7).

Un segundo cierre sobre una petición ya cerrada afecta 0 filas y no tiene efecto: la idempotencia no depende del reloj, sino de la transición condicional desde `active`, del lock de la petición y de la actualización atómica de contadores y eventos. En `Release`, 0 filas con `requestedReleaseReason=deadline` y al menos una reserva `active` significa `HOLD_ACTIVE`, no un cierre idempotente; el sweep, en cambio, solo selecciona peticiones cuyo `expires_at` ya venció y no puede producir ese caso.

Consecuencia: una cancelación antes del deadline sí libera las reservas `active`; una expiración nunca libera una reserva vigente; una discrepancia de integridad libera aunque el deadline almacenado aún no haya vencido.

Los eventos se escriben en la misma transacción; el cierre de un lote publica todos o ninguno.

### Evento de liberación: `reason` en `inventory.stock_released` v1 (B46, aprobado)

**Decisión aprobada:** se añade `reason` **opcional** al payload de `inventory.stock_released` v1. Es **obligatorio en todo evento nuevo** y su valor es `effectiveReleaseReason`. La ausencia del campo solo es válida en eventos históricos y significa **desconocido**; no se infiere del estado `released`/`expired`, del nombre del evento ni del `closingReason` de Orders. No se crea un evento de expiración separado: una separación futura exigiría una versión nueva y aprobación explícita.

Reglas normativas:

- El cierre persiste `release_reason` en la misma transacción local que cierra las reservas y los contadores, **antes** de construir y publicar el evento. El evento se construye a partir del valor persistido, no de un parámetro efímero de la llamada.
- `reason` es el `effectiveReleaseReason` de esa transacción (`expired`, `deadline`, `cancelled`, `incident`, `explicit`, `integrity`), nunca el `requestedReleaseReason` ni el `closingReason` de Orders.
- Un replay o `ALREADY_RELEASED` no republica el evento ni cambia `reason`; el evento original es inmutable y conserva la causa realmente aplicada.
- Un evento histórico sin `reason` se consume como desconocido: no se trata como expiración, ni como liberación explícita, ni como error de contrato. Un consumidor no puede reconstruir la causa desde el estado de la reserva.
- El campo es aditivo y compatible con el envelope v1; los consumidores actuales que ignoran campos desconocidos no se rompen. Si un consumidor futuro lo exige, se evalúa una versión 2 con `reason` requerido, no un segundo evento.
- La aprobación es **documental**: no se modifica código, migración, payload ni contrato implementado en esta revisión. La implementación se hará en el bloque que corresponda y con pruebas de payload.

Cambios de implementación requeridos (cuando se apruebe el plan):

| Componente | Cambio |
|---|---|
| `ReservationReleasedDomainEvent` | Aceptar y exponer `reason`; validar el conjunto cerrado de valores y conservar la compatibilidad de construcción |
| `toPrimitives()` / `fromPrimitives()` | Incluir/leer `reason`; tolerar su ausencia en eventos históricos y no inventar un valor |
| `StockItem::releaseReservation()` y `StockReservation::release()` | Recibir la causa efectiva y propagarla al evento; no deducirla del estado |
| `StockItemIntegrationEventMapper` | Mapear `reason` al payload de `inventory.stock_released` |
| `database/migrations/...inventory_stock_reservations...` | Añadir `release_reason` a `inventory_reservation_requests` (nullable, inmutable una vez escrito) en la migración del bloque que implemente el cierre; no rellenar históricos |
| `docs/architecture/inventory-integration-events.md` §4.4 | Documentar el campo, su obligatoriedad en eventos nuevos y la semántica de ausencia |
| Consumidor `InventoryStockProjectionSubscriber` | No requiere cambio funcional; probar que un payload con `reason` no rompe la proyección |
| Tests de mapper y payload | Actualizar el JSON exacto y añadir casos con `reason`, sin `reason` histórico y con valor inválido |

La decisión queda registrada en §10.2 como aprobada y pendiente de implementación; no se declara implementada ni se modifica el contrato externo en esta revisión.

## 1.8 Contrato de `Idempotency-Key`

| Aspecto | Decisión |
|---|---|
| Ámbito | `(order_id, endpoint, idempotency_key)`, único por pedido y endpoint |
| Persistencia | `orders_checkout_idempotency`: `request_fingerprint`, `attempt_id` nullable, `response_status`, `response_body`, `created_at`, `expires_at` |
| Huella HTTP | SHA-256 de método + ruta normalizada + cuerpo canónico; sin cabeceras volátiles |
| Misma clave, mismo contenido | Si la fila de idempotencia tiene `response_status` y `response_body` persistidos: devolver exactamente esos valores de estado y cuerpo con `Idempotent-Replayed: true`, sin evaluar elegibilidad, sin llamar a Inventory y sin crear ningún intento ni efecto. Si `response_status` y `response_body` son `NULL` por interrupción tras el commit del intento: no crear intento, no reclamar lease, no llamar a Inventory y no evaluar elegibilidad; leer el estado autoritativo del intento existente, construir la primera respuesta real desde ese estado (`202` si el intento es no terminal `Pending`/`Releasing`; `200` si está `Active` o terminal), persistirla mediante actualización condicional `WHERE response_status IS NULL AND response_body IS NULL` y, si la actualización afecta 1 fila, enviarla sin `Idempotent-Replayed: true`; si afecta 0 filas, releer la fila de idempotencia y devolver exactamente la respuesta canónica persistida con `Idempotent-Replayed: true`, descartando la respuesta candidata local.
| Misma clave, contenido distinto | `422 idempotency_key_reuse`, sin efectos, **incluso si la respuesta histórica era un `409`** |
| Intento `Pending`/`Releasing` | La misma clave devuelve `202` con el intento actual; una clave distinta devuelve `409 active_checkout_attempt` |
| Intento terminal | Para iniciar otro checkout, clave nueva; la clave antigua sigue devolviendo su respuesta **solo si la huella coincide** |
| Retención | 24 h desde la creación, configurable; purga periódica |
| Clave ausente o inválida | `422 idempotency_key_required` / `422 invalid_idempotency_key` |

### Orden normativo de resolución (B32/B35)

Con el pedido ya identificado (`404` previo si no existe), la resolución sigue este orden y no otro:

1. Validar el formato de `Idempotency-Key` (`8..255` caracteres): `422 idempotency_key_required` o `422 invalid_idempotency_key` antes de buscar nada.
2. Buscar la clave en `(order_id, endpoint)`.
3. Si existe, comparar `request_fingerprint`.
4. Huella distinta → `422 idempotency_key_reuse`, **sin leer ni replicar la respuesta histórica** y sin evaluar elegibilidad. Un `409` persistido bajo esa clave no se replica con contenido distinto.
5. Huella igual → si `response_status`/`response_body` están persistidos, replay literal de la respuesta persistida (incluido el `409` histórico); si son `NULL` tras el commit del intento, protocolo de primera respuesta canónica de §1.9. No se rerenderiza el intento actual ni se construye una segunda respuesta provisional.
6. Si la clave no existe → evaluar elegibilidad.
7. Elegible → crear intento, snapshot y clave. No elegible por otro intento no terminal → persistir `409 active_checkout_attempt`.

La huella es el discriminador de contenido; el replay histórico nunca la sustituye. Este orden es el mismo para la primera petición y para cualquier reintento.

### Qué se persiste y qué no (corrección B9)

| Respuesta | ¿Se persiste? | Motivo |
|---|---|---|
| `202` (intento creado o en cierre: `Pending`/`Releasing`) | Sí, con `attempt_id` | Primera respuesta canónica persistida; el replay es literal y no rerenderiza el estado actual |
| `200` (intento `Active`/terminal) | Sí, con `attempt_id` | Primera respuesta canónica persistida; el replay es literal y no rerenderiza el estado actual |
| `409 active_checkout_attempt` | **Sí**, con `attempt_id=NULL` y el id del intento en conflicto en el cuerpo | Depende de estado mutable: sin persistirlo no se puede prometer replay literal |
| `422 idempotency_key_reuse` | No | Es la lectura de la fila existente; reproducible por construcción |
| `404` pedido inexistente | No | No hay pedido al que asociar la clave; el mismo `404` se reproduce |
| `422` de validación de cuerpo | No | Determinista, no depende de estado |

### Semántica del replay

- La respuesta persistida es inmutable y se replica literalmente. Un `202` persistido que luego pasó a `Active` o terminal sigue devolviendo exactamente ese `202` con `Idempotent-Replayed: true`; un `200` persistido devuelve exactamente su cuerpo histórico. No se rerenderiza el estado actual del intento.
- Si `response_status` y `response_body` son `NULL` por interrupción tras el commit del intento, no se crea intento, no se reclama lease, no se llama a Inventory y no se evalúa elegibilidad. Se lee el estado autoritativo del intento existente y se construye la primera respuesta real: `202` si el intento es no terminal `Pending`/`Releasing`; `200` si está `Active` o terminal. Se persiste mediante actualización condicional `WHERE response_status IS NULL AND response_body IS NULL` y, si afecta 1 fila, se envía sin `Idempotent-Replayed: true`; si afecta 0 filas, se relee la fila y se devuelve exactamente la respuesta canónica persistida con `Idempotent-Replayed: true`, descartando la respuesta candidata local.
- Si dos procesos compiten por completar la respuesta, solo uno afecta la actualización condicional; el perdedor relee y devuelve la respuesta persistida con `Idempotent-Replayed: true`. Nunca se envía un resultado local alternativo ni una segunda respuesta provisional.
- `409` persistido: se replica literal **solo si la huella de la petición coincide**. Si el intento en conflicto ya terminó, el cliente debe usar una clave nueva. Esta es la excepción B27. Con huella distinta no hay replay: aplica el `422 idempotency_key_reuse` del orden normativo (B32).
- `404`/`422`: se recalculan; son deterministas.
- `GET /orders/{orderId}/checkout` siempre lee el estado actual del intento, no participa en este protocolo y no modifica la fila de idempotencia.

### Concurrencia y transacción

Ambas peticiones se serializan en el lock de `orders`. Si la clave ya existe, la segunda lee la fila confirmada, compara la huella y hace replay literal, aplica el protocolo de primera respuesta canónica o devuelve `422`; nunca evalúa elegibilidad antes de esa comparación. El `409` se inserta y se confirma en la misma transacción en la que se detecta: no hay respuesta dependiente de estado que se devuelva sin persistir. La pareja `response_status`/`response_body` se escribe en una sola sentencia condicional atómica sobre la fila única de idempotencia; no existe una ventana con solo uno de los dos campos escrito. La transición del intento es independiente de la persistencia de la respuesta y el worker nunca escribe idempotencia (§1.9).

### Distinción con `409 reservation_request_conflict`

`409 active_checkout_attempt` es un rechazo normal del endpoint y se persiste. `409 reservation_request_conflict` es una incidencia interna de Inventory y **nunca** se propaga como `409` al cliente: el checkout responde `202` con `blocker=incident` (interno: `reservation_blocker=fingerprint_conflict`) mientras el intento siga `Pending`. La separación interno/público se define en §4.7 (B33/B34).

## 1.9 Petición HTTP y worker de recuperación

> **Nombres de columnas:** en los fragmentos SQL y en las guardas de este documento, `lease_token`, `lease_until` y `next_attempt_at` son abreviaturas de `reservation_lease_token`, `reservation_lease_until` y `reservation_next_attempt_at` (§1.12). La misma correspondencia se aplica a los diagramas.

### Adquisición inicial y reclamación posterior (B22)

Hay dos momentos distintos y no intercambiables:

| Momento | Quién | Cómo se obtiene el token | Transacción |
|---|---|---|---|
| Creación del intento | Proceso HTTP que atiende el checkout | Se genera y se persiste `reservation_lease_token` en el `INSERT` inicial | La misma que crea el intento |
| Recuperación | Worker | `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE` solo si el lease está vencido o liberado | Transacción de claim |

- El creador **conserva** el token del `INSERT` y lo usa para la primera llamada a Inventory. No vuelve a reclamar su propio intento en una segunda transacción: hacerlo podría sustituir un lease todavía válido.
- El worker solo puede reclamar cuando `lease_until IS NULL` o `lease_until < UTC_TIMESTAMP()`. Nunca sustituye un lease vigente.
- Si el creador agota su presupuesto o pierde la respuesta, limpia el lease **condicionado por su token** y fija `next_attempt_at`; solo entonces el intento queda disponible para recuperación.
- La cancelación invalida el lease bajo el lock de `orders` (§1.11), no mediante el claim.
- Una petición HTTP posterior con la misma `Idempotency-Key` **y la misma huella** hace replay literal de la respuesta persistida o, si `response_status`/`response_body` son `NULL`, aplica el protocolo de primera respuesta canónica de §1.8/§1.9; no reclama el intento, no crea otro intento ni llama a Inventory. `GET` lee el estado actual y no modifica la idempotencia.

### Claim del worker (corrección B4)

`UPDATE ... FOR UPDATE SKIP LOCKED` no existe en MySQL: `FOR UPDATE` es una lectura bloqueante. El claim correcto es una transacción explícita:

```sql
BEGIN;

SELECT id
FROM checkout_attempts
WHERE (
        (status = 'awaiting_payment' AND reservation_state = 'pending')
     OR (status = 'awaiting_payment' AND reservation_state = 'active'
         AND reservation_deadline <= UTC_TIMESTAMP())
     OR (status = 'releasing' AND reservation_state = 'pending'
         AND closing_reason = 'cancelled')
     OR (status = 'releasing' AND reservation_state = 'active')
     OR (status = 'releasing' AND reservation_state = 'release_pending')
      )
  AND next_attempt_at <= UTC_TIMESTAMP()
  AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP())
ORDER BY next_attempt_at
LIMIT :batch
FOR UPDATE SKIP LOCKED;

UPDATE checkout_attempts
SET lease_token = :token,
    lease_until = TIMESTAMPADD(SECOND, :leaseSeconds, UTC_TIMESTAMP())
WHERE id IN (:ids);

COMMIT;
```

- El `SELECT ... FOR UPDATE` bloquea las filas seleccionadas hasta el commit; dos workers no pueden reclamar la misma.
- Las filas bloqueadas por otro worker se saltan y quedan para el siguiente ciclo.
- El `UPDATE` no necesita `FOR UPDATE`: la fila ya está bloqueada por esta transacción.
- Todas las comparaciones de lease y `next_attempt_at` usan el reloj de base de datos.
- El lease usa `<` (sigue vigente en el instante exacto); el deadline de negocio usa `>=` (vencido en el instante exacto). Son comparaciones distintas a propósito.
- `:token` es un UUIDv4 distinto por claim de recuperación; nunca se reutiliza el token del creador.
- El claim no adquiere el lease inicial: ese ya está escrito por la transacción de creación. Solo reclama intentos cuyo lease venció o se liberó.

### Ejecución

1. Claim (arriba).
2. Seleccionar la operación según el estado **completo** del intento, no solo `reservation_state` (B13):

   | Estado del intento | `reservation_state` | Operación |
   |---|---|---|
   | `AwaitingPayment` | `Pending` | `ReserveStockBatch` (replay idempotente) |
   | `Releasing` | `Pending` | **Solo** `GetReservationRequest` (B28: `closing_reason='cancelled'` obligatorio) |
   | `Releasing` | `Active` | `ReleaseReservationBatch` |
   | (cualquiera no terminal) | `ReleasePending` | `ReleaseReservationBatch` |
   | `AwaitingPayment` | `Active` | Con `DB now < expiresAt`, nada: espera de pago (bloque 02). Con `DB now >= expiresAt`, `ReleasePending` + `Releasing` y `ReleaseReservationBatch` |

   En `Releasing + Active` la solicitud se registra primero como `ReleasePending` en una transacción corta y después se llama a Inventory: una caída entre ambos pasos deja un hold con intención de cierre, no un hold huérfano. `Releasing + Pending` solo puede existir con `closing_reason='cancelled'`; cualquier otra combinación es una violación de invariante y se trata como `UNKNOWN`/incidencia.

   **Reserva inicial tardía:** si el replay de `AwaitingPayment + Pending` devuelve `RESERVED` con líneas `ACTIVE` y el `decision_time` post-lock de Orders es `>= expiresAt`, nunca se escribe `Active`. Orders llama obligatoriamente a `GetReservationRequest(R, expiresAt)` con la misma `reservationRequestId`: si todas las líneas esperadas siguen `ACTIVE`, pasa a `Releasing + ReleasePending` con `closingReason=deadline` y ejecuta `ReleaseReservationBatch(R, requestedReleaseReason=deadline, expiresAt)` sin crear reservas nuevas; si el estado autoritativo ya es terminal, aplica la validación E-B completa de §1.3 y §5.3; si el resultado es incompleto o desconocido, el intento permanece no terminal en `UNKNOWN` y lo recupera el worker con la misma `R`.

3. Llamada a Inventory **fuera** de la transacción, con timeout acotado.
4. Actualización condicional por el tuple completo (abajo).
5. `COMMIT`.

### Guardas de escritura (corrección B12)

Toda escritura de resultado se condiciona por el tuple completo de origen, no solo por el estado de reserva:

| Desde | Hacia | Condición `WHERE` |
|---|---|---|
| `AwaitingPayment + Pending` | `Active` | `status='AwaitingPayment' AND reservation_state='Pending' AND closing_reason IS NULL AND lease_token=:token` |
| `AwaitingPayment + Pending` | `ReleasePending` | idem |
| `AwaitingPayment + Pending` | `None` + `Failed` | idem |
| `AwaitingPayment + Pending` | `None` + `Expired` | idem + `AND reservation_deadline <= :decision_time` |
| `AwaitingPayment + Pending` | `Released` + terminal (hold ya cerrado) | idem |
| `AwaitingPayment + Active` | `ReleasePending` | `status='AwaitingPayment' AND reservation_state='Active' AND closing_reason IS NULL AND reservation_deadline <= UTC_TIMESTAMP() AND lease_token=:token` |
| `Releasing + Pending` | `ReleasePending` | `status='Releasing' AND reservation_state='Pending' AND closing_reason='cancelled' AND lease_token=:token` |
| `Releasing + Pending` | `None`/`Released` + `Cancelled` | idem |
| `Releasing + Active` | `ReleasePending` | `status='Releasing' AND reservation_state='Active' AND closing_reason=:expected AND lease_token=:token` |
| `Releasing + ReleasePending` | `Released`/`None` + terminal | `status='Releasing' AND reservation_state='ReleasePending' AND closing_reason=:expected AND lease_token=:token` |

`:expected` pertenece a `{cancelled, deadline, incident}`; no se admite un valor comodín. Cada escritura declara el cierre concreto que espera.

Toda escritura cuyo terminal sea `Expired` añade `AND reservation_deadline <= :decision_time` a la guarda, tanto desde `AwaitingPayment + Pending` como desde `Releasing + ReleasePending`. `:decision_time` se captura con una sentencia `SELECT UTC_TIMESTAMP(6)` **después** de adquirir el lock de la fila del intento y **antes** del `UPDATE`, en la misma transacción; el lock se mantiene hasta el `COMMIT`. La condición pertenece al mismo `UPDATE` que escribe el terminal; no se ejecuta en un `SELECT` previo fuera de la transacción, no se calcula antes de esperar el lock, no se sustituye por una comprobación en PHP y no se usa `UTC_TIMESTAMP()` dentro del `UPDATE` para decidir el deadline. La misma secuencia se usa en HTTP y en el worker; si el `UPDATE` afecta 0 filas, no se terminaliza y se reintenta (§2.4, B42). En la ruta directa desde `AwaitingPayment + Pending`, el mismo `UPDATE` fija `closing_reason='deadline'` y la guarda exige que siga siendo `NULL`; una cancelación concurrente que ya fijó `cancelled` no se sobrescribe. No se escribe `Expired` con el reloj de Inventory solo (B37/B38).

La guarda no terminal `AwaitingPayment + Active → Releasing + ReleasePending` conserva `UTC_TIMESTAMP()` y, por tanto, la semántica conservadora de B49: si esa sentencia empieza antes de `E` y espera el lock hasta después, afecta 0 filas y se reintenta. No escribe un terminal y no se le exige `decision_time`. B42/T4b mantienen el protocolo post-lock aprobado para `Expired`; la v15 precisa además que el **protocolo uniforme de escritura terminal** se aplica a todos los caminos terminales (`Expired`, `Failed`, `Cancelled`): row lock de la fila del intento, lectura independiente de `decision_time` después del lock, guardas de tuple/lease y `UPDATE` condicional en la misma transacción; si afecta 0 filas, se relee el estado autoritativo y nunca se repite la escritura con el mismo token/lease. La guarda temporal `reservation_deadline <= :decision_time` solo es específica de `Expired`; no cambia la clasificación de `Failed`/`Cancelled`.

`ReleasePending` solo persiste bajo `Releasing`. Puede alcanzarse desde:

- `AwaitingPayment + Pending` → `Releasing + ReleasePending` (deadline o incidencia con evidencia de hold);
- `AwaitingPayment + Active` → `Releasing + ReleasePending` (deadline vencido con hold vigente);
- `Releasing + Pending` → `Releasing + ReleasePending` (la recuperación encontró un hold);
- `Releasing + Active` → `Releasing + ReleasePending` (cierre ya decidido).

No hay otra transición de entrada. La fila persistida siempre tiene `status='Releasing'`, y por eso la guarda terminal lo exige. Ninguna fila de la tabla omite `status`: el tuple completo es obligatorio para toda escritura de resultado. Al pasar a `ReleasePending`, `next_attempt_at=UTC_TIMESTAMP()`; el lease se conserva si el mismo worker libera en el ciclo y se limpia si debe reclamar otro.

Reglas:

- `closing_reason IS NULL` es obligatorio para cualquier avance a `Active` o a un terminal de negocio (`Failed`/`Expired`) desde `AwaitingPayment`.
- Si la cancelación ya fijó `closing_reason`, la única escritura permitida es de cierre.
- La guarda terminal desde `ReleasePending` exige `status='Releasing'`; ningún otro estado de intento puede escribir ese terminal.
- 0 filas ⇒ otro proceso avanzó. Se relee y se responde el estado actual; nunca se repite la escritura con el mismo token.
- El resultado de una operación iniciada antes de una decisión de cierre **no puede reabrir** el checkout.
- La misma guarda se aplica al worker: no hay una regla distinta para HTTP y recuperación.

### Invalidación del lease al cancelar (B12)

La cancelación, bajo el lock de `orders`, invalida el lease en la misma transacción:

```sql
UPDATE checkout_attempts
SET status = 'Releasing',
    closing_reason = 'cancelled',
    lease_token = NULL,
    lease_until = NULL,
    next_attempt_at = UTC_TIMESTAMP()
WHERE id = ?
  AND status = 'AwaitingPayment';
```

Rotar a `NULL` invalida cualquier token en vuelo: la respuesta HTTP antigua no cumple `lease_token = :token` y no puede escribir `Active`. El claim del worker ya admite `lease_until IS NULL`.

Si la cancelación ocurre con `reservation_state='Active'`, el `UPDATE` mantiene `Active` y el worker ejecuta la liberación.

| Situación | HTTP | Worker |
|---|---|---|
| Claim | Al crear el intento escribe `lease_token` y `lease_until` | Claim de arriba |
| Llamada | Una sola, presupuesto acotado | Una por ciclo |
| Update | Condicional por tuple y token | Igual |
| 0 filas | Releer y responder el estado autoritativo; no sobrescribir | Descartar resultado, telemetría, no reintentar en el ciclo |
| Lease perdido | No escribir | No escribir |

- Las transiciones son monótonas: un worker obsoleto no puede devolver `Released` a `Active`.
- Si el HTTP supera su presupuesto, el worker puede reclamar y duplicar la llamada. Es aceptable: Inventory es idempotente.
- El HTTP nunca mantiene el lock de `orders` durante la llamada.

### Ciclo de vida del lease y `next_attempt_at` (ajuste 2)

| Momento | Lease | `next_attempt_at` |
|---|---|---|
| Creación del intento (`Pending`) | `lease_token` + `lease_until = now + budget`, escritos por el proceso HTTP en el `INSERT` inicial | `now` |
| Resultado resuelto `Active` | Se limpia (`NULL`) en la misma transacción | `next_attempt_at = expiresAt`: el worker debe reclamar el intento al vencer el deadline |
| Resultado terminal (`Failed`, `Expired`, `Cancelled`) | Se limpia (`NULL`) en la misma transacción | Se limpia (`NULL`) |
| Respuesta desconocida | Se limpia condicionado por `lease_token=:creatorToken` | `now + backoff` (1/5/15/60/300 s) |
| Paso a `ReleasePending` sin liberar en el mismo ciclo | Se limpia | `now` (el worker puede reclamar de inmediato) |
| Paso a `ReleasePending` y liberación en el mismo ciclo | Se **conserva** el lease del worker | `now` |
| Caída del proceso | Vence por tiempo | Sin cambio |

Reglas:

- La limpieza del lease ocurre en la misma actualización condicional que cambia el estado: no hay ventana con estado nuevo y lease viejo.
- Si el creador no va a escribir el resultado, limpia el lease con `WHERE lease_token=:creatorToken`; si afecta 0 filas, otro proceso ya lo reclamó y no debe insistir.
- Al escribir `Active`, `next_attempt_at` se fija en `expiresAt`; sin ese valor el claim no seleccionaría el intento al vencer el deadline.
- Si el mismo worker va a escribir el terminal tras `ReleasePending`, conserva el token: la guarda de escritura lo exige. Si no, se limpia para que otro worker reclame.
- `next_attempt_at` se calcula con el reloj de base de datos.
- Tras `HOLD_ACTIVE`, `NOT_FOUND NOT_STABLE` o `UNKNOWN`, el worker fija `next_attempt_at` con backoff; para `HOLD_ACTIVE` y `NOT_FOUND NOT_STABLE` usa `expiresAt`, porque solo pueden resolverse en el deadline. No reintenta en el mismo ciclo.
- Un intento nunca queda esperando por un lease vencido que nadie limpia: el predicado de claim ya incluye `lease_until < now`.
- El lease (30 s por defecto) supera el timeout de la llamada (10 s); si el proceso muere, vence y el worker reclama sin esperar una limpieza que nunca llegará.
- Si el HTTP termina con `202` y deja el lease limpio con `next_attempt_at=now`, el worker puede retomar en el siguiente ciclo sin esperar 30 s.

### Protocolo de primera respuesta canónica y carrera POST/retry

Todo proceso —el POST original, un retry HTTP o cualquier proceso que complete o envíe la respuesta— usa el siguiente protocolo:

1. **Independencia de la transición:** la transición del intento (resultado de Inventory) se persiste de forma independiente con su guarda condicional de tupla/lease. Que la respuesta HTTP ya esté persistida no cancela ni sustituye la aplicación del resultado de Inventory al intento; el intento puede pasar a `Active` o terminal aunque la respuesta HTTP canónica ya sea un `202` histórico.
2. **Escritura condicional atómica de la respuesta:** sobre la fila única de idempotencia:
   `UPDATE ... SET response_status=?, response_body=? WHERE order_id=? AND endpoint=? AND idempotency_key=? AND request_fingerprint=? AND response_status IS NULL AND response_body IS NULL`.
   InnoDB bloquea la fila durante la actualización; `response_status` y `response_body` son una pareja inseparable.
3. **1 fila afectada:** ese proceso es el primero en persistir la respuesta; envía su respuesta candidata sin `Idempotent-Replayed: true`.
4. **0 filas o respuesta ya existente:** relee la fila de idempotencia; si `response_status`/`response_body` están persistidos, devuelve exactamente esos valores con `Idempotent-Replayed: true` y descarta su resultado local alternativo. No construye ni envía otra respuesta.
5. **0 filas y campos aún `NULL`:** condición de invariante/error de lectura; no se inventa una segunda respuesta provisional ni se sobrescribe nada.
6. **Inmutabilidad y `GET`:** la respuesta persistida es inmutable; `GET` siempre lee el estado actual del intento y no participa en este protocolo ni modifica idempotencia.
7. **Worker:** el worker de recuperación nunca escribe la fila de idempotencia.

| Escenario | Resultado |
|---|---|
| Original sigue ejecutándose; retry encuentra respuesta `NULL`; retry gana y persiste `202`; original termina con resultado que produciría `200` | El retry envía `202` sin replay. El original puede aplicar su transición de intento a `Active`/terminal; al intentar persistir su `200`, la actualización condicional afecta 0 filas; relee y recibe el `202` persistido; debe devolver exactamente ese `202` con `Idempotent-Replayed: true`. No envía el `200` local. `GET` devuelve `200` actual. |
| Original persiste primero su `200`; retry encuentra la respuesta al leer o pierde la actualización condicional | El retry devuelve exactamente el `200` persistido con `Idempotent-Replayed: true`. El original envía su `200` sin replay. |
| Retry persiste primero `202`; original muere antes de terminar | Permanece el `202` persistido. El worker resuelve el intento; un POST posterior con misma clave/huella devuelve el `202` literal con replay; `GET` muestra el estado actual. |
| Ambos intentan persistir respuesta simultáneamente | La actualización condicional y el lock de fila garantizan un único ganador. El perdedor relee y devuelve exactamente la respuesta persistida con replay. |
| Original muere antes de persistir respuesta | La fila conserva `response_status/body=NULL`; el lease vence; el worker recupera con la misma `R`/huella y sin segunda reserva. El retry HTTP completa la primera respuesta real desde el estado autoritativo y la persiste condicionalmente; no marca replay si gana. |
| Dos retries compiten con respuesta `NULL` | Uno gana la actualización y envía su respuesta sin replay; el otro afecta 0 filas, relee y envía la misma respuesta con `Idempotent-Replayed: true`. |
| Dos peticiones con misma clave compiten por un `409` persistido | La unicidad de la clave y la transacción de detección garantizan una sola fila; el perdedor relee la respuesta `409` persistida y la replica literal con la huella coincidente. |

## 1.10 Semántica definitiva de `reservationState`

| Valor | Significado exacto | Evidencia |
|---|---|---|
| `None` | No hay hold y **no hubo** hold confirmado. Puede existir una petición histórica `REJECTED`/`DEADLINE_PASSED`, o ninguna. | E-A |
| `Pending` | Hay identidad de petición y no hay prueba de ausencia de hold. Incluye no enviada, enviada sin respuesta y conflicto en investigación. | Ninguna |
| `Active` | Hold vigente en todas las líneas y `DB now < expiresAt`. Evidencia perecedera. | E-R |
| `ReleasePending` | Se solicitó el cierre y su resultado es desconocido: puede quedar hold. | Solicitud emitida |
| `Released` | Hubo hold y se verificó que ya no existe. `originalReleaseReason` indica la causa real del cierre. | E-B |
| `ConfirmedHold` | Hold confirmado sin expiración. No alcanzable en el bloque 01 (§5.7). | Evidencia de confirmación (bloque 02) |

`None` frente a `Released` es ahora objetivo: si la petición nunca se ejecutó, `None`; si se ejecutó y llegó a reservar, `Released`.

`Pending` nunca se cierra por reloj. `Active` nunca se escribe con `now >= expiresAt`. `Released` nunca se escribe sin E-B.

## 1.11 Cancelación y cierre (correcciones B2 y B10)

### Regla

La cancelación es una **decisión de cierre**, no una prueba de ausencia de hold. Por eso:

- `AwaitingPayment + Pending` + cancelación → `Releasing + Pending` con `closingReason=cancelled`.
- La incertidumbre se conserva: `Releasing + Pending` es un estado transitorio válido y **no terminal**.
- La recuperación resuelve:
  - hold existente → `ReleasePending` → `Released` → `Cancelled + Released`.
  - sin hold (E-A) → `None` → `Cancelled + None`.
  - desconocido → permanece `Releasing + Pending`.

`Releasing` admite oficialmente `Pending`, `Active` y `ReleasePending`. `Releasing + Released` no persiste: el paso a `Released` y el estado terminal se escriben en la misma transacción.

**Restricción B28:** `Releasing + Pending` solo puede existir con `closing_reason='cancelled'`. Es el estado de una cancelación cuya reserva aún no se conoce. Un intento `Releasing + Pending` con otro `closing_reason` es una violación de invariante: no se recupera con la regla de cancelación ni se terminaliza como `Cancelled`; se registra incidencia y se trata como `UNKNOWN`. Las otras rutas de cierre usan `Releasing + Active` o `Releasing + ReleasePending`.

La transacción de cancelación fija `closing_reason='cancelled'` e **invalida el lease** (`lease_token=NULL`) bajo el lock de `orders` (§1.9). Cualquier respuesta de reserva iniciada antes de esa transacción falla su guarda y no puede escribir `Active`: el resultado de una operación anterior a la cancelación no reabre el checkout.

### Matriz completa

| `closingReason` | Estado del pedido | Estado del intento | `reservationState` | Cuándo |
|---|---|---|---|---|
| `stock_rejected` | `pending` | `Failed` | `None` | Inventory rechazó por stock |
| `deadline` | `pending` | `Expired` | `None` | Deadline vencido sin hold |
| `deadline` | `pending` | `Expired` | `Released` | Había hold y se cerró |
| `deadline` | `cancelled` | `Expired` | `None`/`Released` | La cancelación no reabre un cierre ya decidido por deadline |
| `cancelled` | `cancelled` | `Cancelled` | `None` | Cancelación sin hold |
| `cancelled` | `cancelled` | `Cancelled` | `Released` | Cancelación con hold cerrado |
| `incident` | `pending` | `Failed` | `None` | Conflicto resuelto sin hold |
| `incident` | `pending` | `Failed` | `Released` | Conflicto resuelto con hold liberado |
| `incident` | `cancelled` | `Failed` | `None`/`Released` | El pedido se canceló después de decidirse el cierre por incidencia; el `closingReason` no se reescribe |

La matriz asume que `originalReleaseReason` corresponde al `closingReason` de la fila. Si no coincide, la tabla de clasificación terminal de §5.3 decide y se registra la discrepancia; el `closingReason` no se reescribe. En particular: `originalReleaseReason=cancelled` produce `Cancelled` aunque el `closingReason` sea `deadline` o `incident`; una discrepancia de deadline en un cierre por `deadline` produce `originalReleaseReason=integrity` y `Failed(incident)`; y `originalReleaseReason ∈ {incident, explicit, integrity}` con `closingReason=deadline` produce `Failed(incident)`, no `Expired`.

Las filas con terminal `Expired` exigen además que el reloj de Orders ≥ `expiresAt` en la transacción del terminal y evidencia E-A (sin hold) o E-B (hold cerrado con `expired`/`deadline`). Si el reloj de Orders aún no llegó, la fila no terminaliza: el intento permanece `Pending`/`ReleasePending` con reintento (§5.3, B37/B38).

### Matriz de escenarios: cancelación, ausencia y hold tardío (B41)

Esta matriz responde a una pregunta concreta: para cada evidencia, qué puede hacer Orders sin convertir un desconocimiento en ausencia y sin permitir que un hold aparezca después de un terminal. `t_I` y `t_O` son los relojes de Inventory y Orders; `E` es `expiresAt`. Las filas de cancelación usan `Releasing + Pending` porque la cancelación ya fijó `closingReason=cancelled`; las filas 4, 5, 9 y 10 admiten también un cierre por deadline, que mantiene `AwaitingPayment + Pending` hasta que se decide. Un intento con `closingReason=cancelled` no puede seguir en `AwaitingPayment`. Si el cierre decidido fue `deadline` o `incident`, la precedencia de §5.3 impide reescribirlo. «—» significa que no hay terminal o motivo público todavía.

| # | Escenario | Estado del intento | Evidencia | Operación permitida | Terminal permitido | `reason` | Reintento | Riesgo de reserva tardía |
|---|---|---|---|---|---|---|---|---|
| 1 | Ambos relojes antes de `E`; petición en vuelo o no concluyente | `Releasing + Pending` | Ninguna; `Get` → `NOT_STABLE` o `UNKNOWN` | `Get`; `Release(cancelled)` solo si aparece hold; nunca `ReserveStockBatch` | Ninguno | — | Backoff; reevaluar tras `E` de Inventory | Sí, hasta que Inventory cierre la ventana; al no haber terminal `None`, el hold se libera si aparece. No puede aparecer después de `ABSENT_STABLE` (B41) |
| 2 | Inventory antes que Orders (`t_I >= E > t_O`, solo con desfase de relojes o failover); cancelación | `Releasing + Pending` o `Releasing + Active` | `NOT_FOUND STABLE`, o `REJECTED`/`DEADLINE_PASSED`; o E-B | `Get`; `Release(cancelled)` si hay hold; terminal con E-A/E-B | `Cancelled + None` (E-A) o `Cancelled + Released` (E-B) | `cancelled` | Ninguno si terminal; si `UNKNOWN`, backoff | **No** con `ABSENT_STABLE`: P y T1/T2/T4 impiden un hold posterior. `Cancelled` no usa el reloj de Orders |
| 3 | Orders antes que Inventory (`t_O >= E > t_I`); cancelación | `Releasing + Pending` o `Releasing + Active` | `NOT_STABLE`/`UNKNOWN`; `REJECTED`; si hay hold, E-R/E-B | `Get`; `Release(cancelled)` si hay hold; no cerrar `None` por ausencia | `Cancelled + Released` con E-B; `Cancelled + None` solo con E-A `REJECTED`; nunca por ausencia antes de `t_I >= E`; `Expired` no aplica por precedencia | `cancelled` | Hasta que Inventory alcance `E` si la evidencia es ausencia; un `REJECTED` no espera deadline; `Released` no espera deadline | Si no hay `REJECTED` ni E-B, aún puede confirmarse un hold: no hay terminal prematuro. Se libera al aparecer y no reaparece tras E-B |
| 4 | Ambos después de `E` (`t_I >= E`, `t_O >= E`) | `Releasing + Pending` (cancelación) o `AwaitingPayment + Pending` (deadline) | `ABSENT_STABLE`, `DEADLINE_PASSED`, `REJECTED` o E-B | Terminal con E-A/E-B | Con cancelación: `Cancelled + None/Released`; con deadline: `Expired + None/Released` | `cancelled` o `expired` | Ninguno si terminal | No: misma prueba que la fila 2; `Expired` además exige `t_O >= E` |
| 5 | Petición nunca enviada | `Releasing + Pending` (cancelación) o `AwaitingPayment + Pending` (deadline) | Antes de `E`: `NOT_STABLE`; después: `ABSENT_STABLE` | `Get`; `Release` solo devuelve estabilidad; no se emite reserva | Solo tras ausencia estable: `Cancelled + None`; `Expired + None` si el cierre es por deadline y `t_O >= E` | `cancelled` o `expired` | Hasta `E` de Inventory si `NOT_STABLE` | No: no hay fila; una petición posterior a `E` es rechazada por el reloj de Inventory y no crea hold, bajo el supuesto de reloj monótono de §2.4 (B50) |
| 6 | En vuelo (enviada, sin confirmar) | `Releasing + Pending` | Ninguna; la lectura bloqueante espera; después `FOUND` o reversión | `Get`/`Release` pueden esperar; no terminalizar mientras esté en vuelo | Ninguno; después `Cancelled + Released` si hay hold, o `Cancelled + None` solo tras ausencia estable si revierte | `cancelled` cuando sea terminal | Backoff; timeout de lock → `UNKNOWN` | Posible hold al confirmar; no después de un terminal `None`, porque la ausencia espera a la inserción. Se libera al aparecer |
| 7 | Procesada con resultado desconocido | `Releasing + Pending` | `UNKNOWN` (transporte, timeout, lectura incompleta) | Reintentar `Get`/`Release`; no terminalizar | Ninguno | — | Backoff; escalar según §1.13 | Posible hold; no hay terminal escrito; se libera al localizarlo. Nunca se trata como ausencia |
| 8 | Hold activo | `Releasing + Active` → `ReleasePending` | E-R y después E-B (`RELEASED`/`ALREADY_RELEASED`) | `Release(cancelled, E)` | `Cancelled + Released` | `cancelled` | Solo si `UNKNOWN`; `HOLD_ACTIVE` no procede con `cancelled` salvo incidencia | No tras E-B: todas las líneas terminales; el replay no recrea el hold |
| 9 | `NOT_FOUND STABLE` | `Releasing + Pending` (cancelación) o `AwaitingPayment + Pending` (deadline) | E-A `ABSENT_STABLE` (`t_I >= E`, lectura bloqueante, sin timeout) | `None` → terminal | `Cancelled + None`; `Expired + None` solo con cierre por deadline y `t_O >= E` | `cancelled` o `expired` | Ninguno | **No**: teorema B41; las peticiones posteriores se rechazan por el reloj de Inventory y no se emite reserva nueva, bajo el supuesto de reloj monótono de §2.4 (B50) |
| 10 | `UNKNOWN` | `Releasing + Pending` o `AwaitingPayment + Pending` | Ninguna (timeout, transporte, lock wait, respuesta incompleta) | Solo reintentar; prohibido liberar a ciegas | Ninguno | — | Backoff, alerta y runbook §1.13 | Posible hold; no hay terminal; se libera cuando se localiza. Nunca se convierte en ausencia |
| 11 | Cancelación concurrente con liberación por incidencia | `Releasing + ReleasePending` o `Cancelled + Released` tras E-B | E-B con `originalReleaseReason=incident` | `Release(cancelled)` u observar el cierre idempotente; no nueva reserva | `Cancelled + Released` (prevalece la cancelación); nunca `Failed(incident)` | `cancelled` | Ninguno si E-B; si `UNKNOWN`, backoff | No tras E-B: todas las líneas terminales; el replay no recrea. La incidencia se conserva en auditoría y métrica |

Reglas de lectura de la matriz:

- `NOT_FOUND NOT_STABLE` nunca cierra, aunque `t_O >= E`: el reloj de Orders no hace estable una ausencia de Inventory.
- `UNKNOWN` nunca cierra y no se convierte en `None` por reintentos ni por el paso del tiempo.
- `Cancelled + None` antes de `t_O = E` no autoriza `Expired`; es un terminal de cancelación, no de deadline. `Expired` exige siempre `t_O >= E` en la misma transacción del terminal.
- Ninguna fila permite escribir `Active` después de una decisión de cancelación; la recuperación en `Releasing` solo consulta.
- La fila 2 es la respuesta directa a la prioridad de esta revisión: la cancelación temprana con `ABSENT_STABLE` es segura y puede terminalizar antes del deadline de Orders. No describe la ruta normal con relojes sincronizados: la escritura del terminal es posterior a la respuesta de Inventory, luego `t_O >= t0 >= E`; se conserva para el caso de desfase o failover (B50). La fila 3 muestra el caso simétrico: sin evidencia E-A concluyente (ausencia estable o rechazo), no se escribe `None` aunque Orders ya haya vencido su reloj; un `REJECTED` sí es E-A y no espera el deadline de Inventory.

Estados terminales del intento en el bloque 01: `Failed`, `Expired`, `Cancelled`. Todos exigen E-A o E-B. `Succeeded` pertenece al bloque 02 y su relación con la cancelación se define allí (§5.7).

**Precedencia del cierre:** el primer `closingReason` decidido prevalece. La transacción de cancelación solo decide el cierre si el intento sigue en `AwaitingPayment`; si ya está en `Releasing` por deadline o incidencia, no reescribe el motivo. Así se evita que una cancelación tardía cambie el significado de una liberación ya emitida. Esa precedencia no autoriza a escribir `Expired` cuando `originalReleaseReason` no es `expired`/`deadline`: la clasificación terminal de §5.3 combina ambos valores y registra la discrepancia. Si el cierre es por cancelación y el hold se liberó con `originalReleaseReason=incident`, el terminal sigue siendo `Cancelled` y la incidencia se conserva para auditoría y métrica (B44).

**`closingReason` frente a `requestedReleaseReason`, `effectiveReleaseReason` y `originalReleaseReason`:** la matriz anterior describe el motivo de negocio de Orders. Inventory aplica su propia política de liberación; `effectiveReleaseReason` puede ser `integrity` si el `expiresAt` recibido no coincide con el persistido, y en un replay es `null` porque la operación ya no aplica ninguna política. El valor que se conserva como causa del cierre es `originalReleaseReason`. La discrepancia de deadline no añade filas a la matriz ni reescribe el `closingReason`: el intento conserva su motivo de negocio, pero la clasificación terminal de §5.3 usa `originalReleaseReason=integrity` y produce `Failed(incident)` con incidencia. `incident` como política de liberación queda reservado para el conflicto real de identidad, no para la discrepancia de deadline.

No se introduce `Cancelled` en la máquina de coordinación: sigue siendo `None`/`Released`. `Cancelled` es un estado del **intento**, no de la reserva.

Alternativa considerada: usar `Failed` con `closingReason=cancelled`. Se descarta porque mezcla cancelaciones de usuario con fallos en métricas y auditoría. El coste es un valor más en el enum del intento, sin transiciones nuevas.

## 1.12 Recuperación

- Datos durables: `reservation_state`, `reservation_blocker`, `reservation_request_id`, `reservation_deadline`, `reservation_requested_at`, `reservation_attempt_count`, `reservation_next_attempt_at`, `reservation_lease_until`, `reservation_lease_token`, `reservation_last_error`, `reservation_resolved_at`, `reservation_release_reason`, `closing_reason`, `conflict_*`, snapshot y `line_revision`. La auditoría de incidencias de integridad/deadline conserva al menos `deadlineMismatch`, `storedExpiresAt`, deadline enviado en la llamada, motivos solicitado/efectivo/original, resultado (`RELEASED`/`ALREADY_RELEASED`) y estados de línea observados.
- `closing_reason` es la decisión de negocio de Orders; `reservation_release_reason` guarda el `originalReleaseReason` recibido de Inventory. Se guardan por separado para no reescribir el motivo de negocio ni perder la causa efectiva del cierre; en el caso `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED` se conserva `reservationState=Released` y `reservation_release_reason=expired` aunque el terminal sea `Failed(incident) + Released` (salvo precedencia de cancelación).
- Claim con el SQL de §1.9; una llamada por ciclo.
- Backoff 1/5/15/60/300 s; nunca se cierra por número de intentos.
- El worker elige la operación por el estado **completo** del intento y clasifica el resultado con la tabla de §1.3, no solo `reservation_state` (B13):
  - `AwaitingPayment + Pending` → `ReserveStockBatch` (replay idempotente permitido). El replay puede devolver líneas ya terminales, no solo `ACTIVE`:
    - todas `ACTIVE`, `originalReleaseReason=null` y `decision_time` post-lock `< expiresAt` → `Active`.
    - todas terminales → validación E-B completa de §1.3 (identidad, huella esperada inmutable `F_R`, `storedExpiresAt == E`, `outcome`, completitud, contenido, estado terminal, motivo original y compatibilidad estado/motivo: `expired`→`EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity`→`RELEASED`) y clasificación por `originalReleaseReason` de §5.3, nunca por el reloj; sin motivo, líneas incompatibles, campos ausentes o `storedExpiresAt ≠ E` → `UNKNOWN`/incidencia. Si `decision_time < expiresAt` y `originalReleaseReason ∈ {expired, deadline}`, aplica la regla 0 de §5.3: sin terminal, sin mutar estado/reserva, se conserva la información de reintento hasta `decision_time >= expiresAt`.
    - todas las líneas `ACTIVE`, ninguna terminal, `originalReleaseReason=null` y `decision_time >= expiresAt` → **nunca `Active`**: `GetReservationRequest(R, expiresAt)` obligatorio con la misma `R`; si todas las líneas esperadas siguen `ACTIVE`, `ReleasePending` + `Releasing` con `closingReason=deadline` y `ReleaseReservationBatch(R, requestedReleaseReason=deadline, expiresAt)` sin crear reservas nuevas; si ya es terminal, validación E-B completa y §5.3; si es incompleto o desconocido, permanece no terminal en `UNKNOWN` y lo recupera el worker con la misma `R`.
    - mezcla de `ACTIVE` y terminales, o `originalReleaseReason` no nulo con líneas `ACTIVE`, con cualquier deadline → `UNKNOWN` + incidencia, sin escritura.
    - `REJECTED`/`DEADLINE_PASSED` → `None` + `Failed`/`Expired`. `Expired` solo si el reloj de Orders ya alcanzó `expiresAt`; si no, `Pending` + `next_attempt_at=expiresAt` y discrepancia temporal registrada (B37/B38).
  - `Releasing + Pending` (solo `closing_reason='cancelled'`) → **solo** `GetReservationRequest(R, expiresAt)`; nunca inicia una reserva nueva (B13/B28):
    - `FOUND` con todas las líneas `ACTIVE`, ninguna terminal y `originalReleaseReason=null` → `ReleasePending` y `ReleaseReservationBatch(R, requestedReleaseReason=cancelled, expiresAt)`.
    - `FOUND` con `outcome=RESERVED` y todas las líneas terminales → validación E-B completa y compatibilidad estado/motivo; `Cancelled + Released` por la precedencia del cierre de negocio (§5.3); se registra incidencia si `originalReleaseReason` no es `cancelled`. Sin motivo, líneas incompatibles o `storedExpiresAt ≠ E` → `UNKNOWN`.
    - `FOUND` con `REJECTED`/`DEADLINE_PASSED` → `None` → `Cancelled + None`.
    - Cualquier otra combinación de `FOUND` (mixta, motivo no nulo con líneas `ACTIVE`, respuesta incompleta, `expiresAt` ausente/divergente) → `UNKNOWN` + incidencia, sin escritura.
    - `NOT_FOUND` con `absence=NOT_STABLE` o `UNKNOWN` → espera y reintenta.
    - `NOT_FOUND` con `absence=STABLE` → `None` → `Cancelled + None`.
  - `Releasing + Active` o `ReleasePending` → `ReleaseReservationBatch(R, requestedReleaseReason=<closing_reason>, expiresAt)`, con `closing_reason ∈ {cancelled, deadline, incident}`. Inventory devuelve los campos obligatorios de §4.3 (`reservationRequestId`, `fingerprint`, `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch`, motivos, reservas completas). Orders valida `response.fingerprint == expectedFingerprint` (calculado una sola vez con los parámetros originales de `R`) y `response.storedExpiresAt == E`; nunca recalcula `F_R` con otro deadline. `deadlineMismatch` es independiente del fingerprint y compara el `expiresAt` enviado en la llamada con `storedExpiresAt`. Con `storedExpiresAt == E`, `deadlineMismatch=true` significa que Orders envió un deadline distinto de `E`: anomalía de parámetros del caller, no un cambio legítimo; no reescribe `storedExpiresAt` ni `F_R`. Si `storedExpiresAt != E`, es incoherencia de identidad/integridad → `UNKNOWN`/conflicto. Las combinaciones válidas/inválidas se validan según §1.3/§4.3. Orders registra la incidencia, conserva su `closing_reason` y clasifica el terminal con §5.3, no con el reloj. Si el terminal propuesto es `Expired`, la guarda exige además el reloj de Orders ≥ `expiresAt` (B38) y la regla 0 de §5.3 cuando `decision_time < expiresAt`.
    - Caso explícito `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`: si `closingReason=cancelled`, prevalece B44 → `Cancelled + Released`; en otro caso → terminal `Failed(incident) + Released` con `reason=incident` público. Orders conserva `reservationState=Released` y `reservation_release_reason=expired`, y registra auditoría/incidencia con `deadlineMismatch`, `storedExpiresAt`, deadline enviado, motivos original/efectivo, `ALREADY_RELEASED` y líneas `EXPIRED`; nunca lo clasifica como `Expired` normal ni afirma que `Release` cerró el hold. Si `decision_time < expiresAt`, aplica primero la regla 0 de §5.3 (sin terminal hasta `decision_time >= E`).
  - `AwaitingPayment + Active` → si `DB now < expiresAt`, nada: espera de pago (bloque 02). Si `DB now >= expiresAt`, `ReleasePending` + `Releasing` con `closing_reason='deadline'` y `ReleaseReservationBatch(R, requestedReleaseReason=deadline, expiresAt)`; después `Expired`/`Failed`/`Cancelled` según §5.3 y el `originalReleaseReason`.
- Motivo de B13: tras una decisión de cancelación no se crean efectos nuevos. La reserva original puede seguir en vuelo porque el HTTP ya la había enviado; si aparece, se libera. Lo prohibido es **emitir** una reserva nueva desde la recuperación.
- B28: si aparece un intento `Releasing + Pending` con `closing_reason` distinto de `cancelled`, no se aplica esta recuperación: `UNKNOWN` + incidencia, sin terminalizar. El claim normal no lo selecciona; una consulta de integridad aparte lo detecta y alerta.

## 1.13 Política operativa de intentos no terminales: `stale`, `warning` y `critical` (B40/B45/B51)

R18 reconoce que Inventory puede permanecer indisponible y dejar el intento `Pending`. Esta sección concreta tres señales **independientes** —estancamiento, aviso de deadline y crítico de deadline—, el responsable, las evidencias exigidas y la operación permitida. **No cambia el contrato público**: un intento no terminal sigue devolviendo `blocker=null` salvo que exista un `fingerprint_conflict` persistido.

### Delimitación B51 para Block 01 (v4.1)

| Concepto | Definición | Decisión Block 01 |
|---|---|---|
| Semántica B51 aprobada | `warning` = `reservation_deadline + 5 min`; `critical` = `+15 min`; `stale` = ausencia de progreso entre muestras sucesivas; independientes de `updated_at`/backoff; ningún umbral terminaliza, libera ni sustituye evidencia; `updated_at` solo cambia por estado/evidencia; `reservation_attempt_count` no aumenta por claim. | Normativa y no reabierta. |
| Pruebas con muestras simuladas | Pruebas de la tabla de decisión B51 mediante series de muestras simuladas y monitor simulado; no forman parte del runtime. | Se conservan únicamente como pruebas de semántica/especificación test-side; no crean componente runtime. |
| Evaluador/consulta read-only en runtime | Proceso o consulta SQL ejecutable que muestrea, compara y emite alertas. Las consultas y el algoritmo descritos abajo son especificación de referencia, no un componente entregado. | **No es imprescindible para Block 01.** Se excluye de F0–F6 y no se implementa. Su incorporación futura exigiría motivo y aprobación de alcance. |
| Infraestructura externa de muestras, deduplicación y alertas | TSDB/logs/tabla, deduplicación, escalado, notificaciones operativas. | Fuera de Block 01; plataforma concreta pendiente y no se inventa (no se añade tabla nueva sin aprobación). |
| Invariantes runtime que Block 01 sí implementa | `updated_at` no cambia por claim/lease/backoff; `reservation_attempt_count` no aumenta por claim; ninguna ruta de código terminaliza/libera por alerta (no existe tal ruta). | Se prueban en F6. |

**F5 revisado:** worker de recuperación, claim `FOR UPDATE SKIP LOCKED`, lease, backoff y recuperación de interrupción. Sin consulta/evaluador B51. **F6 revisado:** pruebas de invariantes runtime anteriores y, si se mantienen, pruebas puramente test-side de la semántica B51 con muestras simuladas, marcadas como especificación y no como componente runtime. No se añade evaluador ni infraestructura.

### Tres señales que no son intercambiables

| Señal | Qué significa | Qué **no** significa | Se calcula con |
|---|---|---|---|
| `stale` | No hubo **progreso relevante** entre observaciones sucesivas del mismo intento | No significa que el deadline haya vencido; no es «antigüedad de `updated_at`» por sí sola | Comparación externa de muestras; el SQL solo filtra candidatos |
| `warning` | El intento sigue no terminal y el reloj de Orders alcanzó `reservation_deadline + 5 min` | No implica estancamiento, ni que el worker esté parado, ni autoriza terminalizar | `reservation_deadline` y reloj de Orders |
| `critical` | El intento sigue no terminal y el reloj de Orders alcanzó `reservation_deadline + 15 min` | No es un terminal, no libera la reserva y no sustituye E-A/E-B | `reservation_deadline` y reloj de Orders |

`warning` y `critical` son señales **temporales de deadline**: se emiten aunque el intento esté progresando (por ejemplo, reintentando contra Inventory). `stale` es una señal de **falta de progreso**: puede aparecer antes o después del deadline y no se deduce de `warning`/`critical`. Ninguna de las tres cierra el intento, libera un hold ni modifica `next_attempt_at`.

### Definición normativa de progreso y de `stale`

Una **observación** es una lectura externa del intento en un instante dado. El monitor compara observaciones sucesivas; la base de datos no guarda el histórico de muestras.

Campos que forman la tupla de progreso:

| Campo | Cuenta como progreso cuando… |
|---|---|
| `status` | cambia a otro estado no terminal o terminal |
| `reservation_state` | cambia (`None`, `Pending`, `Active`, `ReleasePending`, `Released`) |
| `reservation_blocker` | aparece, cambia o desaparece |
| `closing_reason` | se fija o cambia |
| `reservation_last_error` | cambia de código/categoría, no de texto volátil |
| `reservation_deadline` | no debería cambiar; un cambio es una violación de inmutabilidad, no progreso |
| `updated_at` | solo si su semántica es la definida abajo; nunca por sí solo |

**No cuentan como progreso:** el claim del worker, la renovación o liberación del lease, el cambio de `next_attempt_at`, el backoff, un reintento programado, una métrica o un `updated_at` tocado por cualquiera de esas operaciones.

**Semántica obligatoria de `updated_at`:** solo cambia cuando cambia el estado del intento, el estado de coordinación de la reserva, el bloqueo, el `closing_reason`, la última evidencia o el resultado de una llamada real a Inventory. No cambia por claim, lease, backoff ni reprogramación. Si la implementación actual lo actualiza por esas operaciones, la detección de `stale` no es válida hasta corregirlo; no se redefine `stale` para acomodar el defecto.

**`reservation_attempt_count`:** conserva su semántica actual de **llamadas reales a Inventory**. El claim no lo incrementa. No se añaden contadores nuevos ni se reutiliza para contar claims, leases o muestras. Puede incluirse como dato de diagnóstico, pero **no es la prueba de progreso** ni el único campo de la comparación. Si una implementación lo incrementa durante el claim, es un defecto que debe corregirse antes de habilitar la alerta; no se cambia su significado.

**Definición de `stale`:** un intento no terminal está `stale` cuando, en una ventana de al menos `stale_window` (por defecto 15 min), se han recogido al menos `stale_min_samples` (por defecto 3) observaciones separadas por `stale_sampling_interval` (por defecto 5 min), la tupla de progreso es idéntica en todas ellas, no hay lease vigente y `reservation_next_attempt_at` ya debía haber sido procesado (`<= now - stale_grace_seconds`, por defecto 60 s). Si no hay muestras suficientes, el resultado es **`UNKNOWN`**, no `stale=false`. La comparación y la ventana son responsabilidad del monitor externo; el SQL de la sección siguiente solo selecciona candidatos.

**`reservation_deadline` frente a `expires_at`:** `reservation_deadline` es el deadline inmutable del snapshot de Orders; `expires_at` es el deadline persistido por Inventory. La igualdad es un invariante de creación, pero **no se asume equivalencia** para monitorización: las alertas temporales usan `reservation_deadline`. Un `NULL` en un intento no terminal es una anomalía de integridad (`checkout_attempt_missing_deadline`), no una razón para usar `created_at` como sustituto ni para omitir la alerta en silencio. Si un diagnóstico compara el `expires_at` de Inventory, una discrepancia es una incidencia; no se elige uno de los dos valores silenciosamente.

**Valores `NULL`:** `reservation_lease_until IS NULL` es normal (sin lease). `reservation_next_attempt_at IS NULL` en un intento no terminal es una anomalía de integridad para la consulta de `stale`; `warning`/`critical` siguen calculándose por deadline. `updated_at` no sustituye una muestra ausente: si no se puede leer, no se infiere progreso ni estancamiento.

### Consulta de candidatos (solo lectura)

Consulta de deadline (`warning`/`critical`), sin depender de `updated_at`, lease ni `next_attempt_at`:

```sql
SELECT id, order_id, status, reservation_state, closing_reason,
       reservation_deadline, reservation_attempt_count,
       reservation_next_attempt_at, reservation_lease_until,
       reservation_last_error, updated_at,
       TIMESTAMPDIFF(SECOND, reservation_deadline, UTC_TIMESTAMP()) AS seconds_over_deadline
FROM checkout_attempts
WHERE status NOT IN ('failed', 'expired', 'cancelled', 'succeeded')
  AND reservation_deadline IS NOT NULL
  AND reservation_deadline + INTERVAL :deadline_warning_after MINUTE <= UTC_TIMESTAMP()
ORDER BY reservation_deadline
LIMIT :batch;
```

El monitor externo clasificaría `seconds_over_deadline >= 900` como `critical` y `>= 300` como `warning` con los valores por defecto; `critical` inhibe `warning` para el mismo intento. Esta consulta es especificación de referencia para la monitorización externa; **no se implementa como evaluador/consulta runtime en Block 01**.

Consulta de candidatos a `stale` (filtro, **no prueba**):

```sql
SELECT id, order_id, status, reservation_state, closing_reason,
       reservation_deadline, reservation_attempt_count,
       reservation_next_attempt_at, reservation_lease_until,
       reservation_last_error, updated_at
FROM checkout_attempts
WHERE status NOT IN ('failed', 'expired', 'cancelled', 'succeeded')
  AND reservation_next_attempt_at IS NOT NULL
  AND (reservation_lease_until IS NULL OR reservation_lease_until < UTC_TIMESTAMP())
  AND reservation_next_attempt_at <= UTC_TIMESTAMP() - INTERVAL :stale_grace_seconds SECOND
  AND updated_at <= UTC_TIMESTAMP() - INTERVAL :stale_window MINUTE
  AND NOT (
        status = 'Releasing'
        AND reservation_state = 'Pending'
        AND (closing_reason IS NULL OR closing_reason <> 'cancelled')
      )
ORDER BY reservation_next_attempt_at
LIMIT :batch;
```

La consulta no demuestra falta de progreso: solo excluye terminales, leases vigentes, reintentos futuros y actualizaciones recientes. La confirmación exige la comparación de muestras descrita arriba. `updated_at` es un filtro de candidatos, no la definición de `stale`. No se usa `reservation_attempt_count` en el `WHERE` como supuesta prueba de progreso. Como el resto de B51 runtime, esta consulta queda fuera de F0–F6 y no se implementa en Block 01.

`Releasing + Pending` con `closing_reason` nulo o distinto de `cancelled` es una violación de invariante, no un estancamiento normal: se consulta y alerta aparte (`checkout_attempt_invalid_releasing_state`), y no se aplica la recuperación de cancelación.

| Momento (reloj de Orders) | Señal | Responsable | Acción |
|---|---|---|---|
| Cualquier instante, según muestras | `checkout_attempt_stale` | Equipo de guardia de Orders | Diagnosticar worker, Inventory o lock; no terminalizar |
| `reservation_deadline + 5 min` | `checkout_attempt_deadline_warning` | Equipo de guardia de Orders | Dashboard, ticket y comprobación del worker/Inventory |
| `reservation_deadline + 15 min` | `checkout_attempt_deadline_critical` | Guardia de Orders + guardia de Inventory | Página y ejecución del runbook |
| `reservation_deadline IS NULL` en no terminal | `checkout_attempt_missing_deadline` | Guardia de Orders | Incidencia de integridad; no usar `created_at` como deadline |
| `Releasing + Pending` con `closing_reason` inválido | `checkout_attempt_invalid_releasing_state` | Guardia de Orders + Inventory | Incidencia de invariante; no aplicar la ruta de cancelación |

Valores por defecto: `deadline_warning_after=5 min`, `deadline_critical_after=15 min`, `stale_sampling_interval=5 min`, `stale_window=15 min`, `stale_min_samples=3`, `stale_grace_seconds=60`, `renotify_interval=60 min`; todos configurables. La alerta incluye `orderId`, `attemptId`, `reservationRequestId`, `status`, `reservation_state`, `reservation_blocker`, `closing_reason`, `reservation_attempt_count`, `reservation_last_error`, edad del lease, `next_attempt_at`, `reservation_deadline`, `seconds_over_deadline` y `clock_skew_detected`.

### Comparación de muestras, ventana y deduplicación

Algoritmo del monitor externo:

1. Cada `stale_sampling_interval`, leer los candidatos de la consulta de `stale`.
2. Para cada `attemptId`, añadir la tupla de progreso a la serie externa.
3. Si el intento es terminal o la tupla cambia, cerrar `stale` (si estaba abierto) y reiniciar la serie.
4. Si hay al menos `stale_min_samples` muestras idénticas dentro de `stale_window`, no hay lease vigente y `next_attempt_at` ya venció con la gracia, emitir `checkout_attempt_stale`.
5. Si no hay muestras suficientes o la lectura falla, no emitir `stale`; registrar `UNKNOWN` operativo.

La serie de muestras vive en el sistema de monitorización (Prometheus/TSDB, histórico de consultas o logs estructurados), **no en una tabla nueva**. Si la plataforma no conserva muestras, las alternativas son: (A) métrica/TSDB externa —recomendada—; (B) comparación basada en logs estructurados; (C) tabla de muestras en la base de datos, que exigiría aprobación explícita y no se implanta en el bloque 01.

Deduplicación sin estado persistente nuevo:

- clave de alerta: `(alert_name, attempt_id)`; `critical` inhibe `warning` para el mismo intento;
- `stale` se resuelve cuando hay progreso o terminal; `warning` y `critical` se resuelven cuando el intento es terminal (el deadline no «desaparece»);
- renotificación como máximo cada `renotify_interval`, salvo cambio de severidad o de causa;
- escalado: `warning` sostenido 10 min sigue no terminal → `critical`; `critical` → guardia de Orders + Inventory; `stale` + `critical` → Inventory;
- un silencio o acuse de recibo exige incidencia y no altera el estado del intento; no se permite silenciar `critical` de forma indefinida.

La deduplicación y el escalado se implementan en el sistema de alertas (Alertmanager o equivalente). Si no existe esa capacidad, las alternativas son (A) Alertmanager externo —recomendada—, (B) notificación idempotente derivada de la lectura actual sin tabla nueva, o (C) estado persistente nuevo, que requiere aprobación. No se implanta C silenciosamente.

### Alcance temporal de `Releasing` (B50)

`Releasing + Pending` no tiene un tiempo máximo garantizado por el diseño. Es un estado no terminal y solo sale con evidencia E-A/E-B:

- con Inventory sano y worker activo, tras `expiresAt` de Inventory el siguiente ciclo puede resolverlo; el retraso máximo es un intervalo de backoff (300 s) más el tiempo de lease/lock, y suele ser menor porque `next_attempt_at` se fija en el deadline;
- con Inventory caído, errores persistentes o `UNKNOWN`, puede permanecer indefinidamente. `deadline_critical_after=15 min` es un umbral de alerta y runbook, no un terminal ni una autorización para cerrar por antigüedad;
- el runbook puede reprogramar `next_attempt_at`, pero no escribir `Cancelled + None` sin `ABSENT_STABLE`; si no hay evidencia, el intento sigue no terminal y con propietario.

Por tanto, el límite es operativo (detección, escalado e intervención), no lógico. La misma regla aplica a `Releasing + Active`/`ReleasePending`: no se cierra por cansancio ni por tiempo; se resuelve con `Release` idempotente o se escala.

### Distinguir worker parado, Inventory caído y lock prolongado

| Señal | Cómo se detecta | Acción permitida |
|---|---|---|
| Worker parado | Heartbeat operativo sin actualizar durante más de 2× el intervalo del ciclo; `schedule:list`/supervisor sin proceso; ninguna llamada real a Inventory avanza el resultado | Reiniciar worker/scheduler; no modificar intentos; alerta `checkout_recovery_worker_down` |
| Inventory caído o error persistente | Heartbeat vivo, `reservation_last_error` de transporte/5xx, `next_attempt_at` avanzando y llamadas reales a Inventory fallando | Escalar a guardia de Inventory; mantener `Pending`, `blocker=null`; no liberar ni terminalizar |
| Lock prolongado | Lease vigente más allá del presupuesto, o `innodb_lock_wait_timeout` repetido; `reservation_lease_until > now + lease_budget` | No robar un lease vigente; esperar su vencimiento y el claim normal; escalar si persiste |
| Reintento programado | `next_attempt_at` futuro y tupla de progreso estable, sin muestras suficientes para `stale` | No es estancamiento; esperar. No adelantar el reintento salvo acción operativa registrada |
| `stale` confirmado | Muestras sucesivas idénticas en la ventana, sin lease vigente y con `next_attempt_at` ya vencido | Runbook siguiente; solo lectura y acciones permitidas. `warning`/`critical` son independientes y pueden coexistir |

El heartbeat es un registro operativo (tabla o clave con `last_seen_at`) actualizado por el worker en cada ciclo; no sustituye al lease ni autoriza escrituras. Un lock de Inventory retenido por una transacción ajena se diagnostica con `performance_schema.data_lock_waits`; no se libera desde Orders.

### Datos del operador

Antes de actuar, el operador registra y verifica:

- `orderId`, estado del pedido, `attemptId`, `status`, `reservation_state`, `closing_reason` (interno);
- `reservationRequestId`, `reservation_deadline` (Orders) y `expiresAt` (Inventory) por separado, sin asumir que son iguales; `reservation_attempt_count`, `reservation_next_attempt_at`, `reservation_lease_until`, `reservation_last_error`;
- la serie de muestras que motivó `stale`, si existe, y las señales `warning`/`critical` con su `seconds_over_deadline`;
- reloj de Orders y reloj de Inventory en el momento de la consulta, y `clock_skew_detected`;
- última evidencia de Inventory: `outcome`, `absence`, `originalReleaseReason`, estado de cada línea y hora de la lectura;
- heartbeat del worker, estado del scheduler y presencia de locks prolongados;
- propietario asignado, número de incidencia y siguiente revisión.

### Runbook obligatorio

1. Comprobar heartbeat, lease y desfase de relojes. No se modifica el intento a mano en este paso.
2. Ejecutar `GetReservationRequest(reservationRequestId, expiresAt)` y registrar la evidencia literal: `outcome`, `fingerprint`, `expiresAt`, `originalReleaseReason`, estado de cada línea, `absence` o `UNKNOWN`.
3. Resolver según la evidencia:
   - `FOUND` con hold activo → `ReleaseReservationBatch(R, requestedReleaseReason=<closing_reason>, expiresAt)`; si el cierre es por cancelación, `Cancelled + Released`; si es por incidencia, `Failed(incident) + Released`; si es por deadline, `Expired` solo con el reloj de Orders ≥ `expiresAt`.
   - `FOUND` con todas las líneas terminales → clasificar por `originalReleaseReason` y `closingReason` de §5.3.
   - `FOUND` sin hold (`REJECTED`/`DEADLINE_PASSED`) → `Failed(stock_rejected)` o `Cancelled + None` si la cancelación ya decidió; `Expired` solo si el cierre es por deadline y el reloj de Orders ≥ `expiresAt`; si no, no se terminaliza.
   - `NOT_FOUND STABLE` → `None`. `Cancelled + None` si el cierre es por cancelación (aunque el reloj de Orders aún no haya llegado; B41, solo con desfase o failover: B50); `Expired + None` solo si el cierre es por deadline y el reloj de Orders ≥ `expiresAt`.
   - `NOT_FOUND NOT_STABLE` o `UNKNOWN` → **no se terminaliza**; se escala a Inventory y se mantiene el pedido bloqueado.
4. Si el worker está parado, reiniciarlo y esperar el claim normal. Si Inventory está caído, escalar y mantener el reintento. Si el lock es prolongado, esperar su liberación; no hay override manual de lease en el bloque 01.
5. Registrar la intervención y verificar el resultado según el apartado siguiente. Si no hay evidencia suficiente, el intento permanece no terminal y con propietario asignado; no se cierra por cansancio operativo.

### Acciones permitidas y prohibidas

Permitidas:

- ejecutar `GetReservationRequest`;
- ejecutar `ReleaseReservationBatch` solo con un hold localizado y un cierre ya decidido, usando el `closingReason` persistido;
- reprogramar `next_attempt_at` para despertar al worker, sin cambiar estado, lease, deadline ni huella;
- invalidar un lease únicamente por el claim normal cuando ya venció; no existe un override manual;
- abrir/asignar la incidencia y registrar la evidencia.

Prohibidas:

- escribir `Expired` con el reloj de Inventory solo (B38);
- escribir `None` sin E-A ni `Released` sin E-B;
- liberar un hold que no se ha podido localizar; un `Get` desconocido no autoriza un `Release` a ciegas;
- convertir `UNKNOWN` o `NOT_STABLE` en ausencia por reintentos, antigüedad o presión operativa;
- usar SQL manual para saltarse las guardas por tuple, cambiar `closing_reason`, `originalReleaseReason`, `expiresAt` o la huella;
- crear una identidad de petición nueva o reemitir `ReserveStockBatch` para el mismo intento;
- exponer `reservation_blocker`, `originalReleaseReason` o `closing_reason` en el contrato público, o añadir valores públicos de `blocker`.

### Registro de intervención

Cada intervención crea un registro append-only (tabla de auditoría o registro estructurado equivalente) con: `attemptId`, `orderId`, operador, instante, acción, evidencia literal consultada, estado antes/después, `closing_reason`, `reservation_release_reason`, resultado y verificación posterior. El registro no sustituye la evidencia ni autoriza a omitir guardas; una intervención sin evidencia suficiente se registra como «sin resolución» y el intento sigue no terminal.

### Verificación posterior

1. Releer el intento y comprobar que el estado final coincide con la evidencia y con la acción registrada.
2. Si el terminal es `Cancelled + None`: `Get` debe devolver `NOT_FOUND STABLE`, `REJECTED` o `DEADLINE_PASSED`; no debe existir hold. Repetir la consulta tras `expiresAt` de Inventory + margen para confirmar que no apareció una reserva tardía (B41).
3. Si el terminal es `Cancelled + Released` o `Expired + Released`: `Get`/`Release` idempotente debe devolver todas las líneas terminales y el mismo `originalReleaseReason`; los contadores deben cumplir `reserved = SUM(active)` y el Outbox no debe duplicar el evento.
4. Si sigue no terminal: confirmar `next_attempt_at`, lease limpio, propietario y siguiente revisión; no cerrar la incidencia hasta que exista evidencia.
5. Adjuntar la verificación al registro de intervención y cerrar la incidencia solo con el resultado comprobado.

El runbook completo y los umbrales definitivos son **requisito operativo obligatorio antes de producción**, no una condición para aprobar la arquitectura. La semántica de `stale`/`warning`/`critical`, su independencia y la prohibición de terminalizar están aprobadas (B51); el evaluador/consulta runtime y la infraestructura externa de muestras/deduplicación/alertas quedan fuera de Block 01 y su incorporación requiere aprobación de alcance. La plataforma concreta de muestras y deduplicación es una decisión operativa pendiente entre las alternativas anteriores y no puede introducir una tabla nueva sin aprobación.

---

# 2. Deadline, aislamiento y prueba de ausencia

## 2.1 Precisión y comparación del deadline

| Aspecto | Decisión |
|---|---|
| Almacenamiento | `DATETIME(6)` en UTC, con valor truncado a segundos (`.000000`) |
| Cálculo | `UTC_TIMESTAMP()` truncado a segundos + TTL entero de negocio |
| Comparaciones | Siempre `DB now >= expiresAt` para "vencido"; nunca `>` |
| Serialización canónica | `Y-m-d\TH:i:s\Z` (segundos, UTC, sin fracción) |
| Origen del reloj | Solo base de datos, en ambos contextos |
| Sincronización | Relojes de BD de Orders e Inventory en UTC y sincronizados (NTP); una desviación detectada se registra como incidencia |
| TTL | 15 min por defecto, configurable |

La v2 mezclaba `>` y `>=`. Desde la v3 se usa `>=` en: rechazo de reserva, gate de `Active`, expiración, prueba de ausencia y liberación por deadline. Un instante exactamente igual al deadline está vencido.

Truncar a segundos evita que dos representaciones del mismo instante generen huellas distintas por microsegundos.

Cada contexto usa su propio reloj para sus propias decisiones: Inventory decide creación de reserva y estabilidad de ausencia; Orders decide `Active` y el terminal `Expired`. La regla de autoridad y el tratamiento del desfase están en §2.4 (B38).

## 2.2 Aislamiento de la lectura de ausencia (corrección B6)

`config/database.php` no fija `isolation`: el default de InnoDB es REPEATABLE READ. La prueba de ausencia no puede apoyarse en el comportamiento de gap locks de forma implícita.

### Decisión

- La lectura de ausencia se ejecuta en una transacción propia con **`READ COMMITTED`**, fijado explícitamente antes del `BEGIN`:
  `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` (afecta solo a la siguiente transacción de esa conexión).
- Se usa `SELECT ... FROM inventory_reservation_requests WHERE id = ? FOR SHARE` sobre la PK.
- El deadline para decidir estabilidad es el `expiresAt` del snapshot, recibido como parámetro; sin él, una petición inexistente no tiene deadline conocido.
- Bajo `READ COMMITTED` no se toman gap locks para claves inexistentes: la lectura **no bloquea** inserciones de otras identidades. Que una inserción no confirmada de la **misma** identidad haga esperar a la lectura es justamente lo que T1 debe demostrar; no se asume.
- Si T1 falla, `READ COMMITTED` no sirve para la prueba de ausencia. **No se cambia el aislamiento ni el locking automáticamente ni se continúa la batería T1–T4a:** se detiene y se sigue el procedimiento de §2.2.1 (registrar evidencia, revisar el diseño y presentar una propuesta explícita sujeta a decisión).
- `SKIP LOCKED` está prohibido en esta lectura.
- El adaptador de aplicación deberá traducir un `lock wait timeout` a `UNKNOWN`, nunca a `NOT_FOUND`. T3 no demuestra ese mapeo: solo acredita el comportamiento de MySQL (§2.2.1).

### Especificación ejecutable T1–T4b

> **Estado: T1–T4a = sondas SQL ejecutadas; T4b = EJECUTADA (evidencia experimental).** Las sondas se ejecutaron en una fase separada con MySQL/InnoDB real, conexiones independientes, bloqueos y esperas reales, y tablas `probe_*` mediante SQL directo. 17/17 métodos superaron, 470 assertions, 0 failures. Acreditan el comportamiento experimental del protocolo de diseño (lectura bloqueante, ausencia estable, timeout real y comprobación tras el lock, identidad de bloqueadores por transacción, decisión temporal post-lock, controles negativos). **No** acreditan la aplicación, sus adaptadores, el mapeo de errores a `UNKNOWN` ni los criterios de aceptación funcionales. T4b consta como **EJECUTADA** (evidencia experimental); T1–T4a constan como sondas SQL ejecutadas. Ninguna de estas categorías aprueba el Bloque 01 ni cierra Task008.

**Evidencia experimental de T1–T4b (fase separada).** Se ejecutaron y registraron estos escenarios sobre MySQL 8.0.32/InnoDB, con SQL directo y tablas de sonda:

- **T1 (3 pruebas, 50 aserciones):** inserción no confirmada seguida de COMMIT o ROLLBACK; lectura bloqueante espera, se observa la fila tras COMMIT y ausencia tras ROLLBACK; control sin inserción sin espera.
- **T2 (3 pruebas, 92 aserciones):** ausencias estables y lecturas bloqueadas antes/después de E; T2-B mantiene dos esperas simultáneas (P→A y B→P) con identidades de conexión y transacción conservadas tras cruzar E; Cancelled + None se comporta como se esperaba.
- **T3 (2 pruebas, 56 aserciones):** lock wait timeout (1205) y deadlock (1213) distinguidos sin mutaciones indebidas.
- **T4a (2 pruebas, 41 aserciones):** comprobación de deadline después del lock; cruza E → DEADLINE_PASSED, no reserva; completa antes de E → reserva correcta.
- **T4b (7 pruebas, 231 aserciones):** 2 positivos (AwaitingPayment+Pending, Releasing+ReleasePending) y 5 controles negativos (N1–N5: status, lease, reservation_state, closing_reason, decision_time antes de E). Todos los métodos 7/7 superaron. La lectura `decision_time` se realiza en sentencia independiente posterior al lock; no se usa `UTC_TIMESTAMP()` dentro del UPDATE. Los controles negativos no producen expiración indebida.

Total: 17 pruebas, 470 aserciones (50 + 92 + 56 + 41 + 231).

Isolation witnesses: demuestran semántica efectiva del servidor para READ COMMITTED (before=0, after=1) y REPEATABLE READ (before=0, after=0) en sesiones independientes, pero **no** demuestran aislamiento efectivo de las conexiones actoras.

Estas sondas usaron tablas `probe_*` y SQL directo; **no** ejercitaron casos de uso, repositorios ni adaptadores reales, y **no** demuestran el mapeo de aplicación a `UNKNOWN`. La ejecución completa de T1–T4b como pruebas de integración de la aplicación sigue pendiente.

#### Entorno común

| Elemento | Requisito |
|---|---|
| Motor | MySQL 8.0/8.4 con InnoDB; se registra `@@version`, `@@innodb_version` y `@@server_uuid` |
| Esquema | Base de datos dedicada de pruebas, sin datos de producción; migraciones reales de Inventory y Orders para la batería de integración. Las sondas SQL de T1–T4a ya ejecutadas usaron tablas `probe_*` y SQL directo, por lo que no cubren migraciones ni adaptadores |
| Conexiones | Al menos tres conexiones independientes (A, B, C), cada una con su propia sesión; no se comparten conexiones entre actores |
| Concurrencia | `pcntl_fork` o procesos paralelos; no se simula el locking con mocks ni con SQLite |
| Observación | `performance_schema.data_lock_waits` y `performance_schema.data_locks` para probar la espera, no solo el resultado final |
| Tiempo | `SET timestamp` por sesión cuando se necesite un instante determinista; se ejecuta además una variante con espera real. `SYSDATE()` no se usa para decidir deadlines |
| Timeout | `innodb_lock_wait_timeout` explícito por sesión; en T1/T2/T4 debe ser mayor que la espera esperada, en T3 se fuerza a 1 s |
| Limpieza | Cada prueba elimina sus filas y restaura el reloj de sesión; se registra el estado final de las tablas y contadores |
| Evidencia | SQL ejecutado, tiempos (`t0`, adquisición de lock, comprobación), filas de `data_lock_waits`, código de error, estado final y salida de la prueba |

#### T1 — La lectura de ausencia espera a una inserción no confirmada de la misma identidad

**Objetivo:** demostrar que, bajo `READ COMMITTED`, `SELECT ... WHERE id = R FOR SHARE` no devuelve ausencia mientras otra conexión tiene insertada y no confirmada la fila `R`.

**Preparación:** identidad `R` nueva, sin fila; `E` futuro; conexión A con `autocommit=0`.

**Pasos:**

1. A ejecuta `INSERT INTO inventory_reservation_requests (id, ...) VALUES (R, ...)` y **no confirma**.
2. B fija `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, abre transacción, captura `t0` y ejecuta `SELECT ... FROM inventory_reservation_requests WHERE id = R FOR SHARE`.
3. C consulta `performance_schema.data_lock_waits`: debe existir una espera de B sobre el lock de la inserción de A.
4. Se comprueba que B **no ha retornado** durante al menos 5 s (o el timeout configurado).
5. A confirma. B debe retornar la fila de `R`, no ausencia.
6. Repetición: A hace `ROLLBACK`; B debe retornar cero filas y la lectura debe completarse sin error.
7. Control negativo: sin inserción en vuelo, B retorna inmediatamente.

**Assertions:**

- B queda bloqueada mientras la inserción de A no está confirmada; `data_lock_waits` lo demuestra.
- B no devuelve `NOT_FOUND`/ausencia con la inserción en vuelo.
- Tras commit, B ve la fila; tras rollback, B ve ausencia.
- No hay `lock wait timeout` con el timeout configurado.

**Fallo:** si B retorna inmediatamente con cero filas mientras A mantiene la inserción sin confirmar, T1 **falla** bajo `READ COMMITTED`. No se reinterpreta como éxito ni se cambia de aislamiento: se detiene la batería T1–T4a, se registra el resultado con las conexiones y locks observados y se sigue el procedimiento de §2.2.1.

#### T2 — Tras `ABSENT_STABLE` no aparece una reserva válida para el mismo deadline

**Objetivo:** demostrar empíricamente el teorema de §1.4: si la lectura de ausencia es estable para `R` con deadline `E`, ninguna creación posterior puede confirmar un hold válido de `R` para `E`, incluida una cancelación temprana.

**Preparación:** stock item `S` con stock suficiente; identidad `R`; `E` a 2–5 s del inicio; reloj de sesión o espera real; conexión A para retener locks; conexión B para la lectura; proceso P para la reserva.

**Escenario A — intento posterior a la ausencia estable:**

1. Sin fila `R`, B fija `t0 >= E`, ejecuta la lectura `FOR SHARE` y obtiene ausencia sin espera; registra `ABSENT_STABLE`.
2. P ejecuta `ReserveStockBatch(R, E)` después de la observación: inserta la petición, bloquea `S`, comprueba el reloj después de los locks y debe obtener `DEADLINE_PASSED`.
3. Se comprueba que no existe ninguna reserva `active` para `R`, que los contadores de `S` no cambiaron y que la petición no quedó en un estado que permita un hold.

**Escenario B — inserción en vuelo:**

1. P empieza antes de `E`, inserta la petición `R` y queda esperando el lock de `S`, retenido por A.
2. Se espera hasta que el reloj de la base supere `E`.
3. B inicia la lectura de ausencia después de `E`. Con T1, B debe esperar la inserción no confirmada de P o ver la fila cuando P confirme; no puede devolver ausencia mientras P sigue en vuelo.
4. A libera `S`; P adquiere el lock, comprueba el reloj después del lock y debe obtener `DEADLINE_PASSED`, sin crear reservas. P confirma o revierte la petición.
5. B completa su lectura: si P confirmó la petición, B ve la fila; si P revirtió, B puede ver ausencia, pero P ya no puede crear un hold válido.
6. Se comprueba que no existe hold `active` para `R` y que no se escribió `Cancelled + None` sobre un hold válido.

**Escenario C — cancelación temprana:**

1. Con `ABSENT_STABLE` ya acreditado, Orders escribe `Cancelled + None` antes de su propio deadline **solo** en el escenario de desfase/failover documentado (B41/B50).
2. Un intento tardío de `ReserveStockBatch(R, E)` debe ser rechazado (`DEADLINE_PASSED` o conflicto de identidad), sin reserva.
3. Se verifica que el terminal sigue siendo `Cancelled + None` y que no apareció un hold después.

**Assertions:**

- `ABSENT_STABLE` solo se acredita con `t0 >= E`, lectura completada, fila ausente y sin timeout.
- Ninguna reserva válida para `R`/`E` se confirma después de la observación.
- Los contadores de stock no cambian por los intentos rechazados.
- La lectura no devuelve ausencia mientras una inserción de la misma identidad está en vuelo (premisa T1).

**Dependencia:** si T1 falla bajo `READ COMMITTED`, T2 no es válido con ese aislamiento. Se detiene la batería T1–T4a y no se repite nada hasta que exista una decisión expresa sobre la estrategia alternativa (§2.2.1).

#### T3 — Un `lock wait timeout` no produce ausencia ni muta estado (el mapeo a `UNKNOWN` queda pendiente)

**Objetivo:** demostrar, a nivel de base de datos, que el agotamiento de la espera de lock no se confunde con `NOT_FOUND` ni con `ABSENT_STABLE`, y que no muta el estado de las entidades implicadas. **No** es objetivo de esta prueba demostrar que el adaptador de aplicación traduzca el error a `UNKNOWN`; ese mapeo se valida con pruebas de integración cuando el adaptador exista.

**Pasos:**

1. A mantiene un lock exclusivo sobre la fila `R` (o una inserción sin confirmar).
2. B fija `innodb_lock_wait_timeout=1`, ejecuta la lectura `FOR SHARE` y agota la espera.
3. Se captura el error bruto de MySQL (código y SQLSTATE) y se registra; no se evalúa aquí el mapeo de la capa de aplicación.
4. Se verifica que el intento de Orders sigue no terminal y que no se escribió `None`/`Released`/`Expired`.
5. Se libera A y se ejecuta una transacción nueva: debe leer la fila o una ausencia válida, sin reutilizar el error anterior.

**Assertions:**

- Existe una espera real de lock y se alcanza el `lock wait timeout`; se registran el código y el SQLSTATE reales.
- El timeout no se interpreta como ausencia: no hay `NOT_FOUND` falso ni `None`/`Released`/`Expired`.
- No cambia el estado de las entidades implicadas ni se libera ningún hold.
- Tras liberar el lock, una transacción nueva lee correctamente.
- **Limitación:** la traducción del error de base de datos a `UNKNOWN` por parte del adaptador de aplicación, la emisión de la métrica/evento de timeout y cualquier aserción sobre el contrato público quedan pendientes de implementación y de pruebas específicas de integración. T3 **no** las acredita.

#### T4a — P llega antes de `E`, espera el lock de stock y lo obtiene después

**Objetivo:** demostrar que la comprobación de deadline de P se ejecuta **después** de adquirir los locks y que una espera que cruza `E` produce `DEADLINE_PASSED`, no una reserva vencida.

**Pasos:**

1. A bloquea el stock item `S` con `SELECT ... FOR UPDATE`.
2. P empieza antes de `E`, inserta la petición `R` y queda esperando el lock de `S`.
3. C muestra la espera en `data_lock_waits`.
4. Se espera hasta que el reloj de la base supere `E`; A confirma/libera.
5. P adquiere el lock y ejecuta `SELECT UTC_TIMESTAMP()` en una sentencia **posterior** a los locks.
6. Se registran `t0`, instante de adquisición y valor de la comprobación.

**Assertions:**

- La comprobación devuelve `>= E`.
- `outcome=DEADLINE_PASSED`, sin reservas y sin cambios de contadores.
- La petición no queda en un estado que permita `Active`.
- Si P se ejecuta con `SET timestamp`, el valor de sesión debe fijarse de forma que la comprobación posterior al lock sea `>= E`; se documenta el mecanismo.

**Control:** una ejecución que completa antes de `E` sí crea la reserva; se limpia antes de la siguiente variante.

#### T4b — El `UPDATE` de `Expired` espera el lock y decide después con `decision_time`

**Objetivo:** demostrar que el protocolo post-lock de B42/B49 detecta el deadline tras una espera de lock y escribe `Expired` en la **primera** transición posterior al lock, tanto desde `AwaitingPayment + Pending` como desde `Releasing + ReleasePending`, sin terminal prematuro si el instante de decisión aún no alcanzó `E`.

**Protocolo bajo prueba (idéntico en HTTP y worker):**

1. `BEGIN`.
2. `SELECT ... FROM checkout_attempts WHERE id = :attemptId FOR UPDATE`; si la fila está bloqueada por A, B espera aquí.
3. Una vez adquirido el lock, `SELECT UTC_TIMESTAMP(6)` en una sentencia **independiente** → `:decision_time`.
4. `UPDATE checkout_attempts SET ... , reservation_resolved_at = :decision_time, updated_at = :decision_time WHERE id = :attemptId AND <guardas de tuple y lease> AND reservation_deadline <= :decision_time`.
5. `COMMIT`. El lock se mantiene desde el paso 2 hasta el `COMMIT`; ningún otro proceso puede cambiar el tuple entre la lectura y la escritura.

**Escenario 1 — `AwaitingPayment + Pending`:**

1. Preparar un intento `X` en `AwaitingPayment + Pending`, con `reservation_deadline=E`, `closing_reason=NULL` y lease válido.
2. A bloquea la fila de `X` con `SELECT ... FOR UPDATE`.
3. B inicia antes de `E` la transacción y queda esperando en el `SELECT ... FOR UPDATE` de la fila de `X` (paso 2). La espera debe observarse en `data_lock_waits`; B **no** ha leído todavía `decision_time`.
4. Se espera hasta después de `E`; A confirma/libera.
5. B adquiere el lock, ejecuta `SELECT UTC_TIMESTAMP(6)` y obtiene `decision_time >= E`; ejecuta el `UPDATE` de B42, que afecta **1 fila** y escribe `Expired + None`, `closing_reason=deadline`, `reservation_release_reason=NULL`.
6. `COMMIT`; se comprueba el estado final y que `reservation_resolved_at`/`updated_at` corresponden a `decision_time` (no a una hora anterior al lock).

**Escenario 2 — `Releasing + ReleasePending`:**

1. Preparar un intento `X` en `Releasing + ReleasePending`, con `reservation_deadline=E`, `closing_reason='deadline'` y lease válido, y con evidencia E-B cuyo `originalReleaseReason ∈ {expired, deadline}` o evidencia E-A (`None`). `cancelled` e `incident` no entran en esta prueba porque sus terminales son `Cancelled` y `Failed`, no `Expired` (§5.3).
2. Repetir los pasos 2–6 del escenario 1 con la guarda de origen `status='Releasing' AND reservation_state='ReleasePending' AND closing_reason='deadline' AND lease_token=:token`.
3. El resultado terminal debe ser `Expired` con `None` o `Released` según la evidencia E-A/E-B ya obtenida; la guarda de deadline y el `decision_time` son los mismos. Si el terminal propuesto no es `Expired`, la prueba no aplica esa guarda y se usa la clasificación de §5.3.

**Controles negativos obligatorios:**

| Control | Preparación antes de que B adquiera el lock | Resultado esperado |
|---|---|---|
| Status cambiado | A/O cancela y deja `status='Releasing'` con `closing_reason='cancelled'` | El `UPDATE` afecta 0 filas; no se escribe `Expired`; el intento conserva el estado de cancelación |
| Lease rotado o limpiado | Otro proceso cambia `lease_token` (o lo pone a `NULL`) | 0 filas; no hay terminal; no se reutiliza el token anterior |
| `reservation_state` cambiado | Pasa de `Pending` a `ReleasePending` (o al revés) | 0 filas; no hay terminal |
| `closing_reason` cambiado | Ya está fijado y no coincide con el esperado | 0 filas; no hay terminal |
| Deadline aún no vencido | `decision_time < E` | 0 filas; el intento no cambia; se reprograma en `E` |

**Assertions:**

- La espera de lock es real y se observa; `decision_time` se lee **después** de adquirir el lock, nunca antes de la espera.
- En el camino con espera que cruza `E`, la primera transición posterior al lock escribe `Expired` (1 fila) y no requiere un reintento posterior; esto corrige la expectativa conservadora anterior.
- El `UPDATE` contiene `reservation_deadline <= :decision_time` y las guardas de tuple/lease; no contiene `UTC_TIMESTAMP()` para decidir el deadline.
- Los controles negativos afectan 0 filas y no escriben `Expired`, `None` ni `Released`.
- `reservation_resolved_at`/`updated_at` no se usan para decidir el deadline; el valor usado es `decision_time`.
- La misma prueba debe ejecutarse desde HTTP y desde el worker, y en ambos escenarios de origen. La sonda experimental v15.2 (7/7 PASS) no cubre esas rutas: la validación de T4b mediante HTTP y worker sigue pendiente de integración.

#### Pruebas adicionales requeridas cuando exista implementación real

T4b valida el protocolo sobre el esquema de pruebas; la aprobación del bloque exige además:

| Nivel | Prueba | Qué debe demostrar |
|---|---|---|
| HTTP | Checkout que llega a `Expired` tras una espera de lock de la fila del intento | La ruta HTTP usa exactamente la secuencia `FOR UPDATE` → `decision_time` → `UPDATE`; la primera transición posterior al lock escribe el terminal; un cambio de status/lease produce 0 filas |
| Worker | Recuperación desde `Releasing + ReleasePending` y replay idempotente | El worker usa el mismo protocolo; no reescribe ni terminaliza si el tuple cambió; no reutiliza un `decision_time` de un ciclo anterior |
| Persistencia | Adaptador/repositorio de `CheckoutAttempt` | El `decision_time` se lee en la conexión y transacción correctas, después del lock; no se genera en PHP ni se captura antes de la espera; el `UPDATE` no contiene `UTC_TIMESTAMP()` para el deadline |
| Observabilidad | Métrica/evento de desfase y de guarda fallida | `clock_skew_detected` solo aparece cuando `decision_time < reservation_deadline`; los controles negativos no emiten terminal ni evento de expiración |
| Concurrencia | Cancelación o rotación de lease mientras la transición espera | El `UPDATE` afecta 0 filas; el intento conserva el estado autoritativo; no se escribe `Expired`, `None` ni `Released` |

Estas pruebas no se ejecutan en esta revisión documental y no se declaran superadas.

#### Criterio de aprobación y procedimiento si T1 falla

Sin pruebas de integración de T1–T4a y sin la validación de T4b mediante la implementación real no se aprueba la prueba de ausencia ni la semántica temporal de P y de la guarda de `Expired`. Probar solo que `FOR SHARE` devuelve `NOT_FOUND` sin concurrencia no demuestra nada. T2 es la sonda empírica del teorema de §1.4 a nivel de base de datos; T1 es su premisa de bloqueo; T4a acredita experimentalmente la comprobación de P después de los locks y la sonda experimental de T4b acreditó el `decision_time` posterior al lock en la guarda de `Expired` (7/7 PASS); su validación mediante la implementación real sigue pendiente.

**Advertencia empírica:** InnoDB desactiva los gap locks en `READ COMMITTED` salvo para comprobaciones de clave foránea y duplicados. Es plausible que T1 falle en ese aislamiento. Un fallo de T1 **no autoriza** a cambiar el aislamiento ni el locking y continuar: activa el procedimiento obligatorio siguiente.

**Procedimiento obligatorio si T1 falla (batería T1–T4a de integración):**

1. Ejecutar inicialmente la batería T1–T4a como pruebas de integración con `READ COMMITTED`. T4b se ejecutó en su fase propia como sonda experimental, no depende del aislamiento de la lectura de ausencia y conserva sus propios criterios de aceptación. Las sondas ya ejecutadas no sustituyen esta batería.
2. Si T1 falla, **detener la batería T1–T4a**.
3. Registrar el resultado, las conexiones implicadas, los locks observados y el comportamiento obtenido.
4. Revisar el diseño de locking y las causas del fallo.
5. Presentar una propuesta explícita de estrategia alternativa.
6. **No adoptar `REPEATABLE READ` ni cambiar `FOR SHARE`/`FOR UPDATE` sin una decisión expresa.**
7. Si se aprueba una estrategia alternativa, repetir íntegramente la batería T1–T4a con esa configuración definitiva.
8. No considerar acreditada la garantía de ausencia hasta que las pruebas hayan terminado satisfactoriamente con la estrategia finalmente aprobada.

No se sustituyen T1–T4a ni T4b por SQLite, por una base en memoria ni por mocks; los mocks solo pueden simular fallos de transporte, no el comportamiento de locking de InnoDB. La decisión 6 de §10.2 sigue pendiente de las pruebas de integración de T1–T4a y de la validación de T4b mediante la implementación real. T4b ya cuenta con evidencia experimental satisfactoria (7/7 PASS) y es independiente de la batería T1–T4a: si T1 falla, el procedimiento de revisión de aislamiento y locking afecta solo a T1–T4a y no invalida ni reinicia T4b. T1–T4a no se declaran superadas como aprobación.

## 2.3 Comprobación del deadline en Inventory (C8)

`expiresAt` se comprueba con `SELECT UTC_TIMESTAMP()` **después** de:

1. insertar la fila de petición,
2. bloquear todos los stock items en orden ascendente.

Si `DB now >= expiresAt`: `outcome=DEADLINE_PASSED`, sin reservas.

### Carrera: llega antes, obtiene los locks después

```
T0 < expiresAt   llega la petición; INSERT de la fila
T1               espera el lock de un stock item
T2 >= expiresAt  obtiene el lock; UTC_TIMESTAMP() vencido
                 → DEADLINE_PASSED, ninguna reserva, COMMIT
```

Se rechaza aunque llegó a tiempo. Es seguridad sobre disponibilidad: se prefiere un falso deadline a confirmar una reserva que ya estaba vencida al obtener los locks. La ventana entre la comprobación y el commit se gestiona como carrera residual.

Alternativa descartada: comprobar antes de los locks y permitir la reserva, expirándola después. Crea reservas ya vencidas de forma sistemática y complica el razonamiento de ausencia.

### Carrera residual

Una petición puede pasar la comprobación en `T2 < expiresAt` y confirmar en `T3 >= expiresAt`. Ese hold existe y está vencido: Inventory lo considera expirable y Orders no lo marca `Active` (C3). No se intenta eliminar la ventana; se gestiona.

### Semántica de `UTC_TIMESTAMP()` y esperas de lock (B49)

`UTC_TIMESTAMP()` es la versión UTC de `NOW()`: MySQL devuelve un valor constante fijado al **inicio de la sentencia**, no al inicio de la transacción y no por fila. `SYSDATE()` es la función que avanza durante la sentencia; queda prohibida para cualquier decisión de deadline, igual que un timestamp calculado en PHP.

Consecuencias normativas:

- **Inventory (P):** la comprobación es una sentencia `SELECT UTC_TIMESTAMP()` **posterior** a la inserción de la petición y a la adquisición de todos los locks de stock. No puede formar parte de la misma sentencia que espera esos locks (por ejemplo, un `INSERT ... SELECT` con `UTC_TIMESTAMP()` en el `WHERE`): el valor se fijaría antes de la espera y una petición que llega antes de `E` pero obtiene los locks después podría aceptarse. La comprobación separada es la que hace que en el ejemplo de la carrera se lea `T2 >= expiresAt`.
- **Orders (`Expired`):** la sentencia que puede esperar es el `SELECT ... FOR UPDATE` sobre la fila del intento, no la que lee el reloj. Una vez adquirido el lock, se ejecuta `SELECT UTC_TIMESTAMP(6)` en una sentencia independiente y el valor se pasa como `:decision_time` al `UPDATE`, que conserva `reservation_deadline <= :decision_time` junto con las guardas de tuple y lease. El `UPDATE` no vuelve a esperar la fila —ya está bloqueada por la misma transacción—, así que el instante de inicio de esa sentencia no decide el deadline. Si la transición espera hasta después de `E`, la primera lectura posterior al lock da `decision_time >= E` y escribe el terminal; si el lock se adquiere antes de `E`, el predicado es falso y no hay terminal.
- **Prohibiciones:** no se calcula `decision_time` antes de esperar el lock, no se captura en otra conexión, no se usa `UTC_TIMESTAMP()` directamente en el `UPDATE` para decidir el deadline y no se decide en PHP. El lock de la fila se mantiene desde antes de la lectura hasta el `COMMIT`, de modo que el tuple no puede cambiar entre la decisión y la escritura.
- Las columnas de auditoría (`reservation_resolved_at`, `updated_at`) se escriben con `:decision_time`; no se usan para decidir el deadline. Un `Expired` escrito por la guarda tiene `decision_time >= E`.
- Tras una guarda de 0 filas, la decisión de reintentar se toma con una lectura nueva del reloj; no se reutiliza el instante de la sentencia que falló.
- Los tests que manipulan el reloj por conexión deben usar `SET timestamp`, que afecta a `NOW()`/`UTC_TIMESTAMP()` pero no a `SYSDATE()`; T4a y T4b usan esa diferencia para separar «inicio de sentencia» de «instante posterior al lock».

No se sustituye `UTC_TIMESTAMP()` por `SYSDATE()` ni por la hora del proceso: `SYSDATE()` no es determinista dentro de la sentencia y las otras no son el reloj de la base.

### Por qué la fila de petición va antes de los locks

Es una precondición de la prueba de ausencia: si la fila se insertara después de los locks, durante la espera no existiría y la lectura bloqueante podría devolver `NOT_FOUND` mientras la reserva sigue viva.

## 2.4 Autoridad temporal entre bases de datos (B38)

Hay dos relojes con ámbitos distintos y no intercambiables:

| Reloj | Decide | No decide |
|---|---|---|
| Inventory (`UTC_TIMESTAMP()` de Inventory) | si puede crear una reserva; si una ausencia es estable (`NOT_FOUND STABLE`); qué política de cierre aplica | si el intento de Orders debe terminalizar como `Expired` |
| Orders (`UTC_TIMESTAMP()` de Orders, leído como `decision_time` tras el lock para `Expired`) | si el intento puede estar `Active`; si un intento se terminaliza como `Expired` | si una petición puede crearse o si una ausencia es estable |

Regla de autoridad:

1. Inventory aporta evidencia sobre la reserva: `DEADLINE_PASSED`, `ABSENT_STABLE`, `HOLD_CLOSED`, etc. Es evidencia **necesaria**, no suficiente, para un terminal por deadline.
2. Antes de escribir `Expired`, Orders comprueba su propio reloj **en la misma transacción** que escribe el terminal: adquiere el lock de la fila del intento, lee `decision_time` después del lock y aplica `reservation_deadline <= :decision_time` en el `UPDATE` (§1.9, §2.4). La comprobación previa fuera de esa transacción no basta.
3. Si Inventory devuelve `DEADLINE_PASSED` o `ABSENT_STABLE` y el reloj de Orders aún marca `now < expiresAt`, **no se escribe `Expired`**. Se registra `clock_skew_detected` (métrica y alerta), se conserva `Pending`/`ReleasePending`, se fija `next_attempt_at=expiresAt` y se reevalúa cuando el reloj de Orders alcance el deadline.
4. Si el reloj de Orders ya alcanzó `expiresAt` pero falta evidencia E-A/E-B, tampoco se terminaliza: se reintenta o se escala según §1.13. No se inventa una ausencia ni se libera un hold no localizado.
5. No hay transacción distribuida ni coordinación de relojes en tiempo real: solo una regla de autoridad. Inventory no espera a Orders para decidir su propia reserva; Orders no acepta el reloj de Inventory para decidir su propio terminal.
6. La comprobación aplica al terminal `Expired`. `Cancelled`, `Failed(stock_rejected)` y `Failed(incident)` no son terminales por deadline y no exigen esta segunda comprobación; si dependen de una ausencia estable, esta sigue siendo válida con el reloj de Inventory.

**Ejemplo B38:** `expiresAt=10:15:00`, Inventory marca `10:15:02` y devuelve `DEADLINE_PASSED`, Orders marca `10:14:58`. Orders **no** escribe `Expired`: conserva `Pending`, registra el desfase y reintenta a las `10:15:00` de su propio reloj. Cuando su reloj alcanza el deadline, la evidencia E-A ya obtenida permite escribir `Expired + None`.

**Ejemplo B37:** Inventory devuelve `ABSENT_STABLE` porque su reloj ya pasó el deadline, pero Orders aún no. El intento no se terminaliza; la ausencia estable sigue siendo evidencia de Inventory, pero el terminal `Expired` espera al reloj de Orders.

### Guarda atómica de `Expired` con `decision_time` post-lock (B42)

La comprobación del reloj de Orders no es un `SELECT` previo fuera de la transacción ni una validación en PHP. La transición a `Expired` usa el siguiente protocolo, idéntico en HTTP y en worker:

1. `BEGIN`.
2. `SELECT ... FROM checkout_attempts WHERE id = :attemptId FOR UPDATE`. Esta sentencia adquiere el lock exclusivo de la fila y lo mantiene hasta el `COMMIT`/`ROLLBACK`. Si otro proceso la tiene bloqueada, aquí es donde se espera.
3. `SELECT UTC_TIMESTAMP(6) INTO :decision_time` (o equivalente que devuelva una sola fila) en una sentencia **independiente, posterior** a la adquisición del lock. El valor debe provenir necesariamente de esta sentencia; no se acepta un instante calculado antes de la espera, por otra conexión ni en PHP.
4. `UPDATE` condicional que escribe el terminal, con `reservation_deadline <= :decision_time` y las guardas de tuple/lease.
5. `COMMIT`.

Ejemplo normativo desde `AwaitingPayment + Pending`:

```sql
BEGIN;

SELECT id, status, reservation_state, closing_reason, lease_token, reservation_deadline
FROM checkout_attempts
WHERE id = :attemptId
FOR UPDATE;

SELECT UTC_TIMESTAMP(6) AS decision_time;

UPDATE checkout_attempts
SET status = 'Expired',
    reservation_state = 'None',
    closing_reason = 'deadline',
    reservation_release_reason = NULL,
    reservation_resolved_at = :decision_time,
    updated_at = :decision_time
WHERE id = :attemptId
  AND status = 'AwaitingPayment'
  AND reservation_state = 'Pending'
  AND closing_reason IS NULL
  AND lease_token = :token
  AND reservation_deadline <= :decision_time;

COMMIT;
```

La sentencia `SELECT UTC_TIMESTAMP(6)` del ejemplo no espera locks: el instante que devuelve es el de una sentencia posterior al lock, no el de una sentencia que haya quedado esperando. El `UPDATE` no vuelve a esperar la fila porque la transacción ya la tiene bloqueada.

La misma forma se usa desde `Releasing + ReleasePending` y en el worker: cambian el estado de origen y el `closing_reason` esperado (`deadline` para la ruta que puede terminalizar como `Expired`; `cancelled` e `incident` producen otros terminales), no la condición de deadline ni el protocolo. En la ruta desde `AwaitingPayment + Pending`, el mismo `UPDATE` fija `closing_reason='deadline'` y exige `closing_reason IS NULL`; una cancelación concurrente que ya fijó `cancelled` no se sobrescribe. `reservation_deadline` es el deadline del snapshot de Orders, no el `expiresAt` que devolvió Inventory.

#### Por qué el protocolo preserva la atomicidad

- El lock de la fila se adquiere **antes** de leer `decision_time` y se mantiene hasta el `COMMIT`. Ningún otro proceso puede modificar `status`, `reservation_state`, `closing_reason`, `lease_token` ni `reservation_deadline` entre la lectura y la escritura.
- El `UPDATE` incluye el predicado de deadline y todas las guardas de tuple/lease; no se apoya en una comprobación previa. Si el tuple cambió antes de adquirir el lock, el `SELECT ... FOR UPDATE` ve el valor actualizado (lectura actual) y el `UPDATE` afecta 0 filas.
- La decisión se toma en `decision_time` y la escritura ocurre en la misma transacción que mantiene el lock. El `COMMIT` puede ser posterior a `decision_time`, pero el terminal solo se escribe si el deadline ya venció en el instante post-lock; nunca se adelanta el terminal por el inicio de una sentencia anterior.
- No hay ventana entre la comprobación y la escritura: el `UPDATE` ya no espera el lock. La única espera es la del `SELECT ... FOR UPDATE`, y el reloj se lee después.

#### Por qué no contradice B38

B38 exige que sea el reloj de Orders el que decida el terminal `Expired` y que la comprobación ocurra en la misma transacción que la escritura. El protocolo lo cumple: el lock, la lectura `UTC_TIMESTAMP(6)` y el `UPDATE` pertenecen a la misma transacción y a la misma primaria de Orders; no se usa el reloj de Inventory ni una réplica. La diferencia con la formulación anterior es que el valor del reloj ya no se toma del inicio de la sentencia que espera, sino de una sentencia posterior al lock.

| Ruta | Comprobación del reloj | Escritura | Si la guarda afecta 0 filas |
|---|---|---|---|
| HTTP, primera llamada | Lock + `SELECT UTC_TIMESTAMP(6)` post-lock; predicado en el `UPDATE` | Una sola transacción condicional | Releer; si el estado no cambió y `decision_time < reservation_deadline`, `next_attempt_at=reservation_deadline`, métrica `clock_skew_detected`; si cambió, descartar el resultado |
| HTTP, replay idempotente | Igual | Igual | Igual; el replay no evita la guarda |
| Worker de recuperación | Igual | Igual | Igual; no se reintenta la escritura con el mismo token en el ciclo |
| Sweep de Inventory | No aplica: no escribe en Orders | — | — |

Reglas:

- Un `SELECT UTC_TIMESTAMP()` seguido de un `UPDATE` sin `reservation_deadline <= :decision_time` es una violación de B38/B42, aunque el valor leído se use para decidir en PHP.
- Un `UPDATE` que evalúa `reservation_deadline <= UTC_TIMESTAMP()` directamente, o que usa un `:decision_time` calculado antes de adquirir el lock, también es una violación de B42 en la ruta `Expired`.
- La guarda y la escritura del terminal están en la misma transacción; no se separa la comprobación del `UPDATE` en dos transacciones. El lock se mantiene hasta el `COMMIT`.
- Si la guarda falla por el reloj (`decision_time < reservation_deadline`), no se escribe `Expired` ni `None`; el intento conserva su estado y se reintenta en `expiresAt` del reloj de Orders.
- Si la guarda falla porque otro proceso cambió el tuple antes del lock, se aplica la regla general de 0 filas: releer y responder el estado autoritativo, sin repetir con el mismo token.
- Si el resultado pendiente era `RELEASED`/`ALREADY_RELEASED` y la guarda de `Expired` falla por el reloj, tampoco se persiste `Releasing + Released` (combinación prohibida): el intento conserva `ReleasePending` y el reintento vuelve a consultar/liberar de forma idempotente. La liberación ya ejecutada en Inventory no se pierde; solo se aplaza el terminal.
- `Cancelled` y `Failed` no llevan esta guarda porque no son terminales por deadline; su evidencia E-A/E-B se valida según §5.3.
- Controles negativos obligatorios: status, `reservation_state`, `closing_reason` o `lease_token` alterados antes de adquirir el lock, y `decision_time < E`, deben producir 0 filas y ningún terminal (T4b).

### Reloj de pared y failover: decisión B50-A y riesgo residual

**Decisión aprobada (B50-A):** se acepta el failover como **riesgo residual operativo** en el bloque 01. No se introduce fencing, generación de primaria, epoch, clock ID ni un mecanismo equivalente **en el código o en el contrato**. El diseño no afirma que la evidencia de ausencia sobreviva a un failover ni que Orders pueda detectarlo; la garantía técnica de §1.4 se limita al supuesto operativo descrito aquí.

La prueba de §1.4 presupone que el reloj de **Inventory** no decrece y que la inserción, la comprobación y la lectura de ausencia usan la misma primaria de Inventory. La guarda de B42 presupone que el reloj de **Orders** no decrece y que la comprobación y el terminal se escriben en la misma primaria de Orders. `UTC_TIMESTAMP()` no es monótono: NTP en modo slew evita saltos, pero un ajuste brusco, un reloj mal configurado o un failover pueden moverlo hacia atrás. Un salto hacia atrás de Inventory entre `t0` y una comprobación posterior puede hacer que una petición creada después de `ABSENT_STABLE` lea `t_check < E` y produzca un hold tardío; el teorema deja de aplicar. Un salto de Orders puede adelantar o retrasar el terminal `Expired`.

#### Supuestos operativos exigidos

1. **Primaria autoritativa única para reservas y evidencias.** Inventory tiene una única primaria autoritativa para reservas, comprobaciones de deadline y lecturas de ausencia. Orders tiene una única primaria autoritativa para la comprobación del reloj y la escritura del terminal. No se usan réplicas de lectura, cachés ni conexiones ambiguas para estas rutas.
2. **Promoción con la primaria anterior fenced.** Un failover solo se considera operativo si la primaria anterior queda aislada/fenced antes de promover la nueva. Sin fencing, dos primarias podrían aceptar reservas o terminales; ese caso queda fuera del supuesto y es una incidencia grave.
3. **Replicación que preserva las reservas confirmadas.** La promoción debe conservar las reservas y peticiones ya confirmadas. Una pérdida de datos confirmados invalida la evidencia y exige reconciliación; no se compensa con una lectura de ausencia.
4. **Relojes UTC con NTP/slew y detección de anomalías.** Ambas bases en UTC, con NTP en modo slew y monitorización que detecte retrocesos, saltos hacia adelante y desviaciones por encima del umbral operativo. La detección es externa; no se asume que MySQL avise.
5. **Detección externa y procedimiento operativo.** La monitorización detecta failovers, cambios de primaria y anomalías de reloj; existe un procedimiento con responsable, evidencia y escalado. Orders no detecta el failover por sí mismo.
6. **Invalidación de evidencias pendientes.** Tras detectar un failover o una anomalía de reloj, las evidencias de ausencia **pendientes** (obtenidas antes del evento y aún no aplicadas a un terminal) no se consideran automáticamente válidas. Se descartan, se relee en la primaria actual y se reevalúa el reloj.
7. **La relectura es mitigación, no garantía.** Releer en la primaria actual reduce la ventana, pero no protege frente a un failover posterior ni frente a una primaria nueva con otro reloj. No se cachea `ABSENT_STABLE`.
8. **Orders no puede invalidar automáticamente una evidencia antigua.** El contrato no transporta época de primaria ni identidad de reloj; Orders no puede saber si la evidencia procede de la primaria actual. La invalidación es una acción operativa basada en la detección externa, no una garantía del código.

#### Escenarios que deben distinguirse

| Escenario | Qué ocurre | Respuesta normativa |
|---|---|---|
| Failover **antes** de la evidencia | La lectura de ausencia todavía no se ha producido o se estaba ejecutando en la primaria anterior | Se descarta cualquier resultado en vuelo; se relee en la primaria actual; si no se puede verificar la primaria o el reloj, Inventory responde `UNKNOWN` y no se terminaliza |
| Failover **después** de la evidencia y **antes** del terminal | Existe `ABSENT_STABLE` de la primaria anterior, aún no aplicado | La evidencia se invalida; no se usa para `None`/`Cancelled + None`; se relee en la primaria actual y se reevalúa el reloj de Orders. Si ya no se puede obtener evidencia, el intento sigue no terminal |
| Failover **después** del terminal | El terminal ya se escribió con la evidencia antigua | No se puede deshacer automáticamente; se abre incidencia, se reconcilia el stock y se comprueba si apareció un hold. La respuesta es operativa, no una garantía retroactiva |
| Anomalía de reloj **antes** de la evidencia | El reloj de Inventory retrocede o salta antes de `t0`/`FOR SHARE` | No se acredita `ABSENT_STABLE`; se registra la anomalía y se espera a un reloj verificado |
| Anomalía de reloj **después** de la evidencia y antes del terminal | La evidencia se obtuvo con un reloj que luego cambió | Se invalida la evidencia pendiente; se reevalúa con el reloj corregido; si el salto es hacia adelante, se comprueba que no se haya escrito un terminal prematuro |
| Anomalía de reloj en Orders | El reloj de Orders adelanta o atrasa el terminal | La guarda de B42 evita el terminal prematuro porque decide con `decision_time` posterior al lock, pero no corrige un reloj mal configurado; se detecta, se registra y se reintenta con el reloj verificado |

#### Mitigaciones operativas

- registrar `@@server_uuid` (o identidad equivalente de la primaria) y el offset de reloj en la evidencia operativa y en las alertas;
- no cachear `ABSENT_STABLE`; cada terminal que dependa de ausencia se basa en una lectura de la primaria actual;
- tratar un error de conexión, un failover o un salto de reloj detectado como `UNKNOWN`/incidencia, nunca como ausencia;
- tras un failover, verificar la primaria y el offset antes de aceptar escrituras de reserva o terminales; si no se puede verificar, Inventory responde `UNKNOWN` y no crea reservas nuevas hasta recuperar el supuesto;
- abrir incidencia y revisar los terminales escritos en la ventana del failover; si aparece un hold tardío, reconciliar stock y no confiar en la evidencia anterior;
- ejecutar simulacros operativos periódicos con el procedimiento y la evidencia esperada.

#### Drills operativos, no pruebas técnicas

`FailoverInvalidatesAbsenceEvidenceTest` y `ClockStepBackInvalidatesAbsenceTest` se reclasifican como **drills/simulacros operativos**. No son pruebas técnicas de una garantía que el código no tiene y no deben citarse como proof de I51/I54. Cada drill debe definir:

- **Procedimiento:** cómo se provoca o simula el failover/cambio de primaria o el salto de reloj en un entorno aislado, y cómo se detecta.
- **Evidencia esperada:** identidad de la primaria antes/después, offset de reloj, evidencia de ausencia obtenida, decisión tomada, estado final del intento y del stock.
- **Responsable:** quién ejecuta, quién observa y quién aprueba el resultado.
- **Criterio de éxito:** la evidencia anterior no se reutiliza, el intento no se terminaliza con ella, se relee en la primaria actual y se registra la incidencia.
- **Limitación:** el drill demuestra el procedimiento operativo, no que el sistema detecte o invalide automáticamente un failover.

Si no se puede definir un procedimiento verificable, se eliminan del catálogo las afirmaciones que no puedan probarse; no se mantienen como tests que sugieren una garantía inexistente.

#### Riesgo residual R42

| Aspecto | Contenido |
|---|---|
| Causa | Failover de MySQL o cambio de primaria entre la lectura de ausencia y la escritura del terminal, con una primaria de reloj distinto; anomalía de reloj no detectada |
| Impacto | Evidencia de ausencia inválida y posible hold tardío; terminal prematuro o retrasado; reconciliación manual necesaria |
| Supuestos | Los ocho supuestos operativos anteriores; sin fencing ni generación de primaria en el contrato |
| Detección | Monitorización externa de primaria, `@@server_uuid`, offset de reloj, alertas de failover y de salto; revisión de terminales en la ventana |
| Mitigación | Relectura en la primaria actual, invalidación de evidencias pendientes, `UNKNOWN` si no se verifica, NTP/slew, procedimiento operativo y drills |
| Respuesta | Incidencia, reconciliación de stock, revisión de terminales afectados, comunicación y corrección del procedimiento; no se declara la garantía recuperada sin verificar primaria y reloj |

El contrato actual no transporta una época de primaria ni un identificador de reloj; por eso el supuesto es **operativo**, no demostrado por el código. B50-A acepta este riesgo residual y no lo convierte en una garantía.

---

# 3. Diagramas de secuencia

## 3.1 Checkout satisfactorio

```mermaid
sequenceDiagram
    autonumber
    participant C as Cliente
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory

    C->>O: POST checkout con Idempotency-Key
    O->>ODB: BEGIN
    O->>ODB: SELECT orders FOR UPDATE
    O->>ODB: SELECT order_lines FOR UPDATE
    O->>ODB: buscar Idempotency-Key (replay si existe)
    O->>ODB: si no existe, revalidar estado y elegibilidad
    O->>ODB: UTC_TIMESTAMP y calcular expiresAt
    O->>ODB: INSERT attempt Pending con leaseToken O y lease_until now+budget
    O->>ODB: INSERT idempotency key
    O->>ODB: COMMIT
    Note over O,ODB: Lock liberado. El intento es el unico no terminal y conserva el lease inicial O
    O->>I: ReserveStockBatch R, expiresAt, lineas
    I->>IDB: BEGIN
    I->>IDB: INSERT reservation_request R outcome pendiente
    I->>IDB: SELECT stock_items FOR UPDATE orden productId
    I->>IDB: UTC_TIMESTAMP menor que expiresAt
    I->>IDB: reservar todo o nada y actualizar contadores
    I->>IDB: UPDATE request outcome RESERVED
    I->>IDB: INSERT outbox stock_reserved
    I->>IDB: COMMIT
    I-->>O: RESERVED con reservas ACTIVE y originalReleaseReason null
    O->>ODB: BEGIN
    O->>ODB: validar completitud, todas ACTIVE, originalReleaseReason null, DB now < expiresAt y fingerprint/deadline
    O->>ODB: UPDATE attempt Active WHERE status, state, closing_reason null, lease O
    O->>ODB: limpiar lease y fijar next_attempt_at = expiresAt
    O->>ODB: COMMIT
    O-->>C: 200 attempt Active
    Note over O,I: La sesion de pago es bloque 02
```

## 3.2 Dos solicitudes simultáneas de checkout

```mermaid
sequenceDiagram
    autonumber
    participant CA as Cliente A
    participant CB as Cliente B
    participant OA as Orders TX A
    participant OB as Orders TX B
    participant DB as MySQL Orders

    CA->>OA: checkout clave K1
    CB->>OB: checkout clave K2
    OA->>DB: BEGIN y SELECT order FOR UPDATE
    OB->>DB: BEGIN y SELECT order FOR UPDATE espera
    OA->>DB: buscar Idempotency-Key K1; no existe
    OA->>DB: revalidar elegibilidad sin intento
    OA->>DB: INSERT attempt Pending
    OA->>DB: INSERT idempotency K1 con attempt
    OA->>DB: COMMIT
    DB-->>OB: lock concedido
    OB->>DB: buscar Idempotency-Key K2; no existe
    OB->>DB: revalidar elegibilidad y ver attempt Pending
    OB->>DB: INSERT idempotency K2 con response 409
    OB->>DB: COMMIT
    OB-->>CB: 409 active_checkout_attempt
    Note over OA,DB: Si TX A revierte, TX B crea el intento
    Note over OB,DB: Con la misma clave K1, TX B haria replay antes de evaluar elegibilidad
```

## 3.3 Reserva confirmada con respuesta perdida

```mermaid
sequenceDiagram
    autonumber
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory
    participant W as Worker de recuperacion

    O->>I: ReserveStockBatch R
    I->>IDB: BEGIN, INSERT request R
    I->>IDB: locks de stock, reservas, outbox
    I->>IDB: COMMIT outcome RESERVED
    I--xO: respuesta perdida por timeout
    O->>ODB: attempt sigue Pending con reservation_blocker unknown_result
    O->>ODB: limpiar lease con token O y fijar next_attempt_at = now + backoff
    Note over O,ODB: No se marca Failed ni se libera nada
    W->>ODB: claim con lease token
    W->>I: replay ReserveStockBatch R
    I->>IDB: SELECT request R fingerprint igual
    I->>IDB: no reejecuta el efecto
    I-->>W: RESERVED original y estado actual
    Note over W,I: Aplicar la tabla de §1.3 antes de escribir: el outcome historico no autoriza Active
    W->>ODB: clasificar: todas ACTIVE, original null, DB now < expiresAt?
    alt todas ACTIVE y deadline vigente
        W->>ODB: UPDATE attempt Active WHERE status, state, closing_reason null, lease W
        W->>ODB: limpiar lease y fijar next_attempt_at = expiresAt
    else todas terminales
        W->>ODB: UPDATE terminal segun §5.3, nunca Active
    else todas ACTIVE y DB now >= expiresAt
        W->>ODB: UPDATE Releasing + ReleasePending
    else mixto ACTIVE/terminal o motivo con ACTIVE
        W->>ODB: UNKNOWN + incidencia, sin escribir estado
    end
```

## 3.4 Caída de Orders después del commit de Inventory

```mermaid
sequenceDiagram
    autonumber
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory
    participant W as Worker de recuperacion

    O->>ODB: INSERT attempt Pending con lease O, COMMIT
    O->>I: ReserveStockBatch R
    I->>IDB: INSERT request R y reservas, COMMIT
    O--xO: proceso caido antes de registrar el resultado
    Note over ODB: El intento queda Pending con lease vencido
    W->>ODB: claim SELECT FOR UPDATE SKIP LOCKED tras vencer el lease
    W->>I: replay ReserveStockBatch R
    I-->>W: RESERVED original
    Note over W,I: Clasificar con §1.3: todas ACTIVE y deadline vigente -> Active; terminales -> §5.3; todas ACTIVE vencidas -> ReleasePending; mixto -> UNKNOWN
    W->>ODB: si todas ACTIVE y now < expiresAt: UPDATE Active; si no, UPDATE segun §1.3/§5.3
    Note over W,ODB: Si el UPDATE afecta 0 filas, otro proceso avanzo y no se sobrescribe
```

## 3.5 Inventory no disponible hasta después del deadline

```mermaid
sequenceDiagram
    autonumber
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory
    participant W as Worker de recuperacion

    O->>I: ReserveStockBatch R expiresAt T
    I--xO: conexion rechazada
    O->>ODB: attempt Pending reservation_blocker unreachable
    O->>ODB: limpiar lease con token O y fijar next_attempt_at
    Note over ODB: El deadline T vence. El intento sigue Pending
    W->>I: replay tras el deadline
    I->>IDB: BEGIN, INSERT request R
    I->>IDB: locks de stock
    I->>IDB: UTC_TIMESTAMP mayor o igual que T
    I->>IDB: outcome DEADLINE_PASSED sin reservas
    I->>IDB: COMMIT
    I-->>W: DEADLINE_PASSED
    W->>ODB: SELECT attempt FOR UPDATE; SELECT UTC_TIMESTAMP(6) como decision_time; UPDATE Expired + None si decision_time >= T y el tuple/lease siguen vigentes; si no, Pending + next_attempt_at = T
    Note over W,ODB: El lock se mantiene; decision_time se lee tras el lock y el predicado reservation_deadline <= decision_time va dentro del UPDATE que escribe Expired (B42), no en un SELECT previo
    Note over ODB: Si el INSERT no puede confirmarse, sigue Pending y se reintenta
```

## 3.6 Expiración concurrente con una reserva

```mermaid
sequenceDiagram
    autonumber
    participant R as TX reserva R
    participant E as Sweep de expiracion
    participant DB as MySQL Inventory

    Note over R,DB: Escenario A: la reserva gana y confirma antes del deadline
    R->>DB: BEGIN
    R->>DB: INSERT request R outcome pendiente
    R->>DB: SELECT stock_items FOR UPDATE orden ascendente
    R->>DB: UTC_TIMESTAMP menor que expiresAt
    R->>DB: INSERT reservas ACTIVE expiresAt T
    R->>DB: UPDATE request outcome RESERVED
    R->>DB: INSERT outbox
    R->>DB: COMMIT
    E->>DB: SELECT candidatas con reservas ACTIVE y expires_at menor o igual que DB now
    Note over E,DB: Sin fila: R no es candidata porque su deadline sigue vigente
    Note over R,E: Un hold no se expira antes de su deadline

    Note over R,DB: Escenario B: el deadline vence antes de que la reserva compruebe
    R->>DB: BEGIN
    R->>DB: INSERT request R outcome pendiente
    R->>DB: SELECT stock_items FOR UPDATE (espera)
    E->>DB: SELECT candidatas con reservas ACTIVE y expires_at menor o igual que DB now
    Note over E,DB: Sin fila: R no esta confirmada o no tiene lineas ACTIVE; SKIP LOCKED la salta
    R->>DB: obtiene los locks y comprueba UTC_TIMESTAMP mayor o igual que expiresAt
    R->>DB: UPDATE outcome DEADLINE_PASSED, sin reservas, COMMIT
    E->>DB: nuevo ciclo: R no tiene lineas ACTIVE que expirar
    Note over R,E: En este escenario no hay hold; el sweep no encuentra lineas ACTIVE que expirar
```

El sweep solo selecciona peticiones con `outcome=RESERVED` y al menos una reserva `active` cuyo `expires_at <= DB now` (§4.4). Un hold vigente no es candidato. Si la reserva comprueba el deadline antes de que venza pero confirma después (carrera residual de §2.3), el hold nace ya vencido y el sweep lo cierra en el siguiente ciclo; Orders no lo marca `Active`. Si la comprobación ocurre después del deadline, Inventory devuelve `DEADLINE_PASSED` y no hay hold. En ningún caso el sweep expira un hold antes de su deadline ni compite por una fila no confirmada.

## 3.7 Reintento con fingerprint diferente

```mermaid
sequenceDiagram
    autonumber
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory

    O->>I: request R fingerprint F1
    I->>IDB: INSERT request R F1 y reservas, COMMIT
    I-->>O: RESERVED
    O->>I: request R fingerprint F2
    I->>IDB: INSERT duplicado, leer request R
    I->>IDB: comparar fingerprint F1 distinto de F2
    I-->>O: 409 reservation_request_conflict con mismatch
    O->>ODB: attempt sigue Pending con reservation_blocker fingerprint_conflict (publico incident)
    Note over O,ODB: No Failed, no release a ciegas, no nueva identidad
    O->>I: GetReservationRequest R, expiresAt
    I-->>O: outcome, fingerprint y estado actual
    O->>I: ReleaseReservationBatch R, requestedReleaseReason incident, expiresAt
    I->>IDB: cierre atomico de todas las lineas y persistir release_reason incident
    I-->>O: RELEASED con effectiveReleaseReason y originalReleaseReason incident
    O->>ODB: intento Failed(incident) y reservation_release_reason incident
```

## 3.8 Petición HTTP concurrente con worker de recuperación

```mermaid
sequenceDiagram
    autonumber
    participant H as Peticion HTTP creadora
    participant W as Worker
    participant ODB as MySQL Orders
    participant I as Inventory

    H->>ODB: INSERT attempt Pending con leaseToken H en la transaccion inicial
    H->>I: ReserveStockBatch R
    Note over H,I: La llamada supera el presupuesto y H no puede escribir el resultado
    W->>ODB: BEGIN SELECT attempt FOR UPDATE SKIP LOCKED con lease vencido
    W->>ODB: UPDATE lease_token W, lease_until +30s; COMMIT
    W->>I: replay ReserveStockBatch R
    I-->>W: RESERVED original; todas ACTIVE, original null, now menor que expiresAt
    W->>ODB: UPDATE attempt Active WHERE status, state, closing_reason null, lease W
    ODB-->>W: 1 fila
    I-->>H: RESERVED original (respuesta tardia)
    H->>ODB: UPDATE attempt Active WHERE status, state, closing_reason null, lease H
    ODB-->>H: 0 filas
    H->>ODB: releer estado actual
    H-->>H: responde el estado autoritativo, sin reclamar ni sobrescribir
    Note over H,W: H conserva el lease inicial; W solo lo reclama cuando vence. La guarda por token impide la doble escritura
```

## 3.9 Cancelación con reserva desconocida

```mermaid
sequenceDiagram
    autonumber
    participant C as Cliente
    participant O as Orders
    participant ODB as MySQL Orders
    participant I as Inventory
    participant IDB as MySQL Inventory
    participant W as Worker

    C->>O: cancelar pedido
    O->>ODB: BEGIN SELECT order FOR UPDATE
    O->>ODB: verificar intento AwaitingPayment y Pending
    O->>ODB: UPDATE attempt Releasing, Pending, closingReason cancelled, lease NULL
    O->>ODB: COMMIT
    Note over ODB: No es terminal: la incertidumbre se conserva
    W->>I: GetReservationRequest R, expiresAt (nunca ReserveStockBatch)
    I->>IDB: SELECT request R FOR SHARE (o FOR UPDATE solo con decisión expresa)
    IDB-->>I: sin fila
    I-->>W: NOT_FOUND absence NOT_STABLE
    W->>ODB: sigue Releasing y Pending sin cerrar
    W->>I: reintento tras el deadline
    I->>IDB: SELECT request R FOR SHARE (o FOR UPDATE solo con decisión expresa), sin fila
    I-->>W: NOT_FOUND absence STABLE
    W->>ODB: UPDATE intento Cancelled y reservationState None
    Note over W,ODB: Puede ocurrir con el reloj de Orders aun antes de expiresAt: Cancelled no decide por deadline; B41 impide un hold posterior
    Note over W,ODB: Si la peticion aparece con hold, se registra ReleasePending y se libera
```

---

# 4. Contratos definitivos

## 4.1 `ReserveStockBatch`

```
ReserveStockBatch(
  reservationRequestId : UUID,
  orderId               : UUID,
  expiresAt             : instante UTC absoluto,
  lines                 : [{ productId, quantity > 0, reservationId }]
)
```

Reglas:

1. Líneas consolidadas y ordenadas por `productId`; el handler reordena para bloquear.
2. Inserta la fila de petición **antes** de los locks de stock, con `outcome` nulo hasta el final de la transacción y `release_reason=NULL` hasta el primer cierre.
3. Bloquea todos los stock items en orden ascendente.
4. Comprueba `expiresAt` con reloj de base de datos después de los locks, en una sentencia separada de la inserción y de los locks (B49).
5. Si `DB now >= expiresAt`: `outcome=DEADLINE_PASSED`, sin reservas.
6. Si no: comprueba **todas** las líneas y reserva todo o nada; `outcome=RESERVED` o `REJECTED` con todas las líneas no disponibles.
7. Escribe reservas, contadores y Outbox en la misma transacción.
8. Si la petición ya existe: compara huella; igual → replay del outcome original + estado actual + `originalReleaseReason` si el hold ya se cerró; distinta → `409 reservation_request_conflict`. Un replay nunca reejecuta el efecto ni reescribe el motivo. El replay lee la petición y el conjunto completo de líneas en una transacción consistente; una lectura parcial es `UNKNOWN`.

Validación previa al paso 2: Inventory recomputa cada `reservationId` con §4.6.1. Una divergencia es `409 reservation_request_conflict`/incidencia y no crea petición ni reservas.

Respuesta:

```
ReservationBatchResult(
  reservationRequestId : UUID,
  fingerprint          : SHA-256,
  expectedLineCount : integer,
  outcome           : RESERVED | REJECTED | DEADLINE_PASSED,
  expiresAt         : instante,
  originalReleaseReason : expired | deadline | cancelled | incident | explicit | integrity | null,
  reservations      : [{ reservationId, productId, quantity,
                         status: ACTIVE | CONFIRMED_HOLD | EXPIRED | RELEASED }],
  failures          : [{ productId, reason: INSUFFICIENT | UNKNOWN_PRODUCT, available? }]
)
```

Invariante de completitud: `count(reservations) + count(failures) == expectedLineCount` para `RESERVED` y `REJECTED`. Cada línea esperada aparece exactamente una vez. Para `RESERVED`, todas las entradas deben ser reservas y `failures` debe estar vacío; para `REJECTED`, al revés. Una respuesta que no cumpla esta igualdad o que mezcle reservas y fallos es incompleta y se trata como `UNKNOWN`.

`originalReleaseReason` es `null` si el hold sigue `ACTIVE` o nunca existió. Si todas las líneas son terminales y el motivo persistido es `null`, la respuesta es `UNKNOWN`/incidencia. Un `outcome` nulo en una fila visible es una violación de invariante: `UNKNOWN`, nunca evidencia. El replay devuelve el motivo original persistido; no lo recalcula.

`CONFIRMED_HOLD` figura en el enum por compatibilidad con el bloque 02, pero el bloque 01 no lo produce ni lo acepta como evidencia (§5.7).

Errores: `409 reservation_request_conflict`, `422` validación, `503`/timeout = desconocido.

## 4.2 `GetReservationRequest`

```
GetReservationRequest(reservationRequestId, expiresAt) ->
  FOUND { reservationRequestId, outcome, fingerprint, expiresAt,
          expectedLineCount, originalReleaseReason?, reservations[], failures[] }
  | NOT_FOUND { reservationRequestId, absence: NOT_STABLE | STABLE }
  | UNKNOWN
```

`FOUND` y `NOT_FOUND` devuelven `reservationRequestId`, que debe coincidir con el solicitado. En `FOUND`, `expiresAt` es el deadline autoritativo persistido (`storedExpiresAt`); si falta, no coincide con el deadline `E` del intento, o el fingerprint/líneas no son coherentes, la respuesta es `UNKNOWN`/integridad, nunca `Active`, E-B ordinaria ni `Expired`. `Get` no devuelve ni infiere `deadlineMismatch`.

- Sin efectos.
- `expiresAt` es el deadline absoluto del snapshot del intento. Es imprescindible cuando la petición no existe: Inventory no tiene otra fuente para decidir si ya no puede aparecer.
- `NOT_FOUND` se obtiene con lectura bloqueante `FOR SHARE` (o `FOR UPDATE` solo con decisión expresa) en el aislamiento y locking que las sondas SQL de T1–T4a acreditan experimentalmente y que las pruebas de integración deberán confirmar (§2.2).
- `absence=STABLE` solo si `t0 := UTC_TIMESTAMP()` se capturó **antes** del `FOR SHARE` en la misma conexión, la lectura se completó, no hubo fila, no hubo timeout y `t0 >= expiresAt`.
- `absence=NOT_STABLE` solo si la lectura se completó, no hubo fila y `DB now < expiresAt`. Una lectura no concluyente **nunca** produce `NOT_STABLE`.
- `UNKNOWN` si hay timeout de lock, `lock wait timeout`, error de transporte o cualquier lectura no concluyente.

| Resultado de la lectura | Respuesta |
|---|---|
| Lectura completada, fila encontrada | `FOUND` |
| Lectura completada, fila ausente, `now < expiresAt` | `NOT_FOUND NOT_STABLE` |
| Lectura completada, fila ausente, `t0` capturado antes del `FOR SHARE` y `t0 >= expiresAt`, ausencia demostrada | `NOT_FOUND STABLE` |
| Timeout, `lock wait timeout` o error de transporte | `UNKNOWN` |
| Fila visible con `outcome=null` | `UNKNOWN` + incidencia |

La diferencia es deliberada: `NOT_FOUND STABLE` puede terminalizar un intento, así que exige una lectura concluyente. `NOT_STABLE` solo describe una ausencia observada antes del deadline, no una lectura fallida. `NOT_FOUND STABLE` acredita la ausencia con el reloj de Inventory; si el terminal es `Expired`, Orders exige además su propio reloj ≥ `expiresAt` antes de escribirlo (§2.4, B38). Si el cierre es por cancelación, `NOT_FOUND STABLE` permite `Cancelled + None` aunque Orders aún no haya alcanzado su deadline: la prueba de no aparición tardía de §1.4 garantiza que no aparecerá un hold (B41); ese caso temprano presupone desfase/failover, no es la ruta normal (B50).

- `FOUND` se obtiene de una lectura consistente de la petición y todas sus líneas; una lectura parcial es `UNKNOWN`.
- `FOUND` con `outcome=RESERVED`/`REJECTED` debe ser completo: `count(reservations) + count(failures) == expectedLineCount`. Si falta o sobra una línea, `UNKNOWN`. Para `RESERVED`, todas las entradas son reservas y `failures` está vacío; para `REJECTED`, al revés. Para `DEADLINE_PASSED` no hay líneas que reportar.
- `FOUND` con `outcome` nulo es una violación de invariante: se responde `UNKNOWN`, nunca ausencia ni reserva. Una fila visible con `outcome` nulo no acredita ninguna evidencia.
- `FOUND` devuelve `originalReleaseReason` si el hold ya está cerrado. Si todas las líneas son terminales y el motivo persistido es `null`, la respuesta es `UNKNOWN`/incidencia.
- Si `FOUND` devuelve un `expiresAt` distinto del solicitado `E`, o falta, o el fingerprint/líneas no son coherentes, la respuesta es `UNKNOWN`/integridad: nunca `Active`, nunca E-B ordinaria y nunca `Expired`. No se reinterpreta el `outcome` ni se usa `originalReleaseReason` para terminalizar con un deadline divergente. La validación de `Release` con `deadlineMismatch` se rige por §1.3/§4.3; `Get` y el replay de `ReserveStockBatch` no devuelven `deadlineMismatch`.

## 4.3 `ReleaseReservationBatch`

```
ReleaseReservationBatch(reservationRequestId, requestedReleaseReason, expiresAt) ->
  RELEASED        { reservationRequestId, fingerprint, outcome, expectedLineCount,
                    storedExpiresAt, deadlineMismatch, requestedReleaseReason,
                    effectiveReleaseReason, originalReleaseReason,
                    reservations[], failures: [] }
  | ALREADY_RELEASED { reservationRequestId, fingerprint, outcome, expectedLineCount,
                       storedExpiresAt, deadlineMismatch, requestedReleaseReason,
                       effectiveReleaseReason: null, originalReleaseReason,
                       reservations[], failures: [] }
  | HOLD_ACTIVE   { reservationRequestId, fingerprint, outcome, expectedLineCount,
                    storedExpiresAt, deadlineMismatch, requestedReleaseReason,
                    effectiveReleaseReason: null }
  | NO_HOLD       { reservationRequestId, fingerprint, outcome, expectedLineCount,
                    storedExpiresAt, deadlineMismatch, requestedReleaseReason,
                    originalReleaseReason: null }
  | NOT_FOUND     { reservationRequestId, absence: NOT_STABLE | STABLE }
  | UNKNOWN
```

Campos obligatorios en `RELEASED`, `ALREADY_RELEASED`, `HOLD_ACTIVE` y `NO_HOLD`: `reservationRequestId`, `fingerprint`, `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch` booleano, `requestedReleaseReason`, `effectiveReleaseReason` (nulo donde corresponde), `originalReleaseReason` (nulo en `NO_HOLD`) y, en `RELEASED`/`ALREADY_RELEASED`, la colección completa `reservations[]` (y `failures=[]`). La ausencia de `fingerprint`, `storedExpiresAt`, `deadlineMismatch`, `originalReleaseReason`, `outcome` o líneas produce `UNKNOWN`, nunca `false` implícito. `NOT_FOUND`/`UNKNOWN` no devuelven `deadlineMismatch`.

| Respuesta | Significado | Efecto en Orders |
|---|---|---|
| `RELEASED` | Había hold activo y se cerró en esta transacción; las líneas persistidas quedan `RELEASED` | E-B. Sin `deadlineMismatch`, `effective=requested=original`; con `deadlineMismatch=true`, `effective=original=integrity`. Clasificación §5.3; nunca `Expired` si hay `deadlineMismatch` |
| `ALREADY_RELEASED` | La petición existe, hubo hold y **todas las líneas esperadas** están en estado persistido terminal compatible con `originalReleaseReason` | E-B con `effectiveReleaseReason=null` y `originalReleaseReason` persistido; clasificación §5.3. Si el cierre original fue el sweep de expiración, las líneas son `EXPIRED`; no se exige `RELEASED` |
| `HOLD_ACTIVE` | La petición existe y queda al menos una reserva `active`; el predicado de `requestedReleaseReason=deadline` no se cumplió (reloj de Inventory aún anterior a `expiresAt`) | **No cerrar**: sigue `ReleasePending` y se reintenta tras `expiresAt` |
| `NO_HOLD` | La petición existe con `outcome=REJECTED`/`DEADLINE_PASSED`: nunca hubo hold | `None` → terminal (E-A). Si el terminal es `Expired`, exige reloj de Orders ≥ `expiresAt` y nunca procede de `deadlineMismatch=true` |
| `NOT_FOUND` + `NOT_STABLE` | No hay petición, pero puede aparecer | **No cerrar**: sigue `ReleasePending` y se reintenta |
| `NOT_FOUND` + `STABLE` | No hay petición y no puede aparecer | `None` → terminal (E-A). Si el terminal es `Expired`, exige reloj de Orders ≥ `expiresAt` |
| `UNKNOWN` | Transporte, timeout de lock o lectura no concluyente | Sigue `ReleasePending` |

Reglas:

- Cierra **todas** las líneas de la petición en una transacción, con el orden de locks de §1.7.
- `requestedReleaseReason` es el motivo de la llamada; `effectiveReleaseReason` es la política aplicada en esta transacción; `originalReleaseReason` es el motivo persistido del cierre real. Solo `requestedReleaseReason` y `effectiveReleaseReason` pueden diferir, y solo por `integrity`.
- **Fingerprint original inmutable:** `fingerprint` es la huella `F_R` calculada al crear `R` con sus parámetros originales (`orderId`, deadline original persistido informado como `storedExpiresAt`, líneas y `reservationId`s originales). Orders calcula una sola vez `expectedFingerprint` con los parámetros originales esperados del intento (`orderId`, `E`, líneas esperadas y `reservationId`s esperados) y exige `response.fingerprint == expectedFingerprint` y `response.storedExpiresAt == E`. Nunca recalcula `F_R` sustituyendo el deadline original por `storedExpiresAt` ni por el `expiresAt` de la llamada `Release`.
- **`deadlineMismatch`:** campo independiente del fingerprint que Inventory calcula comparando el `expiresAt` enviado en la llamada `Release` con `storedExpiresAt` persistido, sin modificar `R`, sin reescribir `storedExpiresAt` y sin alterar `F_R`. Orders valida `deadlineMismatch === (expiresAtEnviadoEnRelease !== storedExpiresAt)`. Con `storedExpiresAt == E`, `deadlineMismatch=true` significa necesariamente que Orders envió un deadline distinto de `E`: anomalía de parámetros del caller, no un cambio legítimo del deadline; no se reescribe `storedExpiresAt` ni `F_R` ni se interpreta como nuevo deadline autorizado. Si `storedExpiresAt != E`, es incoherencia de identidad/integridad → `UNKNOWN`/conflicto, nunca E-B ordinaria ni `Expired`. Si el fingerprint o `storedExpiresAt` faltan o no coinciden, tampoco es E-B ordinaria.
- **Compatibilidad estado/motivo:** se determina por el origen real del cierre, no por la última operación solicitada. `originalReleaseReason=expired` (sweep de expiración de Inventory) exige todas las líneas `EXPIRED`; `originalReleaseReason ∈ {deadline, cancelled, incident, explicit, integrity}` (cierre mediante `ReleaseReservationBatch`) exige todas las líneas `RELEASED`. Cualquier otra combinación, estado distinto o mezcla es `UNKNOWN`/incidencia. Una respuesta `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración; en ese caso exige `EXPIRED`.
- **Combinaciones de integridad:** se validan según §1.3. `RELEASED + deadlineMismatch=true` exige `storedExpiresAt == E`, fingerprint esperado, coherencia de `deadlineMismatch`, `effectiveReleaseReason=originalReleaseReason=integrity`, `outcome=RESERVED`, `failures=[]`, conjunto completo de líneas esperadas y todas `RELEASED`; es E-B de cierre por integridad, nunca `Expired` ni `Active`. `ALREADY_RELEASED + deadlineMismatch=true` exige `storedExpiresAt == E`, fingerprint esperado, coherencia de `deadlineMismatch`, `effectiveReleaseReason=null`, `originalReleaseReason` persistido y estado persistido compatible; es E-B de cierre existente con anomalía de deadline, no reescribe el motivo original ni atribuye al `Release` actual el cierre, no produce `Active` ni `Expired`, y se clasifica como integridad con precedencia de cancelación. `NO_HOLD + deadlineMismatch=true` es válido solo como E-A de `None`, nunca `Expired`, y registra incidencia. Son inválidas y producen `UNKNOWN`/incidencia sin terminal: `deadlineMismatch=false` con `storedExpiresAt ≠ expiresAt` enviado; `deadlineMismatch=true` con `storedExpiresAt = expiresAt` enviado; `deadlineMismatch=true` en `RELEASED` con efectivo/original distinto de `integrity`; `deadlineMismatch=true` en `HOLD_ACTIVE` o en `ALREADY_RELEASED` con huella/líneas/motivo incoherentes; cualquier campo ausente o huella no coherente con el deadline almacenado y las líneas esperadas.
- `expiresAt` es el deadline del snapshot. Si la petición no existe, `expiresAt` es la única fuente para decidir `NOT_FOUND STABLE`.
- El predicado de cierre depende de `effectiveReleaseReason` (B11/B20): `expired`/`deadline` exigen `expires_at <= DB now`; `cancelled`/`incident`/`explicit`/`integrity` cierran cualquier reserva `active` sin condición de deadline. `explicit` designa una liberación operativa/manual; el bloque 01 no expone ningún endpoint que la produzca.
- `HOLD_ACTIVE` solo puede aparecer con `requestedReleaseReason=deadline`, `deadlineMismatch=false` y `effectiveReleaseReason=null`. Si `deadlineMismatch=true` o falta → `UNKNOWN`/incidencia.
- `RELEASED` y `ALREADY_RELEASED` devuelven `expectedLineCount` y una entrada por cada línea esperada, con el estado persistido compatible con `originalReleaseReason` (`EXPIRED` para `expired`; `RELEASED` para el resto). `confirmed_hold` **no** es un estado terminal admisible en el bloque 01: si aparece, la respuesta es `UNKNOWN`/incidencia. Si la lista es incompleta, el motivo falta o el estado es incompatible, la respuesta es `UNKNOWN`.
- `ALREADY_RELEASED` devuelve `effectiveReleaseReason=null` y el `originalReleaseReason` persistido. Nunca presenta el motivo solicitado como aplicado: una repetición con `deadline` de un cierre `cancelled` sigue devolviendo `cancelled`.
- **Regla 0 / gate E-B:** `ALREADY_RELEASED` con `originalReleaseReason ∈ {expired, deadline}` y `decision_time < expiresAt` —incluido `originalReleaseReason=deadline` con `DB now < expiresAt`— no terminaliza ni muta estado/reserva; conserva la información de reintento y se reevalúa cuando `decision_time >= expiresAt`. Nunca `Expired + Released` ni `Failed(incident) + Released` antes del deadline (regla 0 de §5.3).
- **`ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`:** con `closingReason=cancelled`, la precedencia B44 produce `Cancelled + Released`; en otro caso, terminal `Failed(incident) + Released` con `reason=incident`. Orders conserva `reservationState=Released` y `reservation_release_reason=expired`, registra la auditoría/incidencia (`deadlineMismatch`, `storedExpiresAt`, deadline enviado, motivos original/efectivo, `ALREADY_RELEASED`, líneas `EXPIRED`) y nunca lo trata como `Expired` normal ni afirma que `Release` cerró el hold. Si `decision_time < expiresAt`, aplica primero la regla 0.
- `NO_HOLD` no devuelve reservas; devuelve `outcome`, `expectedLineCount`, `reservationRequestId`, `fingerprint`, `storedExpiresAt` y `deadlineMismatch`. Si `deadlineMismatch=true`, se registra incidencia; el efecto sigue siendo `None` y nunca habilita `Expired` por deadline (`DEADLINE_PASSED` con divergencia no justifica `Expired` y queda sin terminal/incidencia si no aplica otra regla).
- `HOLD_ACTIVE` no es un error: documenta que el cierre no procedía con el reloj de Inventory. Orders no lo interpreta como liberado ni como fallo. Deja el intento en `ReleasePending`, limpia el lease y fija `next_attempt_at = expiresAt`; no se reintenta antes del deadline de Inventory.
- **Huella obligatoria:** toda respuesta de `Release` que encuentra la petición incluye `fingerprint`; no existe exención «sin huella». Una huella ausente o no coincidente con `expectedFingerprint` es conflicto/`UNKNOWN`/integridad.
- Repetir no cambia contadores ni duplica eventos.
- `NOT_FOUND` se obtiene con lectura bloqueante; `SKIP LOCKED` prohibido.
- Una petición visible con `outcome` nulo es una violación de invariante: `UNKNOWN`, nunca `NO_HOLD` ni `NOT_FOUND`.
- Invariante de Orders: tras decidir el cierre no se emite una nueva reserva para `R`; el intento pasa a `ReleasePending` antes de la llamada.
- La estabilidad la evalúa Inventory con su reloj: Orders no reinterpreta `expiresAt`.

## 4.4 `ExpireReservationBatch` (interno)

```
ExpireReservationBatch() ->
  { expiredRequests: n, skippedLocked: n }
```

- Un ciclo por petición: `SELECT ... LIMIT 1 FOR UPDATE SKIP LOCKED`, procesar en la misma transacción con `closeLockedRequest`, commit.
- Candidata: `outcome=RESERVED` con alguna reserva `active` y `expires_at <= DB now`.
- Reutiliza `closeLockedRequest(lockedRequest, effectiveReleaseReason=expired)`; el sweep ya tiene el lock y no llama a `closeRequest`. En el sweep, solicitado y efectivo coinciden (`expired`); no hay `deadlineMismatch`.
- Idempotente: un segundo sweep no encuentra reservas `active` que expirar.
- **Una sola adquisición del lock de la petición por transacción.** El sweep bloquea; `closeLockedRequest` no vuelve a seleccionar.

## 4.5 Fingerprint canónico

```
{
  "v": 1,
  "orderId": "...",
  "expiresAt": "2026-12-11T10:15:00Z",
  "lines": [{ "productId": "...", "quantity": 2, "reservationId": "..." }]
}
```

- JSON canónico: sin espacios, UTF-8, UUID en minúsculas, cantidades enteras. El orden de claves es **fijo por esquema**, no alfabético: `v`, `orderId`, `expiresAt`, `lines`; en cada línea, `productId`, `quantity`, `reservationId`.
- Líneas ordenadas por `productId` (comparación de cadena), después de normalizar los UUID a minúsculas.
- `expiresAt` con segundos y `Z`; nunca microsegundos.
- SHA-256 hexadecimal.
- Incluye `expiresAt`: un cambio de deadline con la misma identidad es conflicto.
- Excluye precios, moneda y datos del cliente.
- Inventory calcula la huella autoritativa. Orders calcula la misma huella canónica como `expectedFingerprint` para comparar la respuesta y para el runbook de conflicto (§1.6); ambos contextos usan la misma definición de bytes.
- Debe existir un **vector dorado** compartido por ambos contextos. El test debe comprobar por separado:
  1. que Orders produce exactamente los bytes canónicos esperados;
  2. que Inventory produce exactamente los mismos bytes;
  3. que ambos obtienen el SHA-256 esperado.
- No basta con comparar los dos hashes entre sí: podrían compartir el mismo error de serialización. El vector incluye además casos de perturbación para detectar cambios en el orden de líneas, representación de UUID, precisión de `expiresAt` y cantidades.
- El mismo principio se aplica a los identificadores deterministas de §4.6.1: vector de `reservationId` para al menos dos pares `(reservationRequestId, productId)` y un caso de cambio de `productId`.

### Vector dorado normativo (B39)

Entrada fijada por la especificación, independiente de la implementación de Orders e Inventory:

| Campo | Valor |
|---|---|
| `reservationRequestId` | `123e4567-e89b-42d3-a456-426614174000` |
| `orderId` | `987fcdeb-51a2-43d7-9012-3456789abcde` |
| `expiresAt` | `2026-12-11T10:15:00Z` |
| Línea 1 | `productId=6ba7b810-9dad-11d1-80b4-00c04fd430c8`, `quantity=2`, `reservationId=d540169e-39e2-5bb0-898e-3e4b2f66b820` |
| Línea 2 | `productId=9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab`, `quantity=1`, `reservationId=ed3e88a1-ba5e-507a-865b-9693d4f90640` |

Bytes canónicos exactos (UTF-8, sin espacios, 343 bytes):

```json
{"v":1,"orderId":"987fcdeb-51a2-43d7-9012-3456789abcde","expiresAt":"2026-12-11T10:15:00Z","lines":[{"productId":"6ba7b810-9dad-11d1-80b4-00c04fd430c8","quantity":2,"reservationId":"d540169e-39e2-5bb0-898e-3e4b2f66b820"},{"productId":"9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab","quantity":1,"reservationId":"ed3e88a1-ba5e-507a-865b-9693d4f90640"}]}
```

| Resultado | Valor esperado |
|---|---|
| `expectedFingerprint` (SHA-256 hex) | `225325c8dffcb03e465d8f5786ae5a4aafa3eee5e3a3554f541e06ae8e5653f0` |
| `reservationId` de la línea 1 | `d540169e-39e2-5bb0-898e-3e4b2f66b820` |
| `reservationId` de la línea 2 | `ed3e88a1-ba5e-507a-865b-9693d4f90640` |

Perturbaciones normativas:

| Perturbación | Resultado esperado |
|---|---|
| `quantity` de la línea 1: `2 → 3` | `expectedFingerprint = 907e880f01148f373f597f7cf07700d1c956a4b4f527d6e7e1cc34d324e8cf07` |
| Invertir el orden de entrada de las líneas | El vector canónico no cambia: mismo `expectedFingerprint` `2253...` porque la implementación ordena por `productId` |
| UUID en mayúsculas | Se normaliza a minúsculas: mismo `expectedFingerprint` `2253...` |
| `expiresAt` con `.000000` o `+00:00` | Se normaliza a `2026-12-11T10:15:00Z`: mismo `expectedFingerprint` `2253...`; si no puede normalizarse, es inválido |
| Cambiar `productId` de la línea 1 | Cambia su `reservationId` y el `expectedFingerprint`; el vector debe fallar |

El vector se fija en esta especificación con resultados literales. Dos implementaciones que compartan el mismo error de serialización producirán el mismo hash incorrecto y fallarán contra estos valores; comparar solo ambos hashes no es suficiente.

## 4.6 Identificadores

| Identificador | Generador | Persistencia | Uso |
|---|---|---|---|
| `attemptId` | Orders (UUIDv4) | `checkout_attempts` | Correlación |
| `reservationRequestId` | Orders (UUIDv4) | intento + petición | Idempotencia |
| `reservationId` | Orders (UUIDv5 determinista, §4.6.1) | intento + reserva | Identidad estable por línea |
| `fingerprint` | Inventory | petición | Detección de reutilización |
| `leaseToken` | HTTP o worker (UUIDv4) | intento | Exclusión de escritura |
| `idempotencyKey` | Cliente | tabla de idempotencia | Replay HTTP |

### 4.6.1 Derivación determinista de `reservationId` (B29)

```
NAMESPACE_RESERVATION_LINE_V1 =
  UUIDv5(UUID_NAMESPACE_URL, "https://stockflow.dev/ns/inventory/reservation-line/v1")

name = "v1|" + lower(reservationRequestId) + "|" + lower(productId)
reservationId = UUIDv5(NAMESPACE_RESERVATION_LINE_V1, name)
```

- `UUID_NAMESPACE_URL` es el namespace estándar de RFC 4122 (`6ba7b811-9dad-11d1-80b4-00c04fd430c8`); `NAMESPACE_RESERVATION_LINE_V1` es una constante **fijada literalmente** en el contrato compartido: `c85c4310-f81d-5050-9401-2e06125df7f9`. No se vuelve a derivar en cada implementación.
- `reservationRequestId` y `productId` se serializan como UUID canónicos en minúsculas, con guiones, sin llaves ni urn.
- El separador es `|`; el prefijo `v1` versiona la derivación. No se concatena ningún otro campo.
- La cadena es ASCII/UTF-8 sin espacios. Cambiar el namespace, el prefijo o el orden invalida todos los IDs y exige una versión nueva.
- Orders genera el `reservationId`; Inventory lo recibe en la línea y puede recomputarlo para detectar divergencias. Un `reservationId` que no coincida con la derivación es `409 reservation_request_conflict`/incidencia, no una línea nueva.

Ejemplo normativo (B39):

```
NAMESPACE_RESERVATION_LINE_V1 = c85c4310-f81d-5050-9401-2e06125df7f9
name = "v1|123e4567-e89b-42d3-a456-426614174000|6ba7b810-9dad-11d1-80b4-00c04fd430c8"
reservationId = d540169e-39e2-5bb0-898e-3e4b2f66b820
```

## 4.7 Contrato HTTP

**Alcance Block 01:** este contrato describe el contrato HTTP objetivo, pero **Block 01 no monta rutas públicas de checkout** y no añade tokens, feature flags ni rutas públicas de recuperación. La autorización/acceso seguro de invitado (B7) sigue abierta y bloquea la exposición pública de `POST/GET /orders/{orderId}/checkout`; las pruebas HTTP de ruta completa quedan pendientes de esa decisión.

**Replay y `GET`:** toda respuesta HTTP persistida se replica literalmente (incluidos `202`, `200` y `409` con huella coincidente); si la respuesta quedó `NULL` por interrupción, se aplica el protocolo de primera respuesta canónica de §1.8/§1.9. `GET /orders/{orderId}/checkout` es de solo lectura, devuelve siempre el estado actual del intento y no participa en la idempotencia.

```
POST /orders/{orderId}/checkout
Idempotency-Key: <8..255 caracteres>

202 { attemptId,
      status: awaiting_payment | releasing,
      reservationState: pending | active | release_pending,
      blocker: null | incident, expiresAt, retryAfterSeconds }
200 { attemptId,
      status: awaiting_payment | failed | expired | cancelled,
      reservationState: active | none | released,
      expiresAt, reason? }
409 { error: active_checkout_attempt, conflictingAttemptId }
422 { error: idempotency_key_reuse | idempotency_key_required | invalid_idempotency_key }
```

- `202` mientras el intento esté resolviéndose (`Pending` o `Releasing`); `200` cuando `Active` o terminal; `409` solo por otro intento no terminal y clave distinta.
- `blocker` solo aparece en `202` (estado no terminal); `reason` solo aparece en `200` con estado terminal. Un `409`/`422` no lleva ninguno de los dos.
- **Replay del 409 (B27/B32):** un `409 active_checkout_attempt` nuevo solo se genera si existe otro intento no terminal y la clave es distinta. Si la clave ya tiene un `409` persistido **y la huella coincide**, el replay devuelve ese `409` original aunque el intento conflictivo ya haya terminado. Si la huella no coincide, la respuesta es `422 idempotency_key_reuse`, nunca el `409` histórico. Para iniciar un checkout nuevo hace falta una clave nueva.
- `GET /orders/{orderId}/checkout` devuelve el intento actual con la misma representación y las mismas reglas de `blocker` y `reason`; es solo lectura y no altera la fila de idempotencia.
- `POST /orders/{orderId}/checkout` con la misma clave y huella replica literalmente la respuesta persistida o completa la primera respuesta canónica desde el estado autoritativo si estaba `NULL`; no rerenderiza el estado actual (§1.8/§1.9).
- `reservation_request_conflict` nunca se expone como `409`: se responde `202` con `blocker=incident` (interno: `reservation_blocker=fingerprint_conflict`).

### `status` del intento y `reservationState` de la reserva (B43)

Son dos ejes distintos y no se sustituyen:

| Campo | Qué representa | Valores públicos | ¿Es terminal? |
|---|---|---|---|
| `status` | Ciclo de vida del intento | `awaiting_payment`, `releasing`, `failed`, `expired`, `cancelled` | `failed`, `expired`, `cancelled` |
| `reservationState` | Coordinación con Inventory | `none`, `pending`, `active`, `release_pending`, `released` | No por sí mismo |

Combinaciones públicas válidas:

| Combinación | HTTP | `blocker` | `reason` | Significado |
|---|---|---|---|---|
| `awaiting_payment + pending` | `202` | `null` o `incident` | — | Intento abierto; reserva aún desconocida |
| `awaiting_payment + active` | `200` | — | — | Intento abierto con hold activo y vigente; es una combinación válida |
| `releasing + pending` | `202` | `null` o `incident` | — | Cierre decidido por cancelación; reserva desconocida (solo `closingReason=cancelled`) |
| `releasing + active` / `releasing + release_pending` | `202` | `null` o `incident` | — | Cierre en curso; el hold puede seguir existiendo |
| `failed` / `expired` / `cancelled` + `none` / `released` | `200` | — | `stock_rejected` / `incident` / `expired` / `cancelled` | Terminal; la reserva ya no existe |

- `awaiting_payment + none/released` y un terminal con `pending/active/release_pending` son combinaciones inválidas (§5.1); no se serializan.
- `reservationState` no se deriva de `status` ni viceversa. `releasing` no implica que exista un hold; `active` no convierte el intento en terminal.
- Mapeo interno → público: `None → none`, `Pending → pending`, `Active → active`, `ReleasePending → release_pending`, `Released → released`. No se añaden valores.
- `confirmed_hold` no existe en el bloque 01; si apareciera, es una violación de invariante y no se serializa.
- **Nunca se exponen** `reservation_blocker`, `originalReleaseReason`, `closingReason`, `reservation_release_reason`, `deadlineMismatch`, `conflict_*` ni el detalle interno de líneas. `blocker` y `reason` son los únicos campos de causa; `reason` solo aparece en un `200` terminal.
- El presentador HTTP es el único punto de traducción y aplica esta tabla; no reutiliza el enum interno tal cual ni inventa un estado combinado.

### `blocker` público (B33/B34)

| `blocker` | Significado | Cuándo |
|---|---|---|
| `null` | Sin bloqueo | El flujo normal puede resolverlo: intento `Pending` transitorio, `unreachable`, `unknown_result` o recuperación automática del worker |
| `incident` | Requiere intervención o recuperación | Conflicto de identidad persistido (`fingerprint_conflict`) que el worker no resuelve solo |

Mapeo interno → público:

| `reservation_blocker` (interno, persistido) | `blocker` público |
|---|---|
| `NULL` | `null` |
| `unreachable` | `null` |
| `unknown_result` | `null` |
| `fingerprint_conflict` | `incident` |

- El conjunto público es **cerrado**: `null | incident`. No se añaden valores sin revisión de contrato.
- `unreachable` y `unknown_result` son transitorios y los resuelve el worker; no se presentan como incidencia al cliente. Si la indisponibilidad persiste, la intervención operativa (R18) no cambia el contrato: el intento sigue sin evidencia y no se inventa un estado anticipatorio.
- `incident` se reserva para el conflicto de identidad persistido, que sí exige intervención humana y no se resuelve solo con reintentos.
- El valor interno se conserva en `reservation_blocker` para diagnóstico, alertas y runbook; el presentador HTTP es el único punto de traducción.

### `reason` terminal público (B36)

La respuesta `200` de un intento terminal incluye `reason`, y solo entonces. Se usa `reason` y no `error` para no mezclar el motivo terminal con los errores HTTP (`409`/`422`). El conjunto es cerrado y estable:

| `reason` | `status` | Causa |
|---|---|---|
| `stock_rejected` | `failed` | Inventory rechazó por stock |
| `expired` | `expired` | Deadline vencido sin captura |
| `cancelled` | `cancelled` | Pedido cancelado durante el checkout |
| `incident` | `failed` | Cierre por incidencia, integridad o conflicto de identidad |

Mapeo desde el terminal de §5.3:

| Terminal interno | `reason` público |
|---|---|
| `Failed` con `closingReason=stock_rejected` | `stock_rejected` |
| `Failed` por incidencia, `integrity` o `deadlineMismatch` | `incident` |
| `Expired` | `expired` |
| `Cancelled` | `cancelled` |

- `originalReleaseReason`, `closingReason` y `reservation_blocker` **no** se serializan en el contrato público.
- El `reason` de este contrato es el motivo terminal público; no confundir con el `reason` del evento `inventory.stock_released`, que es `effectiveReleaseReason` (§1.7).
- Un intento `Active` (`200`) no lleva `reason`: no es terminal.
- Un valor fuera del conjunto cerrado es un error de contrato, no un valor a interpretar por el cliente.

---

# 5. Estados y transiciones definitivos

## 5.1 Intento (`status`) — FSM del bloque 01

| Estado | Significado | `reservationState` permitido | Terminal |
|---|---|---|---|
| `AwaitingPayment` | Abierto, sin captura | `Pending`, `Active` | No |
| `Releasing` | Cierre decidido, cierre de hold pendiente | `Pending`, `Active`, `ReleasePending` | No |
| `Failed` | Fallo definitivo | `None`, `Released` | Sí |
| `Expired` | Deadline vencido sin captura | `None`, `Released` | Sí |
| `Cancelled` | Pedido cancelado durante el checkout | `None`, `Released` | Sí |

Combinaciones prohibidas: `Failed`/`Expired`/`Cancelled` con `Pending`, `Active` o `ReleasePending`; `Releasing` con `None` o `Released` persistidos; `AwaitingPayment` con `None` o `Released`.

`Releasing + Pending` es válido y transitorio **solo** con `closingReason=cancelled` (cancelación con reserva desconocida); cualquier otra combinación es `UNKNOWN`/incidencia (B28). `Releasing + Released` no persiste: se escribe el terminal en la misma transacción.

### Estados reservados al bloque 02

`PaymentUnknown`, `Captured`, `Succeeded` y `ConfirmedHold` **no forman parte del FSM del bloque 01** y no se producen en él. Se enumeran solo para fijar la frontera (§5.7). El bloque 01 no define sus transiciones ni su cancelación.

## 5.2 Coordinación de reserva

| Desde | Evidencia / evento | Hacia |
|---|---|---|
| `Pending` | `RESERVED_ACTIVE_VALID` con `decision_time` post-lock `< expiresAt` | `Active` |
| `Pending` | `RESERVED` con todas las líneas `ACTIVE`, ninguna terminal y `decision_time >= expiresAt` | Nunca `Active`: `GetReservationRequest(R, expiresAt)` obligatorio con la misma `R`; si sigue activo → `Releasing` + `ReleasePending` con `closingReason=deadline` y `ReleaseReservationBatch` con la misma `R` sin nuevas reservas; si terminal → validación E-B y §5.3; si desconocido → no terminal recuperable por worker |
| `Pending` | `HOLD_CLOSED` con `originalReleaseReason=expired/deadline` y `decision_time >= expiresAt`, estado compatible (`EXPIRED` para `expired`, `RELEASED` para `deadline`) | `Released` → terminal según la tabla de clasificación de §5.3 |
| `Pending` | `HOLD_CLOSED` con `originalReleaseReason=expired/deadline` y `decision_time < expiresAt` | Sin terminal ni mutación: conservar estado no terminal e información de reintento hasta `decision_time >= expiresAt` (regla 0 de §5.3) |
| `Pending` | `HOLD_CLOSED` con `originalReleaseReason ∈ {incident, explicit, integrity}` y estado persistido compatible | `Released` + incidencia → terminal según §5.3 (normalmente `Failed(incident)`) |
| `Pending` | `HOLD_CLOSED` con `originalReleaseReason=cancelled` y líneas `RELEASED` | `Released` → `Cancelled` |
| `Pending` | `HOLD_CLOSED` sin `originalReleaseReason`, estado incompatible o combinación `deadlineMismatch` inválida | `UNKNOWN` (sin cambio) |
| `Pending` | `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED` con `decision_time >= expiresAt` | Si `closingReason=cancelled` → `Released` + `Cancelled`; si no → `Released` + `Failed(incident)` con auditoría (§5.3) |
| `Pending` | `EXECUTED_REJECTED` | `None` → `Failed(stock_rejected)` |
| `Pending` | `EXECUTED_DEADLINE_PASSED` con cierre por deadline | `None` → `Expired` solo si el reloj de Orders ≥ `expiresAt` y sin `deadlineMismatch`; si no, sigue `Pending` con reintento |
| `Pending` | `ABSENT_STABLE` con `closingReason=cancelled` | `None` → `Cancelled` (no exige el reloj de Orders; B41; el caso `t_O < E` exige desfase o failover, B50) |
| `Pending` | `ABSENT_STABLE` con `closingReason=deadline` | `None` → `Expired` solo si el reloj de Orders ≥ `expiresAt`; si no, sigue `Pending` con reintento |
| `Pending` | `409 reservation_request_conflict` | `Pending` + `reservation_blocker=fingerprint_conflict` (interno; público `blocker=incident`) |
| `Active` | cierre decidido (cancelación, deadline, incidencia) | `ReleasePending` |
| `ReleasePending` | `RELEASED` | `Released` (validación completa E-B y `deadlineMismatch`; clasificación §5.3) |
| `ReleasePending` | `HOLD_CLOSED` (`ALREADY_RELEASED`) con estado persistido compatible con `originalReleaseReason` | `Released` (`EXPIRED` si el original es `expired`; `RELEASED` para el resto; nunca exige `RELEASED` por el mero hecho de llamar `Release`) |
| `ReleasePending` | `NO_HOLD` | `None`; si `deadlineMismatch=true`, incidencia y nunca `Expired` por deadline |
| `ReleasePending` | `HOLD_ACTIVE` | `ReleasePending` (sin cambio); solo válido con `deadlineMismatch=false`; si `true` o falta → `UNKNOWN` |
| `ReleasePending` | `NOT_FOUND` + `STABLE` | `None` → terminal. Si es `Expired`, exige reloj de Orders ≥ `expiresAt`; si no, sigue `ReleasePending` |
| `ReleasePending` | `NOT_FOUND` + `NOT_STABLE` o `UNKNOWN` | `ReleasePending` (sin cambio) |
| `None` / `Released` | — | terminal |

Prohibidas: `None → Pending`, `None → Active`, `Released → *`, `Active → None`, `Active → Released` (debe pasar por `ReleasePending`), `Active → Pending`, `Pending → None` sin E-A, `ReleasePending → Released` sin E-B.

En esta tabla `now`/`decision_time` es el reloj de base de datos de **Orders**, leído como `decision_time` post-lock en la escritura. `originalReleaseReason` es evidencia persistida por Inventory y no se recalcula aquí; la comparación de `decision_time` con `expiresAt` decide si el cierre del hold pudo deberse al deadline acordado (§5.3). Toda escritura de transición usa el protocolo uniforme de escritura terminal de §5.3/§1.9: bloqueo de fila, `decision_time` independiente posterior al lock, guardas de tupla/lease y `UPDATE` condicional; si afecta 0 filas, se relee el estado autoritativo y nunca se repite la escritura con el mismo token/lease.

`ConfirmedHold` no aparece en esta tabla: la confirmación y la cancelación de un hold confirmado son bloque 02 (§5.7).

## 5.3 Intento según la coordinación

| Desde | Hecho | Hacia | `closingReason` |
|---|---|---|---|
| `AwaitingPayment` + `Pending` | `Active` | `AwaitingPayment` + `Active` | — |
| `AwaitingPayment` + `Pending` | `None` por `REJECTED` | `Failed` + `None` | `stock_rejected` |
| `AwaitingPayment` + `Pending` | `None` por deadline/ausencia y reloj de Orders ≥ `expiresAt` | `Expired` + `None` | `deadline` |
| `AwaitingPayment` + `Pending` | `None` por deadline/ausencia y reloj de Orders < `expiresAt` | Sin cambio (`Pending`) y reintento en `expiresAt` | — |
| `AwaitingPayment` + `Pending` | `Released` (hold ya cerrado) | `Expired`/`Failed`/`Cancelled` + `Released` según la tabla de clasificación terminal | según causa efectiva |
| `AwaitingPayment` + `Pending` | cancelación | `Releasing` + `Pending` | `cancelled` |
| `AwaitingPayment` + `Pending` | hold que debe cerrarse | `Releasing` + `ReleasePending` | `deadline`/`incident` |
| `AwaitingPayment` + `Active` | cancelación | `Releasing` + `Active` | `cancelled` |
| `AwaitingPayment` + `Active` | deadline vencido (reloj de Orders) | `Releasing` + `ReleasePending` | `deadline` |
| `Releasing` + `Pending` | E-A | `Cancelled` + `None` | `cancelled` |
| `Releasing` + `Pending` | E-B | `Cancelled` + `Released` | `cancelled` |
| `Releasing` + `Pending` | hold íntegro (todas `ACTIVE`, ninguna terminal, motivo `null`) | `Releasing` + `ReleasePending` | `cancelled` |
| `Releasing` + `Active` | solicitud de cierre | `Releasing` + `ReleasePending` | `cancelled`/`deadline`/`incident` |
| `Releasing` + `ReleasePending` | `Released`/`ALREADY_RELEASED` | `Cancelled`/`Expired`/`Failed` + `Released` según la tabla de clasificación terminal | según causa efectiva |
| `Releasing` + `ReleasePending` | `None` (stable) | `Cancelled`/`Expired`/`Failed` + `None` | según la tabla de clasificación terminal |
| `AwaitingPayment` + `Pending` | deadline vencido sin evidencia | sin cambio | — |

### Clasificación terminal basada en la causa efectiva (B19/B37/B38)

El terminal **no** se decide solo con el reloj. Para E-B (hubo hold y se cerró) se decide con `originalReleaseReason` (causa persistida) y `closingReason` (decisión de negocio). Para E-A (no hubo hold) `originalReleaseReason` es `null` por definición: la causa efectiva es la **evidencia E-A** (`REJECTED`, `DEADLINE_PASSED` o `ABSENT_STABLE`) más `closingReason`. Ninguna rama E-A exige `originalReleaseReason`. En esta sección, «reloj de Orders ≥ `expiresAt`» significa `decision_time` leído **después** del lock de la fila del intento y aplicado en el `UPDATE` que escribe el terminal (B42); no es una lectura previa ni el inicio de la sentencia que espera.

**Protocolo uniforme de escritura terminal (v15).** Todos los caminos terminales —`Expired`, `Failed` y `Cancelled`, en HTTP y en worker— usan el mismo protocolo: transacción con `SELECT ... FOR UPDATE` de la fila del intento; lectura de `decision_time` en una sentencia independiente posterior al lock; guardas de tupla/lease (`status`, `reservation_state`, `closing_reason` esperado, `lease_token`); `UPDATE` condicional en la misma transacción. `Expired` conserva además el predicado `reservation_deadline <= :decision_time` (B42/T4b). Si el `UPDATE` afecta 0 filas, se relee el estado autoritativo y nunca se repite la escritura con el mismo token/lease. Esta extensión es compatibilidad operativa uniforme y no reabre B42/T4b.

**Regla previa de evidencia y validación E-B:** si hay **alguna línea terminal** y `originalReleaseReason=null`, el resultado es `UNKNOWN` + incidencia; no se terminaliza. Toda respuesta candidata a E-B debe superar los 11 puntos de §1.3 (identidad, `fingerprint == expectedFingerprint` con `F_R` original inmutable, `storedExpiresAt == E`, coherencia de `deadlineMismatch`, `outcome=RESERVED`, `failures=[]`, completitud, contenido de línea, estado terminal, motivo original, compatibilidad estado/motivo y coherencia de operación con resultado). Una combinación de `deadlineMismatch` inválida o cualquier campo ausente/incoherente produce `UNKNOWN`/incidencia sin terminal. Las reglas siguientes presuponen E-A o E-B válida.

| Orden | Condición | Terminal | Nota |
|---|---|---|---|
| 0 | **Gate E-B:** `outcome=RESERVED`, `originalReleaseReason ∈ {expired, deadline}`, estado persistido compatible y `decision_time` post-lock `< expiresAt` | Sin terminal | No se muta estado ni reserva; se conserva la información de reintento (`Pending`/`ReleasePending`, `next_attempt_at=expiresAt`, limpieza condicionada del lease) y se reevalúa cuando `decision_time >= expiresAt`. **Nunca** `Expired + Released` ni `Failed(incident) + Released` antes del deadline. Aplica también antes de clasificar `ALREADY_RELEASED + deadlineMismatch=true + original=expired + EXPIRED` |
| 1 | `originalReleaseReason=cancelled` o `closingReason=cancelled` | `Cancelled` | Si el original no es `cancelled` (por ejemplo, `incident` o integridad por `deadlineMismatch`), se registra incidencia y **no** se cambia el terminal; la cancelación es un cierre de negocio válido (B44). Si el caso es `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`, el terminal es `Cancelled + Released`, conservando `reservationState=Released`, `reservation_release_reason=expired` y la auditoría de la anomalía |
| 2 | `closingReason ∈ {incident, stock_rejected}` o `originalReleaseReason ∈ {incident, explicit, integrity}` o combinación E-B válida con `deadlineMismatch=true` (no cubierta por la regla 1) | `Failed` | `Failed(stock_rejected)` si el motivo de negocio es rechazo; en los demás casos `Failed(incident)`. Incluye `RELEASED + deadlineMismatch=true` (`effective=original=integrity`) → `Failed(incident) + Released`, y `ALREADY_RELEASED + deadlineMismatch=true` con cualquier motivo persistido compatible (salvo cancelación) → clasificación de integridad/incidente, nunca `Active` ni `Expired` |
| 3 | E-B: `originalReleaseReason ∈ {expired, deadline}`, `deadlineMismatch=false`, `decision_time` post-lock ≥ `expiresAt` (solo si no se cumplió 1 ni 2) | `Expired` | `Expired + Released` si estado compatible; nunca si hay `deadlineMismatch=true` o motivo distinto de `expired`/`deadline`. Si `closingReason=deadline` pero el original es `null` y hay líneas terminales, aplica la regla previa (`UNKNOWN`) |
| 4 | E-A: `outcome=REJECTED` (solo si no se cumplió 1 ni 2) | `Failed(stock_rejected)` | No depende del deadline |
| 5 | E-A: `DEADLINE_PASSED` o `ABSENT_STABLE` **y** reloj de Orders ≥ `expiresAt` (solo si no se cumplió 1 ni 2) | `Expired(deadline)` + `None` | La causa efectiva es la evidencia E-A + `closingReason=deadline`; `originalReleaseReason` es `null`; con `deadlineMismatch=true` nunca procede de esta regla |
| 5b | E-A: `DEADLINE_PASSED` o `ABSENT_STABLE` **y** reloj de Orders < `expiresAt` | Sin terminal | `Pending`/`ReleasePending`, `next_attempt_at=expiresAt` y discrepancia temporal registrada; nunca `Expired` (B37/B38) |

Reglas:

- **Gate E-B (`decision_time < E`):** si E-B demuestra un cierre por `expired`/`deadline` y el `decision_time` post-lock es anterior a `expiresAt`, no se escribe ningún terminal, no se muta estado ni reserva, no aparece `Expired + Released` ni `Failed(incident) + Released`; se conserva el estado no terminal y la información de reintento, y se reintenta una vez `decision_time >= expiresAt`. Es la regla 0 y se aplica antes de cualquier clasificación terminal.
- En E-A no existe `originalReleaseReason`: no se exige ni se inventa. La regla 3 solo aplica a E-B; la regla 5 aplica a E-A con `closingReason=deadline`.
- `Expired` exige **siempre** que el reloj de Orders, con `decision_time` leído tras el lock de la fila del intento y aplicado en el mismo `UPDATE` que escribe el terminal, sea ≥ `expiresAt` (B42), que no haya `deadlineMismatch=true` y que la causa sea `originalReleaseReason ∈ {expired, deadline}` (E-B) o `DEADLINE_PASSED`/`ABSENT_STABLE` con `closingReason=deadline` (E-A). Si el hold se cerró por `incident`, `explicit`, `integrity` o `cancelled`, o si Orders aún no alcanzó el deadline, **no** se escribe `Expired`.
- **Caso `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`:** si `closingReason=cancelled`, prevalece la regla 1 (`Cancelled + Released`); en otro caso, la regla 2 produce terminal `Failed(incident) + Released` con `reason=incident` público. Orders conserva `reservationState=Released` y `reservation_release_reason=expired`, registra incidente/auditoría con `deadlineMismatch`, `storedExpiresAt`, deadline enviado, motivos original/efectivo, resultado `ALREADY_RELEASED` y líneas `EXPIRED`, y **nunca** lo trata como `Expired` normal ni afirma que `Release` cerró el hold. La anomalía se clasifica como integridad/incidente, no como cambio legítimo de deadline.
- El instante de recuperación no cambia la clasificación: un cierre por incidencia a las 10:10 y recuperado a las 10:20 sigue siendo `Failed(incident)`, no `Expired`.
- La matriz de §1.11 enumera los motivos de negocio; esta tabla es la que resuelve la combinación con `originalReleaseReason`, `deadlineMismatch` o la evidencia E-A. Un `Expired` con un original distinto de `expired`/`deadline` o con `deadlineMismatch=true` es una violación de invariante.
- Si el intento ya tenía `closingReason` decidido y el original lo contradice, se conserva el `closingReason` para auditoría y se registra la discrepancia; el terminal sigue esta tabla, nunca el reloj.
- Precedencia: la cancelación (por `closingReason` o `originalReleaseReason`) decide primero; después `incident`/`stock_rejected`/`deadlineMismatch` de integridad; en los demás casos decide la causa efectiva persistida o la evidencia E-A. `closingReason=deadline` por sí solo **no** produce `Expired`: si el hold se cerró por otra causa o hay `deadlineMismatch`, esa causa manda. `Failed` y `Cancelled` nunca se reescriben como `Expired` por recuperar el intento después del deadline.
- La comprobación del reloj de Orders solo se exige cuando el terminal propuesto es `Expired`. `Cancelled` y `Failed(stock_rejected)`/`Failed(incident)` no son terminales por deadline; una cancelación con `ABSENT_STABLE` puede terminalizar como `Cancelled + None` aunque el reloj de Orders aún no haya llegado, porque no está decidiendo por deadline y la ausencia estable impide un hold posterior (B38/B41). Ese caso temprano exige desfase de relojes o failover; con relojes sincronizados y respuesta secuencial, `t_O >= E` (B50).
- La clasificación terminal no depende de que la transición del intento o la respuesta HTTP se persistan en el mismo orden: la transición del intento es independiente de la persistencia de la respuesta (§1.9).

### Cancelación con incidencia: precedencia y auditoría (B44)

Caso concreto: el intento ya está en `Releasing` con `closingReason=cancelled` y la liberación se ejecutó con `requestedReleaseReason=incident` (o el hold se cerró por una incidencia de identidad). Inventory devuelve `RELEASED`/`ALREADY_RELEASED` con `originalReleaseReason=incident`. La regla 1 de esta tabla decide `Cancelled` porque la cancelación es la causa de negocio; la regla 2 **no** lo convierte en `Failed(incident)`.

| Dato | Valor | Dónde |
|---|---|---|
| `closingReason` | `cancelled` | Intento |
| `originalReleaseReason` | `incident` | Persistido por Inventory; `reservation_release_reason` en Orders |
| Terminal | `Cancelled + Released` | Intento |
| `reason` público | `cancelled` | HTTP `200` |
| Auditoría | Conservar ambos valores y registrar la discrepancia | Incidencia y registro de intervención |
| Métrica | `checkout_cancelled_with_incident_release` | Observabilidad |

Reglas:

- No se reescribe `closingReason` a `incident`; no se convierte el terminal en `Failed`.
- No se pierde el motivo original: `originalReleaseReason` permanece en el registro de coordinación y, con B46 aprobado, en el evento de liberación como `reason=effectiveReleaseReason`.
- La cancelación prevalece aunque el hold se haya cerrado antes o después del deadline; si además `t_O >= expiresAt`, no se cambia a `Expired`.
- Si el intento aún no tenía `closingReason` y la primera decisión es `incident`, el terminal es `Failed(incident)`; la precedencia solo aplica cuando la cancelación ya decidió el cierre.
- **Coherencia con B46:** el `reason` del evento `inventory.stock_released` es `effectiveReleaseReason` (la causa aplicada por Inventory, por ejemplo `incident`), no el `reason` público del intento (`cancelled`). No se mapea uno a otro ni se usa el evento para decidir el terminal.
- Prueba obligatoria: `CancelledWithIncidentReleaseReasonTest` (§6).

### Deadline sin hold: condiciones explícitas (B37)

| Evidencia | Reloj de Orders | Resultado |
|---|---|---|
| `DEADLINE_PASSED` | `DB now >= expiresAt` | `Expired` + `None`; `closingReason=deadline` |
| `DEADLINE_PASSED` | `DB now < expiresAt` | Sin terminal: `Pending` o `ReleasePending`, reintento en `expiresAt`; discrepancia registrada |
| `ABSENT_STABLE` | `DB now >= expiresAt` | `Expired` + `None`; `closingReason=deadline` |
| `ABSENT_STABLE` | `DB now < expiresAt` | Sin terminal: `Pending` o `ReleasePending`, reintento en `expiresAt`; discrepancia registrada |

La evidencia de Inventory es necesaria pero no suficiente: la fila de §2.4 fija la autoridad del reloj de Orders. Si la evidencia E-A llega antes del deadline de Orders por desfase de relojes, no se terminaliza y se reevalúa cuando el reloj de Orders alcance `expiresAt`. La comprobación se incorpora al mismo `UPDATE` que escribe `Expired` con `decision_time` leído tras el lock de la fila (B42); no se hace un `SELECT` previo fuera de la transacción ni se usa `UTC_TIMESTAMP()` en el `UPDATE` para decidir el deadline.

El terminal resultante se expone con el `reason` público de §4.7: `Failed(stock_rejected)` → `stock_rejected`; `Failed(incident)` → `incident`; `Expired` → `expired`; `Cancelled` → `cancelled`. `originalReleaseReason` y `closingReason` permanecen internos (B36).

## 5.4 Reserva en Inventory

| Estado | Significado | Bloque | Transiciones |
|---|---|---|---|
| `active` | Hold temporal con `expires_at`, creado por el checkout | 01 | `expired`, `released` |
| `expired` | Deadline alcanzado; stock devuelto | 01 | terminal |
| `released` | Cierre explícito; stock devuelto | 01 | terminal |
| `confirmed_hold` | Hold confirmado por el flujo de pagos, sin expiración | 02 | Cierre definido en bloque 02; la transición es local de Inventory y se coordina con Orders/Payments por el protocolo del bloque 02 (B21) |

La petición mantiene un `outcome` inmutable (`RESERVED`, `REJECTED`, `DEADLINE_PASSED`); expirar o liberar solo cambia el estado de las reservas. Desde la v6 la petición guarda además `release_reason` (nullable, inmutable tras el primer cierre): es la causa efectiva y la única fuente de `originalReleaseReason`. El estado `expired`/`released` de las reservas no sustituye ese dato.

El bloque 01 **no produce** `confirmed_hold` ni lo cierra. Si aparece en una respuesta del bloque 01, es una violación de invariante: no se avanza y se registra incidencia.

## 5.5 Snapshot comercial y frontera con el bloque 02 (B47-B y B47-B-1, aprobados)

Regla que el bloque 01 deja fijada: **el importe de un intento se deriva de su snapshot; nunca se vuelve a consultar el precio actual**.

**Decisión B47-B:** el bloque 01 **no habilita checkout real** ni permite intentos comerciales utilizables sin snapshot, no monta rutas públicas de checkout y no añade tokens, flags ni rutas públicas de recuperación (B7 sigue abierto). El snapshot comercial debe estar completo y persistido en la creación inicial del intento, copiado del snapshot del pedido y validado antes del `COMMIT`. La v4.1 aclara que el plan de Block 01 incluye la captura del snapshot del pedido y la copia/validación del intento (B47-B-1), pendiente de aprobación explícita del plan; la habilitación de checkout real y la exposición pública siguen fuera de Block 01. El snapshot contiene, como mínimo:

- líneas y producto;
- cantidad;
- precio unitario;
- moneda;
- total de cada línea;
- total del pedido/intento;
- `lineRevision` copiada del pedido.

**Decisión B47-B-1 (opción 1, aprobada en v13):** la primera captura comercial corresponde al **pedido**, no al intento.

- Orders lee `product_prices` y captura el snapshot comercial **solo** al crear el pedido y en cada reemplazo explícito de líneas. Es el único punto de captura y la única fuente de verdad comercial de cada revisión.
- Un intento **copia** el snapshot del pedido y su `lineRevision` en su transacción de creación, antes del primer `COMMIT` y antes de llamar a Inventory. No lee `product_prices`, no recalcula precios y no reprecisa.
- La copia es un registro derivado e inmutable para pago, confirmación, reembolso, notificación y auditoría. No es una segunda fuente de precio: solo puede escribirse mediante la copia validada del snapshot del pedido.
- Antes de confirmar la creación del intento, Orders valida que las líneas, cantidades, precios unitarios, moneda, totales y `lineRevision` son completos y coinciden con el snapshot del pedido. La validación incluye la consistencia aritmética: `lineTotal = quantity × unitPrice` en cada línea, `orderTotal = Σ lineTotal` y la misma moneda en todas las líneas y en el total. Si falta información, los importes no cuadran o la aritmética no se cumple, **se aborta antes de llamar a Inventory**; no se crea un intento pagable, no se corrige ni se recalcula, y no se rellena después. Esta precisión concreta una condición de integridad de B47-B-1 y **no reabre la decisión**.
- Payments usa exclusivamente el total del snapshot del intento. Inventory recibe producto y cantidad, nunca precios.

Prohibiciones y dependencia:

- **Prohibido el backfill** con precios actuales: un intento creado sin snapshot no puede completarse después con el precio vigente en ese momento.
- El plan de Block 01 incluye la captura del snapshot comercial del pedido y la copia validada del intento (B47-B-1), además del snapshot de coordinación (líneas consolidadas + `lineRevision` + `orderId` + `expiresAt`). Block 01 no captura precios desde el flujo de checkout ni produce un intento público pagable; el reemplazo de líneas §8.2 sigue **propuesto y fuera de Block 01**.
- La creación del intento no puede separar la disponibilidad del snapshot comercial de la creación del intento: la copia completa y su validación ocurren en la misma transacción de creación, antes del primer `COMMIT` y antes de llamar a Inventory.
- La habilitación del checkout real queda condicionada a que el plan de Block 01 (incluida la copia comercial) y el bloque 02 (pagos/confirmación y resolución de B7) estén completos, migrados, probados y validados. No se habilita un intento real “a medias” ni se confía en un `UPDATE` posterior.
- **No se inventa un feature flag.** En el repositorio no existe un flag de checkout comprobado; el punto de control es una condición de despliegue/revisión: no se expone ni se permite el inicio de checkout real hasta que la copia comercial esté integrada y verificada. Block 01 no añade flags, tokens ni rutas públicas de recuperación. Si más adelante se propone un flag, requiere comprobar si ya existe uno aprobado y una decisión explícita; no se crea silenciosamente.

### Flujo y responsabilidades

| Momento | ¿Quién lee `product_prices`? | Qué se persiste |
|---|---|---|
| Creación del pedido | Orders | Líneas, precio unitario, moneda, total de línea, total del pedido y `lineRevision` |
| Reemplazo explícito de líneas | Orders | Nuevo snapshot completo y nueva `lineRevision` |
| Creación del intento | Nadie | Copia exacta del snapshot del pedido y de su `lineRevision`; validación de igualdad y consistencia aritmética (incluida en el plan de Block 01) |
| Reserva en Inventory | Nadie | Producto y cantidad; nunca precios |
| Pago, confirmación, reembolso, notificación | Nadie | Snapshot inmutable del intento |

El intento se crea en la misma transacción que bloquea `orders` y se confirma en base de datos **antes** de llamar a Inventory. Esa es la razón de attempt-first: la copia es local y determinista, y el intento deja persistidos la identidad de la petición, el deadline, el lease y el snapshot antes de un efecto externo. Si la copia o la validación fallan, no hay llamada a Inventory. El intento queda en un estado no terminal y **no pagable** hasta que la reserva atómica termina con éxito.

### Corrección de FR-16

FR-16 tenía dos ambigüedades que la v13 corrige en la especificación general:

1. **Orden:** “starts only after atomically reserving” se interpretaba como creación del intento después de la reserva. El diseño consolidado es attempt-first: la fila se crea antes, pero el intento **no es utilizable para pagar** hasta que la reserva succeede. La especificación general se reescribe en esos términos.
2. **Captura:** “snapshots the validated lines/prices/total” se interpretaba como una nueva captura de precios. La opción 1 la concreta como **copia** del snapshot del pedido, sin reprecio. También se añade `cancelled` a los terminales del intento.

### Alternativas descartadas

| Opción | Descripción | Motivo del descarte |
|---|---|---|
| 1. Pedido primero | El pedido captura precio/moneda/total al crearse y en cada reemplazo; el intento copia sin repreciar | **Aprobada**: concilia FR-17, el criterio de aceptación y la arquitectura §7/§10; una sola captura y una copia derivada |
| 2. Intento primero | El intento captura el precio validado al iniciar; el pedido deriva su total del intento | Contradice FR-17 y la creación del pedido con total definitivo; obliga a un total provisional o a una segunda captura |
| 3. Doble snapshot con precedencia | El pedido captura al crearse; el intento captura de nuevo al iniciar y se define cuál prevalece | Dos observaciones de precio, reprecio potencial y una regla de precedencia no aprobada; contradice “exactly two instants” de §10 |
| 4. Revalidar y rechazar sin repreciar | El intento compara el snapshot con `product_prices` y rechaza si cambió | Añade una segunda lectura de precios y un modo de fallo nuevo; no se adopta en el MVP |

### Consecuencias aceptadas y pendientes

- **Precio antiguo:** un pedido puede conservar un precio anterior si se encadenan intentos; un nuevo intento copia el mismo snapshot salvo que el comprador reemplace líneas. No se introduce edad máxima ni revalidación automática en el MVP. Es un riesgo de negocio aceptado (R46).
- **Reemplazo de líneas:** es el único punto de refresco y reprecisa todas las líneas, no solo la modificada, según la política de §7/§10.
- **Pedidos antiguos sin snapshot:** no son checkoutables y no se rellenan con precios actuales. La política de recuperación —reemplazo explícito de líneas o pedido nuevo— queda pendiente para Block 02 (R49). El backfill automático está prohibido en ambos casos.
- **Divergencia de la copia:** si el snapshot del pedido y la copia del intento no coinciden, se aborta antes de Inventory y se registra incidencia (R50).

### Dependencia temporal y punto de control

El intento se crea y se confirma en base de datos **antes** de llamar a Inventory. Por tanto, la copia comercial debe estar disponible y validada en esa transacción inicial. En ningún caso puede completarse después mediante un `UPDATE` ni rellenarse con los precios vigentes en ese momento: el precio pudo cambiar y el intento ya es inmutable.

Punto de control del plan de Block 01 (captura/copia/validación) y de la habilitación posterior:

1. Migración aditiva que añade las columnas de snapshot sin romper la inmutabilidad.
2. Captura del snapshot del pedido en la creación (y en el reemplazo explícito cuando §8.2 sea aprobado; ese contrato sigue fuera de Block 01) y copia del snapshot y de `lineRevision` en la misma transacción de creación del intento, antes del `COMMIT` y antes de Inventory.
3. Validación de líneas, cantidades, precios, moneda, totales y revisión, más consistencia aritmética (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, moneda única); aborto sin llamada a Inventory si falta o no cuadra.
4. Prueba de que el intento no puede quedar utilizable sin snapshot y de que un cambio de precio posterior no altera el snapshot.
5. Prueba de que no existe backfill ni lectura de `product_prices` para un intento ya creado.
6. Verificación de que Block 01 no expone checkout real, rutas públicas, tokens ni flags de recuperación; la exposición pública espera a B7 y al bloque 02.

## 5.6 Unicidad de intento activo (ajuste 5)

- G1 ya serializa las operaciones normales mediante el lock de `orders`.
- Defensa adicional: columna generada `active_order_id` = `order_id` solo para estados no terminales, con índice único.
- Estados **no terminales**: `awaiting_payment`, `payment_unknown`, `captured`, `releasing`. `payment_unknown` y `captured` no se producen en el bloque 01; se enumeran para que la restricción siga siendo válida cuando el bloque 02 los introduzca.
- Estados terminales: `succeeded`, `failed`, `expired`, `cancelled`.
- Justificación: protege ante futuros escritores que olviden el lock, ante regresiones y ante accesos fuera de la aplicación. Coste: una columna generada y un índice único; MySQL 8 lo soporta.
- Límite: la restricción garantiza "un intento no terminal por pedido", no "sin intento en pedido confirmado"; eso sigue siendo regla de elegibilidad.

## 5.7 Frontera con pagos (B15)

- `active` es el hold **temporal** del checkout; `confirmed_hold` es el hold **ya confirmado** por pagos. Son estados distintos y no intercambiables.
- El bloque 01 produce `active` y lo cierra por deadline, cancelación o incidencia. Nunca produce `confirmed_hold` ni `Succeeded`.
- `Active` (intento) exige `reservation_state=Active` con todas las líneas `active` y `now < expiresAt`. No se acredita con `confirmed_hold`.
- La confirmación (`AwaitingPayment → Succeeded`) y la cancelación de un pedido confirmado son bloque 02. Ese bloque debe definir:
  - la transición `active → confirmed_hold` en una **transacción local de Inventory**, coordinada con la confirmación de Orders/Payments mediante el protocolo del bloque 02;
  - si `Succeeded` sigue siendo terminal y cómo se representa una cancelación posterior, sin reutilizar `Releasing + Pending` del bloque 01;
  - el cierre de `confirmed_hold`, que no tiene expiración.
- **Sin transacciones distribuidas (B21):** la transición de la reserva y la confirmación de Orders/Payments no se escriben en una misma transacción ni se asume atomicidad entre ambos contextos. Inventory confirma su cambio local; la coordinación entre ambos se resuelve con el protocolo idempotente del bloque 02 (outbox/saga o equivalente), que no se diseña aquí. La frontera del bloque 01 solo prohíbe la interpretación de una transacción única entre Orders y Inventory.
- Restricción para el bloque 02: no reinterpretar `None`, `Pending`, `Active`, `ReleasePending` ni `Released`; no reabrir `Failed`, `Expired` o `Cancelled`; no hacer que `Active` signifique "confirmado".
- El bloque 01 no define la cancelación de pedidos confirmados.

---

# 6. Pruebas necesarias

> **Estado de T1–T4: no aprobadas por esta revisión.** **T1–T4a = sondas SQL ejecutadas** (evidencia experimental del diseño, con tablas `probe_*` y SQL directo; no son pruebas de integración de la aplicación y no validan adaptadores ni el mapeo a `UNKNOWN`). **T4b = EJECUTADA (evidencia experimental).** Ninguna de las dos categorías aprueba el Bloque 01. Las pruebas no ejecutadas no se citan como aprobación. Su especificación ejecutable está en §2.2.1. El resto de la tabla son pruebas que deben implementarse cuando se apruebe el plan; esta revisión no las ejecuta.

| Prueba | Escenario | Técnica | Assertions clave |
|---|---|---|---|
| `CheckoutStartHappyPathTest` | Checkout correcto | MySQL real | `Pending → Active`; snapshot; `reservation_deadline = expires_at`; una reserva por línea; lease inicial escrito en el `INSERT`; guarda con el mismo token; lease limpio |
| `InitialLeaseOwnershipTest` | Creación y primera llamada | MySQL real + puerto espía | El token del `INSERT` es el de la llamada; no hay claim intermedio; el worker no puede reclamar con lease vigente (B22) |
| `CheckoutStartConcurrencyTest` | Dos checkout simultáneos | `pcntl_fork`, dos conexiones, `performance_schema` | Un intento, un 409 persistido, una petición, sin segunda sesión |
| `CheckoutStartVsLineReplacementTest` | G1 en ambos órdenes | Patrón de `OrderCancellationConcurrencyTest` | Snapshot coherente con el ganador; sin estado parcial |
| `IdempotencyReplayTest` | Misma clave y contenido | HTTP real | Mismo intento, `Idempotent-Replayed`; sin segunda petición |
| `IdempotencyReuseTest` | Misma clave, contenido distinto | HTTP real | 422; sin efectos |
| `IdempotencyWhilePendingTest` | Clave igual y distinta estando `Pending` | HTTP real | Igual → 202; distinta → 409 |
| `IdempotencyConflictPersistenceTest` | Clave nueva con intento activo | HTTP real | 409 persistido y replicado; nueva clave permitida tras terminal |
| `Idempotency409ReplayAfterConflictTest` | 409 persistido y conflicto ya terminado, misma huella | HTTP real | La misma clave y el mismo contenido devuelven el 409 histórico, no un checkout nuevo; clave nueva inicia el checkout (B27/B32) |
| `IdempotencyHistorical409DifferentFingerprintTest` | Clave con 409 histórico reutilizada con contenido distinto | HTTP real | `422 idempotency_key_reuse`; **no** se replica el 409 histórico; sin efectos (B32) |
| `IdempotencyResolutionOrderTest` | Clave inválida, huella distinta y otro intento no terminal a la vez | HTTP real | Formato → clave → huella → replay/422 → elegibilidad → 409; nunca se evalúa elegibilidad antes de la huella (B35) |
| `IdempotencyFirstResponseFromNullTest` | Interrupción tras commit del intento con `response_status`/`response_body` `NULL`; retry con misma clave/huella | HTTP real + MySQL real | No crea intento, no reclama lease, no llama a Inventory ni evalúa elegibilidad; lee estado autoritativo y construye primera respuesta real (`202` en `Pending`/`Releasing`; `200` en `Active`/terminal); `UPDATE` condicional `WHERE response_status IS NULL AND response_body IS NULL`; si afecta 1 fila envía sin replay; si afecta 0 filas relee y devuelve la respuesta canónica persistida con `Idempotent-Replayed: true` |
| `IdempotencyPostRetryRaceTest` | POST original y retry HTTP compiten por persistir la respuesta en ambos órdenes; uno produce `202` y el otro `200` | `pcntl_fork` + HTTP real | Solo un proceso afecta 1 fila; el perdedor relee y devuelve literalmente la respuesta persistida con replay, descartando su resultado local; la transición del intento puede avanzar a `Active`/terminal aunque la respuesta canónica sea `202`; `GET` muestra el estado actual; nunca hay segunda respuesta provisional |
| `WorkerNeverWritesIdempotencyTest` | Worker recupera intento con respuesta HTTP `NULL` o persistida | Worker + MySQL real | El worker resuelve la transición del intento sin escribir `response_status`/`response_body` ni modificar la fila de idempotencia; un POST posterior aplica replay literal o primera respuesta canónica |
| `BlockerPublicContractTest` | Intento `fingerprint_conflict`, `unreachable`, `unknown_result` y sin bloqueo | HTTP real + presentador | `fingerprint_conflict` → `blocker=incident`; `unreachable`/`unknown_result`/`NULL` → `blocker=null`; el conjunto público es `null\|incident` y no se serializa `reservation_blocker` (B33/B34) |
| `TerminalReasonContractTest` | Intentos `Failed(stock_rejected)`, `Failed(incident)`, `Expired` y `Cancelled` | HTTP real | `reason` es `stock_rejected`, `incident`, `expired` y `cancelled` respectivamente; ausente en `Active`; `originalReleaseReason` no se expone (B36) |
| `ReservationRequestReplayTest` | Misma identidad y huella | Inventory real | IDs originales; sin filas nuevas; estado actual |
| `ReservationFingerprintConflictTest` | Identidad repetida con otra huella | Inventory real | 409; sin reservas nuevas; stock intacto |
| `FingerprintConflictRunbookTest` | Conflicto y remediación | Inventory real | Intento `Pending` con `reservation_blocker=fingerprint_conflict` (público `blocker=incident`); liberación; `Failed(incident)`; nunca `Failed` automático |
| `AbsenceProofUncommittedInsertTest` | T1: inserción sin commit | `pcntl_fork` + `data_lock_waits`, SQL directo y `probe_*` | **(SONDA SQL EJECUTADA; no es integración ni aprobación)** La lectura espera; no devuelve `NOT_FOUND` antes; ve la fila tras `COMMIT` y ausencia tras `ROLLBACK` |
| `AbsenceProofNoLateReservationTest` | T2: tras `NOT_FOUND` estable | Carrera + intento de inserción vencida, SQL directo y `probe_*` | **(SONDA SQL EJECUTADA; no es integración ni aprobación)** Ninguna reserva válida aparece después, en los escenarios de intento posterior, inserción en vuelo y cancelación temprana |
| `AbsenceProofLockTimeoutTest` | T3: lock wait agotado (y deadlock real como control) | `innodb_lock_wait_timeout=1`, SQL directo y `probe_*` | **(SONDA SQL EJECUTADA; no es integración ni aprobación)** Timeout real (1205) y deadlock real (1213); no hay ausencia falsa ni mutaciones; una transacción nueva lee tras liberar el lock. **El mapeo de aplicación a `UNKNOWN` no se demuestra aquí** |
| `AbsenceBeforeDeadlineIsNotStableTest` | `NOT_FOUND` con `now < expiresAt` | Inventory real | `absence=NOT_STABLE`; no cierra |
| `DeadlineCheckUnderLockWaitTest` | Llega antes, locks después | Dos transacciones | `DEADLINE_PASSED`; sin reservas |
| `DeadlineCheckLockWaitCrossesDeadlineTest` | T4a: la petición llega antes de `E`, espera el lock de stock y lo obtiene después | Dos conexiones + `pcntl_fork`; SQL directo y `probe_*`; espera real o reloj de sesión | **(SONDA SQL EJECUTADA; no es integración ni aprobación)** La comprobación posterior a los locks da `>= E`; `DEADLINE_PASSED`; sin reservas (B49/T4a) |
| `ExpiredGuardLockWaitCrossesDeadlineTest` | T4b: la transición a `Expired` espera el lock de la fila del intento y decide después con `decision_time`; ambos orígenes | Dos conexiones + `pcntl_fork`; `SET timestamp` por sesión; lock retenido | **(SONDA EXPERIMENTAL EJECUTADA; no es integración ni aprobación)** `decision_time` se lee tras el lock; la primera transición posterior afecta 1 fila y escribe `Expired`; controles negativos (status/lease/estado/`closing_reason`) y `decision_time < E`: 0 filas; nunca terminal prematuro (B42/B49/T4b). La ejecución experimental v15.2 no valida todavía las rutas HTTP y worker; esas validaciones de integración siguen pendientes |
| `ExpiredGuardStaleTupleControlTest` | T4b control: status, `reservation_state`, `closing_reason` o lease cambian antes de que B adquiera el lock | Dos conexiones + `pcntl_fork` | El `UPDATE` afecta 0 filas; no se escribe `Expired`/`None`/`Released`; se conserva el estado autoritativo (B42) |
| `ExpiredGuardNoPrematureTerminalTest` | T4b control: `decision_time < E`, sin espera o con una espera que no cruza `E` | Reloj de sesión + MySQL real | 0 filas; el intento no cambia; `next_attempt_at=E`; no hay terminal prematuro (B42/B49) |
| `AbsenceClockCapturedBeforeReadTest` | B48: lectura sin fila antes de `E`, inserción válida antes de `E`, reloj capturado después de `E` | `pcntl_fork` + conexiones independientes; instrumentación del orden | Con `t0` después del `FOR SHARE` se produciría un `STABLE` falso; con `t0` antes, no hay `STABLE` y la inserción válida se rechaza o se ve; nunca `Cancelled + None` falso (B48) |
| `DeadlinePassedBeforeOrdersDeadlineTest` | Inventory devuelve `DEADLINE_PASSED` con su reloj vencido, pero el reloj de Orders aún < `expiresAt` | Relojes manipulados por conexión | No se escribe `Expired`; sigue `Pending` con `next_attempt_at=expiresAt`; discrepancia registrada (B37/B38) |
| `AbsentStableBeforeOrdersDeadlineTest` | Inventory devuelve `NOT_FOUND STABLE`, pero Orders aún < `expiresAt` | Relojes manipulados | No se escribe `Expired`; sigue `Pending`/`ReleasePending`; nunca se inventa ausencia en Orders (B37/B38) |
| `ClockSkewTerminalAuthorityTest` | Inventory `10:15:02` con `DEADLINE_PASSED`; Orders `10:14:58`; después Orders alcanza `10:15:00` | Dos conexiones con reloj controlado | Primero no terminaliza; al alcanzar Orders el deadline escribe `Expired + None`; métrica `clock_skew_detected` (B38) |
| `ExpiredGuardUsesOrdersClockTest` | Intento con evidencia E-A y guarda de escritura `Expired` | MySQL real + fork | La guarda `reservation_deadline <= :decision_time` está en el `UPDATE`; con `decision_time` anterior al deadline afecta 0 filas (B37/B38/B42) |
| `RequestRowInsertedBeforeStockLocksTest` | Orden de inserción y locks | Instrumentación + concurrencia | La fila existe antes de los locks |
| `LostResponseTest` | Inventory commitea y se pierde respuesta | Decorador que delega y lanza timeout | `Pending`; replay original; sin duplicar; `next_attempt_at` fijado |
| `ReplayNeverPromotesClosedHoldTest` | Replay devuelve líneas terminales | Inventory real + worker | No escribe `Active`; terminal según §5.3; mixto `ACTIVE`/terminal → `UNKNOWN` (B23) |
| `AllActiveAfterDeadlineClosesTest` | Replay devuelve **todas** las líneas `ACTIVE` con deadline vencido | Reloj de BD | `Releasing + ReleasePending`; nunca `Active`; cierre posterior (B24) |
| `MixedActiveTerminalIsUnknownTest` | Replay devuelve líneas `ACTIVE` y terminales | Inventory real | `UNKNOWN` + incidencia; no hay cierre parcial (B23) |
| `OrdersCrashAfterInventoryCommitTest` | Caída tras commit de Inventory | Fork que mata el proceso | Un request, una reserva, `Active` al recuperar |
| `InventoryUnavailableUntilAfterDeadlineTest` | Inventory no recibe hasta después | Puerto que falla y luego delega | `DEADLINE_PASSED`, `Expired + None`, nunca `Failed` por timeout |
| `ReservationExpiryVsReservationConcurrencyTest` | Expiración y reserva compitiendo | Dos conexiones | Contadores correctos; sin sobre-reserva |
| `ExpirySingleLockStrategyTest` | Sweep y reserva/liberación | `pcntl_fork` + instrumentación | Una sola adquisición del lock de la petición por transacción; `closeLockedRequest` no vuelve a seleccionar; un efecto (B26) |
| `BatchExpiryAtomicityTest` | Hold multi-línea expira | Inventory real | Todas las líneas juntas; un commit |
| `BatchExpiryOutboxTest` | Eventos del cierre | Inventory real | En la misma transacción; ninguno si revierte |
| `ReservationCounterInvariantTest` | Cierres, expiraciones y reservas concurrentes | MySQL real | `reserved = SUM(active) + SUM(confirmed_hold)` tras cada transición; sin negativos ni doble descuento (I6) |
| `ReservationExpiryBeforeOrdersRecordsTest` | Reserva expira antes de registrarse | Inventory real + recovery | Nunca `Active`; con `decision_time >= expiresAt` consulta obligatoria `Get` con la misma `R` y termina `Released` + `Expired` (salvo causa/mismatch según §5.3); con `decision_time < E` aplica regla 0 sin terminal ni mutación |
| `NoActiveAfterDeadlineTest` | `RESERVED` con deadline vencido | Reloj manipulado | `GetReservationRequest` obligatorio con la misma `R` y sin reservas nuevas; si sigue activo `ReleasePending + Releasing`; nunca `Active`; secuencia hasta `Expired` |
| `ReleaseNotFoundNotStableTest` | Liberación antes del deadline sin petición | Inventory real | `NOT_FOUND NOT_STABLE`; sigue `ReleasePending` |
| `ReleaseNotFoundStableTest` | Igual tras el deadline | Inventory real | `NOT_FOUND STABLE`; `None`; terminal |
| `GetTimeoutIsUnknownTest` | Lectura con lock wait agotado o error de transporte | `innodb_lock_wait_timeout=1` + conexión rota | `UNKNOWN`; nunca `NOT_FOUND NOT_STABLE` ni cierre (B25) |
| `ReleaseNotFoundWithHoldTest` | La petición aparece con hold | Carrera inserción/liberación | `RELEASED`; `Released`; terminal |
| `CancellationWhilePendingNoHoldTest` | Cancelación sin petición | Integración | `Releasing + Pending` → `Cancelled + None` |
| `CancellationWhilePendingWithHoldTest` | Cancelación con hold | Integración | `Releasing + ReleasePending` → `Cancelled + Released` |
| `CancellationUnknownStaysPendingTest` | Cancelación e Inventory caído | Decorador | Nunca terminaliza sin evidencia |
| `CancellationMatrixTest` | Matriz de §1.11 | Integración | `closingReason`, pedido, intento y reserva coherentes |
| `ReleasingPendingOnlyCancelledTest` | `Releasing + Pending` con otro `closing_reason` | Integración | `UNKNOWN` + incidencia; no se aplica la recuperación de cancelación ni se terminaliza (B28) |
| `RecoveryClaimTest` | Dos workers reclaman | Fork + `SKIP LOCKED` | Cada fila reclamada una vez; `SELECT` + `UPDATE` válidos |
| `RecoveryLeaseTest` | Dos workers y caída | Dos forks | Un efecto; el lease vencido retoma |
| `HttpVsWorkerLeaseTest` | HTTP creador y worker concurrentes | Fork + decorador que bloquea | H no reclama: usa el token inicial; el worker espera a que venza; el update perdedor afecta 0 filas (B22) |
| `LeaseLifecycleTest` | Limpieza y `next_attempt_at` | Integración | El creador limpia con su token; lease limpio tras definitivo; worker reclama sin esperar 30 s |
| `DeadlineBoundaryTest` | Instante exactamente igual | Reloj de BD | `>=` en rechazo, gate de `Active`, expiración y ausencia |
| `FingerprintGoldenVectorTest` | Vector dorado literal de §4.5 | Unitario por contexto, mismo vector | Orders produce exactamente los 343 bytes y el SHA-256 `2253...`; Inventory los produce por separado; las perturbaciones de cantidad, orden, UUID y `expiresAt` se comportan como fija §4.5 (B30/B39) |
| `ReservationIdGoldenVectorTest` | Derivación UUIDv5 con namespace literal | Unitario | `NAMESPACE_RESERVATION_LINE_V1 = c85c4310-f81d-5050-9401-2e06125df7f9`; los pares del vector producen `d540...` y `ed3e...`; cambiar `productId` o el namespace cambia el ID (B29/B39) |
| `ReservationIdMismatchRejectedTest` | Línea con `reservationId` que no coincide con la derivación | Inventory real | `409 reservation_request_conflict`/incidencia; no crea petición ni reserva (B29) |
| `EligibilityBlocksPendingTest` | Intento `Pending` | Aplicación | Sin nuevo intento ni reemplazo de líneas |
| `ActiveAttemptConstraintTest` | Segundo intento no terminal | MySQL real | El índice único de la columna generada lo rechaza |
| `AllLinesFailureReportingTest` | Varias líneas insuficientes | Inventory real | Se reportan todas; no se reserva ninguna |
| `NoSecondAttemptTest` | Intento terminal | Integración | Se permite otro, con nueva identidad y nuevo deadline |
| `ClosePredicateByReasonTest` | Cierre con y sin deadline vencido | Inventory real | `expired`/`deadline` no cierran una reserva vigente y devuelven `HOLD_ACTIVE`; `cancelled`/`incident`/`explicit`/`integrity` sí; contadores correctos |
| `DeadlineMismatchIntegrityTest` | `Release` con `expiresAt` distinto del persistido y deadline almacenado aún futuro | Inventory real | `effectiveReleaseReason=integrity`, `deadlineMismatch=true`, hold cerrado; el `closingReason` de Orders no cambia y se registra incidencia |
| `ReleaseReasonReplayPrecedenceTest` | Cierre con `cancelled`, respuesta perdida y reintento con `deadline` | Inventory real + worker | `ALREADY_RELEASED` devuelve `originalReleaseReason=cancelled` y `effectiveReleaseReason=null`; no cambia contadores ni eventos; Orders no clasifica `Expired` |
| `TerminalClassificationByOriginalReasonTest` | Hold cerrado por `incident` a las 10:10 y recuperado a las 10:20 | Integración | El terminal es `Failed(incident)`, no `Expired`, aunque el deadline ya pasó |
| `ClosedHoldWithoutReasonTest` | Todas las líneas terminales con `release_reason` nulo | Inventory real | `UNKNOWN`/incidencia; nunca `RELEASED`, `ALREADY_RELEASED` ni `Expired` |
| `AlreadyReleasedBeforeDeadlineTest` | `ALREADY_RELEASED` con `decision_time < expiresAt` (original `deadline`/`expired`, estado compatible) | Inventory real + reloj manipulado | Evidencia E-B válida; aplica la regla 0: sin terminal y sin mutar estado/reserva con `decision_time < expiresAt`, conserva información de reintento; al alcanzar `decision_time >= expiresAt` clasifica según §5.3 (nunca terminal ni `Failed(incident)` prematuro antes del deadline) |
| `LateInitialReservationMandatoryGetTest` | Llega `RESERVED` con líneas `ACTIVE` y `decision_time` post-lock `>= expiresAt` | Reloj manipulado + Inventory real + puerto espía | Nunca escribe `Active`; llama obligatoriamente a `GetReservationRequest(R, expiresAt)` con la misma `reservationRequestId`; no crea reservas nuevas ni identidad nueva; si sigue activo pasa a `Releasing + ReleasePending` con `closingReason=deadline` y ejecuta `Release` con la misma `R`; si terminal aplica E-B completa; si desconocido permanece no terminal recuperable por worker con la misma `R` |
| `EbpGateBeforeDeadlineTest` | E-B `expired`/`deadline` con `decision_time < expiresAt` | Inventory real + reloj manipulado | Sin terminal y sin mutar estado ni reserva; conserva estado no terminal e información de reintento (`next_attempt_at=expiresAt`); reintenta y solo terminaliza cuando `decision_time >= expiresAt`; nunca `Expired + Released` ni `Failed(incident) + Released` antes del deadline |
| `AlreadyReleasedExpiredLinesCompatibleTest` | `ALREADY_RELEASED` con `originalReleaseReason=expired` y todas las líneas `EXPIRED`, `deadlineMismatch=false` | Inventory real + Orders | E-B válida; no se exige `RELEASED` por la llamada actual; con `decision_time >= expiresAt` y cierre por deadline se clasifica `Expired + Released`; con `decision_time < E` aplica regla 0 |
| `AlreadyReleasedDeadlineMismatchExpiredAuditTest` | `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED` con `storedExpiresAt == E`; `closingReason=deadline`/`incident` y `closingReason=cancelled` | Inventory real + Orders + auditoría | Con cancelación: `Cancelled + Released`; en otro caso: `Failed(incident) + Released` con `reason=incident`; conserva `reservationState=Released` y `reservation_release_reason=expired`; registra auditoría (`deadlineMismatch`, `storedExpiresAt`, deadline enviado, motivos original/efectivo, `ALREADY_RELEASED`, líneas `EXPIRED`); nunca lo clasifica como `Expired` normal ni afirma que `Release` cerró el hold |
| `DeadlineMismatchCombinationsTest` | Todas las combinaciones válidas e inválidas de `deadlineMismatch` y `storedExpiresAt`/fingerprint (`RELEASED`, `ALREADY_RELEASED`, `NO_HOLD`, `HOLD_ACTIVE`; `false` con `storedExpiresAt != expiresAt`; `true` con iguales; campos ausentes; `storedExpiresAt != E`; huella divergente) | Inventory real + contrato Orders | Combinaciones válidas de integridad se clasifican por §5.3 (`Failed(incident)` salvo cancelación; nunca `Expired`/`Active`); inválidas → `UNKNOWN`/incidencia sin terminal; `Orders` valida `response.fingerprint == expectedFingerprint` y `storedExpiresAt == E`; `deadlineMismatch` es independiente del fingerprint y compara deadline enviado con `storedExpiresAt`; con `storedExpiresAt == E` y `deadlineMismatch=true` es anomalía de parámetros del caller y no reescribe `storedExpiresAt` ni `F_R` |
| `OriginalFingerprintImmutableTest` | `Release` con deadline enviado distinto de `E` sobre petición con `storedExpiresAt == E` | Inventory real + Orders | `F_R`/`previous fingerprint` no se recalcula con otro deadline; `storedExpiresAt` y `F_R` permanecen inmutables; `deadlineMismatch` refleja la comparación; huella esperada del intento calculada una sola vez con los parámetros originales |
| `ReleasePendingGuardTupleTest` | Transición terminal desde `ReleasePending` | MySQL real + fork | Solo escribe con `status='Releasing'`, estado, `closing_reason` esperado y lease; otro estado de origen afecta 0 filas |
| `ActiveAttemptExpiresAtDeadlineTest` | Intento `AwaitingPayment + Active` supera el deadline | Reloj de BD + worker | El claim lo selecciona; pasa a `Releasing + ReleasePending`; libera y termina `Expired`, nunca espera indefinidamente al pago |
| `StaleHttpResponseAfterCancellationTest` | Respuesta HTTP antigua tras cancelar | `pcntl_fork` + decorador que retrasa | El token invalidado afecta 0 filas; no escribe `Active`; el intento sigue `Releasing` |
| `RecoveryDoesNotReserveAfterCancellationTest` | Worker en `Releasing + Pending` | Puerto espía | Solo `GetReservationRequest`; nunca `ReserveStockBatch`; si hay hold se libera |
| `IdempotencyOrderingTest` | Reintento con la misma clave e intento `Pending` | HTTP real | Replay, no `409`; la elegibilidad no se evalúa antes de la clave |
| `HoldClosedCompletenessTest` | Respuesta de cierre incompleta | Inventory real | Falta una línea → `UNKNOWN`; nunca `Released` |
| `AbsenceUsesSnapshotDeadlineTest` | `Get`/`Release` de una petición inexistente | Inventory real | Con `expiresAt` futuro → `NOT_STABLE`; con el deadline del snapshot ya vencido → `STABLE`; Inventory no inventa el deadline |
| `ConfirmedHoldBoundaryTest` | Respuesta con `confirmed_hold` en bloque 01 | Unitario/aplicación | Violación de invariante; no se avanza a `Active` |
| `DeadlineWarningTest` | Intento no terminal en `reservation_deadline + 5 min` | **Prueba semántica test-side con monitor simulado** + reloj manipulado | La tabla de decisión semántica B51 clasifica `warning`; no depende de `updated_at` ni de `stale`; no terminaliza; el contrato sigue `blocker=null`. No es una prueba de evaluador runtime ni este se implementa en Block 01 |
| `DeadlineCriticalRunbookTest` | Intento no terminal en `reservation_deadline + 15 min` con hold activo | **Prueba semántica/runbook test-side con monitor simulado** + Inventory real | La señal semántica `critical` no terminaliza; el runbook autorizado consulta `Get`, confirma hold, ejecuta `Release(incident)` y clasifica `Failed(incident)+Released` con evidencia registrada; sin evaluador runtime B51 en Block 01 |
| `DeadlineWarningIgnoresUpdatedAtTest` | Intento con `updated_at` reciente pero deadline vencido +5 min; intento con `updated_at` antiguo pero deadline no vencido | **Prueba semántica test-side con monitor simulado** + reloj/MySQL real | La clasificación temporal de la especificación depende solo de `reservation_deadline`; no se emite antes del umbral ni se suprime por `updated_at`; no crea componente runtime |
| `StaleRequiresSuccessiveSamplesTest` | Una sola muestra con `updated_at` antiguo; después tres muestras idénticas en la ventana | **Prueba semántica test-side con muestras y monitor simulados** + MySQL real | Una muestra no produce `stale`; la serie idéntica sí; sin muestras suficientes el resultado es `UNKNOWN`; no forma parte del runtime de Block 01 |
| `StaleResetsOnProgressTest` | Serie idéntica y después cambio de `reservation_state` o `reservation_last_error` | **Prueba semántica test-side con monitor simulado** | `stale` se resuelve/reinicia; no se emite con progreso reciente; sin componente runtime |
| `StaleIndependentFromDeadlineTest` | Intento con worker parado antes del deadline; intento con deadline vencido pero progresando | **Prueba semántica test-side con muestras/monitor simulados** | `stale` puede existir antes del deadline; `warning`/`critical` existen aunque haya progreso; no se sustituyen; no crea evaluador runtime |
| `UpdatedAtNotTouchedByClaimTest` | Claim, renovación de lease y backoff sin cambio de estado | MySQL real | **Invariante runtime de Block 01 (F6):** `updated_at` no cambia por claim/lease/backoff; solo por estado/evidencia (B51) |
| `AttemptCountNotIncrementedByClaimTest` | Claim del worker sin llamada real a Inventory | MySQL real + puerto espía | **Invariante runtime de Block 01 (F6):** `reservation_attempt_count` no cambia; no se añade un contador de claims (B51) |
| `NullReservationDeadlineIntegrityTest` | Intento no terminal con `reservation_deadline` nulo | **Prueba semántica test-side/especificación de monitor externo** + MySQL real | La regla semántica clasifica `checkout_attempt_missing_deadline`; no usa `created_at` como deadline; `warning`/`critical` no se calculan con un valor inventado; no hay consulta runtime B51 en Block 01 |
| `InvalidReleasingClosingReasonTest` | `Releasing + Pending` con `closing_reason` nulo o distinto de `cancelled` | MySQL real | Alerta de invariante de la especificación; no se aplica la recuperación de cancelación; no se terminaliza (B28/B51); no implementa evaluador runtime |
| `NoB51RuntimeEvaluatorTest` | Revisión de composición, dependencias, migraciones y tareas programadas de Block 01 | Inspección de código/configuración + suite | No existe evaluador/consulta read-only runtime B51, tabla nueva de muestras, deduplicación persistente ni infraestructura externa de alertas añadida; F5 es solo worker/recuperación; las pruebas con muestras simuladas son test-side |
| `NoAlertPathTerminalizesOrReleasesTest` | Búsqueda de rutas que terminalicen o liberen por alerta/umbral | Inspección + aplicación | **Invariante runtime de Block 01 (F6):** ninguna ruta de código terminaliza, libera ni sustituye E-A/E-B por una señal `stale`/`warning`/`critical` |
| `ManualRecoveryRequiresEvidenceTest` | Runbook con `Get` en `UNKNOWN`/`NOT_STABLE` | Puerto que falla | No se terminaliza, no se libera a ciegas, no se escribe `None`; se escala y el intento conserva propietario (B40) |
| `CancelledNoneBeforeOrdersDeadlineTest` | Inventory adelantado respecto a Orders (`t_I >= E > t_O`), cancelación sin hold; caso de desfase, no ruta normal | Relojes manipulados por conexión + `pcntl_fork` | `Cancelled + None`; no `Expired`; no se exige el reloj de Orders para cancelar; se registra el desfase (B41/B50) |
| `NoLateHoldAfterStableAbsenceTest` | Tras `ABSENT_STABLE` con cancelación, se intenta una reserva tardía para la misma identidad | `pcntl_fork`, dos conexiones, `performance_schema.data_lock_waits`, MySQL real | El intento permanece `Cancelled + None`; la petición tardía recibe `DEADLINE_PASSED` o es rechazada sin hold; ninguna reserva válida aparece después (B41/T2) |
| `StableAbsenceWaitsForInflightInsertTest` | Inserción de la misma identidad sin confirmar durante la cancelación | `pcntl_fork` + lock retenido | La lectura no devuelve `ABSENT_STABLE`; espera, ve la fila si confirma, o `UNKNOWN` si agota el lock; nunca `Cancelled + None` con la inserción en vuelo (B41/T1) |
| `ExpiredGuardSameStatementTest` | HTTP y worker intentan escribir `Expired` con `decision_time` anterior a `expiresAt` | MySQL real + fork | La guarda `reservation_deadline <= :decision_time` está en el mismo `UPDATE`; afecta 0 filas; no hay terminal; `next_attempt_at=expiresAt`; métrica de desfase (B42) |
| `StatusReservationStateContractTest` | `awaiting_payment + active`, `releasing + pending` y terminales | HTTP real + presentador | `awaiting_payment + active` es `200` sin `reason`; `releasing + pending` es `202`; terminal + `none/released` lleva `reason`; no se serializan campos internos (B43) |
| `CancelledWithIncidentReleaseReasonTest` | `closingReason=cancelled` y `originalReleaseReason=incident` | Integración Inventory + Orders | Terminal `Cancelled + Released`; `reason=cancelled`; se conserva `originalReleaseReason=incident`; métrica `checkout_cancelled_with_incident_release`; nunca `Failed(incident)` (B44) |
| `RecoveryWorkerHeartbeatTest` | Worker parado con intentos no terminales | Reloj + heartbeat manipulado | Alerta `checkout_recovery_worker_down`; ningún intento se terminaliza ni se libera; el runbook no sustituye al worker (B45) |
| `StaleCandidateQueryDistinguishesBackoffTest` | Intento con `next_attempt_at` futuro vs candidato sin progreso | **Prueba test-side de la especificación de consulta** + MySQL real + reloj | La consulta de referencia no marca el backoff programado; selecciona candidatos; no prueba `stale` por sí sola; no escribe ni bloquea; no se implementa como consulta/evaluador runtime en Block 01 (B51) |
| `ManualInterventionAuditTest` | Intervención con evidencia y sin ella | Integración + registro | Acción permitida registrada; acción prohibida rechazada; sin evidencia el intento sigue no terminal; verificación posterior adjunta (B45) |
| `ReleaseEventReasonContractTest` | Cierre por `expired`, `deadline`, `cancelled` e `incident` | Inventario real + Outbox | **Aprobado B46:** un evento por cierre con `reason=effectiveReleaseReason`; replay sin republicación; sin doble evento de expiración; el valor se lee del `release_reason` persistido |
| `HistoricalReleaseEventWithoutReasonTest` | Evento histórico sin `reason` | Unitario + consumidor | Se trata como desconocido; no se infiere expiración/liberación; el consumidor no falla (B46) |
| `CheckoutDisabledWithoutCommercialSnapshotTest` | Intento sin snapshot comercial o creación interna sin copia validada | Aplicación (plan Block 01) | No se expone checkout real ni se crea un intento pagable; la creación interna exige snapshot capturado/copiado/validado antes del `COMMIT`; no hay backfill ni lectura de `product_prices` en checkout (B47-B/B47-B-1); la ruta HTTP pública queda pendiente de B7 y del bloque 02 |
| `NoPublicCheckoutRoutesTest` | Revisión de rutas, tokens, flags y rutas públicas de recuperación de Block 01 | Inspección de rutas/configuración + suite | Block 01 no monta `POST/GET /orders/{orderId}/checkout` ni añade tokens, feature flags ni rutas públicas de recuperación; B7 sigue abierto (B47-B) |
| `OrderCapturesCommercialSnapshotTest` | Creación del pedido (plan Block 01); reemplazo de líneas (propuesto §8.2, fuera de Block 01) | Orders real + contrato de precios | El pedido captura líneas, precio unitario, moneda, totales y `lineRevision` en creación/reemplazo; un cambio posterior de `product_prices` no altera el snapshot (B47-B-1) |
| `AttemptCopiesOrderSnapshotTest` | Creación del intento (plan Block 01) | Orders real + puerto de precios espía | El intento copia exactamente líneas, precios, moneda, totales y `lineRevision`; no consulta `product_prices` (B47-B-1) |
| `AttemptSnapshotValidationAbortsBeforeInventoryTest` | Snapshot ausente, incompleto, con total/moneda divergente o con aritmética incoherente (`lineTotal ≠ quantity × unitPrice` o `orderTotal ≠ Σ lineTotal`) (plan Block 01) | Orders + puerto de Inventory espía | El intento no se crea; `Inventory.reserve` no se invoca; se registra incidencia; no hay backfill ni recálculo (B47-B-1) |
| `PriceChangeDoesNotAffectAttemptSnapshotTest` | Cambio de precio después de crear el pedido o el intento (plan Block 01) | Orders real | El pedido y el intento conservan sus snapshots; el intento copia el del pedido; no hay reprecio (B47-B/B47-B-1) |
| `LineReplacementRefreshesOrderSnapshotTest` | Reemplazo explícito antes de un nuevo intento (fuera de Block 01; §8.2 propuesto / bloque 02) | Orders real | El reemplazo crea nueva revisión y snapshot; el nuevo intento copia esa revisión; el intento anterior conserva la suya (B47-B-1) |
| `StalePriceAcrossAttemptsAcceptedTest` | Intento fallido, precio cambiado y nuevo intento sin reemplazo (plan Block 01 para captura/copia; habilitación de checkout, bloque 02) | Orders real | El nuevo intento copia el mismo snapshot del pedido; no lee `product_prices`; se documenta el riesgo aceptado (R46) |
| `MissingCommercialSnapshotBlocksCheckoutTest` | Pedido legacy sin snapshot | Aplicación (plan Block 01); HTTP público pendiente de B7/bloque 02 | Checkout rechazado antes de Inventory; no backfill; política de recuperación pendiente Block 02 (R49) |
| `LateCaptureUsesAttemptSnapshotTest` | Captura tardía de un intento antiguo | Bloque 02 | El reembolso usa el snapshot del intento, no el pedido actual; no confirma el pedido (B47-B-1) |

Todas las pruebas de persistencia y concurrencia se ejecutan sobre MySQL real, con conexiones independientes y `DB::purge()/reconnect()` en los hijos. Los mocks solo simulan fallos de transporte. No se sustituyen T1–T4a ni T4b por SQLite ni por mocks; si T1 falla bajo `READ COMMITTED`, se detiene la batería T1–T4a y no se cambia de aislamiento ni de locking sin una decisión expresa (§2.2.1). Las pruebas de reloj usan `SET timestamp` por conexión; `SYSDATE()` no se usa para decidir deadlines. En T4b, `decision_time` debe leerse después del lock; un valor capturado antes de la espera invalida la prueba. T1–T4a constan como sondas SQL ejecutadas (evidencia experimental del diseño, no integración de aplicación) y T4b está **EJECUTADA (evidencia experimental)**; esta tabla no las declara superadas.

### Drills operativos de failover y reloj (no son pruebas técnicas)

`FailoverInvalidatesAbsenceEvidenceTest` y `ClockStepBackInvalidatesAbsenceTest` no figuran como pruebas de la garantía. Se ejecutan como simulacros operativos según §2.4, con procedimiento, evidencia esperada y responsable. Su resultado demuestra que el procedimiento detecta e invalida la evidencia, no que el sistema la detecte o la invalide automáticamente. Si no se puede definir un procedimiento verificable, se eliminan las afirmaciones que no puedan probarse en lugar de mantener un test que sugiera una garantía inexistente.

---

# 7. Cambios documentales: aplicados en esta revisión y pendientes

Task008 general se actualiza en esta revisión documental v15 para recoger las correcciones aprobadas de v4.1 —reserva inicial tardía, compatibilidad estado/motivo en `ALREADY_RELEASED`, `deadlineMismatch` y fingerprint original inmutable, respuesta canónica persistida y carrera POST/retry, delimitación B51 y alcance de snapshot comercial en Block 01— además de las precisiones de v14/B42/B49 y B46, B47-B, B50-A y B51. Los cuatro documentos de diseño se alinean en la misma revisión; los contratos implementados **no se modifican** mientras la decisión no se implemente: las filas siguientes indican el cambio documental y, cuando corresponde, la fase en que se aplicará.

| Archivo | Sección | Cambio |
|---|---|---|
| `docs/tasks/008-bloque-01-coordination-design-review.md` | v15 (esta revisión) | Reserva inicial tardía con `Get` obligatorio y misma `R`; compatibilidad estado/motivo (`expired` → `EXPIRED`, resto → `RELEASED`); validación E-B de 11 puntos; `deadlineMismatch` con fingerprint original inmutable; fila §1.8 exacta; replay literal y protocolo de primera respuesta canónica; carrera POST/retry; gate E-B sin terminal antes de `E`; protocolo terminal uniforme; delimitación B51 (evaluador/consulta runtime fuera de Block 01); snapshot comercial como parte del plan de Block 01; sin rutas públicas |
| `docs/architecture/guest-checkout-and-payments.md` | §2.1–2.4, §3, §4, §8.3, §9, §10 (v15) | Mismos contratos y flujos v4.1: `Release` con campos obligatorios y `deadlineMismatch`; compatibilidad estado/motivo; `Get` obligatorio en reserva inicial tardía; respuesta canónica persistida y worker sin idempotencia; B51 runtime fuera de Block 01; snapshot comercial en el plan de Block 01 y sin rutas públicas |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §2, §7, §8.4, §9, §11, §12, §13 (v15) | Estado y decisiones v15; snapshot comercial en Block 01; replay literal y primera respuesta canónica; gate E-B; `ALREADY_RELEASED`/`deadlineMismatch`; pruebas B51 test-side/runtime excluido; B7 abierto y sin exposición pública |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | Contexto/Decisión/Estado (v15) | Precisión v4.1 de `RELEASED` vs `ALREADY_RELEASED`, estado/motivo original, `deadlineMismatch`, `Get` autoritativo tras deadline, respuesta canónica persistida y copia de snapshot en Block 01 sin reabrir B47-B-1, B42/B49, B46 ni replay literal |
| `docs/architecture/guest-checkout-and-payments.md` | §2.1–2.3 | `Pending` en la coordinación; `Releasing + Pending`; elegibilidad bloquea `Pending`; guardas por estado y `closing_reason`; la cancelación invalida el lease |
| `docs/architecture/guest-checkout-and-payments.md` | §3 | `expiresAt` absoluto y precisión; huella; replay con outcome + estado; comprobación tras locks; ausencia estable; cierre por política y `HOLD_ACTIVE`; `originalReleaseReason` persistido y clasificación terminal por causa |
| `docs/architecture/guest-checkout-and-payments.md` | §4 | Attempt-first; timeout ≠ fallo; conflicto ≠ fallo; deadline no cierra; secuencia de cierre sin salto; recuperación en `Releasing` solo consulta |
| `docs/architecture/guest-checkout-and-payments.md` | §5 | `ConfirmedHold` y `Succeeded` fuera del FSM del bloque 01; frontera de pagos |
| `docs/architecture/guest-checkout-and-payments.md` | §8.3 | Claim con `SELECT FOR UPDATE SKIP LOCKED`; lease inicial del creador; solo se reclama vencido o liberado; backoff |
| `docs/architecture/guest-checkout-and-payments.md` | §3, §4, §8.3 (v7–v11) | Clasificación del replay; `NOT_FOUND`/`UNKNOWN`; `closeRequest`/`closeLockedRequest`; replay del 409; UUIDv5; orden normativo de idempotencia; huella antes del replay; `reservation_blocker` interno frente a `blocker` público; `reason` terminal público; autoridad del reloj de Orders para `Expired`; vector dorado literal y namespace; runbook de intentos estancados |
| `docs/architecture/guest-checkout-and-payments.md` | §2.2, §3, §4 (v10) | Prueba de no aparición tardía de holds; `Cancelled + None` antes del deadline de Orders; guarda de `Expired` en el mismo `UPDATE`; separación `status`/`reservationState`; cancelación con `originalReleaseReason=incident` |
| `docs/architecture/guest-checkout-and-payments.md` | §3, §4 (v11) | Captura de `t0` antes del `FOR SHARE`; semántica de `UTC_TIMESTAMP()` en P y en la guarda de `Expired`; T4; supuesto de reloj/failover y alcance real de `Cancelled + None` |
| `docs/architecture/guest-checkout-and-payments.md` | §3, §4, §10 (v12) | B46: `reason=effectiveReleaseReason` en `stock_released`; B47-B: checkout deshabilitado hasta el snapshot del bloque 02 y prohibición de backfill; B50-A: failover como riesgo residual y supuestos operativos; B51: `stale`/`warning`/`critical` separados; T1–T4 como condición NO EJECUTADA |
| `docs/architecture/guest-checkout-and-payments.md` | §2.1–2.4, §7, §10 (v13) | B47-B-1: terminología captura/copia; el intento copia líneas, precios, moneda, totales y `lineRevision` sin leer `product_prices`; validación de igualdad antes del `COMMIT`; total de línea y `lineRevision` en el snapshot |
| `docs/architecture/guest-checkout-and-payments.md` | §4 (v14) | La transición a `Expired` adquiere el lock de la fila del intento, lee `decision_time` después del lock y conserva `reservation_deadline <= :decision_time` en el `UPDATE`; no se decide con el inicio de la sentencia que espera |
| `docs/architecture/guest-checkout-and-payments.md` | nueva § | `Idempotency-Key`, persistencia del 409, runbook de conflicto, contrato público de `blocker` y `reason`, contrato `status`/`reservationState`, runbook de estancamiento y verificación posterior |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §3–4 | Identidad, huella, deadline, ausencia demostrable, orden de locks, `None`/`Released`, cierre por política, motivo efectivo persistido, guardas por tuple completo, lease inicial del creador, `closeLockedRequest`, UUIDv5, replay literal del 409 solo con la misma huella, autoridad del reloj de Orders para `Expired`, vector dorado literal y runbook de estancamiento |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §3–4 (v10) | Demostración de ausencia estable y no aparición tardía; guarda única de `Expired`; precedencia de cancelación sobre incidencia; operativa de worker parado/Inventory caído/lock prolongado |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §3–4 (v11) | Orden de `t0` antes del `FOR SHARE`; semántica de `UTC_TIMESTAMP()` y esperas de lock; supuesto de misma primaria/reloj y failover; alcance temporal de `Releasing` |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §3–4 (v12) | B46: `reason=effectiveReleaseReason`; B47-B: checkout deshabilitado y snapshot del bloque 02; B50-A: failover como riesgo residual; B51: `stale`/`warning`/`critical`; T1–T4 como condición NO EJECUTADA |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §2.1 (v13) | B47-B-1: propiedad y puntos de captura del snapshot, copia validada del intento, prohibición de backfill y pendiente de pedidos legacy; estado del ADR actualizado |
| `docs/adr/006-guest-checkout-and-cross-context-coordination.md` | §4 (v14) | La decisión de `Expired` usa el reloj de Orders leído después del lock de la fila del intento; el predicado de deadline permanece en la escritura condicional (B42/B49) |
| `docs/architecture/inventory-integration-events.md` | §4.4 (B46 aprobado) | Documentar `reason=effectiveReleaseReason` en `stock_released` v1: opcional en el esquema, obligatorio en eventos nuevos, ausencia histórica = desconocido; no se modifica el payload implementado hasta la fase de implementación |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §2, 3, 5, 6, 7, 9, 11 (v10) | Supuestos de B41–B47; corregir FR-16; `Pending`; `Cancelled`; conflictos; idempotencia; orden de replay; 409 histórico; clasificación del replay; lease inicial; frontera de pagos; pruebas de cancelación temprana, guarda de `Expired` y contrato `status`/`reservationState` |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §2, 3, 5, 6, 7, 9, 11 (v11) | Supuestos de B48–B50; T1–T4; captura de `t0`; semántica de `UTC_TIMESTAMP()`; límite operativo de `Releasing`; failover y reloj |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §2, 7, 8, 9, 11, 12, 13 (v12) | B46: `reason` en `stock_released`; B47-B: checkout deshabilitado y snapshot del bloque 02; B50-A: riesgo residual y drills; B51: alertas `stale`/`warning`/`critical`; T1–T4 NO EJECUTADAS |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §2, 5, 7, 8.2, 8.3, 8.4, 11, 12, 13 (v13) | B47-B-1 resuelta: el pedido captura en creación/reemplazo, el intento copia y valida antes del `COMMIT` sin repreciar; AC-40; pedidos legacy sin snapshot bloqueados y política pendiente para el bloque 02; riesgo de precio antiguo documentado |
| `docs/tasks/008-guest-checkout-payments-and-orders.md` | §9, §11, §13 (v14) | T4b: la guarda de `Expired` usa `decision_time` post-lock y la primera transición posterior al lock escribe el terminal; controles negativos de tuple/lease; T4b sigue NO EJECUTADA |
| `docs/project/requirements.md` | FR-16, FR-17 (v13) | B47-B-1: intento creado antes de Inventory en estado no pagable, copia del snapshot comercial sin reprecio, terminal `cancelled`; captura solo en creación del pedido y reemplazo de líneas; Payments usa solo el total del intento |
| `docs/project/acceptance-criteria.md` | AC-32, AC-39, AC-40 (v13) | B47-B-1: AC-32 con copia sin reprecio; AC-39 con copia del snapshot; AC-40 nueva para captura/copia, validación y ausencia de backfill |
| `docs/architecture/domain-model.md` | §2, §4, §7 (v13) | B47-B-1: `OrderLine` con total de línea; `CheckoutAttempt` con copia inmutable del snapshot y `lineRevision`, sin consultar `product_prices`; captura única en el pedido |
| `docs/project/requirements.md` | FR-16, FR-17, FR-20 | Intento antes de reservar; deadline absoluto; timeout no es fallo; captura del snapshot en el pedido y copia en el intento (B47-B-1); alertas `stale`/`warning`/`critical` sin terminalizar |
| `docs/project/acceptance-criteria.md` | AC-32, AC-33, AC-40 y nuevos | Replay, conflicto, ausencia, expiración atómica, cancelación; `reason` en `stock_released`; captura/copia del snapshot y validación antes de Inventory; alertas de deadline independientes de `stale` |
| `docs/architecture/domain-model.md` | §4 | `CheckoutAttempt` con coordinación, copia inmutable del snapshot comercial, bloqueo, evidencia y `Cancelled` |
| `docs/architecture/architecture.md` | §4 paso 2 | Intento y copia del snapshot del pedido antes de la reserva |
| `docs/architecture/open-decisions.md` | OD-006 | Resolución con identidad, huella, deadline y evidencia |
| `docs/architecture/orders-domain-and-lifecycle.md` | evolución | Persistencia de coordinación; `save()` sigue siendo solo de estado |

---

# 8. Cambios entre versiones

> Las entradas de esta sección son **históricas**: describen lo que cambió en cada versión. Las menciones a un «plan B» o a «T1–T4 NO EJECUTADAS» reflejan el estado de esas versiones y no el procedimiento vigente. El procedimiento actual si T1 falla es el de §2.2.1: detener la batería T1–T4a y no cambiar aislamiento ni locking sin una decisión expresa.

## 8.1 v2 → v3

| v2 | v3 | Motivo |
|---|---|---|
| `ReleasePending → Released` con `NOT_FOUND` | `ReleasePending → None` con `NOT_FOUND STABLE`; `Released` solo con E-B | B1 |
| `Releasing` sin `Pending` | `Releasing + Pending` válido y transitorio | B2 |
| Expiración: selección `SKIP LOCKED` + segundo `FOR UPDATE` | Un único `SELECT ... FOR UPDATE SKIP LOCKED` + proceso en la misma transacción, una petición por transacción | B3 |
| Claim con `UPDATE ... FOR UPDATE SKIP LOCKED` | `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE` + `COMMIT` | B4 |
| "Failed/Expired con las cuatro primeras evidencias" | Tres categorías E-A/E-B/E-R/E-C y regla única | B5 |
| Ausencia con `FOR SHARE`, aislamiento sin fijar | `READ COMMITTED` explícito + T1/T2/T3 sobre MySQL real + plan B (T4 se añade en v11) | B6 |
| `NOT_FOUND` "estable" sin definición | `absence: NOT_STABLE`/`STABLE` en el contrato y regla de cierre | B7 |
| `Pending → Expired` con cierre desconocido | `Pending → ReleasePending + Releasing → Released → Expired` | B8 |
| Idempotencia solo al crear intento | Se persiste también el `409`; tabla de qué se guarda y qué no | B9 |
| Cancelación `Pending` sin transición | Matriz `closingReason`/pedido/intento/reserva + `Cancelled` | B10 |
| `>` y `>=` mezclados; precisión sin fijar | `>=` en todo; `DATETIME(6)` truncado a segundos; serialización `Z` | Ajuste 1 |
| Lease sin ciclo de vida | Limpieza, `next_attempt_at`, reloj de BD, presupuesto | Ajuste 2 |
| Evento de expiración como duda suelta | Decisión contractual bloqueante para Inventory | Ajuste 3 |
| Snapshot sin precios sin regla | Regla de derivación del importe y frontera con bloque 02 | Ajuste 4 |
| Columna generada "opcional" | Justificada + estados no terminales enumerados | Ajuste 5 |

## 8.2 v3 → v4

| v3 | v4 | Motivo |
|---|---|---|
| `closeRequest` cerraba con `status='active' AND expires_at <= now` para todo | Predicado por `reason`: `expired`/`deadline` con deadline; `cancelled`/`incident`/`explicit` sin él; si no aplica, `HOLD_ACTIVE` | B11 |
| Update condicional solo por `lease_token` y `reservation_state` | Guarda por `(status, reservation_state, closing_reason, lease_token)`; la cancelación invalida el lease | B12 |
| Recuperación de `Releasing + Pending` podía reemitir `ReserveStockBatch` | Solo `GetReservationRequest`; nunca una reserva nueva tras la decisión de cierre | B13 |
| Elegibilidad antes que la clave de idempotencia | Clave primero; replay antes de elegibilidad | B14 |
| `ConfirmedHold` dentro del FSM del bloque 01 | Fuera del FSM; frontera explícita en §5.7 | B15 |
| `HOLD_CLOSED` = "ninguna reserva activa" | Conjunto completo de líneas esperadas, todas terminales; si falta una, `UNKNOWN` | Precisión |
| `CONFIRMED_HOLD` acreditaba `Active` | Solo `ACTIVE`; `CONFIRMED_HOLD` es violación de invariante en bloque 01 | B15 |
| `Get`/`Release` sin deadline no podían acreditar ausencia de una petición inexistente | El `expiresAt` del snapshot se pasa como parámetro y decide la estabilidad | Hallazgo de consistencia |
| `ReleasePending` siempre limpiaba el lease | Se conserva cuando el mismo worker va a escribir el terminal; si no, se limpia | Hallazgo de consistencia |
| `202` solo cubría `Pending` | `202` cubre `Pending` y `Releasing`; `200` queda para `Active` y terminales | Hallazgo de consistencia |

## 8.3 v4 → v5

| v4 | v5 | Motivo |
|---|---|---|
| `deadlineMismatch` liberaba con el predicado de `deadline` | `releaseReason=integrity` cierra cualquier `active` sin condición de deadline; `closingReason` no cambia | B16 |
| Guarda terminal de `ReleasePending` sin `status` | `status='Releasing'` y `closing_reason=:expected`; entrada solo desde `AwaitingPayment + Pending`, `AwaitingPayment + Active` con deadline vencido, `Releasing + Pending` o `Releasing + Active` | B17 |
| `AwaitingPayment + Active` no se reclamaba ni tenía `next_attempt_at` | El claim incluye `active` con deadline vencido y `next_attempt_at=expiresAt`; el intento expira en vez de esperar pago | Hallazgo de consistencia B17 |
| Snapshot comercial descrito como columnas que "se añaden en su migración" | Debe capturarse en el `INSERT` inicial; prohibido el backfill; opciones A/B de implantación | Dependencia bloque 02 |
| T1–T3 como recomendación de validación | Condición de aprobación con cuatro pasos y repetición tras el plan B (hoy T1–T4) | Precisión |

## 8.4 v5 → v6

| v5 | v6 | Motivo |
|---|---|---|
| Un único `releaseReason` de respuesta | `requestedReleaseReason`, `effectiveReleaseReason` y `originalReleaseReason`; el original se persiste y el replay lo devuelve | B18 |
| `ALREADY_RELEASED` devolvía el motivo solicitado | Devuelve `effectiveReleaseReason=null` y el `originalReleaseReason` persistido; nunca presenta la política nueva como aplicada | B18 |
| Terminal decidido con `DB now >= expiresAt` | Terminal decidido por `originalReleaseReason` y `closingReason` (§5.3); el instante de recuperación no altera la causa | B19 |
| §10.2 decisión 12 e I15 omitían `cancelled` e `incident` | Enumeración completa de los cinco predicados, incluido `explicit` | B20 |
| `active → confirmed_hold` "en la misma transacción de confirmación" | Transacción local de Inventory, coordinada por el protocolo del bloque 02; sin transacción distribuida | B21 |
| Diagramas 3.1–3.4 sin validación de completitud ni resultado parcialmente cerrado | Se muestran la validación `ACTIVE + now < expiresAt`, el orden clave → replay → elegibilidad y la clasificación de líneas ya terminales (3.1–3.4, 3.7, 3.8) | Precisión |
| `Get` con `outcome` nulo sin regla | `UNKNOWN`/violación de invariante | Precisión |
| `ClosePredicateByReasonTest` sin `explicit` | Matriz completa de motivos | Precisión |
| Sin prueba de precedencia del motivo | `ReleaseReasonReplayPrecedenceTest`, `TerminalClassificationByOriginalReasonTest`, `ClosedHoldWithoutReasonTest` | B18/B19 |

## 8.5 v6 → v7

| v6 | v7 | Motivo |
|---|---|---|
| §3.8 mostraba al HTTP reclamando en una segunda transacción un lease que el `INSERT` ya había creado | El creador conserva el token inicial; solo el worker reclama leases vencidos o liberados | B22 |
| §3.3 escribía `Active` tras el replay sin clasificar la evidencia actual | Tabla normativa §1.3: `Active` exige todas `ACTIVE`, `originalReleaseReason=null`, deadline vigente, fingerprint/deadline coherentes y guarda; mixto → `UNKNOWN` | B23 |
| «alguna `ACTIVE`» podía excluir el caso de todas activas tras el deadline | Todas las líneas `ACTIVE` con `now >= expiresAt` cierran; la mezcla con terminales sigue siendo `UNKNOWN` | B24 |
| `NOT_STABLE` incluía «lectura no concluyente» | `NOT_STABLE` exige lectura completada y deadline futuro; timeout/error → `UNKNOWN` | B25 |
| El sweep y `closeRequest` podían adquirir dos veces el lock | `closeRequest` adquiere y delega; `closeLockedRequest` exige el lock y nunca reselecciona; el sweep usa la segunda | B26 |
| §4.7 no documentaba el replay literal del 409 histórico | Excepción explícita: 409 persistido se replica; para un checkout nuevo hace falta clave nueva | B27 |
| `Releasing + Pending` no estaba restringido por motivo | Solo válido con `closing_reason='cancelled'`; otra combinación es `UNKNOWN`/incidencia | B28 |
| «UUIDv5 de reservationRequestId + productId» sin namespace ni serialización | Namespace fijo, nombre canónico `v1\|reservationRequestId\|productId` y validación por Inventory | B29 |
| Vector dorado comparaba solo hashes | Se comprueban bytes de Orders, bytes de Inventory, hash y perturbaciones; vector de `reservationId` | B30 |
| §3.6 mostraba al sweep procesando una petición vigente | Dos escenarios: reserva confirma antes del deadline o nace `DEADLINE_PASSED`; el sweep no expira un hold vigente | B31 |

## 8.6 v7 → v8

| v7 | v8 | Motivo |
|---|---|---|
| §1.2/§1.8 no fijaban la precedencia entre huella y replay | Orden normativo: formato → clave → huella → replay/`422` → elegibilidad → creación/409 | B32/B35 |
| Una clave con huella distinta podía devolver el `409` histórico | Huella distinta → `422 idempotency_key_reuse`, aunque la respuesta persistida fuera un `409` | B32 |
| §5.2 exponía `blocker=fingerprint_conflict` y §4.7 `blocker=incident` | `reservation_blocker` es interno; el presentador traduce a `blocker` público | B33 |
| `blocker` sin conjunto cerrado | `null \| incident`, con mapeo interno → público | B34 |
| `200` terminal sin motivo público | `reason ∈ {stock_rejected, expired, cancelled, incident}`; `originalReleaseReason` no se serializa | B36 |

## 8.7 v8 → v9

| v8 | v9 | Motivo |
|---|---|---|
| La regla 5 de §5.3 terminalizaba con `DEADLINE_PASSED`/ausencia estable sin exigir el reloj de Orders | `Expired` exige reloj de Orders ≥ `expiresAt`; si no, `Pending`/`ReleasePending` y reintento | B37 |
| En E-A no estaba claro si la causa era `originalReleaseReason`, `closingReason` o la evidencia | En E-A `originalReleaseReason=null`; la causa es la evidencia E-A + `closingReason=deadline` | B37 |
| No había regla de autoridad temporal entre los dos relojes | §2.4: Inventory aporta evidencia; Orders decide `Expired` con su propio reloj en la transacción del terminal | B38 |
| El vector dorado no tenía valores literales ni namespace fijado | §4.5 con UUIDs, bytes, SHA-256, IDs y perturbaciones; §4.6.1 con `NAMESPACE_RESERVATION_LINE_V1` literal | B39 |
| R18 solo mencionaba alerta y runbook sin umbrales ni evidencias | §1.13: aviso a +5 min, crítico a +15 min, responsable, runbook y prohibiciones | B40 |

## 8.8 v9 → v10

| v9 | v10 | Motivo |
|---|---|---|
| `Cancelled + None` antes del deadline de Orders estaba permitido, pero no se demostraba que no pudiera aparecer un hold después | §1.4: teorema de no aparición tardía, protocolo de inserción primero, condiciones T1/T2 (hoy T1/T2/T4) y corolarios; §1.11: matriz de 11 escenarios | B41 |
| La guarda de `Expired` se describía como condición de la escritura, pero no se fijaba que debiera formar parte de la misma sentencia `UPDATE` en HTTP y worker | §2.4: guarda única en el mismo `UPDATE`, tabla HTTP/worker y regla de 0 filas; §1.9 refuerza la misma condición | B42 |
| El contrato HTTP mezclaba `status` del intento y `reservationState` sin enumerar sus combinaciones | §4.7: tabla de ejes, valores públicos, combinaciones válidas, `awaiting_payment + active` y prohibición de exponer campos internos | B43 |
| La precedencia de cancelación no tenía un caso explícito con `originalReleaseReason=incident` | §5.3: subsección de cancelación con incidencia, terminal `Cancelled + Released`, auditoría y métrica; prueba dedicada | B44 |
| El runbook de estancamiento no concretaba consulta, heartbeat, error persistente, lock prolongado, datos del operador, registro ni verificación | §1.13: consulta SQL, tabla de señales, datos, acciones, prohibiciones, registro y verificación posterior | B45 |
| La decisión sobre `stock_released` era una nota de una línea | §1.7: comparación de opciones, recomendación con condiciones y estado pendiente | B46 |
| Las opciones A/B del snapshot no tenían criterios de elección | §5.5: tabla comparativa, recomendación condicionada y prohibición de backfill | B47 |

## 8.9 v10 → v11

| v10 | v11 | Motivo |
|---|---|---|
| `ABSENT_STABLE` no fijaba si `t0` se capturaba antes o después del `FOR SHARE` | §1.4: `t0` antes, sentencias consecutivas y contraejemplo del intercalado; B48 | B48 |
| La comprobación de deadline no fijaba la semántica de `UTC_TIMESTAMP()` ni el riesgo de una comprobación dentro de la sentencia que espera locks | §2.3: `UTC_TIMESTAMP()` al inicio de sentencia, no de transacción; P en sentencia separada; guarda de `Expired` conservadora; `SYSDATE()` prohibido; T4 (la semántica conservadora de `Expired` se sustituye en v14 por `decision_time` post-lock) | B49 |
| `Cancelled + None` antes del deadline de Orders se presentaba sin distinguir la ruta normal del desfase de relojes; `Releasing` no tenía alcance temporal explícito | §1.4/§1.13: el caso temprano exige desfase/failover; sin máximo garantizado en `Releasing`; B50 | B50 |
| No había supuesto explícito de failover ni de reloj monótono para la evidencia de ausencia | §2.4: misma primaria, NTP slew, invalidación de evidencia, mitigaciones y R42; B50 | B50 |
| T1–T3 no cubrían una espera de lock que cruza `E` | §2.2: T4 con dos caminos (P y `Expired`), §6: dos pruebas, §10.2 y §11 actualizados | B49 |

## 8.10 v11 → v12

| v11 | v12 | Motivo |
|---|---|---|
| B46 era una comparación con recomendación pendiente y el contrato de `stock_released` quedaba sin decidir | §1.7: decisión aprobada, `reason` opcional en v1, obligatorio en eventos nuevos, valor `effectiveReleaseReason`, ausencia histórica = desconocido; cambios de dominio/mapper/contrato/consumidor/pruebas enumerados | B46 |
| B47 comparaba las opciones A/B y dejaba la elección al bloque 02 | §5.5: B47-B aprobada; el bloque 01 no habilita checkout real; el bloque 02 garantiza el snapshot completo en la creación inicial del intento (captura o copia según B47-B-1); prohibición de backfill; criterio de habilitación y punto de control; sin feature flag inventado; B47-B-1 pendiente por contradicción documental | B47-B |
| B50 se presentaba como supuesto exigido sin decisión explícita y los tests de failover/reloj figuraban como pruebas | §2.4: B50-A aprobada como riesgo residual operativo, sin fencing/generación/epoch; ocho supuestos; distinción failover antes/después de la evidencia y anomalía de reloj; R42; los tests pasan a drills operativos | B50-A |
| `stale` se definía con `updated_at`, `reservation_attempt_count` y un umbral absoluto; `warning`/`critical` se llamaban `stale_*` y dependían de la misma condición | §1.13: `stale` = ausencia de progreso entre muestras; `warning` = `reservation_deadline + 5 min`; `critical` = `+15 min`; independencia de `updated_at`/`stale`; `updated_at` solo por estado/evidencia; sin contadores nuevos; sin tabla de muestras; SQL como filtro de candidatos; NULLs y `reservation_deadline`/`expires_at` tratados por separado; deduplicación externa | B51 |
| T1–T4 eran una tabla de demostraciones sin procedimiento ejecutable | §2.2.1: especificación completa por prueba (entorno, actores, pasos, observaciones, assertions, fallo, plan B), marcada **NO EJECUTADA**; §6 distingue las pruebas no ejecutadas y los drills | T1–T4 |
| §10.3 mantenía B46/B47 como decisiones de otras áreas y §11 citaba tests de failover como proof | §10.2 recoge las decisiones aprobadas y sus pendientes; §11 actualiza I48/I49/I51/I54 y añade la semántica de alertas; la matriz de trazabilidad distingue pruebas, drills y bloques | Coherencia |

## 8.11 v12 → v13

| v12 | v13 | Motivo |
|---|---|---|
| B47-B-1 quedaba pendiente entre “el pedido captura” y “el intento captura”, con FR-16/FR-17 y la arquitectura en desacuerdo | §5.5: opción 1 aprobada — el pedido captura en creación y reemplazo; el intento copia sin leer `product_prices` ni repreciar y valida antes del `COMMIT`; se descartan las opciones 2/3/4; consecuencias, riesgos y punto de control del bloque 02 | B47-B-1 |
| FR-16 decía que el intento empezaba después de reservar y “snapshoteaba” precios, sin `cancelled` | FR-16: intento creado antes de Inventory en estado no pagable, copia del snapshot comercial, usable solo tras reserva atómica, terminal `cancelled` incluido | B47-B-1 |
| FR-17, AC-32, `architecture.md`, ADR 006, `guest-checkout-and-payments.md` y `domain-model.md` no distinguían captura de copia ni incluían `lineRevision`/total de línea | Terminología captura/copia, `lineRevision` y totales por línea en los ocho documentos; validación de igualdad y consistencia aritmética (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, moneda única); ADR 006 añade §2.1 con la propiedad del snapshot; se añade AC-40 | B47-B-1 |
| R46 describía la frontera sin resolver como riesgo y no existía riesgo de precio antiguo ni de pedidos legacy | R46 pasa a riesgo de negocio aceptado (precio antiguo encadenado); se añaden R49 (pedidos legacy) y R50 (divergencia de la copia); se añaden I60/I61 y las pruebas de captura/copia/validación | B47-B-1 |

## 8.12 v13 → v14

| v13 | v14 | Motivo |
|---|---|---|
| La guarda de `Expired` usaba `reservation_deadline <= UTC_TIMESTAMP()` dentro del `UPDATE`; si la sentencia empezaba antes de `E` y esperaba el lock, el valor de inicio de sentencia era anterior a `E` y afectaba 0 filas | §1.9 y §2.4: protocolo post-lock — `SELECT ... FOR UPDATE`, `SELECT UTC_TIMESTAMP(6)` en sentencia independiente tras el lock, y `UPDATE` con `reservation_deadline <= :decision_time` y las guardas de tuple/lease; el lock se mantiene hasta el `COMMIT` | B42 |
| B49 describía la guarda de `Expired` como conservadora por el inicio de sentencia y T4b esperaba 0 filas en el primer intento | §2.3: se distingue Inventory (P, sentencia posterior a los locks) de Orders (`decision_time` posterior al lock); la limitación de inicio de sentencia desaparece para `Expired`; T4b espera 1 fila en la primera transición posterior al lock | B49 |
| T4b solo cubría `AwaitingPayment + Pending` y no tenía controles de tuple obsoleto | §2.2.1: T4b cubre `AwaitingPayment + Pending` y `Releasing + ReleasePending`, exige espera observable, `decision_time >= E`, y añade controles negativos de status, lease, `reservation_state`, `closing_reason` y deadline no vencido; §6 añade `ExpiredGuardStaleTupleControlTest` y `ExpiredGuardNoPrematureTerminalTest` | T4b/B42 |
| R35/R43 no distinguían entre `SELECT` previo, `UTC_TIMESTAMP()` en el `UPDATE` y `decision_time` pre-lock | §9: R35/R43 actualizadas y se añaden R51 (implementación incorrecta del protocolo) y R52 (tuple obsoleto durante la espera) | B42/B49 |
| I44/I53 describían la guarda con `UTC_TIMESTAMP()` y la semántica conservadora | §11: I44 exige `:decision_time` post-lock y guardas de tuple/lease; I53 distingue P y `Expired`; se añaden I62 (lock mantenido hasta el `COMMIT`) e I63 (0 filas si el tuple ya no coincide); §11 y §12 actualizan la trazabilidad | B42/B49 |

## 8.13 v14 → v15

| v14 / v4.1 | v15 | Motivo |
|---|---|---|
| La reserva inicial `RESERVED` con líneas `ACTIVE` y deadline vencido no tenía flujo obligatorio cerrado | §1.2, §1.5, §4.2, §5.2: si `decision_time` post-lock `>= E`, nunca `Active`; `GetReservationRequest(R, expiresAt)` obligatorio con la misma `R`; si sigue activo, `Releasing + ReleasePending` + `Release` con la misma `R` sin reservas nuevas; si terminal, E-B completa; si desconocido, `UNKNOWN` recuperable por worker | Corrección v4.1 1 |
| `ALREADY_RELEASED` exigía o se describía con líneas `RELEASED`, y la validación no distinguía el origen real del cierre | §1.3, §4.3, §5.2–§5.3: compatibilidad estado/motivo (`expired` → `EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity` → `RELEASED`); la última operación solicitada no define el estado esperado; 11 puntos de validación E-B | Corrección v4.1 2 |
| `deadlineMismatch` no tenía definición única ni campos obligatorios; se decía que `Release` «no exige huella» y podía haber contradicción con el fingerprint/deadline | §1.3, §4.2–§4.3, §5.3: campos obligatorios en `RELEASED`/`ALREADY_RELEASED`/`HOLD_ACTIVE`/`NO_HOLD`; `F_R` inmutable calculada con parámetros originales; Orders valida `fingerprint == expectedFingerprint` y `storedExpiresAt == E`; `deadlineMismatch` independiente del fingerprint compara deadline enviado con `storedExpiresAt`; anomalía de caller con `storedExpiresAt == E`; combinaciones válidas/inválidas; `Get`/replay no devuelven `deadlineMismatch` | Corrección v4.1 3 |
| El replay literal se contradecía con «rerenderizado» y no cubría la carrera POST/retry ni la respuesta interrumpida | §1.8–§1.9, §4.7: replay literal inmutable; protocolo de primera respuesta canónica desde estado autoritativo con `UPDATE` condicional `WHERE response_status IS NULL AND response_body IS NULL`; perdedor relee y devuelve la persistida con replay; transición del intento independiente; worker nunca escribe idempotencia; `GET` solo lectura | Corrección v4.1 4/6 |
| B51 se presentaba como si el evaluador/consulta runtime y la infraestructura externa formaran parte de Block 01 | §1.13, §6, §10: delimitación semántica aprobada / pruebas test-side con muestras simuladas / evaluador-consulta runtime excluido / infraestructura externa fuera; F5 solo worker/recuperación; F6 invariantes runtime y, si se conservan, pruebas semánticas test-side; `NoB51RuntimeEvaluatorTest` | Corrección v4.1 5 |
| E-B con `decision_time < E` podía producir `Failed(incident)+Released` o terminal prematuro | §1.5, §4.3, §5.2–§5.3: regla 0/gate E-B sin terminal ni mutación; conserva información de reintento hasta `decision_time >= E`; nunca `Expired+Released` ni `Failed(incident)+Released` antes del deadline; protocolo uniforme de escritura terminal para `Expired`/`Failed`/`Cancelled` | Corrección v4.1 (opción A) |
| `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED` no tenía clasificación explícita | §1.3, §1.12, §4.3, §5.3: `Failed(incident) + Released` con `reason=incident` salvo `closingReason=cancelled` → `Cancelled + Released`; conserva `reservationState=Released`, `reservation_release_reason=expired` y auditoría; nunca `Expired` normal ni atribuye el cierre a `Release` | Precisión v4.1 aprobada |
| B47-B-1 se describía como implementación solo del bloque 02 y Block 01 sin captura de snapshot | §5.5, §6, §10: el plan de Block 01 incluye captura del snapshot del pedido y copia/validación del intento; no se expone checkout real ni rutas públicas; §8.2 (reemplazo de líneas) sigue propuesto/fuera de Block 01; B7 abierto | Precisión v4.1 aprobada |
| Los documentos de arquitectura, Task008 y ADR aún reflejaban v14/B51 operativo | §7: se alinean los cuatro documentos en la misma revisión documental, sin cambios de código/migraciones/esquema/pruebas ni ejecución de acciones prohibidas | Coherencia documental v15 |

---

# 9. Riesgos abiertos

| ID | Riesgo | Impacto | Mitigación |
|---|---|---|---|
| R1 | T1 no se cumple bajo READ COMMITTED (probable por la ausencia de gap locks) | La prueba de ausencia no es válida | **Detener la batería T1–T4a**, registrar conexiones/locks/comportamiento, revisar el diseño y presentar una estrategia alternativa sujeta a decisión expresa; no cambiar a `REPEATABLE READ` ni a `FOR UPDATE`/`FOR SHARE` automáticamente. No aprobar sin T1–T4a con la estrategia aprobada |
| R2 | Gap locks bajo REPEATABLE READ | Latencia y falsos timeouts | Solo aplica si una decisión expresa aprueba esa estrategia; aislamiento fijado y probado con la batería T1–T4a completa; ninguna adopción automática |
| R3 | Worker de recuperación no operativo (hoy solo `artisan serve`) | Intentos `Pending` sin resolver | Prerrequisito operativo; alerta si no corre |
| R4 | No existe `lineRevision` ni persistencia de coordinación | Snapshot inconsistente | Incluirlo en el plan del bloque |
| R5 | Columna generada única | Migración y compatibilidad | Aprobación explícita; estados enumerados en §5.6 |
| R6 | Conflicto de huella con intervención manual | Carga operativa | Runbook + alerta + métrica |
| R7 | Cambio del CHECK de `inventory_stock_reservations.status` | Migración y contrato | Aprobación explícita |
| R8 | `stock_released` sin `reason` en eventos históricos o productores nuevos que omitan el campo | Consumidores y auditoría | B46 aprobado: `reason` obligatorio en eventos nuevos, persistido antes de publicar; la ausencia histórica se trata como desconocido y no se infiere; prueba de payload y de consumidor |
| R9 | Sweep en productos calientes | Contención | Una petición por transacción; locks ascendentes |
| R10 | Retención de idempotencia | UX, no seguridad | 24 h; unicidad del intento como red |
| R11 | El deadline consume ventana de pago | Producto | Aceptar o separar TTL de reserva y de pago |
| R12 | Autorización de invitado (B7) abierta | Seguridad del endpoint | Fuera del bloque; resolver antes de exponerlo |
| R13 | Dependencia de reloj | Diferencias de instante | Solo reloj de base de datos, en UTC y con NTP; la autoridad por contexto se fija en §2.4; una desviación detectada se registra como incidencia |
| R14 | TLS/red del proveedor y captura (B3, B4) | No verificable aquí | Bloque 02 |
| R15 | Cancelación sin hold tarda hasta el deadline de Inventory en terminalizar | UX interna | Aceptado; el pedido ya está cancelado. Con `ABSENT_STABLE` solo puede terminalizar antes del deadline de Orders si los relojes discrepan (Inventory adelantado) o hay un salto/failover; con relojes sincronizados la escritura es posterior a `E` (B41/B50) |
| R16 | Una respuesta HTTP antigua podría reabrir un intento cancelado | Doble estado / pago indebido | Guardas por tuple + invalidación de lease; test obligatorio |
| R17 | `HOLD_CLOSED` con respuesta incompleta | Cierre con hold vivo | Validación de completitud; si falta una línea, `UNKNOWN` |
| R18 | Inventory indisponible de forma indefinida deja el intento `Pending` y bloquea el pedido | Pedido bloqueado | No se cierra sin evidencia; la semántica B51 (`warning`/`critical` por deadline y `stale` por muestras) rige con responsable y runbook de §1.13; el evaluador/consulta runtime y la infraestructura externa quedan fuera de Block 01; las alertas no relajan las guardas |
| R19 | `HOLD_ACTIVE` o `DEADLINE_PASSED` por desfase de reloj entre bases | Cierre retrasado o terminal prematuro | §2.4: el reloj de Orders decide `Expired`; si aún no llegó, se reintenta en `expiresAt`; nunca se interpreta como liberado |
| R20 | `Get`/`Release` de una petición inexistente dependen de que Orders envíe el `expiresAt` correcto | Falsa ausencia estable | Se lee del snapshot inmutable, nunca se recalcula; prueba dedicada |
| R21 | La liberación por integridad cierra un hold antes de su deadline almacenado | Auditoría y stock | `effectiveReleaseReason=integrity`, `deadlineMismatch=true`, incidencia; el `closingReason` de Orders no cambia |
| R22 | Un intento real creado antes del snapshot comercial no puede fijar su importe después | Inmutabilidad rota | B47-B/B47-B-1: el plan de Block 01 incluye captura del snapshot del pedido y copia/validación del intento; no se habilita checkout real ni rutas públicas; prohibición de backfill; punto de control de habilitación |
| R23 | Filas históricas cerradas sin `release_reason` persistido | Clasificación imposible o falsa | El motivo es obligatorio al cerrar; el legado sin motivo se trata como `UNKNOWN`/incidencia, nunca se infiere del estado |
| R24 | La causa del cierre se deduce del estado `released`/`expired` | Pérdida de trazabilidad | `release_reason` es una columna inmutable escrita en la misma transacción del cierre; el estado no la reconstruye |
| R25 | Un replay tardío intenta escribir `Active` sobre un hold ya cerrado | Stock vencido marcado como vigente | Clasificación §1.3 obligatoria; guarda por tuple; si el estado es mixto, `UNKNOWN` |
| R26 | El sweep y el cierre vuelven a adquirir el lock de la petición | Deadlock o doble procesamiento | `closeRequest` adquiere y delega; `closeLockedRequest` no reselecciona; prueba de una sola adquisición |
| R27 | Orders genera y Inventory recomputa `reservationId` con bytes distintos | Identidades divergentes y conflicto falso | Namespace y nombre canónicos §4.6.1; vector dorado y validación en Inventory |
| R28 | Un 409 histórico impide iniciar el checkout hasta usar otra clave | UX del cliente | Documentado; el cliente debe usar una clave nueva cuando el intento conflictivo terminó |
| R29 | El presentador expone un `reservation_blocker` interno o un valor nuevo de `blocker` | Contrato público inestable | Conjunto cerrado `null \| incident`, mapeo §4.7 y `BlockerPublicContractTest` |
| R30 | El `reason` terminal se deduce de `originalReleaseReason` y filtra un valor interno | Fuga de contrato y auditoría inconsistente | Mapeo §5.3 → §4.7; `originalReleaseReason` nunca se serializa; `TerminalReasonContractTest` |
| R31 | Un desfase de reloj retrasa `Expired` después de que Inventory ya venció el deadline | Intento `Pending` más tiempo del previsto | §2.4: reintento en `expiresAt` del reloj de Orders, métrica `clock_skew_detected` y alerta de §1.13 |
| R32 | La intervención manual terminaliza sin E-A/E-B o libera un hold no localizado | Estado inventado o stock liberado a ciegas | Runbook §1.13 con evidencias obligatorias y prohibiciones; `ManualRecoveryRequiresEvidenceTest` |
| R33 | Una implementación deriva el namespace o serializa distinto y el vector dorado no lo detecta | Huellas/IDs divergentes silenciosos | Valores literales en §4.5/§4.6.1; `FingerprintGoldenVectorTest` y `ReservationIdGoldenVectorTest` contra resultados fijos |
| R34 | Se escribe `Cancelled + None` y después aparece un hold válido para la misma identidad | Terminal falso y stock reservado | Demostración B41: inserción primero, comprobación de deadline tras locks, lectura bloqueante que las sondas SQL de T1/T2 acreditan experimentalmente y comprobación tras lock que la sonda de T4a acredita experimentalmente (no son pruebas de integración); `NoLateHoldAfterStableAbsenceTest`, `AbsenceClockCapturedBeforeReadTest` |
| R35 | La guarda de `Expired` se ejecuta en un `SELECT` previo, usa `UTC_TIMESTAMP()` directamente en el `UPDATE` o usa un `decision_time` capturado antes de esperar el lock | Terminal prematuro, o retraso sistemático cuando la espera cruza el deadline | Protocolo post-lock de §2.4: lock de fila, `decision_time` posterior en sentencia independiente, guarda `reservation_deadline <= :decision_time` en el mismo `UPDATE`; `ExpiredGuardSameStatementTest`, T4b (B42) |
| R36 | El contrato público confunde `status` con `reservationState` o expone campos internos | Cliente interpreta mal el estado; fuga de contrato | Tabla §4.7, valores cerrados, `StatusReservationStateContractTest` (B43) |
| R37 | `closingReason=cancelled` con `originalReleaseReason=incident` se convierte en `Failed` o pierde auditoría | Métricas y terminal incorrectos | Precedencia §5.3, conservar ambos valores, métrica y `CancelledWithIncidentReleaseReasonTest` (B44) |
| R38 | El worker está parado o Inventory falla de forma persistente y nadie lo distingue de un backoff | Intento bloqueado indefinidamente | Heartbeat, semántica `stale`/`warning`/`critical`, tabla de señales y runbook §1.13 (B45/B51); el evaluador/consulta runtime y la infraestructura externa de muestras/alertas no se implementan en Block 01 y quedan como requisito operativo posterior |
| R39 | El evento `stock_released` no distingue expiración y los consumidores la interpretan mal, o un evento histórico sin `reason` se interpreta como una causa concreta | Métricas/consumidores incorrectos | B46 aprobado: `reason=effectiveReleaseReason` obligatorio en eventos nuevos; ausencia histórica = desconocido; comparación y contrato §1.7 |
| R40 | Se habilitan intentos reales antes del snapshot comercial y se intenta rellenar después | Precio histórico perdido e inmutabilidad rota | B47-B/B47-B-1: checkout real y rutas públicas deshabilitados; el plan de Block 01 incluye captura del snapshot del pedido y copia/validación antes del `COMMIT`; prohibición de backfill |
| R41 | El reloj de Inventory retrocede después de una ausencia estable | La comprobación de deadline podría aceptar una petición posterior | NTP en modo slew, alerta de salto hacia atrás y tratamiento como incidencia; una ausencia estable no se usa si el reloj no es monotónico (B41/B50) |
| R42 | Failover de MySQL entre la lectura de ausencia y la escritura del terminal, con una primaria de reloj distinto; failover después de la evidencia o después del terminal | Evidencia de ausencia inválida y posible hold tardío; terminal prematuro o reconciliación manual | B50-A: riesgo residual aceptado sin fencing; supuestos §2.4; invalidación de evidencias pendientes, relectura en la primaria actual, `UNKNOWN` si no se verifica, monitorización, runbook y drills operativos |
| R43 | `UTC_TIMESTAMP()` se confunde con `SYSDATE()` o con el inicio de transacción, o la comprobación se incrusta en la sentencia que espera locks | Aceptación de una reserva vencida o terminal prematuro | §2.3: P usa una sentencia separada tras los locks; `Expired` usa `decision_time` post-lock; `SYSDATE()` prohibido; T4a/T4b y `ExpiredGuardSameStatementTest` (B49) |
| R44 | `stale` se calcula con una ventana/intervalo inadecuados o con `updated_at` que cambia por claims/lease/backoff | Falso positivo (alerta ruidosa) o falso negativo (intento bloqueado sin alerta) | Muestras externas, tupla de progreso, `stale_window`/`stale_min_samples` configurables y prueba de que claim/lease/backoff no tocan `updated_at`; sin muestras suficientes = `UNKNOWN` (B51) |
| R45 | `warning`/`critical` se emiten para intentos que progresan y generan fatiga operativa | Alertas ignoradas o escalado tardío | Son señales de deadline, no de estancamiento; deduplicación, inhibición de `warning` por `critical`, renotificación limitada y escalado definido; no se silencian indefinidamente (B51) |
| R46 | Precio antiguo aceptado: un pedido conserva su snapshot y los intentos encadenados lo reutilizan aunque `product_prices` haya cambiado | Cobro con un precio que ya no es el vigente, con impacto comercial y de atención al cliente | Riesgo de negocio **aceptado** en B47-B-1: el único refresco es un reemplazo explícito de líneas; no hay edad máxima ni revalidación automática en el MVP. Se documenta y se revisa si cambian las condiciones de negocio |
| R47 | Un productor nuevo omite `reason` aunque el esquema lo permita y la auditoría queda incompleta | Pérdida de causa en eventos nuevos | B46 lo exige en eventos nuevos; prueba de payload y revisión de mapper; el esquema opcional es solo compatibilidad histórica |
| R48 | Se confunden las sondas experimentales con aprobación del diseño o con pruebas de integración, o se toma la sonda experimental de T4b por su validación de aplicación | Terminal falso con hold tardío o terminal prematuro sin evidencia | Estado explícito: T1–T4a son sondas SQL ejecutadas (evidencia experimental del diseño, no integración de aplicación); T4b es una sonda experimental ejecutada (7/7 PASS, evidencia experimental, no integración de aplicación); la decisión 6 de §10.2 no se cierra hasta completar las pruebas de integración de T1–T4a y la validación de T4b mediante la implementación real; SQLite/mocks no sustituyen |
| R49 | Pedidos creados antes de la política de snapshot sin datos comerciales completos | Checkout imposible o, si se rellena, precio histórico falso | No son checkoutables y se rechazan antes de Inventory; prohibido el backfill con precios actuales; la política de recuperación (reemplazo explícito o pedido nuevo) queda pendiente para el bloque 02 |
| R50 | La copia del intento no coincide con el snapshot del pedido (total, moneda, líneas o `lineRevision`) o no cumple la aritmética (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`) | Cobro por un importe distinto del aceptado o auditoría incoherente | Validación de igualdad y consistencia aritmética antes del `COMMIT`; si falla, se aborta sin llamar a Inventory, se registra incidencia y no se repara con precios actuales |
| R51 | La implementación captura `decision_time` antes de esperar el lock, lo calcula en PHP o en otra conexión, o evalúa `reservation_deadline <= UTC_TIMESTAMP()` dentro del `UPDATE` | Reintroduce la semántica de inicio de sentencia o decide con un instante pre-lock; terminal prematuro o cierre innecesariamente retardado | §2.4: `decision_time` solo desde el `SELECT UTC_TIMESTAMP(6)` posterior al `SELECT ... FOR UPDATE` de la misma transacción; revisión de código y T4b; la prueba debe fallar si el valor se captura antes del lock (B42/B49) |
| R52 | El tuple cambia mientras la transición espera el lock (cancelación, rotación de lease, cambio de `reservation_state` o de `closing_reason`) y el `UPDATE` no vuelve a comprobarlo | Se escribe `Expired` sobre un intento ya cancelado o con otro propietario | El `SELECT ... FOR UPDATE` es lectura actual y el `UPDATE` repite todas las guardas de tuple/lease; 0 filas ⇒ no hay terminal; `ExpiredGuardStaleTupleControlTest` (T4b/B42); el protocolo uniforme se aplica también a `Failed`/`Cancelled` |
| R53 | Una reserva inicial llega con `decision_time >= E` o una E-B por `expired`/`deadline` se clasifica antes de `E` | Intento `Active` vencido, terminal prematuro o cierre inventado | §1.5/§4.3/§5.3: nunca `Active` en `>= E`; `Get` obligatorio con la misma `R` y sin nuevas reservas; regla 0 sin terminal ni mutación con `decision_time < E`; `LateInitialReservationMandatoryGetTest`, `EbpGateBeforeDeadlineTest` |
| R54 | `ALREADY_RELEASED`, `deadlineMismatch` o fingerprint se clasifican mal, se recalcula `F_R` con otro deadline o se convierte una anomalía de caller en `Expired`/cambio legítimo | Terminal incorrecto, auditoría falsa o cierre de hold no justificado | §1.3/§4.3/§5.3: `F_R` inmutable; `storedExpiresAt == E`; `deadlineMismatch` independiente; compatibilidad estado/motivo; caso `ALREADY_RELEASED + deadlineMismatch=true + expired + EXPIRED` con `Failed(incident)+Released`/cancelación y auditoría; `AlreadyReleasedDeadlineMismatchExpiredAuditTest`, `DeadlineMismatchCombinationsTest`, `OriginalFingerprintImmutableTest` |
| R55 | POST original y retry HTTP compiten, uno envía su resultado local alternativo o el worker escribe idempotencia | Respuesta histórica incoherente, segunda respuesta provisional o replay incorrecto | §1.8–§1.9: replay literal; primera respuesta canónica con `UPDATE` condicional atómico; perdedor relee y devuelve la persistida con `Idempotent-Replayed: true`; transición del intento independiente; worker nunca escribe idempotencia; `GET` solo lectura; `IdempotencyFirstResponseFromNullTest`, `IdempotencyPostRetryRaceTest`, `WorkerNeverWritesIdempotencyTest` |
| R56 | Se asume implementado en Block 01 el evaluador/consulta runtime B51 o su infraestructura externa, o se introduce un componente/tabla nuevos sin aprobación | Alcance ampliado y dependencia no aprobada | §1.13: semántica B51 aprobada; evaluador/consulta runtime e infraestructura externa fuera de Block 01; F5 solo worker/recuperación; F6 invariantes runtime y pruebas semánticas test-side; `NoB51RuntimeEvaluatorTest` |

---

# 10. Decisiones

## 10.1 Confirmadas en la revisión anterior

No se reabren; las precisiones de la v5 a la v15 no cambian su significado.

1. **Attempt-first** y corrección de FR-16: el intento y su snapshot de coordinación se crean antes de llamar a Inventory, bajo el lock de `orders` (G1). El plan de Block 01 incluye la captura del snapshot comercial del pedido y la copia/validación del intento sin repreciar (B47-B/B47-B-1, §5.5); la exposición pública y la habilitación del checkout real pertenecen al bloque 02 y a la resolución de B7.
2. **Identidad e idempotencia de Inventory**: `reservationRequestId`, huella canónica, IDs deterministas por línea y replay del outcome original.
3. **Semántica `None` / `Released`**: `None` = nunca hubo hold; `Released` = hubo hold y ya no existe.
4. **Deadline absoluto propiedad de Orders**: Inventory lo persiste y nunca lo recalcula.

## 10.2 Decisiones del bloque 01 y condiciones de cierre

### 10.2.1 Aprobadas en v12–v13 (implementación o ejecución pendiente)

| ID | Decisión | Estado |
|---|---|---|
| B46 | `reason` opcional en `inventory.stock_released` v1, obligatorio en eventos nuevos, valor `effectiveReleaseReason`; ausencia histórica = desconocido | **Aprobada**; no implementada; cambios enumerados en §1.7 |
| B47-B | El bloque 01 no habilita checkout real ni monta rutas públicas; el snapshot comercial completo se captura/copia/valida en la creación inicial del intento y se prohíbe el backfill | **Aprobada**; captura/copia/validación en el plan de Block 01; habilitación pública bloque 02 + B7 |
| B47-B-1 | El pedido captura el snapshot comercial al crearse y en cada reemplazo explícito de líneas; el intento copia líneas, precios, moneda, totales y `lineRevision` sin leer `product_prices` ni repreciar, validando la copia antes del `COMMIT` | **Aprobada** en v13; captura del pedido y copia/validación del intento en el plan de Block 01; reemplazo de líneas §8.2 propuesto y fuera de Block 01 |
| B50-A | Failover como riesgo residual operativo, sin fencing en el contrato/generación/epoch; supuestos §2.4 y R42 | **Aprobada**; no es una garantía técnica |
| B51 | `stale` (falta de progreso entre muestras), `warning` (`reservation_deadline + 5 min`) y `critical` (`+15 min`) separados e independientes | **Aprobada**; semántica normativa; evaluador/consulta runtime e infraestructura externa fuera de Block 01; plataforma de muestras/deduplicación pendiente como decisión operativa futura |

### 10.2.2 Diseño consolidado y condiciones de cierre

No se reabre lo ya consolidado; las precisiones de la v12, v13, v14 y v15 no cambian su significado. La lista incluye decisiones de diseño y condiciones que aún deben ejecutarse o implementarse; no todas están pendientes de aprobación.

5. **`Pending` como no-evidencia** y prohibición de cerrar por deadline.
6. **Prueba de ausencia** con `FOR SHARE`, el `expiresAt` del snapshot como parámetro y las demostraciones T1–T4a y T4b. Condición de aprobación: ejecutar la batería T1–T4a con `READ COMMITTED`; **si T1 falla, detener la batería T1–T4a, registrar resultado/conexiones/locks, revisar el diseño y presentar una propuesta explícita de estrategia alternativa; no adoptar `REPEATABLE READ` ni cambiar `FOR SHARE`/`FOR UPDATE` sin decisión expresa; si se aprueba, repetir íntegramente la batería T1–T4a con esa configuración definitiva; no considerar acreditada la ausencia hasta que termine satisfactoriamente con la estrategia aprobada**. T4b se ejecutó de forma independiente, no depende del aislamiento de la lectura de ausencia y conserva sus propios criterios de aceptación. No se acepta un `NOT_FOUND` sin concurrencia como evidencia. **Estado: T1–T4a = sondas SQL ejecutadas (evidencia experimental del diseño, no integración de aplicación); T4b = sonda experimental ejecutada, 7/7 PASS (evidencia experimental, no integración de aplicación)** (§2.2.1); la decisión no se cierra hasta completar las pruebas de integración de T1–T4a y la validación de T4b mediante la implementación real (rutas HTTP y worker).
7. **`ReleasePending → None`** cuando se acredita ausencia; `Released` solo con hold previo.
8. **`Releasing + Pending`** para cancelación con reserva desconocida; solo es válido con `closing_reason='cancelled'` (B28).
9. **Estado `Cancelled` del intento**, matriz `closingReason` de §1.11 y clasificación terminal por `originalReleaseReason` de §5.3: nunca `Expired` por el mero paso del reloj (B19).
10. **Conflicto de huella** como incidencia bloqueante; liberación por `reservationRequestId`, sin adopción.
11. **`ReleaseReservationBatch`** con `requestedReleaseReason`, `effectiveReleaseReason`, `originalReleaseReason` persistido, `expiresAt`, `NO_HOLD`, `HOLD_ACTIVE` y `absence=NOT_STABLE|STABLE`; cierre solo con evidencia. En v15 los campos obligatorios incluyen `reservationRequestId`, `fingerprint` (`F_R` original inmutable), `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch` booleano, motivos y reservas completas; `Get`/replay de `Reserve` no devuelven `deadlineMismatch`. Un replay devuelve el motivo original, nunca el solicitado (B18). La clasificación previa a escribir es la tabla de §1.3 (B23/B24) con compatibilidad estado/motivo (`expired` → `EXPIRED`; resto → `RELEASED`).
12. **Política de cierre por `effectiveReleaseReason`**: `expired`/`deadline` exigen `active AND expires_at <= DB now`; `cancelled`/`incident`/`explicit` cierran `active` sin deadline; `integrity` cierra `active` sin deadline solo con `deadlineMismatch`. Si el predicado no se cumple, `HOLD_ACTIVE` sin cierre. No se reescribe el `closingReason` de Orders (B11/B16/B20).
13. **Guardas de escritura por tuple** e invalidación del lease al cancelar (B12). La guarda terminal de `ReleasePending` exige `status='Releasing'` y estados de origen enumerados (B17). El cierre separa `closeRequest` de `closeLockedRequest`: una sola adquisición del lock por transacción (B26).
14. **Recuperación sin reserva nueva** en `Releasing` (B13).
15. **Orden de idempotencia**: clave antes de elegibilidad (B14).
16. **`HOLD_CLOSED` completo**: todas las líneas esperadas, todas terminales y `originalReleaseReason` persistido; si falta el motivo, `UNKNOWN` (precisión/B18).
17. **Frontera con pagos**: `ConfirmedHold`, `Succeeded` y cancelación confirmada fuera del bloque 01 (B15). `active → confirmed_hold` es una transacción local de Inventory, sin transacción distribuida ni atomicidad asumida con Orders/Payments (B21).
18. **Expiración atómica** con una sola adquisición del lock por petición (`FOR UPDATE SKIP LOCKED`); `closeLockedRequest` no vuelve a bloquear.
19. **Claim del worker** con `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE`, solo para leases vencidos o liberados; el lease inicial se persiste en la creación y lo conserva el proceso HTTP (B22). `Releasing + Pending` exige `closing_reason='cancelled'` (B28).
20. **`Idempotency-Key` obligatoria**, persistencia del `409`, respuesta persistida literal y retención 24 h. La respuesta persistida es inmutable y se replica literalmente (sin rerenderizar el intento actual); si `response_status`/`response_body` son `NULL` tras el commit del intento, se aplica el protocolo de primera respuesta canónica de §1.8/§1.9 con `UPDATE` condicional y, si pierde, se relee y devuelve la persistida con `Idempotent-Replayed: true`. El `409` persistido se replica literal **solo con la misma huella**; con huella distinta se devuelve `422 idempotency_key_reuse` (B27/B32). Cualquier proceso que complete la respuesta usa la canónica persistida; el worker nunca escribe idempotencia; `GET` es solo lectura.
21. **`expiresAt` con `>=`**, `DATETIME(6)` truncado a segundos y serialización `Z`.
22. **Ciclo de vida del lease** y `next_attempt_at` con reloj de BD; el lease inicial se escribe en la transacción de creación y no se reclama hasta que vence o se libera (B22).
23. **Snapshot comercial** (B47-B/B47-B-1): el bloque 01 no habilita checkout real ni monta rutas públicas, pero su plan incluye la captura del snapshot comercial del pedido y la copia/validación completa del intento en la creación inicial, antes del `COMMIT`, con líneas/producto, cantidad, precio unitario, moneda, totales y `lineRevision`; se prohíbe el backfill con precios vigentes. La habilitación pública queda para el bloque 02/B7.
24. **Columna generada única** para intento no terminal.
25. **Valores operativos**: TTL 15 min, lease 30 s, timeout 10 s, backoff 1/5/15/60/300 s, retención 24 h.
26. **Respuesta `202` + `GET`** mientras el intento está `Pending` o `Releasing`.
27. **Orden normativo de idempotencia** (B32/B35): formato → clave → huella → replay/`422` → elegibilidad → creación/409. La huella distinta produce `422` aunque la respuesta histórica fuera un `409`.
28. **Contrato público cerrado de `blocker`** (B33/B34): `null | incident`; `reservation_blocker` persiste el motivo interno (`fingerprint_conflict`, `unreachable`, `unknown_result`) y el presentador lo traduce.
29. **`reason` terminal público** (B36): `stock_rejected | expired | cancelled | incident`; `originalReleaseReason` y `closingReason` permanecen internos.
30. **`Expired` sin hold con reloj de Orders** (B37): `DEADLINE_PASSED` y `ABSENT_STABLE` solo terminalizan como `Expired` si el reloj de Orders ≥ `expiresAt`; en E-A la causa efectiva es la evidencia más `closingReason=deadline` y `originalReleaseReason` es `null`.
31. **Autoridad temporal entre bases** (B38): Inventory aporta la evidencia de reserva y ausencia; Orders decide y escribe `Expired` con su propio reloj en la transacción del terminal. Un desfase se registra como `clock_skew_detected` y se reintenta, sin inventar evidencia.
32. **Vector dorado literal** (B39): §4.5 fija entrada, bytes, SHA-256, `reservationId` y perturbaciones; §4.6.1 fija `NAMESPACE_RESERVATION_LINE_V1 = c85c4310-f81d-5050-9401-2e06125df7f9`. Las pruebas se validan contra esos valores, no solo entre contextos.
33. **Alertas de intento no terminal** (B51): `stale` = ausencia de progreso entre muestras sucesivas; `warning` = `reservation_deadline + 5 min`; `critical` = `reservation_deadline + 15 min`. `warning`/`critical` son independientes de `updated_at` y de `stale`; ninguno terminaliza, libera ni sustituye E-A/E-B. `updated_at` solo cambia por estado/evidencia; `reservation_attempt_count` conserva su semántica de llamadas reales y no se incrementa por claim; no se añaden contadores ni tabla de muestras. La comparación es externa; el SQL es filtro de candidatos. El contrato público no cambia. **B51 runtime:** la semántica está aprobada; el evaluador/consulta runtime y la infraestructura externa no forman parte de Block 01 (F5 solo worker/recuperación); solo se conservan pruebas de invariantes runtime y, si se mantienen, pruebas semánticas test-side con muestras simuladas; su incorporación futura requiere aprobación de alcance.
34. **Ausencia estable y cancelación temprana** (B41): `Cancelled + None` puede escribirse antes del deadline de Orders si Inventory acreditó `ABSENT_STABLE`; la prueba de no aparición tardía exige inserción de petición primero, comprobación de deadline tras los locks y lectura bloqueante sujeta a T1/T2/T4a, acreditadas experimentalmente por sondas SQL (no integración de aplicación). No se exige el reloj de Orders para `Cancelled`; sí para `Expired`. El caso temprano presupone desfase/failover; no es la ruta normal (B50).
35. **Guarda atómica de `Expired`** (B42): `reservation_deadline <= :decision_time` forma parte del mismo `UPDATE` que escribe el terminal, en HTTP y worker; `decision_time` se captura después de adquirir el lock de la fila del intento y antes del `UPDATE`, en la misma transacción, que se mantiene hasta el `COMMIT`. Una comprobación previa, un valor calculado antes del lock o `UTC_TIMESTAMP()` directamente en el `UPDATE` no sustituyen la guarda. Si afecta 0 filas, no hay terminal.
36. **Contrato `status`/`reservationState`** (B43): ejes separados; `awaiting_payment + active` es válido; `releasing + pending` solo por cancelación; no se exponen `reservation_blocker`, `originalReleaseReason` ni `closingReason`.
37. **Cancelación con incidencia** (B44): `closingReason=cancelled` prevalece sobre `originalReleaseReason=incident`; terminal `Cancelled + Released`, auditoría conservada y métrica, nunca `Failed(incident)`.
38. **Operativa de estancamiento** (B45): consulta, heartbeat, distinción worker/Inventory/lock/backoff, datos del operador, acciones permitidas/prohibidas, registro y verificación posterior. No se añade ningún atajo que omita E-A/E-B o las guardas.
39. **Orden de captura de `t0`** (B48): `t0` se captura antes del `FOR SHARE`, en sentencias consecutivas de la misma conexión; capturarlo después no acredita `ABSENT_STABLE`.
40. **Semántica de `UTC_TIMESTAMP()`** (B49): valor de inicio de sentencia, no de transacción; P comprueba en una sentencia posterior a los locks; `Expired` usa `decision_time` leído tras el lock de la fila, en una sentencia independiente, y el `UPDATE` compara contra ese parámetro; `SYSDATE()` prohibido; T4a/T4b.
41. **Reloj de pared y failover** (B50-A): se acepta el failover como riesgo residual operativo, sin fencing, generación de primaria, epoch ni clock ID. Supuestos de primaria única, promoción con la anterior fenced, replicación que preserva reservas, UTC/NTP con detección de anomalías, detección externa, invalidación de evidencias pendientes, relectura como mitigación y ausencia de detección automática desde Orders (§2.4). `Releasing` sin máximo garantizado; `Cancelled + None` temprano solo con desfase/failover.
42. **`reason` en `inventory.stock_released`** (B46): aprobado; campo opcional en v1, obligatorio en eventos nuevos, valor `effectiveReleaseReason`, persistido antes de construir/publicar; ausencia histórica = desconocido; sin evento de expiración separado (§1.7).
43. **Habilitación del checkout** (B47-B): el bloque 01 no habilita checkout real ni intentos pagables sin snapshot y no monta rutas públicas; su plan incluye la captura del snapshot del pedido y la copia/validación del intento (B47-B-1); no se inventa feature flag; el punto de control es la verificación de que no existe intento utilizable sin snapshot (§5.5).
44. **Frontera del snapshot resuelta** (B47-B-1, opción 1): Orders es el único punto de captura (creación del pedido y reemplazo explícito de líneas) y el intento es una copia derivada e inmutable, validada antes del `COMMIT`; un snapshot ausente o incoherente aborta antes de Inventory y no se repara con precios actuales. El precio antiguo encadenado se acepta como riesgo de negocio (R46) y los pedidos legacy sin snapshot quedan pendientes de política en el bloque 02 (R49). El reemplazo de líneas §8.2 sigue propuesto y fuera de Block 01.
45. **Plataforma de muestras y deduplicación:** pendiente elegir entre TSDB externa (recomendada), logs estructurados o tabla nueva (requiere aprobación); la tabla nueva no está aprobada y no se implementa en el bloque 01 (§1.13). El evaluador/consulta runtime también queda fuera de Block 01.
46. **Reserva inicial tardía:** una evidencia `RESERVED` con líneas `ACTIVE` solo puede escribir `Active` si la validación completa es correcta y el `decision_time` post-lock cumple `decision_time < expiresAt`. Si `decision_time >= expiresAt`, nunca se escribe `Active`; `GetReservationRequest(R, expiresAt)` es obligatorio con la misma `reservationRequestId`; si sigue activo, `Releasing + ReleasePending` + `Release` con la misma `R` y sin reservas nuevas; si terminal, validación E-B completa y §5.3; si inconcluyente, `UNKNOWN` recuperable por el worker con la misma `R`.
47. **Compatibilidad estado/motivo en E-B:** `originalReleaseReason=expired` exige líneas `EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity` exigen `RELEASED`. Una respuesta `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración; la última operación solicitada no define el estado esperado. La validación E-B aplica los 11 puntos de §1.3.
48. **`deadlineMismatch` y fingerprint:** `F_R` es inmutable y se calcula con los parámetros originales de `R`; Orders valida `response.fingerprint == expectedFingerprint` y `storedExpiresAt == E`, sin recalcular `F_R` con otro deadline. `deadlineMismatch` compara el `expiresAt` enviado en `Release` con `storedExpiresAt`, independientemente del fingerprint; con `storedExpiresAt == E`, `true` es anomalía de parámetros del caller, no un cambio legítimo del deadline; no reescribe `storedExpiresAt` ni `F_R`. Si `storedExpiresAt != E` es incoherencia de identidad/integridad → `UNKNOWN`/conflicto. `Get`/replay de `Reserve` no devuelven `deadlineMismatch`.
49. **`ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED`:** con `closingReason=cancelled` → `Cancelled + Released`; en otro caso → `Failed(incident) + Released` con `reason=incident`. Orders conserva `reservationState=Released` y `reservation_release_reason=expired`, registra auditoría/incidencia (campos de la anomalía, `ALREADY_RELEASED`, líneas `EXPIRED`) y nunca lo trata como `Expired` normal ni afirma que `Release` cerró el hold.
50. **Gate E-B y protocolo terminal uniforme:** con `decision_time < E`, E-B por `expired`/`deadline` no produce terminal ni mutación de estado/reserva; conserva información de reintento y se reevalúa cuando `decision_time >= E`; nunca `Expired + Released` ni `Failed(incident) + Released` antes del deadline. Todo camino terminal (`Expired`, `Failed`, `Cancelled`) usa row lock, `decision_time` post-lock independiente, guardas de tuple/lease y `UPDATE` condicional; 0 filas ⇒ relectura autoritativa y nunca reintento con el mismo token/lease (compatibilidad operativa con B42/T4b, sin reabrirlo).
51. **Respuesta canónica persistida:** cualquier proceso —POST original, retry HTTP o cualquier otro— que complete o envíe respuesta usa la fila de idempotencia: si `response_status`/`response_body` están persistidos, los devuelve literalmente con `Idempotent-Replayed: true`; si son `NULL`, construye la primera respuesta real desde el estado autoritativo y la persiste con `UPDATE` condicional atómico; si pierde (0 filas), relee y devuelve la persistida con replay, descartando su resultado local. La transición del intento es independiente de la persistencia de la respuesta; el worker nunca escribe idempotencia; `GET` solo lee el estado actual.
52. **Alcance Block 01 de B7 y rutas públicas:** B7/contrato de acceso seguro de invitado sigue abierto; Block 01 no monta `POST/GET /orders/{orderId}/checkout`, no añade tokens, feature flags ni rutas públicas de recuperación; las pruebas HTTP públicas quedan pendientes de B7.
53. **B51 runtime:** la semántica está aprobada; el evaluador/consulta runtime y la infraestructura externa no forman parte de Block 01; solo se conservan pruebas de invariantes runtime y pruebas semánticas simuladas test-side. F5 se limita a worker/recuperación y su incorporación futura exige aprobación de alcance.

## 10.3 Decisiones de otras áreas, no del bloque 01

- **`reason` en `inventory.stock_released`** (B46): aprobada y registrada en §10.2.1; su implementación pertenece a Inventory y no se ejecuta en esta revisión documental.
- **Precios del snapshot y captura comercial** (B47-B/B47-B-1): aprobadas y registradas en §10.2.1; el pedido captura y el intento copia sin repreciar. La captura del pedido y la copia/validación del intento forman parte del plan de Block 01; la habilitación pública, los pagos y la política de recuperación de pedidos legacy (R49) pertenecen al bloque 02; el reemplazo de líneas §8.2 sigue propuesto y fuera de Block 01.
- **Cancelación de pedidos confirmados y relación con `Succeeded`**: bloque 02.
- **Autorización de invitado**: Task008, antes de exponer `POST`/`GET` de checkout.

---

# 11. Anexo: invariantes

| ID | Invariante |
|---|---|
| I1 | Como máximo un intento no terminal por pedido. |
| I2 | El snapshot y el intento se escriben bajo el mismo lock de `orders` que el reemplazo de líneas. |
| I3 | Ninguna llamada a Inventory ocurre con locks de Orders tomados. |
| I4 | `expiresAt` se calcula una sola vez y no se recalcula ni se amplía. |
| I5 | Inventory no crea reservas cuando la comprobación tras los locks da `DB now >= expiresAt`; un hold que nace vencido por la carrera residual se expira por el sweep. |
| I6 | `reserved` es siempre la suma de reservas `active` y `confirmed_hold`. |
| I7 | Una identidad de petición tiene un único efecto de stock. |
| I8 | `Failed`, `Expired` y `Cancelled` solo se escriben con E-A o E-B. |
| I9 | `Active` exige respuesta completa, todas las líneas esperadas `ACTIVE`, `originalReleaseReason=null`, `decision_time` post-lock `< expiresAt`, fingerprint/deadline coherentes y guarda por tuple; ninguna otra combinación escribe `Active`. Si una reserva inicial con líneas `ACTIVE` llega con `decision_time >= expiresAt`, nunca se escribe `Active`. |
| I10 | `None` solo se escribe con E-A; `Released` solo con E-B. |
| I11 | Un worker sin lease no escribe estado. |
| I12 | La ausencia solo se concluye con `NOT_FOUND STABLE`: lectura bloqueante, sin timeout, `t0` capturado antes del `FOR SHARE` y `t0 >= expiresAt`. |
| I13 | El cierre de una petición se hace en una transacción, con **una sola** adquisición del lock de petición y locks de stock ascendentes; `closeRequest` adquiere y `closeLockedRequest` nunca vuelve a seleccionar. |
| I14 | El importe de un intento se deriva de su snapshot, nunca de precios actuales. |
| I15 | El cierre aplica exactamente: `expired`/`deadline` → `active AND expires_at <= DB now`; `cancelled`/`incident`/`explicit` → `active` sin deadline; `integrity` → `active` sin deadline y solo con `deadlineMismatch`; si no se cumple, `HOLD_ACTIVE` y sin cierre. |
| I16 | Ninguna escritura de resultado puede reabrir el checkout: exige el tuple completo `(status, reservation_state, closing_reason, lease_token)`. |
| I17 | En `Releasing`, la recuperación solo consulta; nunca emite una reserva nueva. |
| I18 | `HOLD_CLOSED` exige el conjunto completo de líneas esperadas en estado terminal y `originalReleaseReason` no nulo. |
| I19 | `ConfirmedHold` no se produce ni se cierra en el bloque 01. |
| I20 | `RELEASED`/`ALREADY_RELEASED` solo se devuelven con todas las líneas esperadas en estado persistido terminal compatible con `originalReleaseReason` (`EXPIRED` para `expired`; `RELEASED` para `deadline`/`cancelled`/`incident`/`explicit`/`integrity`); si queda alguna `active`, la respuesta es `HOLD_ACTIVE` o `UNKNOWN`. `ALREADY_RELEASED` no exige `RELEASED` si el cierre original fue el sweep de expiración; la última operación solicitada no define el estado esperado. |
| I21 | La estabilidad de una ausencia usa el `expiresAt` del snapshot, enviado en la llamada; Inventory no lo infiere si la petición no existe. Si existe y no coincide, se libera con `effectiveReleaseReason=integrity` y se marca incidencia. |
| I22 | El lease que autoriza la escritura del terminal no se limpia antes de esa escritura; si el proceso no va a escribirla, se limpia para permitir el claim. |
| I23 | `closingReason`, `requestedReleaseReason`, `effectiveReleaseReason` y `originalReleaseReason` son conceptos distintos: una discrepancia de deadline cambia la política aplicada a `integrity`, nunca el motivo de negocio del intento. |
| I24 | El terminal desde `ReleasePending` exige `status='Releasing'`; las únicas entradas a `ReleasePending` son `AwaitingPayment + Pending`, `AwaitingPayment + Active` con deadline vencido, `Releasing + Pending` (solo con `closing_reason='cancelled'`) y `Releasing + Active`. |
| I25 | Todo intento `Active` tiene `next_attempt_at=expiresAt`, de modo que el worker lo reclama al vencer el deadline y no queda esperando pago indefinidamente. |
| I26 | `originalReleaseReason` se escribe en la misma transacción local que cierra el hold y es inmutable; un replay lo devuelve tal cual y no lo recalcula. |
| I27 | La clasificación terminal usa `originalReleaseReason`, `closingReason` y la validez de `deadlineMismatch` en E-B, y la evidencia E-A más `closingReason` en E-A; el instante de recuperación no convierte `Failed(incident)` ni `Cancelled` en `Expired`, y `Expired` exige causa efectiva `expired`/`deadline` (E-B) o `DEADLINE_PASSED`/`ABSENT_STABLE` con `closingReason=deadline` (E-A), `deadlineMismatch=false` **y** reloj de Orders ≥ `expiresAt` en la transacción del terminal; con `decision_time < expiresAt` aplica la regla 0 sin terminal ni mutación. |
| I28 | `active → confirmed_hold` es una transición local de Inventory; no se asume atomicidad ni transacción distribuida con Orders/Payments (bloque 02). |
| I29 | `Releasing + Pending` solo existe con `closing_reason='cancelled'`; cualquier otra combinación es `UNKNOWN`/incidencia y no se terminaliza con la regla de cancelación. |
| I30 | El lease inicial se escribe en la transacción de creación y lo conserva el proceso HTTP; la recuperación solo reclama leases vencidos o liberados y nunca sustituye uno vigente. |
| I31 | Un hold con todas las líneas `ACTIVE` y `DB now >= expiresAt` conduce al cierre; una línea `ACTIVE` con el deadline vencido impide `Active`, y una mezcla de `ACTIVE` y terminales es `UNKNOWN`, nunca un cierre parcial. |
| I32 | `NOT_FOUND NOT_STABLE` exige lectura completada, fila ausente y `DB now < expiresAt`; timeout, `lock wait timeout` o error de transporte son `UNKNOWN`. |
| I33 | `reservationId` se deriva con UUIDv5, namespace fijo y nombre canónico `v1\|reservationRequestId\|productId`; ambos contextos usan la misma definición. |
| I34 | Un `409` persistido se replica literal aunque el intento conflictivo ya haya terminado; un `409` nuevo exige otro intento no terminal. |
| I35 | La resolución de idempotencia sigue el orden formato → clave → huella → replay/`422` → elegibilidad → creación/409; ninguna evaluación de elegibilidad precede a la comparación de huella. |
| I36 | Una clave con huella distinta devuelve `422 idempotency_key_reuse` incluso si su respuesta histórica era un `409`; la huella manda sobre el replay. |
| I37 | `reservation_blocker` es interno y persiste el motivo específico; el contrato HTTP solo expone `blocker ∈ {null, incident}` y nunca serializa el valor interno. |
| I38 | La respuesta `200` de un intento terminal incluye `reason ∈ {stock_rejected, expired, cancelled, incident}`; `originalReleaseReason` y `closingReason` no se exponen. |
| I39 | `Expired` sin hold exige que el reloj de Orders ≥ `expiresAt`; `DEADLINE_PASSED` o `ABSENT_STABLE` con el reloj de Orders anterior dejan el intento `Pending`/`ReleasePending` con reintento, nunca `Expired`. |
| I40 | El reloj de Inventory decide creación de reserva y estabilidad de ausencia; el reloj de Orders decide `Active` y el terminal `Expired`. Ningún contexto usa el reloj del otro para su propia decisión. |
| I41 | El vector dorado y el namespace UUIDv5 son literales de la especificación; una implementación debe reproducir exactamente los bytes, SHA-256 y `reservationId` publicados, no solo coincidir con el otro contexto. |
| I42 | Un intento estancado no se terminaliza sin E-A/E-B ni se libera un hold no localizado; la alerta y el runbook no relajan las guardas ni amplían el contrato público de `blocker`. |
| I43 | Tras `ABSENT_STABLE(R)` con `t_I >= expiresAt` no puede confirmarse un hold de `R`: toda creación inserta primero la petición, bloquea stock y comprueba el deadline después; la lectura bloqueante, acreditada experimentalmente por las sondas SQL de T1/T2, y la comprobación tras lock, acreditada experimentalmente por la sonda de T4a (ninguna es prueba de integración de aplicación), impiden que una inserción en vuelo se escape. `Cancelled + None` puede escribirse antes del deadline de Orders solo con desfase/failover; `Expired + None` exige `decision_time` de Orders posterior al lock. |
| I44 | La guarda `reservation_deadline <= :decision_time` forma parte del mismo `UPDATE` que escribe `Expired`, tanto en HTTP como en worker; `decision_time` se captura con `SELECT UTC_TIMESTAMP(6)` después de adquirir el lock de la fila del intento y antes del `UPDATE`, en la misma transacción. Una comprobación previa, un valor calculado antes del lock, `UTC_TIMESTAMP()` directamente en el `UPDATE` o una decisión en PHP no satisfacen la invariante. Si la guarda afecta 0 filas, no hay terminal. |
| I45 | `status` (intento) y `reservationState` (reserva) son ejes separados: `awaiting_payment + active` es válido; `awaiting_payment + none/released` y terminal + `pending/active/release_pending` son inválidos; el contrato no serializa `reservation_blocker`, `originalReleaseReason` ni `closingReason`. |
| I46 | Si `closingReason=cancelled` y `originalReleaseReason=incident`, el terminal es `Cancelled + Released`; se conservan ambos valores para auditoría y se emite la métrica, sin convertir el terminal en `Failed(incident)`. |
| I47 | El runbook de estancamiento solo lee, consulta Inventory y reprograma `next_attempt_at`; no escribe terminales, no libera holds no localizados, no altera `closingReason`/`expiresAt`/huella y no sustituye el claim normal. Toda intervención queda registrada y verificada. |
| I48 | El evento de liberación lleva `reason=effectiveReleaseReason` (B46): campo opcional en el esquema v1, obligatorio en eventos nuevos, persistido antes de construir/publicar; un replay no republica y no se publica un segundo evento de expiración para el mismo cierre. La ausencia en un evento histórico significa desconocido y no se infiere. |
| I49 | La copia comercial del intento es exacta al snapshot del pedido en su revisión: líneas, cantidades, precios unitarios, moneda, totales y `lineRevision` deben coincidir, y debe cumplirse la consistencia aritmética (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, moneda única); la copia se valida antes del `COMMIT`, no lee `product_prices` y es inmutable. Si falta o no cuadra, no se crea un intento pagable ni se llama a Inventory (B47-B-1). |
| I50 | Todo camino de creación de reservas usa el protocolo P de §1.4; una reserva sin fila de petición o una reactivación manual de líneas invalida la prueba de ausencia y es una violación de invariante. |
| I51 | La prueba de ausencia estable presupone el supuesto operativo B50-A: reloj de Inventory no decreciente y misma primaria. Un salto hacia atrás o un failover detectado invalida la evidencia pendiente y se trata como incidencia, no como terminal; la invalidación es operativa y no automática desde Orders. |
| I52 | `ABSENT_STABLE` captura `t0` antes del `FOR SHARE`, en sentencias consecutivas de la misma conexión; capturarlo después del `FOR SHARE` no acredita ausencia. |
| I53 | `UTC_TIMESTAMP()` se evalúa al inicio de la sentencia, no al inicio de la transacción; P comprueba después de los locks en una sentencia separada; `Expired` lee `decision_time` después de adquirir el lock de la fila y lo aplica en el `UPDATE`, de modo que la sentencia que espera no decide el deadline. `SYSDATE()` no se usa para deadlines. |
| I54 | La evidencia de ausencia presupone la misma primaria y un reloj no decreciente; un salto hacia atrás o un failover detectado se trata como incidencia, no como terminal, y `Releasing` no tiene un máximo garantizado. B50-A acepta este riesgo residual; no hay fencing en el contrato ni detección automática. |
| I55 | `stale`, `warning` y `critical` son señales distintas: `stale` exige falta de progreso entre muestras sucesivas; `warning`/`critical` se anclan a `reservation_deadline + 5/15 min` y son independientes de `updated_at` y de `stale`. Ninguna terminaliza, libera un hold ni sustituye E-A/E-B. La semántica está aprobada; el evaluador/consulta runtime y la infraestructura externa de muestras/deduplicación/alertas no forman parte de Block 01; las pruebas con muestras simuladas son semántica test-side, no componente runtime. |
| I56 | `updated_at` solo cambia por estado, evidencia, bloqueo, `closing_reason` o resultado de una llamada real a Inventory; no cambia por claim, lease, backoff ni reprogramación. `reservation_attempt_count` conserva su semántica de llamadas reales y no se incrementa por claim; no se añaden contadores nuevos. |
| I57 | El bloque 01 no habilita checkout real ni crea intentos pagables sin snapshot comercial; su plan incluye la captura del snapshot del pedido y la copia/validación del intento (líneas/producto, cantidad, precio unitario, moneda, totales y `lineRevision`) en la creación inicial, sin repreciar y sin backfill. La habilitación pública y de checkout real queda para el bloque 02/B7 y exige completar y verificar ese punto de control. |
| I58 | Un evento `inventory.stock_released` histórico sin `reason` se consume como causa desconocida; no se interpreta como expiración, liberación explícita ni error. Un evento nuevo sin `reason` es una violación de B46. |
| I59 | `reservation_deadline` (Orders) y `expires_at` (Inventory) son deadlines de contextos distintos; su igualdad es un invariante de creación, pero la monitorización no la asume. Las alertas temporales usan `reservation_deadline`; un `NULL` en un intento no terminal es una anomalía de integridad y no se sustituye por `created_at`. |
| I60 | Orders es el único contexto que lee `product_prices`; la captura comercial ocurre solo en la creación del pedido y en cada reemplazo explícito de líneas, y produce una revisión completa con nuevo `lineRevision`. Ningún camino de checkout ni de pago escribe un snapshot comercial desde precios actuales (B47-B-1). |
| I61 | Un pedido sin snapshot comercial completo no es checkoutable y se rechaza antes de llamar a Inventory; no se rellena con precios actuales. Su recuperación —reemplazo explícito de líneas o pedido nuevo— queda pendiente de política en el bloque 02 (R49). |
| I62 | La transición a `Expired` adquiere el lock exclusivo de la fila del intento antes de leer `decision_time` y lo mantiene hasta el `COMMIT`; la lectura del reloj, el `UPDATE` condicional y el commit pertenecen a la misma transacción y a la misma primaria de Orders. Ningún otro proceso puede cambiar el tuple entre la lectura y la escritura. |
| I63 | Si al adquirir el lock el intento ya no cumple `status`, `reservation_state`, `closing_reason` o `lease_token`, o si `decision_time < reservation_deadline`, el `UPDATE` afecta 0 filas y no se escribe `Expired`; el estado autoritativo se relee y no se repite la escritura con el mismo token. El protocolo uniforme de escritura terminal extiende row lock, `decision_time` post-lock independiente, guardas de tuple/lease y `UPDATE` condicional a todos los caminos terminales (`Expired`, `Failed`, `Cancelled`), sin reabrir B42/T4b. |
| I64 | Si llega una reserva inicial `RESERVED` con líneas `ACTIVE` y el `decision_time` post-lock de Orders es `>= expiresAt`, nunca se escribe `Active`. Orders consulta obligatoriamente `GetReservationRequest(R, expiresAt)` con la misma `reservationRequestId`; si todas las líneas esperadas siguen `ACTIVE`, pasa a `Releasing + ReleasePending` con `closingReason=deadline` y ejecuta `ReleaseReservationBatch` con la misma `R`, sin crear reservas nuevas ni identidad nueva; si el estado autoritativo es terminal aplica la validación E-B completa y §5.3; si es incompleto o desconocido permanece no terminal en `UNKNOWN` y lo recupera el worker con la misma `R`. |
| I65 | Toda evidencia candidata a E-B supera los 11 puntos de §1.3: identidad, fingerprint esperado, deadline, `outcome=RESERVED`, `failures=[]`, completitud, contenido de línea, estado persistido terminal, motivo original presente, compatibilidad estado/motivo y coherencia operación-resultado. Cualquier campo ausente, mezcla, motivo nulo o estado incompatible produce `UNKNOWN`/incidencia sin terminal ni mutación. |
| I66 | El fingerprint `F_R` es inmutable y se calcula con los parámetros originales de `R`; Orders calcula `expectedFingerprint` una sola vez y valida `response.fingerprint == expectedFingerprint` y `response.storedExpiresAt == E`, sin recalcular `F_R` con otro deadline. `deadlineMismatch` es independiente del fingerprint y compara el `expiresAt` enviado en `Release` con `storedExpiresAt`; con `storedExpiresAt == E`, `true` es anomalía de parámetros del caller, no un cambio legítimo, y no reescribe `storedExpiresAt` ni `F_R`; si `storedExpiresAt != E` es incoherencia de identidad/integridad → `UNKNOWN`/conflicto. Las combinaciones inválidas de §1.3/§4.3 producen `UNKNOWN`/incidencia sin terminal; `Get`/replay de `Reserve` no devuelven `deadlineMismatch`. |
| I67 | Con `decision_time < E`, una E-B válida por `expired`/`deadline` no escribe terminal ni muta estado ni reserva; conserva estado no terminal e información de reintento y se reevalúa cuando `decision_time >= E`. Nunca se produce `Expired + Released` ni `Failed(incident) + Released` antes del deadline; la regla 0 se aplica antes de cualquier clasificación terminal, incluido el caso `ALREADY_RELEASED + deadlineMismatch=true + expired + EXPIRED`. |
| I68 | Toda respuesta HTTP de idempotencia se rige por la respuesta canónica persistida: si `response_status`/`response_body` existen, se replican literalmente con `Idempotent-Replayed: true`; si son `NULL`, se construye la primera respuesta real desde el estado autoritativo y se persiste con `UPDATE` condicional atómico `WHERE response_status IS NULL AND response_body IS NULL`; si afecta 1 fila se envía sin replay, si afecta 0 filas se relee y se devuelve exactamente la persistida con replay, descartando el resultado local. La transición del intento es independiente de la persistencia de la respuesta; el worker nunca escribe idempotencia; `GET` solo lee el estado actual y no modifica idempotencia. |
| I69 | `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + líneas EXPIRED` con `storedExpiresAt == E` se clasifica como `Cancelled + Released` si `closingReason=cancelled` (precedencia B44) y como `Failed(incident) + Released` con `reason=incident` en otro caso; Orders conserva `reservationState=Released` y `reservation_release_reason=expired`, registra auditoría/incidencia (`deadlineMismatch`, `storedExpiresAt`, deadline enviado, motivos original/efectivo, `ALREADY_RELEASED`, líneas `EXPIRED`) y nunca lo trata como `Expired` normal ni afirma que `Release` cerró el hold. |
| I70 | Block 01 no monta rutas públicas de checkout (`POST/GET /orders/{orderId}/checkout`), no añade tokens, feature flags ni rutas públicas de recuperación; B7/contrato de acceso seguro de invitado sigue abierto y bloquea la exposición pública y las pruebas HTTP de ruta completa. |

### Matriz de trazabilidad invariante → regla → prueba

La regla remite a la sección normativa; la prueba, al nombre de §6. Cuando la invariante pertenece al bloque 02 o queda fuera de Block 01, se indica y no se implementa en Block 01; las pruebas semánticas B51 con muestras simuladas son test-side y no crean componente runtime.

| Invariante | Regla | Prueba |
|---|---|---|
| I1 | §1.2, §5.6 | `CheckoutStartConcurrencyTest`, `ActiveAttemptConstraintTest` |
| I2 | §1.2, §5.6 | `CheckoutStartVsLineReplacementTest` |
| I3 | §1.2 (P2) | `CheckoutStartHappyPathTest` |
| I4 | §2.1 | `DeadlineBoundaryTest`, `AbsenceUsesSnapshotDeadlineTest` |
| I5 | §2.3 | `DeadlineCheckUnderLockWaitTest`, `ReservationExpiryVsReservationConcurrencyTest` |
| I6 | §1.7 | `ReservationCounterInvariantTest` |
| I7 | §4.1 | `ReservationRequestReplayTest`, `ReservationFingerprintConflictTest` |
| I8 | §1.3 | `TerminalReasonContractTest`, `ClosedHoldWithoutReasonTest` |
| I9 | §1.3, §1.5 | `ReplayNeverPromotesClosedHoldTest`, `NoActiveAfterDeadlineTest`, `LateInitialReservationMandatoryGetTest` |
| I10 | §1.3 | `ReleaseNotFoundStableTest`, `AlreadyReleasedBeforeDeadlineTest`, `EbpGateBeforeDeadlineTest` |
| I11 | §1.9 | `HttpVsWorkerLeaseTest`, `RecoveryLeaseTest` |
| I12 | §2.2 | `AbsenceProofUncommittedInsertTest` (T1, sonda SQL ejecutada; no integración), `AbsenceBeforeDeadlineIsNotStableTest` |
| I13 | §1.7 | `ExpirySingleLockStrategyTest` |
| I14 | §5.5 | `OrderCapturesCommercialSnapshotTest`, `AttemptCopiesOrderSnapshotTest` (captura/copia en plan Block 01; reemplazo de líneas fuera de Block 01) |
| I15 | §1.7 | `ClosePredicateByReasonTest` |
| I16 | §1.9 | `StaleHttpResponseAfterCancellationTest`, `ReleasePendingGuardTupleTest` |
| I17 | §1.12 | `RecoveryDoesNotReserveAfterCancellationTest` |
| I18 | §1.3 | `HoldClosedCompletenessTest` |
| I19 | §5.7 | `ConfirmedHoldBoundaryTest` |
| I20 | §4.3 | `HoldClosedCompletenessTest`, `ReleaseNotFoundWithHoldTest` |
| I21 | §4.2, §4.3 | `AbsenceUsesSnapshotDeadlineTest`, `DeadlineMismatchIntegrityTest` |
| I22 | §1.9 | `LeaseLifecycleTest` |
| I23 | §1.7 | `DeadlineMismatchIntegrityTest`, `ReleaseReasonReplayPrecedenceTest` |
| I24 | §1.9 | `ReleasePendingGuardTupleTest` |
| I25 | §1.9 | `ActiveAttemptExpiresAtDeadlineTest` |
| I26 | §1.7 | `ReleaseReasonReplayPrecedenceTest` |
| I27 | §5.3 | `TerminalClassificationByOriginalReasonTest`, `CancelledWithIncidentReleaseReasonTest` |
| I28 | §5.7 | — (bloque 02; frontera cubierta por `ConfirmedHoldBoundaryTest`) |
| I29 | §1.11 | `ReleasingPendingOnlyCancelledTest` |
| I30 | §1.9 | `InitialLeaseOwnershipTest` |
| I31 | §1.3 | `AllActiveAfterDeadlineClosesTest`, `MixedActiveTerminalIsUnknownTest` |
| I32 | §4.2 | `ReleaseNotFoundNotStableTest`, `GetTimeoutIsUnknownTest` |
| I33 | §4.6.1 | `ReservationIdGoldenVectorTest`, `ReservationIdMismatchRejectedTest` |
| I34 | §1.8 | `Idempotency409ReplayAfterConflictTest` |
| I35 | §1.8 | `IdempotencyResolutionOrderTest` |
| I36 | §1.8 | `IdempotencyHistorical409DifferentFingerprintTest` |
| I37 | §4.7 | `BlockerPublicContractTest` |
| I38 | §4.7 | `TerminalReasonContractTest` |
| I39 | §5.3 | `DeadlinePassedBeforeOrdersDeadlineTest`, `AbsentStableBeforeOrdersDeadlineTest`, `ClockSkewTerminalAuthorityTest` |
| I40 | §2.4 | `ClockSkewTerminalAuthorityTest`, `ExpiredGuardUsesOrdersClockTest` |
| I41 | §4.5, §4.6.1 | `FingerprintGoldenVectorTest`, `ReservationIdGoldenVectorTest` |
| I42 | §1.13 | `ManualRecoveryRequiresEvidenceTest`, `DeadlineCriticalRunbookTest` |
| I43 | §1.4, §1.11 | `NoLateHoldAfterStableAbsenceTest`, `CancelledNoneBeforeOrdersDeadlineTest`, `StableAbsenceWaitsForInflightInsertTest`, `AbsenceClockCapturedBeforeReadTest`, `DeadlineCheckLockWaitCrossesDeadlineTest` (T4a, sonda SQL ejecutada; no integración) |
| I44 | §2.4 | `ExpiredGuardSameStatementTest`, `ExpiredGuardStaleTupleControlTest`, `ExpiredGuardNoPrematureTerminalTest` |
| I45 | §4.7 | `StatusReservationStateContractTest` |
| I46 | §5.3 | `CancelledWithIncidentReleaseReasonTest` |
| I47 | §1.13 | `RecoveryWorkerHeartbeatTest`, `StaleCandidateQueryDistinguishesBackoffTest`, `ManualInterventionAuditTest` |
| I48 | §1.7 | `ReleaseEventReasonContractTest`, `HistoricalReleaseEventWithoutReasonTest` |
| I49 | §5.5 | `AttemptCopiesOrderSnapshotTest`, `AttemptSnapshotValidationAbortsBeforeInventoryTest`, `PriceChangeDoesNotAffectAttemptSnapshotTest` |
| I50 | §1.4 | `AbsenceProofUncommittedInsertTest` (T1, sonda SQL ejecutada; no integración), `RequestRowInsertedBeforeStockLocksTest` |
| I51 | §1.4, §2.4 | Drill operativo `ClockStepBackInvalidatesAbsenceTest`, drill `FailoverInvalidatesAbsenceEvidenceTest` (no son pruebas técnicas) |
| I52 | §1.4, §2.2 | `AbsenceClockCapturedBeforeReadTest`, `StableAbsenceWaitsForInflightInsertTest` |
| I53 | §2.3, §2.4 | `DeadlineCheckLockWaitCrossesDeadlineTest` (T4a, sonda SQL ejecutada; no integración), `ExpiredGuardLockWaitCrossesDeadlineTest` (T4b, sonda experimental ejecutada; integración pendiente), `ExpiredGuardSameStatementTest`, `ExpiredGuardNoPrematureTerminalTest` |
| I54 | §2.4, §1.13 | Drill operativo `ClockStepBackInvalidatesAbsenceTest`, drill `FailoverInvalidatesAbsenceEvidenceTest` (no son pruebas técnicas) |
| I55 | §1.13 | `DeadlineWarningTest`, `DeadlineCriticalRunbookTest`, `DeadlineWarningIgnoresUpdatedAtTest`, `StaleRequiresSuccessiveSamplesTest`, `StaleIndependentFromDeadlineTest` |
| I56 | §1.13 | `UpdatedAtNotTouchedByClaimTest`, `AttemptCountNotIncrementedByClaimTest`, `StaleResetsOnProgressTest` |
| I57 | §5.5 | `CheckoutDisabledWithoutCommercialSnapshotTest`, `AttemptSnapshotValidationAbortsBeforeInventoryTest`, `MissingCommercialSnapshotBlocksCheckoutTest`, `NoPublicCheckoutRoutesTest` (HTTP público pendiente de B7/bloque 02) |
| I58 | §1.7 | `ReleaseEventReasonContractTest`, `HistoricalReleaseEventWithoutReasonTest` |
| I59 | §1.13 | `NullReservationDeadlineIntegrityTest`, `DeadlineWarningTest`, `StaleIndependentFromDeadlineTest` |
| I60 | §5.5 | `OrderCapturesCommercialSnapshotTest`, `AttemptCopiesOrderSnapshotTest`, `LineReplacementRefreshesOrderSnapshotTest`, `StalePriceAcrossAttemptsAcceptedTest` |
| I61 | §5.5 | `MissingCommercialSnapshotBlocksCheckoutTest`, `AttemptSnapshotValidationAbortsBeforeInventoryTest` |
| I62 | §2.4 | `ExpiredGuardLockWaitCrossesDeadlineTest` (T4b, sonda experimental ejecutada; integración pendiente), `ExpiredGuardSameStatementTest` |
| I63 | §1.9, §2.4, §5.3 | `ExpiredGuardStaleTupleControlTest`, `ExpiredGuardNoPrematureTerminalTest`, `ReleasePendingGuardTupleTest` |
| I64 | §1.5, §4.2, §5.2 | `LateInitialReservationMandatoryGetTest`, `ReservationExpiryBeforeOrdersRecordsTest`, `NoActiveAfterDeadlineTest` |
| I65 | §1.3, §4.3 | `HoldClosedCompletenessTest`, `ClosedHoldWithoutReasonTest`, `AlreadyReleasedExpiredLinesCompatibleTest` |
| I66 | §1.3, §4.2, §4.3 | `OriginalFingerprintImmutableTest`, `DeadlineMismatchCombinationsTest`, `AlreadyReleasedDeadlineMismatchExpiredAuditTest` |
| I67 | §5.3, §4.3 | `EbpGateBeforeDeadlineTest`, `AlreadyReleasedBeforeDeadlineTest`, `DeadlineMismatchCombinationsTest` |
| I68 | §1.8, §1.9, §4.7 | `IdempotencyFirstResponseFromNullTest`, `IdempotencyPostRetryRaceTest`, `WorkerNeverWritesIdempotencyTest` |
| I69 | §1.3, §1.12, §4.3, §5.3 | `AlreadyReleasedDeadlineMismatchExpiredAuditTest`, `DeadlineMismatchCombinationsTest` |
| I70 | §4.7, §5.5 | `NoPublicCheckoutRoutesTest`, `NoB51RuntimeEvaluatorTest` |

### Matriz de trazabilidad requisito → diseño → contrato/invariante → prueba → aceptación

Las pruebas T1–T4 y los drills no se consideran evidencia de aprobación: T1–T4a son sondas SQL ejecutadas (evidencia experimental del diseño, no integración de aplicación), T4b **EJECUTADA (evidencia experimental)** y los drills son operativos. Las aceptaciones marcadas «nueva» corresponden a Task008 §11 y todavía requieren aprobación; las existentes se citan por su identificador.

| Requisito / decisión | Diseño | Contrato o invariante | Prueba | Aceptación |
|---|---|---|---|---|
| FR-16, AC-32: un solo intento activo, attempt-first | §1.2, §5.6 | `CheckoutAttempt`, unicidad de intento no terminal, I1–I3 | `CheckoutStartConcurrencyTest`, `ActiveAttemptConstraintTest`, `CheckoutStartHappyPathTest`, `EligibilityBlocksPendingTest` | AC-32 |
| FR-16, AC-33: identidad y replay de la petición de reserva | §1.8, §4.1, §4.5 | `reserveStockBatch`, huella canónica, UUIDv5, I7/I33 | `ReservationRequestReplayTest`, `ReservationFingerprintConflictTest`, `FingerprintGoldenVectorTest`, `ReservationIdGoldenVectorTest` | AC-33 |
| FR-16, FR-20, AC-35: deadline absoluto y expiración atómica | §1.7, §2.1–§2.4 | `reservation_deadline`, guarda de `Expired` con `decision_time`, I4/I5/I39/I44/I62/I63 | T1–T4a (sondas SQL ejecutadas; no integración), T4b (**EJECUTADA**, evidencia experimental), `DeadlineBoundaryTest`, `ExpiredGuardSameStatementTest`, `ExpiredGuardLockWaitCrossesDeadlineTest`, `ExpiredGuardStaleTupleControlTest`, `ReservationExpiryVsReservationConcurrencyTest` | AC-35 |
| FR-16, B41/B50: ausencia estable y no aparición tardía | §1.4, §1.11, §2.4 | `ABSENT_STABLE`, `absence`, `Cancelled + None`, I8/I10/I43/I52/I54 | `NoLateHoldAfterStableAbsenceTest`, `StableAbsenceWaitsForInflightInsertTest`, `AbsenceClockCapturedBeforeReadTest`; drills B50 | AC-35 (caso negativo) y nueva «ausencia estable» |
| FR-17, AC-32, AC-40, B47-B/B47-B-1: snapshot comercial inmutable | §5.5 | captura en pedido, copia del intento, `lineRevision`, prohibición de backfill, I14/I49/I57/I60/I61 | `OrderCapturesCommercialSnapshotTest`, `AttemptCopiesOrderSnapshotTest`, `AttemptSnapshotValidationAbortsBeforeInventoryTest`, `PriceChangeDoesNotAffectAttemptSnapshotTest`, `LineReplacementRefreshesOrderSnapshotTest`, `StalePriceAcrossAttemptsAcceptedTest` (captura/copia en plan Block 01; habilitación de checkout en bloque 02) | AC-32, AC-40 y nueva «checkout deshabilitado hasta el snapshot» |
| FR-16, AC-39: reemplazo de líneas frente a checkout | §1.2 (G1) | lock de `orders`, snapshot coherente, I2 | `CheckoutStartVsLineReplacementTest` | AC-39 (contrato propuesto §8.2, fuera de Block 01) |
| B46: motivo de liberación | §1.7 | `inventory.stock_released.reason`, I48/I58 | `ReleaseEventReasonContractTest`, `HistoricalReleaseEventWithoutReasonTest` | nueva «reason en stock_released» |
| B51, R18: intentos no terminales | §1.13 | `stale`, `warning`, `critical`, I55/I56/I59; evaluador/consulta runtime e infraestructura externa fuera de Block 01 | Pruebas semánticas test-side `DeadlineWarningTest`, `DeadlineCriticalRunbookTest`, `StaleRequiresSuccessiveSamplesTest`; invariantes runtime `UpdatedAtNotTouchedByClaimTest`, `AttemptCountNotIncrementedByClaimTest`, `NoAlertPathTerminalizesOrReleasesTest`; `NoB51RuntimeEvaluatorTest` | nueva «alertas sin terminalizar» (semántica; runtime fuera de Block 01) |
| V15/v4.1: reserva inicial tardía, `ALREADY_RELEASED` y `deadlineMismatch`, respuesta canónica, gate E-B | §1.3, §1.5, §1.8–§1.9, §4.2–§4.3, §5.3 | `Get` obligatorio con misma `R`; compatibilidad estado/motivo; `F_R` inmutable; `deadlineMismatch`; primera respuesta canónica y replay literal; regla 0 sin terminal antes de `E`; I64–I70 | `LateInitialReservationMandatoryGetTest`, `AlreadyReleasedExpiredLinesCompatibleTest`, `DeadlineMismatchCombinationsTest`, `OriginalFingerprintImmutableTest`, `IdempotencyFirstResponseFromNullTest`, `IdempotencyPostRetryRaceTest`, `WorkerNeverWritesIdempotencyTest`, `EbpGateBeforeDeadlineTest`, `AlreadyReleasedDeadlineMismatchExpiredAuditTest`, `NoPublicCheckoutRoutesTest` | AC-32, AC-33, AC-35 y nueva «coherencia de coordinación v15» |
| B50-A, R42: failover y reloj | §2.4 | supuestos operativos, I51/I54; sin fencing ni detección automática | drills `FailoverInvalidatesAbsenceEvidenceTest`, `ClockStepBackInvalidatesAbsenceTest` | nueva «riesgo residual y drills» |
| B47-B-1: captura en pedido y copia en el intento | §5.5 | snapshot del pedido, copia validada, I49/I60/I61 | `OrderCapturesCommercialSnapshotTest`, `AttemptCopiesOrderSnapshotTest`, `AttemptSnapshotValidationAbortsBeforeInventoryTest`, `MissingCommercialSnapshotBlocksCheckoutTest` (plan Block 01; ruta HTTP pública pendiente de B7/bloque 02) | AC-40 (nueva, propuesta) |

---

**Cierre histórico de la propuesta v14 (revisión correctiva documental).** Este cierre describe el estado de la v14 y se conserva como registro histórico; no describe el estado documental posterior a la batería experimental v15.2 ni a la revisión documental v15. En aquella revisión no se modificó código, esquema, dependencias ni datos, y no se ejecutaron pruebas ni operaciones de base de datos. Las sondas SQL de T1–T4a se ejecutaron en una fase anterior y constan como evidencia experimental del diseño, no como pruebas de integración; en v14, T4b seguía **NO EJECUTADA**. No se aprobó el diseño completo ni se cerró Task008; no se creó un plan de implementación ni se avanzó al bloque 02. B42/B49 se mantienen sin cambios sustanciales con el protocolo post-lock.

**Nota de actualización documental posterior a v15.2.** La batería experimental v15.2 (17/17 métodos, 470 aserciones, 0 fallos) ejecutó T1–T4b, incluida T4b (7/7 PASS). Por tanto, T4b ya no está pendiente de ejecución experimental. Siguen pendientes las pruebas de integración de la aplicación (rutas HTTP y worker, adaptadores y mapeo de errores a `UNKNOWN`), que son la condición para cerrar la decisión 6 de §10.2 y para aprobar el Bloque 01. El diseño no se ha aprobado y Task008 no se ha cerrado.

**Nota de revisión documental v15 (v4.1).** Se incorporaron a los cuatro documentos de diseño las correcciones aprobadas v4.1: reserva inicial tardía con `Get` obligatorio y misma `R`; compatibilidad estado/motivo en `ALREADY_RELEASED`; `deadlineMismatch` con fingerprint original inmutable y combinaciones válidas/inválidas; fila §1.8 exacta, replay literal y protocolo de primera respuesta canónica con carrera POST/retry; gate E-B sin terminal antes de `E`; protocolo terminal uniforme; delimitación B51 (semántica aprobada, pruebas test-side, evaluador/consulta runtime e infraestructura externa fuera de Block 01); snapshot comercial en el plan de Block 01; y ausencia de rutas públicas/tokens/flags en Block 01 con B7 abierto. En esta revisión documental v15 no se ha modificado código, migraciones, esquema ni pruebas, ni se han ejecutado tests, SQL, sondas, `create-plan`, commits ni push. El diseño sigue pendiente de aprobación explícita del plan y Task008 no se ha cerrado.
