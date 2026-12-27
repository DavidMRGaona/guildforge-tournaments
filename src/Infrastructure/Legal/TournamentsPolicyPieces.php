<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about tournaments (tournaments#257). In Spanish and written here, as the policy is
 * only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * Whoever changes what is kept, which name somebody reads, who gets the notices or what an erasure leaves
 * goes over these texts too.
 */
final class TournamentsPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'tournaments.results',
                title: 'Torneos',
                data: 'Si confirma su asistencia, su orden de emparejamiento, sus partidas con el rival, las puntuaciones, las estadísticas y el resultado, y su puesto. También los resultados que comunica, confirma, discute o cambia, con el motivo si lo escribe. Lo usamos para llevar las rondas y la clasificación y para poder revisar los cambios.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'Sí, si juega en el torneo.',
                retention: 'La indicada en el apartado {{apartado_plazos}}. Al borrar sus datos, sus partidas, sus resultados y su puesto se quedan sin su nombre, para no cambiar la clasificación de los demás, y se borran los motivos que escribió y los que otras personas escribieron sobre sus partidas.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'tournaments.organization',
                title: 'Organización de torneos',
                data: 'Qué torneos organiza, si la asociación le indica como quien los organiza, y el correo que la asociación indica en un torneo para recibir sus avisos, que puede ser el de quien lo crea o lo organiza.',
                legalBasis: 'Interés legítimo en saber quién organiza cada torneo y en que reciba sus avisos (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si pide que se quite, deja de constar y de recibir esos avisos.',
                retention: 'Mientras el torneo lo tenga indicado o hasta que pida que se quite. Darse de baja de la cuenta no lo quita. Al anonimizar la cuenta, sigue constando que alguien organizó el torneo, sin su nombre, y el correo de los avisos se quita si es el suyo.',
                order: 20,
            ),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Cualquier persona, que puede ver su nombre si participa en un torneo, en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación. Si tiene cuenta, sale su nombre público o, si no lo tiene, "Participante sin nombre público". Si se inscribió sin cuenta, sale el nombre que dio.', order: 1),
            new PolicyLineDTO('Quien recibe por correo los avisos de un torneo, que ve su nombre público, si lo tiene, o el que dio al inscribirse sin cuenta, y su correo. Si discute un resultado, ve también el motivo. Quienes gestionan los torneos de la asociación ven el nombre de su cuenta.', order: 2),
            new PolicyLineDTO('Su rival en un torneo, que recibe su nombre público y el resultado que usted comunica y, si discute el suyo, el motivo.', order: 3),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('Al darse de baja, también se cancelan las inscripciones en torneos que hizo sin cuenta, si tienen el correo que verificó y su mismo nombre y el torneo no ha empezado.', order: 5),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Places, 'torneos'),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'torneos'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'se inscriben en una actividad'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::DuplicateGuardEnds, 'empieza o se cancela el torneo'),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'los torneos'),
        ];
    }
}
