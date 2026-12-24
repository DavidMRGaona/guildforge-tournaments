---
id: tournaments.panel.participants
title: Gestionar los participantes de un torneo
summary: Añade participantes, aprueba inscripciones, haz el check-in, retira o descalifica a alguien y revisa a las personas sin cuenta, desde la pestaña Participantes del torneo.
category: activities
audience: panel
order: 240
keywords: [participantes, inscritos, inscripciones, jugadores, añadir participante, apuntar a alguien, aprobar inscripción, confirmar participante, confirmación manual, check-in, presentado, retirar, dar de baja, descalificar, expulsar, invitado, invitado/a, anonimizado, borrar datos, protección de datos, sin cuenta, cuenta dada de baja, cuenta desactivada, email sin confirmar, posible duplicado, caducada, semilla, bye recibido]
related: [tournaments.panel.tournament-lifecycle, tournaments.panel.rounds, tournaments.panel.settings, tournaments.panel.overview]
conditions:
  permissions:
    all: ['tournaments:tournaments.manage_participants']
---
Los participantes de un torneo están en la pestaña **Participantes** de su ficha. Desde ahí haces todo lo que la web no deja hacer a los jugadores.

## Ver los participantes

1. Abre **Actividades** → **Torneos** y pulsa el torneo en la lista (o **Editar** en su menú **⋯**).
2. Baja hasta la pestaña **Participantes**.

Arriba de la lista ves un resumen, por ejemplo "12 total · 8 confirmados · 4 con check-in". Cada fila muestra el **Nombre**, el **Email**, si es **Invitado** (sin cuenta), el **Estado**, el **Bye recibido**, la **Semilla**, la **Hora de check-in** y la **Fecha de inscripción**. En una pantalla estrecha solo ves el **Nombre** y el **Estado**: el resto de columnas aparecen según el ancho de la pantalla (**Bye recibido**, **Semilla** y **Hora de check-in**, solo en pantallas muy anchas). Puedes filtrar por **Estado** y por **Email confirmado**.

Dos marcas te ayudan con las personas sin cuenta:

- Bajo el estado, **Email sin confirmar**: aún no ha pulsado el enlace del correo. Dice hasta cuándo tiene plaza ("caduca el …") o que no ocupa plaza hasta confirmar.
- **Posible duplicado**: otra inscripción del torneo se hizo desde la misma conexión y navegador hace poco. Revísala antes de aprobarla.

## Quién juega las rondas

Las rondas solo emparejan a los participantes **Confirmado** o **Registrado**:

- Si el torneo tiene **Requiere confirmación manual**, aprueba cada inscripción con **Confirmar**.
- Si tiene **Requiere check-in**, las inscripciones se quedan en **Inscrito** hasta que hacen el check-in. **Check-in seleccionados** lo hace de una vez.
- Si no pide ninguna de las dos, la inscripción pasa sola a **Confirmado**: con cuenta, al inscribirse y, sin cuenta, al confirmar su email. No reciben el correo "Inscripción aprobada".

Si quitas la confirmación manual o el check-in de un torneo que aún no ha empezado, y ya no pide ninguna de las dos, las inscripciones en **Inscrito** que no esperan la confirmación del email pasan a **Confirmado** al guardar.

## Añadir a alguien

1. Pulsa **Añadir participante**.
2. Elige su **Usuario** o, si no tiene cuenta, escribe el **Nombre del invitado** y, si quieres, el **Email del invitado**.
3. Elige el **Estado**: **Inscrito**, **Confirmado** o **Registrado**.
4. Si quieres, escribe su **Semilla**.
5. Pulsa **Crear**.

Desde el panel no cuentan las fechas de inscripción: puedes añadir a alguien con la inscripción cerrada o el torneo empezado. Sí cuenta el **Máximo de participantes**. El email de un invitado añadido aquí se da por confirmado, y no se envía ningún correo.

## Las acciones de cada fila

Están en el menú **⋯** de cada fila. Solo salen las que valen para esa inscripción.

