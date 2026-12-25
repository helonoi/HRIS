<?php

declare(strict_types=1);

namespace App\Modules\Organization\Enums;

/**
 * Kode tetap alasan bawaan. Barisnya dibuat migrasi `assignment_reasons`. Pakai kode ini untuk mengenali
 * alasan, bukan namanya. Alasan yang ditambah HR tidak punya kode. Internal modul Organization.
 */
enum AssignmentReasonCode: string
{
    case InitialPlacement = 'initial_placement';
    case Promotion = 'promotion';
    case Demotion = 'demotion';
    case Transfer = 'transfer';
    case LegalEntityChange = 'legal_entity_change';
    case TemporaryAssignment = 'temporary_assignment';
    case TemporaryAssignmentEnd = 'temporary_assignment_end';
    case Reorganization = 'reorganization';
    case ManagerChange = 'manager_change';
    case DataCorrection = 'data_correction';
}
