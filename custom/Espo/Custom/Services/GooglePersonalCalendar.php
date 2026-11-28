<?php
namespace Espo\Custom\Services;

use Espo\ORM\Entity;

/** Regola per il solo calendario personale: Google -> impegni privati, nessuna esportazione. */
class GooglePersonalCalendar
{
    public static function accountFor(Entity $calendar, Entity $account): Entity
    {
        if ($calendar->get('userId') !== '67c93e694705fde80'
            || $calendar->get('googleCalendarId') !== '67f22a95216a801f5') return $account;
        $personal = clone $account;
        $personal->set([
            'calendarDirection' => 'GCToEspo',
            'calendarDefaultEntity' => 'Meeting',
            'calendarEntityTypes' => ['Meeting'],
            'calendarStartDate' => '2026-11-28',
            'calendarAssignDefaultTeam' => false,
            'dontSyncEventAttendees' => true,
            'personalCalendarImport' => true,
        ]);
        return $personal;
    }
}
