<?php

namespace App\Services;

use App\Models\Visit;
use Carbon\Carbon;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use RuntimeException;
use Throwable;

class GoogleCalendarService
{
    private function makeCalendarClient(string $subjectEmail): Calendar
    {
        $credRelPath = (string) config('services.google_sheets.credentials', 'storage/app/google/service-account.json');
        $credFullPath = str_starts_with($credRelPath, '/') || preg_match('/^[A-Za-z]:\\\\/', $credRelPath)
            ? $credRelPath
            : base_path($credRelPath);

        if (! is_file($credFullPath)) {
            throw new RuntimeException("File kredensial Google Service Account tidak ditemukan di: {$credRelPath}");
        }

        $client = new Client();
        $client->setApplicationName('PROvisit Calendar Sync');
        $client->setAuthConfig($credFullPath);
        $client->addScope(Calendar::CALENDAR_EVENTS);
        $client->setSubject($subjectEmail);

        return new Calendar($client);
    }

    public function syncVisitEvent(Visit $visit): void
    {
        $calendarId = (string) config('services.google_calendar.marketing_calendar_id', '');
        if ($calendarId === '') {
            return;
        }

        try {
            $service = $this->makeCalendarClient($calendarId);
            $visit->loadMissing(['customer', 'customerPic', 'primarySalesUser', 'principalReviews.principal']);

            $dateStr = Carbon::parse($visit->visit_date)->format('Y-m-d');
            $startTimeStr = $visit->start_time ? Carbon::parse($visit->start_time)->format('H:i:s') : '09:00:00';
            $start = Carbon::parse("{$dateStr} {$startTimeStr}", 'Asia/Jakarta');
            $end = $visit->end_time
                ? Carbon::parse("{$dateStr} " . Carbon::parse($visit->end_time)->format('H:i:s'), 'Asia/Jakarta')
                : $start->copy()->addHour();

            $principals = $visit->principalReviews
                ->map(fn ($r) => $r->principal?->name)
                ->filter()
                ->implode(', ');

            $customerName = $visit->customer?->name ?? $visit->customer_name_snapshot ?? '-';
            $picName = $visit->customerPic?->name ?? $visit->pic_name_snapshot ?? '-';
            $summaryTitle = $visit->title ?: ($visit->agenda ?: 'Customer Visit');

            $descLines = array_filter([
                "Kode Visit: {$visit->visit_code}",
                "Customer: {$customerName}",
                "PIC Pelanggan: {$picName}",
                'Sales PIC: ' . ($visit->primarySalesUser?->name ?? '-'),
                'Principal: ' . ($principals !== '' ? $principals : '-'),
                'Tipe Kunjungan: ' . ($visit->visit_type ?? '-'),
                $visit->agenda ? "Agenda: {$visit->agenda}" : null,
                $visit->previsit_notes ? "Catatan: {$visit->previsit_notes}" : null,
            ]);

            $event = new Event([
                'summary' => "{$summaryTitle} - {$customerName}",
                'location' => $visit->customer?->address ?? ($visit->customer?->city ?? ''),
                'description' => implode("\n", $descLines),
                'start' => new EventDateTime([
                    'dateTime' => $start->toRfc3339String(),
                    'timeZone' => 'Asia/Jakarta',
                ]),
                'end' => new EventDateTime([
                    'dateTime' => $end->toRfc3339String(),
                    'timeZone' => 'Asia/Jakarta',
                ]),
            ]);

            if ($visit->google_calendar_event_id) {
                $updated = $service->events->update($calendarId, $visit->google_calendar_event_id, $event);
                $visit->updateQuietly(['google_calendar_event_id' => $updated->getId()]);
            } else {
                $created = $service->events->insert($calendarId, $event);
                $visit->updateQuietly(['google_calendar_event_id' => $created->getId()]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function deleteVisitEvent(Visit $visit): void
    {
        $calendarId = (string) config('services.google_calendar.marketing_calendar_id', '');
        if ($calendarId === '' || ! $visit->google_calendar_event_id) {
            return;
        }

        try {
            $service = $this->makeCalendarClient($calendarId);
            $service->events->delete($calendarId, $visit->google_calendar_event_id);
        } catch (Throwable $e) {
            report($e);
        }
    }
}