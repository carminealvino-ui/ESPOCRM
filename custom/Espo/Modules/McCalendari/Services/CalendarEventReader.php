<?php
declare(strict_types=1);

namespace Espo\Modules\McCalendari\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class CalendarEventReader
{
    /** Produces CRM input without writing any records or sending invitations. */
    public function normalize(string $provider, array $event, bool $personalCalendar): array
    {
        if (!in_array($provider, ['google', 'outlook'], true) ||
            !is_string($event['id'] ?? null) || $event['id'] === '') {
            throw new InvalidArgumentException('Invalid provider event identity.');
        }

        $google = $provider === 'google';
        $removed = $google
            ? ($event['status'] ?? '') === 'cancelled'
            : isset($event['@removed']) || ($event['isCancelled'] ?? false) === true;
        if ($removed) {
            return ['remoteId' => $event['id'], 'removed' => true];
        }

        $privacy = $google ? ($event['visibility'] ?? '') : ($event['sensitivity'] ?? '');
        $private = $personalCalendar || in_array($privacy, ['private', 'personal', 'confidential'], true);
        $start = $event['start'] ?? [];
        $end = $event['end'] ?? [];
        if (!is_array($start) || !is_array($end)) {
            throw new RuntimeException('Calendar event times are missing.');
        }

        $allDay = $google ? isset($start['date']) : ($event['isAllDay'] ?? false) === true;
        $first = $this->parseBoundary($start, $allDay, $google);
        $last = $this->parseBoundary($end, $allDay, $google);
        if ($first > $last || ($allDay && $first == $last)) {
            throw new RuntimeException('Calendar event times are out of order.');
        }

        $title = $google ? ($event['summary'] ?? '') : ($event['subject'] ?? '');

        return [
            'remoteId' => $event['id'],
            'removed' => false,
            'private' => $private,
            'allDay' => $allDay,
            'name' => is_string($title) && trim($title) !== '' ? trim($title) : 'Impegno',
            'dateStart' => $first->format($allDay ? 'Y-m-d' : 'Y-m-d H:i:s'),
            'dateEnd' => $last->format($allDay ? 'Y-m-d' : 'Y-m-d H:i:s'),
        ];
    }

    private function parseBoundary(array $boundary, bool $allDay, bool $google): DateTimeImmutable
    {
        $raw = $allDay && $google ? ($boundary['date'] ?? null) : ($boundary['dateTime'] ?? null);
        $pattern = $allDay && $google
            ? '/^\d{4}-\d{2}-\d{2}$/D'
            : '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/D';
        if (!is_string($raw) || !preg_match($pattern, $raw)) {
            throw new RuntimeException('Invalid calendar event date.');
        }

        $utc = new DateTimeZone('UTC');
        if ($allDay) {
            // Provider end dates are exclusive. Retain the calendar dates.
            $day = substr($raw, 0, 10);
            $result = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $utc);
            if (!$result || $result->format('Y-m-d') !== $day) {
                throw new RuntimeException('Invalid all-day calendar date.');
            }

            return $result;
        }

        $hasOffset = (bool) preg_match('/(?:Z|[+-]\d{2}:\d{2})$/D', $raw);
        $zone = $utc;
        if (!$hasOffset) {
            $name = $boundary['timeZone'] ?? '';
            if (!is_string($name) || $name === '' || (!$google && $name !== 'UTC')) {
                throw new RuntimeException('Calendar response is missing an unambiguous time zone.');
            }
            $zone = new DateTimeZone($name);
        }

        $parsed = new DateTimeImmutable($raw, $zone);
        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] || $errors['error_count'])) {
            throw new RuntimeException('Invalid calendar timestamp.');
        }

        return $parsed->setTimezone($utc);
    }
}
