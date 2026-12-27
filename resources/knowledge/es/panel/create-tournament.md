---
id: tournaments.panel.create-tournament
title: Crear un torneo
summary: Crea un torneo para un evento con su capacidad, sus fechas de inscripción, sus reglas y sus opciones de inscripción, check-in y resultados.
category: activities
audience: panel
order: 210
keywords: [información para los inscritos, qué traer, contenido de los correos, correos a participantes, crear torneo, nuevo torneo, añadir torneo, organizar torneo, evento asociado, plazas, máximo de participantes, mínimo de participantes, número de rondas, apertura de inscripción, cierre de inscripción, invitados, check-in, confirmación manual, email de notificaciones, reporte de resultados, perfil de torneo, organización, imagen]
related: [tournaments.panel.overview, tournaments.panel.scoring, tournaments.panel.tournament-lifecycle, tournaments.panel.event-tournament, tournaments.panel.game-profiles, core.panel.mail-content]
conditions:
  permissions:
    all: ['tournaments:tournaments.create']
---
Un torneo siempre pertenece a un evento publicado. Puedes crearlo aquí, con todas sus opciones, o desde la pestaña **Configuración del torneo** del evento, con lo básico (lo explica la guía "Configurar el torneo desde su evento").

## Crear el torneo

1. En el menú lateral, abre **Actividades** y elige **Torneos**.
2. Pulsa **Crear torneo**.
3. Rellena las pestañas que necesites (las explica esta guía).
4. Pulsa **Crear**.

El torneo nace como **Borrador**: no se ve en la web hasta que abres la inscripción. Lo explica la guía "Abrir la inscripción, iniciar, finalizar y cancelar un torneo".

## General

- **Evento asociado**: el evento donde se juega. Solo salen los eventos publicados, y cada evento admite un solo torneo. La fecha de inicio del evento es la del torneo.
- **Nombre del torneo** y **Descripción**: lo que se ve en la web.
- **Información para los inscritos**: lo propio de este torneo que necesita quien juega (formato de la lista, qué traer, a qué hora llegar). Lo explica el apartado "Información para los inscritos".
- **Imagen**: opcional, hasta 2 MB.
- **Perfil de torneo**: elige uno para cargar sus estadísticas, su puntuación, sus desempates y sus emparejamientos en las pestañas de reglas. Los perfiles del sistema llevan una estrella. Si no eliges ninguno, el torneo empieza con 3 puntos por victoria, 1 por empate, 0 por derrota y 3 por bye, y los desempates Buchholz y Progresivo.
- **Organización**: las personas que organizan el torneo. Si tu web tiene encuestas, pueden gestionar las del torneo desde la web.

## Capacidad

- **Máximo de participantes**: déjalo vacío para no poner límite. Con el máximo alcanzado, nadie más puede inscribirse.
- **Mínimo de participantes**: cuántas inscripciones activas hacen falta para iniciar el torneo. Como mínimo, 2.
- **Número de rondas**: el tope de rondas. Si lo dejas vacío, el módulo no pone tope: generas rondas hasta que finalizas el torneo.

## Fechas

- **Apertura de inscripción**: desde cuándo se puede inscribir la gente. Vacío, desde que abres la inscripción.
- **Cierre de inscripción**: hasta cuándo. Tiene que ser posterior a la apertura y no puede pasar del inicio del evento. Vacío, la inscripción cierra al empezar el evento.

## Reglas

Las pestañas **Estadísticas**, **Reglas de puntuación**, **Configuración de desempates** y **Configuración de emparejamientos** deciden cómo se puntúa, cómo se desempata y cómo se empareja. Si has elegido un perfil, ya vienen rellenas y llevan la marca **Heredado del perfil de juego**. Lo explica la guía "Puntuación, desempates y emparejamientos".

## Opciones

