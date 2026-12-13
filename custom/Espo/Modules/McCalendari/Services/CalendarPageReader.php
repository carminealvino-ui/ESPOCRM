<?php
declare(strict_types=1);

namespace Espo\Modules\McCalendari\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class CalendarPageReader
{
    /** The transport accepts a URL and returns a status code and decoded JSON. */
    public function google(string $calendarId, callable $get, ?string $checkpoint = null, ?string $page = null, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): array
    {
        if ($calendarId === '') {
            throw new InvalidArgumentException('Missing Google calendar ID.');
        }

        $query = ['showDeleted' => 'true', 'showHiddenInvitations' => 'true', 'singleEvents' => 'false', 'maxResults' => 250];
        if ($from && $to) {
            if ($from >= $to || $checkpoint !== null) {
                throw new InvalidArgumentException('Invalid Google calendar view.');
            }
            $query['singleEvents'] = 'true';
            $query['timeMin'] = $from->format(DATE_ATOM);
            $query['timeMax'] = $to->format(DATE_ATOM);
        }

        if ($checkpoint !== null) {
            $query['syncToken'] = $checkpoint;
        }
        if ($page !== null) {
            $query['pageToken'] = $page;
        }

        [$status, $body] = $get('https://www.googleapis.com/calendar/v3/calendars/' .
            rawurlencode($calendarId) . '/events?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        if ($status === 410 && $checkpoint !== null) {
            return ['events' => [], 'next' => null, 'checkpoint' => null, 'reset' => true];
        }

        $this->assertSuccess($status, $body, 'items');
        $next = $this->readToken($body, 'nextPageToken');
        $sync = $this->readToken($body, 'nextSyncToken');
        if (($next === null) === ($sync === null)) {
            throw new RuntimeException('Unexpected Google calendar cursor.');
        }

        return ['events' => $body['items'] ?? [], 'next' => $next, 'checkpoint' => $sync, 'reset' => false];
    }

    /** Outlook secondary calendars use a bounded calendarView pass. */
    public function outlook(
        string $calendarId,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        callable $get,
        ?string $page = null,
    ): array {
        if ($calendarId === '' || $from >= $to) {
            throw new InvalidArgumentException('Invalid Outlook calendar range.');
        }

        $path = '/v1.0/me/calendars/' . rawurlencode($calendarId) . '/calendarView';
        $query = ['startDateTime' => $from->format(DATE_ATOM), 'endDateTime' => $to->format(DATE_ATOM), '$top'=>1000];
        $url = $page ?? ('https://graph.microsoft.com' . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $this->assertOutlookUrl($url, $path);

        [$status, $body] = $get($url);
        $this->assertSuccess($status, $body, 'value');
        $next = $this->readToken($body, '@odata.nextLink');
        if ($next !== null) {
            $this->assertOutlookUrl($next, $path);
        }

        return ['events' => $body['value'] ?? [], 'next' => $next, 'checkpoint' => null, 'reset' => false];
    }

    private function assertSuccess(int $status, mixed $body, string $itemsField): void
    {
        if ($status !== 200 || !is_array($body) || (isset($body[$itemsField]) && !is_array($body[$itemsField]))) {
            throw new RuntimeException('Unsupported calendar response, HTTP ' . $status);
        }
    }

    private function readToken(array $body, string $field): ?string
    {
        $value = $body[$field] ?? null;
        if ($value !== null && (!is_string($value) || $value === '')) {
            throw new RuntimeException('Malformed calendar cursor.');
        }

        return $value;
    }

    private function assertOutlookUrl(string $url, string $expectedPath): void
    {
        $expected = rawurldecode($expectedPath);
        $calendar = substr($expected, strlen('/v1.0/me/calendars/'), -strlen('/calendarView'));
        $allowedPaths = [$expected, "/v1.0/me/calendars('" . str_replace("'", "''", $calendar) . "')/calendarView"];
        $parsed = parse_url($url);
        if (!is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https' ||
            strcasecmp($parsed['host'] ?? '', 'graph.microsoft.com') !== 0 ||
            isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['fragment']) ||
            ($parsed['port'] ?? 443) !== 443 ||
            !in_array(rawurldecode($parsed['path'] ?? ''), $allowedPaths, true)) {
            throw new RuntimeException('Unexpected Outlook pagination URL.');
        }
    }
}