| Acción | Cuándo sale | Qué hace | Correo |
|---|---|---|---|
| **Confirmar** | Inscripción **Inscrito** en un torneo con confirmación manual | La aprueba. Puedes escribir **Notas para el participante**. | "Inscripción aprobada", con las notas |
| **Marcar email como confirmado** | Persona sin cuenta con el email sin confirmar | Hace como si hubiera pulsado el enlace del correo y ocupa su plaza. | Su correo de inscripción |
| **Check-in** | Inscripción que puede hacer el check-in (en un torneo con confirmación manual, solo **Confirmado**) | La pasa a **Registrado**. | Ninguno |
| **Retirar** | Inscripción activa | La pasa a **Retirado** y libera su plaza. | Ninguno |
| **Descalificar** | Inscripción activa | La pasa a **Descalificado**. Puedes escribir un **Motivo**. No se puede deshacer, y esa persona no puede volver a inscribirse. | "Descalificación", con el motivo |
| **Borrar** | Siempre | La quita de la lista. | Ninguno |

Seleccionando varias filas tienes **Confirmar seleccionados**, **Check-in seleccionados**, **Descalificar seleccionados** y borrar. Cada una se aplica a quien la admite. Si alguien no la admite, sale "Participantes sin cambios: …" con el motivo.

Desde el panel puedes retirar a alguien en cualquier momento, también con el torneo en curso. Los jugadores solo pueden cancelar su inscripción desde la web hasta que empieza el evento.

## Personas sin cuenta

En un torneo con **Permitir invitados**, quien no tiene cuenta se inscribe con su nombre y su correo, y recibe un enlace para confirmarlo. Si no lo confirma a tiempo, su inscripción pasa a **Caducada**, recibe un correo y su plaza queda libre. La guía de ajustes explica el plazo y si guarda plaza mientras tanto.

### Cuándo se borran sus datos

Pasado un tiempo desde el final del torneo, o desde su cancelación, la web borra el nombre y el email de quien se inscribió sin cuenta, y sus enlaces dejan de funcionar. Su fila se queda como **Invitado/a**, con su estado, y las rondas y la clasificación no cambian. También se borran los motivos escritos en los enfrentamientos que jugó, porque pueden nombrarle.

- El plazo lo elige la administración en **Sistema** → **Configuración** → **Privacidad**. Allí también se puede desactivar.
- Finaliza o cancela cada torneo cuando acabe: el plazo cuenta desde ese momento. Si nadie lo cierra, cuenta desde el final del evento o, si se siguió jugando después, desde la última ronda o el último resultado.
- Si alguien pide que se borren sus datos antes de que empiece el torneo, su plaza sigue ocupada por **Invitado/a**. Pulsa **Retirar** en su fila para liberarla.
- También puedes ver un **Invitado/a** retirado antes de tiempo. Es de alguien que se retiró con su cuenta, se apuntó después sin ella y al final recuperó su inscripción con la cuenta. Sigue en la lista con su nombre, en la fila de su cuenta, y ocupa una sola plaza.

## Cuando una cuenta se da de baja

Si alguien da de baja su cuenta, o la administración la desactiva, sus inscripciones en los torneos que no han empezado pasan solas a **Retirado** y sus plazas quedan libres. La organización recibe el mismo aviso que con cualquier cancelación, sin el email de esa persona.

- También se cancela la inscripción que hizo sin iniciar sesión, con el email verificado y el nombre de su cuenta. Con otro nombre no, porque puede ser de otra persona que usa el mismo email. Si sabes que no va a venir, pulsa **Retirar**. Tampoco se cancela si se apuntó después de darse de baja.
- Los torneos en curso o finalizados no cambian. En uno en curso, retira a esa persona con **Retirar** para que no salga en las siguientes rondas.
- Quien está en el campo **Organización** sigue en él. Cámbialo tú si hace falta.
- Si la cuenta se recupera, la inscripción no vuelve: esa persona tiene que apuntarse otra vez, o puedes añadirla tú.

## Si algo no sale bien

- **"El torneo está completo"**: no queda plaza. Retira a alguien o sube el **Máximo de participantes**.
- **"Este usuario ya tiene una inscripción en este torneo."**: búscalo en la lista.
- **"Ya hay una inscripción con este email."**: ya hay una persona sin cuenta inscrita con ese correo.
- **"Esta inscripción no admite esa acción en su estado actual."**: el estado ha cambiado o la acción no vale para él. Recarga la lista.

[[action:filament.admin.resources.tournaments.index|Ver los torneos]]