| Campo | Qué decide |
|---|---|
| **Reporte de resultados** | Quién registra los resultados: **Solo administradores**, **Jugadores con confirmación** (un jugador informa y su rival confirma o discute) o **Jugadores sin confirmación** (cuenta en cuanto se informa). La organización siempre puede registrarlos y corregirlos. |
| **Permitir invitados** | Si se pueden inscribir personas sin cuenta, con su nombre y su correo. |
| **Mostrar participantes** | Si la página del torneo muestra la lista de inscritos mientras está abierta la inscripción. |
| **Requiere check-in** | Si los participantes tienen que hacer el check-in antes de empezar. |
| **Minutos antes para check-in** | Con check-in, cuántos minutos antes del inicio del evento se abre. |
| **Permitir auto check-in** | Con check-in, si los participantes lo hacen desde la web. Si no, lo haces tú en la pestaña **Participantes**. |
| **Requiere confirmación manual** | Si cada inscripción necesita tu aprobación antes de poder jugar. |
| **Email de notificaciones** | Obligatorio. Recibe un aviso de cada inscripción y de cada baja, y de los resultados que los jugadores discuten. Como puede ser la dirección de cualquiera, lee el nombre público de cada persona, o "Participante sin nombre público" si no lo tiene, nunca el nombre de su cuenta. Quien puede gestionar participantes o registrar resultados los ve además en los avisos de la web (la campana), y puede apagarlos en **Ajustes de la cuenta** (*Gestión de torneos*). |

Los valores con que empiezan **Reporte de resultados**, **Permitir invitados**, **Requiere check-in** y **Minutos antes para check-in** salen de los ajustes del módulo.

Si tu web tiene encuestas, esta pestaña trae además el campo **Encuesta al terminar**, con su propia ayuda.

## Información para los inscritos

Un texto con enlaces de hasta 1.000 caracteres, en la pestaña **General**. Las direcciones que empiezan por `http://` o `https://` se convierten en enlaces. El resto sale tal cual, sin negritas ni formato.

- **Dónde sale**: en los correos de inscripción, inscripción aprobada y recordatorio, también a los invitados, y en la página del torneo solo para quien está inscrito y para las personas de **Organización**. Nadie más lo ve, así que puedes poner, por ejemplo, un teléfono de contacto.
- **Cuándo cambiarlo**: en cualquier momento, también con el torneo publicado o empezado, y no vuelve a revisión. Cada correo lleva el texto que hay al enviarlo, así que un recordatorio enviado días después ya sale con el cambio.
- **Quién lo cambia**: quien puede editar el torneo, solo desde el panel: aquí o en la pestaña **Configuración del torneo** del evento. Cada cambio queda anotado en el registro del servidor (no en el panel) con quién lo hizo y cuándo, nunca con el texto.

## Los correos a los participantes

El texto general de los correos que reciben los participantes (inscripción recibida, inscripción confirmada, inscripción aprobada, recordatorio y torneo cancelado) se cambia, si tienes el permiso **Editar el contenido de los correos**, en **Sistema** → **Configuración** → **Contenido de los correos**: el asunto, el texto de la asociación y la despedida, para contar, por ejemplo, cómo se paga la inscripción o las normas del local. Salvo en "Torneo cancelado", que es solo texto, también puedes añadir hasta dos botones. Tu texto va después de los datos del torneo y antes del botón. El saludo, las líneas con la fecha, las notas y el check-in, el botón del torneo (o el de cancelar de los invitados) y el aviso de privacidad de los correos de inscripción no cambian. Vale para todos los torneos. Lo de cada torneo va en **Información para los inscritos**.

Los avisos a la organización, los de resultados y descalificación y el correo que pide a un invitado confirmar su inscripción no se pueden cambiar.

## Si algo no sale bien

- **No sale el evento en Evento asociado**: no está publicado. Publícalo antes.
- **No deja guardar con un evento**: ese evento ya tiene torneo. Búscalo en la lista de torneos.
- **"El cierre de inscripción no puede ser posterior al inicio del evento (…)"**: adelanta el cierre o déjalo vacío.

[[action:filament.admin.resources.tournaments.create|Crear un torneo]]
